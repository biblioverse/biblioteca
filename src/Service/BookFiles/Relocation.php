<?php

namespace App\Service\BookFiles;

use App\Entity\Book;
use App\Library\Libraries;
use App\Service\BookFileSystemManagerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;

/**
 * Books whose file is not where the naming format (BOOK_FOLDER_NAMING_FORMAT, BOOK_FILE_NAMING_FORMAT) puts it, and
 * books whose file is missing. The library is scanned in batches and the result kept a while: it changes only when
 * books are added, edited or moved, and moving books updates it.
 *
 * @phpstan-type Misplaced array{id: int, title: string, slug: string, library: string, current: string, expected: string}
 * @phpstan-type Missing array{id: int, title: string, slug: string, library: string, path: string}
 * @phpstan-type Scan array{misplaced: list<Misplaced>, missing: list<Missing>, unreachable: array<string, string>, books: int, scannedAt: \DateTimeImmutable}
 */
final readonly class Relocation
{
    private const string CACHE_KEY = 'relocation-scan-libraries';
    private const int BATCH = 500;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private BookFileSystemManagerInterface $fileSystemManager,
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        private Libraries $libraries,
    ) {
    }

    /**
     * @return Scan
     */
    public function scan(bool $refresh = false): array
    {
        $item = $this->cache->getItem(self::CACHE_KEY);
        if (!$refresh && $item->isHit()) {
            /** @var Scan $scan */
            $scan = $item->get();

            return $scan;
        }

        $scan = $this->compute();
        $this->save($scan);

        return $scan;
    }

    /**
     * Moves the files of these books (and their covers) to their expected place.
     *
     * @param list<int> $ids
     *
     * @return array{moved: int, failed: list<array{id: int, title: string, error: string}>}
     */
    public function relocate(array $ids): array
    {
        $moved = [];
        $failed = [];
        foreach ($this->entityManager->getRepository(Book::class)->findBy(['id' => $ids]) as $book) {
            try {
                $this->fileSystemManager->renameFiles($book);
                $this->entityManager->flush();
                $moved[] = (int) $book->getId();
            } catch (\Throwable $e) {
                $failed[] = ['id' => (int) $book->getId(), 'title' => $book->getTitle(), 'error' => $e->getMessage()];
            }
        }

        // The scan stays true without scanning again
        $item = $this->cache->getItem(self::CACHE_KEY);
        if ($item->isHit()) {
            /** @var Scan $scan */
            $scan = $item->get();
            $scan['misplaced'] = array_values(array_filter($scan['misplaced'], static fn (array $book): bool => !in_array($book['id'], $moved, true)));
            $this->save($scan);
        }

        return ['moved' => count($moved), 'failed' => $failed];
    }

    /**
     * Removes the folders the moves left empty.
     */
    public function removeEmptyFolders(): void
    {
        $this->fileSystemManager->removeEmptyFolders();
    }

    public function forget(): void
    {
        $this->cache->deleteItem(self::CACHE_KEY);
    }

    /**
     * @return Scan
     */
    private function compute(): array
    {
        $misplaced = [];
        $missing = [];
        $count = 0;
        // Their books are neither missing nor misplaced, nobody knows
        $unreachable = $this->fileSystemManager->preloadLibraries();
        $libraries = [];
        foreach ($this->libraries->all() as $library) {
            $libraries[(int) $library->getId()] = $library;
        }
        // Plain rows, read by batches: managing thousands of entities would be slow and use a lot of memory
        for ($offset = 0;; $offset += self::BATCH) {
            /** @var list<array{id: int, title: string, slug: string, authors: array<string>|null, serie: ?string, serieIndex: ?float, language: ?string, extension: string, bookPath: string, bookFilename: string, library: int|string|null}> $rows */
            $rows = $this->entityManager->createQueryBuilder()
                ->select('book.id', 'book.title', 'book.slug', 'book.authors', 'book.serie', 'book.serieIndex', 'book.language', 'book.extension', 'book.bookPath', 'book.bookFilename', 'IDENTITY(book.library) AS library')
                ->from(Book::class, 'book')
                ->orderBy('book.id', 'ASC')
                ->setFirstResult($offset)
                ->setMaxResults(self::BATCH)
                ->getQuery()
                ->getArrayResult();
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                ++$count;
                // A detached copy for the naming format, which reads the book's fields
                $book = new Book();
                $book->setTitle($row['title']);
                $book->setAuthors($row['authors'] ?? []);
                $book->setSerie($row['serie']);
                $book->setSerieIndex($row['serieIndex']);
                $book->setLanguage($row['language']);
                $book->setExtension($row['extension']);
                $book->setBookPath($row['bookPath']);
                $book->setBookFilename($row['bookFilename']);

                $library = $libraries[(int) $row['library']] ?? $this->libraries->default();
                $book->setLibrary($library->getId() === null ? null : $library);
                if (isset($unreachable[$library->getName()])) {
                    continue;
                }

                $current = $book->getFilePath();
                if (!$this->fileSystemManager->fileExist($book)) {
                    $missing[] = ['id' => $row['id'], 'title' => $row['title'], 'slug' => $row['slug'], 'library' => $library->getName(), 'path' => $current];
                    continue;
                }
                if ($this->fileSystemManager->needsRelocation($book)) {
                    $expected = $this->fileSystemManager->getCalculatedFilePath($book).$this->fileSystemManager->getCalculatedFileName($book);
                    $misplaced[] = ['id' => $row['id'], 'title' => $row['title'], 'slug' => $row['slug'], 'library' => $library->getName(), 'current' => $current, 'expected' => $expected];
                }
            }
        }

        return ['misplaced' => $misplaced, 'missing' => $missing, 'unreachable' => $unreachable, 'books' => $count, 'scannedAt' => $this->clock->now()];
    }

    /**
     * @param Scan $scan
     */
    private function save(array $scan): void
    {
        $item = $this->cache->getItem(self::CACHE_KEY);
        $item->set($scan);
        $item->expiresAfter(3600);
        $this->cache->save($item);
    }
}
