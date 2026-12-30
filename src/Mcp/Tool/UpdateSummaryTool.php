<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\User;
use App\Mcp\BookView;
use App\Mcp\ReadableBooks;
use App\Metadata\LanguagePolicy;
use App\Metadata\Quality\SummaryInspector;
use App\Metadata\Quality\SummaryIssue;
use App\Metadata\Quality\TextCleaner;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\SecurityBundle\Security;

class UpdateSummaryTool
{
    /**
     * Why a summary is refused, in words the client can act on.
     */
    private const array PROBLEMS = [
        'empty' => 'the summary is empty',
        'refusal' => 'it reads like a refusal or an "I could not find" answer: only write a summary when you know this exact book',
        'wrong_language' => 'it is not written in the expected language (%s)',
    ];

    public function __construct(
        private readonly ReadableBooks $readableBooks,
        private readonly EntityManagerInterface $entityManager,
        private readonly BookView $bookView,
        private readonly LanguagePolicy $languagePolicy,
        private readonly Security $security,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'update_summary',
        description: 'Replace the summary of a book, or remove a wrong one with an empty summary. Write it from what get_book returns (or a web search for this exact book), in the language it gives, as one or two paragraphs of plain text (no markdown, no title, no "Here is a summary") and without spoiling the end. Summaries that break these rules are refused with the reason. Verified books were checked by a librarian: only change them when asked. Administrators only.',
    )]
    public function __invoke(
        #[Schema(description: 'Book id')]
        int $bookId,
        #[Schema(description: 'The new summary; an empty string removes the current one')]
        string $summary,
    ): array {
        $book = $this->readableBooks->editable($bookId);
        $user = $this->security->getUser();
        $language = $this->languagePolicy->forBook($book, $user instanceof User ? $user : null) ?? 'en';

        if (trim($summary) === '') {
            $book->setSummary(null);
            $this->entityManager->flush();

            return $this->bookView->brief($book) + ['summary' => null];
        }

        $summary = TextCleaner::clean($summary);
        $blocking = array_values(array_filter(
            SummaryInspector::inspect($summary, $language),
            static fn (SummaryIssue $i) => $i->needsRegeneration(),
        ));
        if ($blocking !== []) {
            throw new ToolCallException('Summary refused: '.implode('; ', array_map(fn (SummaryIssue $i) => $this->explain($i, $language), $blocking)).'. Fix it and call update_summary again.');
        }

        $book->setSummary($summary);
        $this->entityManager->flush();

        return $this->bookView->brief($book) + ['summary' => $summary];
    }

    private function explain(SummaryIssue $issue, string $language): string
    {
        $text = self::PROBLEMS[$issue->value] ?? $issue->value;

        return $issue === SummaryIssue::WrongLanguage ? sprintf($text, $language) : $text;
    }
}
