<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\Book;
use App\Metadata\Thema\ThemaScheme;
use App\Repository\BookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;

class ClassifyBooksTool
{
    public const int MAX_BOOKS = 50;

    public function __construct(
        private readonly BookRepository $bookRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ThemaScheme $scheme,
    ) {
    }

    /**
     * @param list<array{book_id?: mixed, codes?: mixed}> $classifications
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'classify_books',
        description: 'Give Thema codes to several books at once (up to 50), replacing their classification: for each book, one to three subject codes, the most specific that fit, the main subject first, then optional qualifiers (place 1…, period 3…, interest age 5…). Use only codes from get_thema_outline or find_thema_codes. Each book is checked on its own: the answer says which were classified and why the others were refused. Verified books were checked by a librarian: only classify them when asked.',
    )]
    public function __invoke(
        #[Schema(
            items: ['type' => 'object', 'properties' => ['book_id' => ['type' => 'integer'], 'codes' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => SetThemaTool::MAX_CODES]], 'required' => ['book_id', 'codes']],
            minItems: 1,
            maxItems: self::MAX_BOOKS,
        )]
        array $classifications,
    ): array {
        if (!$this->scheme->isImported()) {
            throw new ToolCallException('The Thema codes are not imported in this library: an administrator must run thema:import.');
        }
        $classified = [];
        $refused = [];
        foreach (array_slice($classifications, 0, self::MAX_BOOKS) as $item) {
            $id = is_int($item['book_id'] ?? null) ? $item['book_id'] : 0;
            $codes = is_array($item['codes'] ?? null) ? array_values(array_unique(array_map(static fn (string $c): string => strtoupper(trim($c)), array_filter($item['codes'], is_string(...))))) : [];
            $book = $this->bookRepository->find($id);
            $error = match (true) {
                !$book instanceof Book => 'no such book',
                $codes === [] => 'no code',
                default => null,
            };
            $unknown = array_values(array_filter($codes, fn (string $code): bool => !$this->scheme->has($code)));
            $subjects = array_values(array_filter($codes, static fn (string $code): bool => !ctype_digit($code[0])));
            $error ??= match (true) {
                $unknown !== [] => 'unknown codes: '.implode(', ', $unknown),
                $subjects === [] => 'no subject code (a code starting with a letter)',
                default => null,
            };
            if ($error !== null || !$book instanceof Book) {
                $refused[] = ['book_id' => $id, 'reason' => $error ?? 'no such book'];
                continue;
            }
            $book->setThema([...$subjects, ...array_diff($codes, $subjects)]);
            $classified[] = ['book_id' => $id, 'title' => $book->getTitle(), 'codes' => $book->getThema()];
        }
        $this->entityManager->flush();

        return ['classified' => $classified, 'refused' => $refused];
    }
}
