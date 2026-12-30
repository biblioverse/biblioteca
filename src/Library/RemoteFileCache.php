<?php

declare(strict_types=1);

namespace App\Library;

use App\Entity\Library;
use App\Library\Storage\LibraryStorage;
use App\Library\Storage\StorageException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * Local copies of the files of the remote libraries: the readers, the converters and the archive tools need a real
 * file. A file is downloaded the first time it is needed; the ones used least recently go when the cache is full.
 */
final readonly class RemoteFileCache
{
    /** Seconds during which a file just used is never removed: it may be being read */
    private const int IN_USE = 600;

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/library/%kernel.environment%')]
        private string $directory,
        #[Autowire(env: 'int:LIBRARY_CACHE_MAX_MB')]
        private int $maxMegabytes = 5120,
    ) {
    }

    /**
     * @param int $size the size of the file in the library: a replaced file is downloaded again
     *
     * @throws StorageException
     */
    public function get(Library $library, LibraryStorage $storage, string $path, int $size): \SplFileInfo
    {
        $file = $this->path($library, $path, $size);
        if (is_file($file)) {
            touch(dirname($file));

            return new \SplFileInfo($file);
        }

        $this->prune($size);
        $filesystem = new Filesystem();
        $filesystem->mkdir(dirname($file));
        // Requests needing the same file at once each download their own
        $temporary = dirname($file).'/.'.bin2hex(random_bytes(6)).'.part';
        try {
            $storage->download($path, $temporary);
            $filesystem->rename($temporary, $file, true);
        } finally {
            $filesystem->remove($temporary);
        }

        return new \SplFileInfo($file);
    }

    public function has(Library $library, string $path, int $size): bool
    {
        return is_file($this->path($library, $path, $size));
    }

    /**
     * The file keeps its name: it is the title of the books without metadata.
     */
    private function path(Library $library, string $path, int $size): string
    {
        return sprintf('%s/%s/%s', $this->directory, sha1(implode('|', [$library->getId(), $library->getEndpoint(), $library->getBucket(), $library->getPath(), $path, $size])), basename($path));
    }

    private function prune(int $needed): void
    {
        if (!is_dir($this->directory)) {
            return;
        }
        $entries = [];
        $total = $needed;
        foreach ((new Finder())->directories()->in($this->directory)->depth(0) as $folder) {
            $size = 0;
            foreach ((new Finder())->files()->ignoreDotFiles(false)->in($folder->getPathname()) as $file) {
                $size += (int) $file->getSize();
            }
            $entries[] = ['path' => $folder->getPathname(), 'size' => $size, 'used' => $folder->getMTime()];
            $total += $size;
        }
        usort($entries, static fn (array $a, array $b): int => $a['used'] <=> $b['used']);
        $filesystem = new Filesystem();
        foreach ($entries as $entry) {
            if ($total <= $this->maxMegabytes * 1024 * 1024 || $entry['used'] > time() - self::IN_USE) {
                break;
            }
            $filesystem->remove($entry['path']);
            $total -= $entry['size'];
        }
    }
}
