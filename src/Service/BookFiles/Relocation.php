<?php

namespace App\Service\BookFiles;

use App\Entity\Book;
use App\Service\BookFileSystemManagerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;

/**
 * Books whose file is not where the naming format (BOOK_FOLDER_NAMING_FORMAT, BOOK_FILE_NAMING_FORMAT) puts it, and
 * books whose file is missing. The library is scanned in batches and the result kept a while: it changes only when
 * books are added, edited or moved, and moving books updates it.
 *
 * @phpstan-type Misplaced array{id: int, title: string, slug: string, current: string, expected: string}
 * @phpstan-type Missing array{id: int, title: string, slug: string, path: string}
 * @phpstan-type Scan array{misplaced: list<Misplaced>, missing: list<Missing>, books: int, scannedAt: \DateTimeImmutable}
 */
final readonly class Relocation
{
    private const string CACHE_KEY = 'relocation-scan';
    private const int BATCH = 500;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private BookFileSystemManagerInterface $fileSystemManager,
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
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
        $this->fileSystemManager->removeEmptySubFolders($this->fileSystemManager->getBooksDirectory());
        $this->fileSystemManager->removeEmptySubFolders($this->fileSystemManager->getCoverDirectory());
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
        // Plain rows, read by batches: managing thousands of entities would be slow and use a lot of memory
        for ($offset = 0;; $offset += self::BATCH) {
            /** @var list<array{id: int, title: string, slug: string, authors: array<string>|null, serie: ?string, serieIndex: ?float, language: ?string, extension: string, bookPath: string, bookFilename: string}> $rows */
            $rows = $this->entityManager->createQueryBuilder()
                ->select('book.id', 'book.title', 'book.slug', 'book.authors', 'book.serie', 'book.serieIndex', 'book.language', 'book.extension', 'book.bookPath', 'book.bookFilename')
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

                $current = $row['bookPath'].$row['bookFilename'];
                if (!$this->fileSystemManager->fileExist($book)) {
                    $missing[] = ['id' => $row['id'], 'title' => $row['title'], 'slug' => $row['slug'], 'path' => $current];
                    continue;
                }
                $expected = $this->fileSystemManager->getCalculatedFilePath($book, false).$this->fileSystemManager->getCalculatedFileName($book);
                if (trim($expected, '/') !== trim($current, '/')) {
                    $misplaced[] = ['id' => $row['id'], 'title' => $row['title'], 'slug' => $row['slug'], 'current' => $current, 'expected' => $expected];
                }
            }
        }

        return ['misplaced' => $misplaced, 'missing' => $missing, 'books' => $count, 'scannedAt' => $this->clock->now()];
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
