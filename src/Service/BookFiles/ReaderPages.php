<?php

namespace App\Service\BookFiles;

use App\Entity\Book;
use App\Service\BookFileSystemManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The pages of a comic (or PDF) for the reader, one at a time: a page is extracted the first time it is asked, into a
 * private folder shared by all users, and served from there afterwards. Only the list of pages is read on opening.
 *
 * @phpstan-type PageList list<array{entry: string, extension: string}>
 */
final readonly class ReaderPages
{
    private const array MIME_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];

    private const string PDF_VERSION = 'v2';

    public function __construct(
        private BookFileSystemManagerInterface $fileSystemManager,
        private BookImageExtractor $imageExtractor,
        private CacheInterface $cache,
        #[Autowire('%kernel.project_dir%/var/reader/%kernel.environment%')]
        private string $directory,
        #[Autowire(env: 'int:READER_CACHE_MAX_MB')]
        private int $maxMegabytes = 2048,
    ) {
    }

    /**
     * @return PageList
     */
    public function pages(Book $book): array
    {
        return $this->cache->get('reader-pages-'.$this->key($book), function (ItemInterface $item) use ($book): array {
            $item->expiresAfter(30 * 24 * 3600);
            $file = $this->fileSystemManager->getBookFile($book);
            if ($book->getExtension() === 'pdf') {
                return array_map(static fn (int $i): array => ['entry' => (string) $i, 'extension' => 'jpg'], range(0, PdfDocument::open($file)->pageCount() - 1));
            }
            $archive = ComicArchive::open($file);

            return $archive instanceof ComicArchive ? array_map(static fn (string $entry): array => ['entry' => $entry, 'extension' => strtolower(pathinfo($entry, PATHINFO_EXTENSION))], $archive->images()) : [];
        });
    }

    /**
     * The file of a page (from 1) and its type, null when the book has no such page.
     *
     * @return array{path: string, mimeType: string}|null
     */
    public function page(Book $book, int $number): ?array
    {
        $page = $this->pages($book)[$number - 1] ?? null;
        if ($page === null) {
            return null;
        }
        $path = sprintf('%s/%s/%04d.%s', $this->directory, $this->key($book), $number, $page['extension']);
        if (is_file($path)) {
            // Last use, for the pruning
            touch($path);
        } else {
            if (!$this->extract($book, $page['entry'], $path)) {
                return null;
            }
            $this->prune();
        }

        return ['path' => $path, 'mimeType' => self::MIME_TYPES[$page['extension']] ?? 'application/octet-stream'];
    }

    private function extract(Book $book, string $entry, string $path): bool
    {
        $file = $this->fileSystemManager->getBookFile($book);
        $filesystem = new Filesystem();
        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.part';
        if ($book->getExtension() === 'pdf') {
            $image = $this->imageExtractor->pdfPage($file, (int) $entry, 1600, 1600);
            if (!$image instanceof ExtractedImage) {
                return false;
            }
            $filesystem->mkdir(dirname($path));
            $filesystem->rename($image->path, $temporary, true);
        } else {
            $archive = ComicArchive::open($file);
            if (!$archive instanceof ComicArchive || !$archive->extractTo($entry, $temporary)) {
                return false;
            }
        }
        // Readers asking for the same page at once each write their own file
        $filesystem->rename($temporary, $path, true);

        return true;
    }

    /**
     * One folder per book version: a replaced file gets new pages. PDF pages have a version of their own, to change when
     * they are rendered differently.
     */
    private function key(Book $book): string
    {
        return $book->getId().'-'.substr(md5($book->getChecksum()), 0, 8).($book->getExtension() === 'pdf' ? '-'.self::PDF_VERSION : '');
    }

    /**
     * Keeps the folder under its size limit, removing the books read least recently.
     */
    private function prune(): void
    {
        // Counting the folder costs: check from time to time only
        if (random_int(1, 20) !== 1 || !is_dir($this->directory)) {
            return;
        }
        $books = [];
        $total = 0;
        foreach ((new Finder())->directories()->in($this->directory)->depth(0) as $folder) {
            $size = 0;
            $lastUsed = 0;
            foreach ((new Finder())->files()->in($folder->getPathname()) as $file) {
                $size += $file->getSize();
                $lastUsed = max($lastUsed, $file->getMTime());
            }
            $books[] = ['path' => $folder->getPathname(), 'size' => $size, 'lastUsed' => $lastUsed];
            $total += $size;
        }
        usort($books, static fn (array $a, array $b): int => $a['lastUsed'] <=> $b['lastUsed']);
        $filesystem = new Filesystem();
        foreach ($books as $folder) {
            if ($total <= $this->maxMegabytes * 1024 * 1024) {
                break;
            }
            $filesystem->remove($folder['path']);
            $total -= $folder['size'];
        }
    }
}
