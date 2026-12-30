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
        description: 'Correct the title, the authors, the series, the language, the publisher or the publication date of a book: typos in a title, harmonizing how an author, a series or a publisher is written across the library, a wrong language (it is the language summaries and tags are written in, see get_book), or a publisher that is the software that made the file ("calibre", "PDFCreator"). Give only the fields to change; removeSerieIndex takes a book out of the numbering of its series (a bonus story) and keeps it in the series. Verified books were checked by a librarian: only change them when asked. Administrators only.',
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
        #[Schema(description: 'The publisher of this edition; an empty string removes it', maxLength: 255)]
        ?string $publisher = null,
        #[Schema(description: 'Publication date of this edition, as YYYY-MM-DD; an empty string removes it')]
        ?string $publishDate = null,
    ): array {
        $book = $this->readableBooks->editable($bookId);
        if ($title === null && $authors === null && $serie === null && $serieIndex === null && $language === null && !$removeSerieIndex && $publisher === null && $publishDate === null) {
            throw new ToolCallException('Nothing to change: give title, authors, serie, serieIndex, removeSerieIndex, language, publisher or publishDate.');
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

        if ($publisher !== null) {
            $publisher = trim((string) preg_replace('/\s+/u', ' ', $publisher));
            if (mb_strlen($publisher) > 255) {
                throw new ToolCallException('A publisher has at most 255 characters.');
            }
        }
        $date = null;
        if ($publishDate !== null && trim($publishDate) !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($publishDate));
            if ($date === false || $date->format('Y-m-d') !== trim($publishDate)) {
                throw new ToolCallException(sprintf('"%s" is not a date as YYYY-MM-DD, such as "1987-03-15".', $publishDate));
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
        if ($publisher !== null) {
            $book->setPublisher($publisher === '' ? null : $publisher);
        }
        if ($publishDate !== null) {
            $book->setPublishDate($date);
        }
        $this->entityManager->flush();

        return $this->bookView->brief($book) + ['publisher' => $book->getPublisher(), 'published' => $book->getPublishDate()?->format('Y-m-d')];
    }
}
