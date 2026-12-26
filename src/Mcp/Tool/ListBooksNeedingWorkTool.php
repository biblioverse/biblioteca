<?php

namespace App\Mcp\Tool;

use App\Entity\Book;
use App\Mcp\BookView;
use App\Mcp\ReadableBooks;
use App\Metadata\LanguagePolicy;
use App\Metadata\Quality\SummaryInspector;
use App\Metadata\Quality\SummaryIssue;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;

class ListBooksNeedingWorkTool
{
    private const int BATCH_SIZE = 500;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BookView $bookView,
        private readonly ReadableBooks $readableBooks,
        private readonly LanguagePolicy $languagePolicy,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'list_books_needing_work',
        description: 'Books whose summary is missing or has problems (chat preamble, refusal like "I could not find this book", wrong language), that have no tags, whose tags break the rules of list_tag_kinds (a parent tag instead of a sub-tag, a required kind missing, several tags of a single kind), or that a librarian has not verified yet (mark them with set_verified once checked). Page through with "afterId".',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function __invoke(
        #[Schema(enum: ['missing_summary', 'problematic_summary', 'missing_tags', 'tag_issues', 'not_verified'])]
        string $problem,
        #[Schema(minimum: 1, maximum: 100)]
        int $limit = 20,
        #[Schema(description: 'Continue after this book id (the "next_after_id" of the previous call)')]
        int $afterId = 0,
    ): array {
        $limit = max(1, min(100, $limit));
        $books = [];
        $lastId = max(0, $afterId);

        do {
            /** @var list<Book> $batch */
            $query = $this->entityManager->getRepository(Book::class)->createQueryBuilder('b')
                ->where('b.id > :lastId')->setParameter('lastId', $lastId)
                ->orderBy('b.id')->setMaxResults(self::BATCH_SIZE);
            $this->readableBooks->restrict($query, 'b');
            // The database narrows the books down; reasons() has the last word
            match ($problem) {
                'not_verified' => $query->andWhere('b.verified = false'),
                'missing_summary' => $query->andWhere("b.summary IS NULL OR b.summary = ''"),
                'problematic_summary' => $query->andWhere("b.summary IS NOT NULL AND b.summary <> ''"),
                // No tag, or an empty or blank one: a quote right after the opening one, or spaces at the start of a tag
                'missing_tags' => $query->andWhere("b.tags IS NULL OR b.tags NOT LIKE '%\"%' OR b.tags LIKE '%\"\"%' OR b.tags LIKE '%[\" %' OR b.tags LIKE '%,\" %' OR b.tags LIKE '%, \" %'"),
                default => $query,
            };
            /** @var list<Book> $batch */
            $batch = $query->getQuery()->getResult();
            foreach ($batch as $book) {
                $lastId = (int) $book->getId();
                $reasons = $this->reasons($book, $problem);
                if ($reasons !== []) {
                    $books[] = $this->bookView->brief($book) + ['problems' => $reasons];
                    if (count($books) >= $limit) {
                        break 2;
                    }
                }
            }
            $this->entityManager->clear();
        } while (count($batch) === self::BATCH_SIZE);

        return ['books' => $books, 'next_after_id' => count($books) >= $limit ? $lastId : null];
    }

    /**
     * @return list<string>
     */
    private function reasons(Book $book, string $problem): array
    {
        return match ($problem) {
            'missing_summary' => $book->isSummaryEmpty() ? ['empty'] : [],
            'missing_tags' => $book->isTagsEmpty() ? ['no tags'] : [],
            'not_verified' => $book->isVerified() ? [] : ['not verified'],
            // Tags without kind are the librarian's business (organize_tags), not the book's
            'tag_issues' => array_values(array_filter($this->bookView->tagIssues($book), static fn (string $issue): bool => !str_starts_with($issue, 'tags without kind'))),
            default => $book->isSummaryEmpty() ? [] : array_values(array_map(
                static fn (SummaryIssue $i) => $i->value,
                array_filter(SummaryInspector::inspect($book->getSummary(), $this->languagePolicy->forBook($book)), static fn (SummaryIssue $i) => $i->needsRegeneration()),
            )),
        };
    }
}
