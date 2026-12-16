<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Entity\Book;
use App\Entity\User;
use App\Metadata\Authors\AuthorAliases;
use App\Metadata\Tags\TagEditor;
use App\Repository\BookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Renames, merges or removes tags, authors and series across the whole library.
 */
class BookListMerger
{
    public function __construct(
        private readonly BookRepository $bookRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly Security $security,
        private readonly LoggerInterface $logger,
        private readonly AuthorAliases $authorAliases,
        private readonly TagEditor $tagEditor,
    ) {
    }

    /**
     * Replaces the given tags with $into on every book that has one of them, or removes them when $into is null.
     *
     * @param list<string> $tags
     *
     * @return list<Book> the books changed (or that would be, on a dry run)
     */
    public function mergeTags(array $tags, ?string $into, bool $dryRun = false): array
    {
        $books = $this->merge('tags', $tags, $into, $dryRun, static fn (Book $b) => $b->getTags() ?? [], static fn (Book $b, array $v) => $b->setTags($v));
        if (!$dryRun) {
            // The kept tag keeps the kind and nesting of the merged ones
            $this->tagEditor->merged($tags, $into);
        }

        return $books;
    }

    /**
     * @param list<string> $authors
     *
     * @return list<Book>
     */
    public function mergeAuthors(array $authors, string $into, bool $dryRun = false): array
    {
        if (!$dryRun) {
            // Books added later with one of these spellings get $into too
            $this->authorAliases->remember($authors, $into);
        }
        $books = $this->merge('authors', $authors, $into, $dryRun, static fn (Book $b) => $b->getAuthors(), static fn (Book $b, array $v) => $b->setAuthors($v));
        if (!$dryRun) {
            $this->entityManager->flush();
        }

        return $books;
    }

    /**
     * @param list<string> $series
     *
     * @return list<Book>
     */
    public function mergeSeries(array $series, string $into, bool $dryRun = false): array
    {
        return $this->merge('serie', $series, $into, $dryRun, static fn (Book $b) => $b->getSerie() === null ? [] : [$b->getSerie()], static fn (Book $b, array $v) => $b->setSerie($v[0] ?? null));
    }

    /**
     * Values are compared without case.
     *
     * @param 'tags'|'authors'|'serie' $field
     * @param list<string> $values
     * @param callable(Book): array<string> $get
     * @param callable(Book, list<string>): mixed $set
     *
     * @return list<Book>
     */
    private function merge(string $field, array $values, ?string $into, bool $dryRun, callable $get, callable $set): array
    {
        $from = array_flip(array_map(static fn (string $v) => mb_strtolower(trim($v)), $values));
        unset($from['']);
        if ($from === []) {
            return [];
        }

        // Matched in PHP: JSON_CONTAINS with LOWER() misses uppercase accented letters, which are stored escaped
        /** @var list<array{id: int, values: mixed}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('book.id', 'book.'.$field.' AS values')
            ->from(Book::class, 'book')
            ->where('book.'.$field.' IS NOT NULL')
            ->getQuery()
            ->getArrayResult();

        $ids = [];
        foreach ($rows as $row) {
            foreach (is_array($row['values']) ? $row['values'] : [$row['values']] as $value) {
                if (is_string($value) && isset($from[mb_strtolower(trim($value))])) {
                    $ids[] = $row['id'];
                    break;
                }
            }
        }
        if ($ids === []) {
            return [];
        }

        $books = array_values($this->bookRepository->findBy(['id' => $ids], ['id' => 'ASC']));
        if ($dryRun) {
            return $books;
        }

        foreach ($books as $book) {
            $result = [];
            foreach ($get($book) as $value) {
                $result[] = isset($from[mb_strtolower(trim($value))]) ? $into : $value;
            }
            // The setters drop duplicates, so a book that had several merged values keeps one
            $set($book, array_values(array_filter($result, is_string(...))));
        }
        $this->entityManager->flush();

        // There is no undo: keep a trace of who changed what
        $user = $this->security->getUser();
        $this->logger->notice('Library-wide {field} merge: {from} into {into} on {count} books, by {user}', [
            'field' => $field,
            'from' => implode(', ', $values),
            'into' => $into ?? '(removed)',
            'count' => count($books),
            'user' => $user instanceof User ? $user->getUserIdentifier() : 'unknown',
            'books' => array_map(static fn (Book $b) => $b->getId(), $books),
        ]);

        return $books;
    }
}
