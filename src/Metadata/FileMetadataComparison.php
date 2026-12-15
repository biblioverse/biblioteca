<?php

namespace App\Metadata;

use App\Entity\Book;
use App\Metadata\Quality\TextCleaner;
use App\Service\BookFileSystemManagerInterface;
use App\Service\BookManager;

/**
 * What the book file says (EPUB metadata, ComicInfo.xml of comics…) compared with the book: books imported before
 * their file had metadata, or edited since, can take the values of the file again.
 *
 * @phpstan-type FileValues array{title: ?string, authors: list<string>, serie: ?string, serieIndex: ?float, publisher: ?string, language: ?string, summary: ?string}
 */
final readonly class FileMetadataComparison
{
    public const array FIELDS = ['title', 'authors', 'serie', 'serieIndex', 'publisher', 'language', 'summary'];

    public function __construct(private BookManager $bookManager, private BookFileSystemManagerInterface $fileSystemManager)
    {
    }

    /**
     * The fields where the file has a value different from the book's.
     *
     * @return array<string, array{current: string, file: string}> by field
     */
    public function differences(Book $book): array
    {
        $file = $this->fileValues($book);
        $differences = [];
        foreach (self::FIELDS as $field) {
            $fileValue = $this->display($file[$field]);
            $current = $this->display($this->bookValue($book, $field));
            if ($fileValue !== '' && $fileValue !== $current) {
                $differences[$field] = ['current' => $current, 'file' => $fileValue];
            }
        }

        return $differences;
    }

    /**
     * Gives the book the file values of these fields.
     *
     * @param list<string> $fields
     */
    public function apply(Book $book, array $fields): void
    {
        $file = $this->fileValues($book);
        if (in_array('title', $fields, true) && $file['title'] !== null) {
            $book->setTitle($file['title']);
        }
        if (in_array('authors', $fields, true) && $file['authors'] !== []) {
            $book->setAuthors($file['authors']);
        }
        if (in_array('serie', $fields, true) && $file['serie'] !== null) {
            $book->setSerie($file['serie']);
        }
        if (in_array('serieIndex', $fields, true) && $file['serieIndex'] !== null) {
            $book->setSerieIndex($file['serieIndex']);
        }
        if (in_array('publisher', $fields, true) && $file['publisher'] !== null) {
            $book->setPublisher($file['publisher']);
        }
        if (in_array('language', $fields, true) && $file['language'] !== null) {
            $book->setLanguage($file['language']);
        }
        if (in_array('summary', $fields, true) && $file['summary'] !== null) {
            $book->setSummary($file['summary']);
        }
    }

    /**
     * @return FileValues
     */
    public function fileValues(Book $book): array
    {
        $metadata = $this->bookManager->extractEbookMetadata($this->fileSystemManager->getBookFile($book));

        $authors = [];
        foreach ([$metadata['main_author'], ...$metadata['authors']] as $author) {
            $name = trim((string) $author?->getName());
            if ($name !== '' && !in_array($name, $authors, true)) {
                $authors[] = $name;
            }
        }
        $title = trim($metadata['title']);
        // Without metadata, the library uses the file name as title: that is not a value of the file
        if ($title === pathinfo($book->getBookFilename(), PATHINFO_FILENAME) || $title === $book->getBookFilename()) {
            $title = '';
        }
        $summary = $metadata['description'] === null ? '' : TextCleaner::clean($metadata['description']);
        $language = strtolower(trim((string) $metadata['language']));

        return [
            'title' => $title === '' ? null : $title,
            'authors' => $authors,
            'serie' => trim((string) $metadata['serie']) === '' ? null : trim((string) $metadata['serie']),
            'serieIndex' => $metadata['serie_index'],
            'publisher' => trim((string) $metadata['publisher']) === '' ? null : trim((string) $metadata['publisher']),
            'language' => strlen($language) === 2 ? $language : null,
            'summary' => $summary === '' ? null : $summary,
        ];
    }

    private function bookValue(Book $book, string $field): mixed
    {
        return match ($field) {
            'title' => $book->getTitle(),
            'authors' => $book->getAuthors(),
            'serie' => $book->getSerie(),
            'serieIndex' => $book->getSerieIndex(),
            'publisher' => $book->getPublisher(),
            'language' => $book->getLanguage(),
            'summary' => $book->getSummary(),
            default => null,
        };
    }

    private function display(mixed $value): string
    {
        return match (true) {
            is_array($value) => implode(', ', array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value)),
            is_float($value) => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.'),
            is_scalar($value) => trim((string) $value),
            default => '',
        };
    }
}
