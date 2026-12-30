<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Mcp\BookView;
use App\Mcp\ReadableBooks;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Symfony\Component\Intl\Locales;

class UpdateMetadataTool
{
    public function __construct(
        private readonly ReadableBooks $readableBooks,
        private readonly EntityManagerInterface $entityManager,
        private readonly BookView $bookView,
    ) {
    }

    /**
     * @param list<string>|null $authors
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'update_metadata',
        description: 'Correct the title, the authors, the series or the language of a book: typos in a title, harmonizing how an author or a series is written across the library, or a wrong language (it is the language summaries and tags are written in, see get_book). Give only the fields to change; removeSerieIndex takes a book out of the numbering of its series (a bonus story) and keeps it in the series. Verified books were checked by a librarian: only change them when asked. Administrators only.',
    )]
    public function __invoke(
        int $bookId,
        #[Schema(description: 'The corrected title, without the series or the authors')]
        ?string $title = null,
        #[Schema(description: 'Full author names, as they should be written', items: ['type' => 'string'])]
        ?array $authors = null,
        #[Schema(description: 'Series name; an empty string removes the book from its series')]
        ?string $serie = null,
        #[Schema(description: 'Position in the series', minimum: 0)]
        ?float $serieIndex = null,
        #[Schema(description: 'Language the book is written in, as a two-letter ISO 639-1 code ("en", "fr", "de"); an empty string removes it')]
        ?string $language = null,
        #[Schema(description: 'Remove the position in the series: the book stays in its series, unnumbered')]
        bool $removeSerieIndex = false,
    ): array {
        $book = $this->readableBooks->editable($bookId);
        if ($title === null && $authors === null && $serie === null && $serieIndex === null && $language === null && !$removeSerieIndex) {
            throw new ToolCallException('Nothing to change: give title, authors, serie, serieIndex, removeSerieIndex or language.');
        }
        if ($removeSerieIndex && $serieIndex !== null) {
            throw new ToolCallException('Give either serieIndex or removeSerieIndex, not both.');
        }
        if ($language !== null) {
            $language = strtolower(trim($language));
            if ($language !== '' && (strlen($language) !== 2 || !Locales::exists($language))) {
                throw new ToolCallException(sprintf('"%s" is not a two-letter ISO 639-1 language code, such as "en" or "fr".', $language));
            }
        }

        if ($title !== null) {
            if (trim($title) === '') {
                throw new ToolCallException('A book needs a title.');
            }
            $book->setTitle($title);
        }

        if ($authors !== null) {
            $authors = array_values(array_unique(array_filter(array_map(trim(...), array_filter($authors, is_string(...))), static fn (string $a) => $a !== '')));
            if ($authors === []) {
                throw new ToolCallException('A book needs at least one author.');
            }
            $book->setAuthors($authors);
        }
        if ($serie !== null) {
            $book->setSerie(trim($serie) === '' ? null : trim($serie));
        }
        if ($serieIndex !== null || $removeSerieIndex) {
            $book->setSerieIndex($serieIndex);
        }
        if ($language !== null) {
            $book->setLanguage($language === '' ? null : $language);
        }
        $this->entityManager->flush();

        return $this->bookView->brief($book);
    }
}
