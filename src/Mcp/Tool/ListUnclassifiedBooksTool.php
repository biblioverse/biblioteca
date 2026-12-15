<?php

namespace App\Mcp\Tool;

use App\Entity\Book;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;

class ListUnclassifiedBooksTool
{
    private const int SUMMARY_LENGTH = 600;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'list_unclassified_books',
        description: 'Books without a Thema classification, with what is needed to classify them (title, authors, series, tags, the start of the summary), to classify them with classify_books. Page through with "afterId". "tag" keeps the books having this tag.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function __invoke(
        #[Schema(minimum: 1, maximum: 50)]
        int $limit = 20,
        #[Schema(description: 'Continue after this book id (the "next_after_id" of the previous call)')]
        int $afterId = 0,
        #[Schema(description: 'Only the books with this tag (any case)')]
        string $tag = '',
        #[Schema(description: 'Include the verified books (checked by a librarian)')]
        bool $includeVerified = false,
    ): array {
        $limit = max(1, min(50, $limit));
        $tag = mb_strtolower(trim($tag));
        $books = [];
        $lastId = max(0, $afterId);

        do {
            $qb = $this->entityManager->createQueryBuilder()
                ->select('b.id', 'b.title', 'b.authors', 'b.serie', 'b.serieIndex', 'b.tags', 'b.summary', 'b.language', 'b.extension')
                ->from(Book::class, 'b')
                ->where('b.thema IS NULL')
                ->andWhere('b.id > :lastId')->setParameter('lastId', $lastId)
                ->orderBy('b.id')
                ->setMaxResults(500);
            if (!$includeVerified) {
                $qb->andWhere('b.verified = false');
            }
            /** @var list<array{id: int, title: string, authors: array<string>|null, serie: ?string, serieIndex: ?float, tags: array<string>|null, summary: ?string, language: ?string, extension: string}> $rows */
            $rows = $qb->getQuery()->getArrayResult();
            foreach ($rows as $row) {
                $lastId = $row['id'];
                if ($tag !== '' && !in_array($tag, array_map(mb_strtolower(...), $row['tags'] ?? []), true)) {
                    continue;
                }
                $summary = trim(strip_tags((string) $row['summary']));
                $books[] = [
                    'id' => $row['id'],
                    'title' => $row['title'],
                    'authors' => array_values($row['authors'] ?? []),
                    'serie' => $row['serie'],
                    'serie_index' => $row['serieIndex'],
                    'tags' => array_values($row['tags'] ?? []),
                    'language' => $row['language'],
                    'format' => $row['extension'],
                    'summary' => mb_strlen($summary) > self::SUMMARY_LENGTH ? mb_substr($summary, 0, self::SUMMARY_LENGTH).'…' : $summary,
                ];
                if (count($books) >= $limit) {
                    break 2;
                }
            }
        } while (count($rows) === 500);

        $remaining = $this->entityManager->createQueryBuilder()->select('count(b.id)')->from(Book::class, 'b')->where('b.thema IS NULL')->getQuery()->getSingleScalarResult();

        return ['books' => $books, 'next_after_id' => count($books) >= $limit ? $lastId : null, 'unclassified_in_library' => (int) $remaining];
    }
}
