<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\Book;
use App\Mcp\BookView;
use App\Metadata\Thema\ThemaScheme;
use App\Repository\BookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;

class SetThemaTool
{
    public const int MAX_CODES = 6;

    public function __construct(
        private readonly BookRepository $bookRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly BookView $bookView,
        private readonly ThemaScheme $scheme,
    ) {
    }

    /**
     * @param list<string> $codes
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'set_thema',
        description: 'Replace the Thema classification of a book: one to three subject codes, the most specific that fit, the main subject first (e.g. FFP for a police procedural, XAMG for a shonen manga), then optional qualifiers for place (1…), period (3…) or interest age (5…). Find codes with find_thema_codes; use only codes it returned. Verified books were checked by a librarian: only change them when asked.',
    )]
    public function __invoke(
        int $bookId,
        #[Schema(items: ['type' => 'string'], minItems: 1, maxItems: self::MAX_CODES)]
        array $codes,
    ): array {
        $book = $this->bookRepository->find($bookId);
        if (!$book instanceof Book) {
            throw new ToolCallException(sprintf('No book with id %d.', $bookId));
        }
        $codes = array_values(array_unique(array_map(static fn (string $c): string => strtoupper(trim($c)), array_filter($codes, is_string(...)))));
        $unknown = array_filter($codes, fn (string $code): bool => !$this->scheme->has($code));
        if ($unknown !== []) {
            throw new ToolCallException(sprintf('Unknown Thema codes: %s. Use find_thema_codes.', implode(', ', $unknown)));
        }
        // Subjects first: the first one is the main subject
        $subjects = array_values(array_filter($codes, static fn (string $code): bool => !ctype_digit($code[0])));
        if ($subjects === []) {
            throw new ToolCallException('At least one subject code is needed (a code starting with a letter); qualifiers alone do not classify a book.');
        }
        $book->setThema([...$subjects, ...array_diff($codes, $subjects)]);
        $this->entityManager->flush();

        return $this->bookView->brief($book) + ['thema' => $this->bookView->thema($book)];
    }
}
