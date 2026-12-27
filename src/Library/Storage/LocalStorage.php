<?php

declare(strict_types=1);

namespace App\Library\Storage;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Exception\AccessDeniedException;
use Symfony\Component\Finder\Finder;

/**
 * A library in a folder of this server (or mounted on it).
 */
final readonly class LocalStorage implements LibraryStorage
{
    private string $root;
    private Filesystem $filesystem;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/').'/';
        $this->filesystem = new Filesystem();
    }

    #[\Override]
    public function check(bool $writable): void
    {
        if (!is_dir($this->root) || !is_readable($this->root)) {
            throw new StorageException(sprintf('The folder "%s" does not exist or cannot be read', $this->root));
        }
        if ($writable && !is_writable($this->root)) {
            throw new StorageException(sprintf('The folder "%s" cannot be written', $this->root));
        }
    }

    #[\Override]
    public function size(string $path): ?int
    {
        $file = $this->localPath($path);
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return null;
        }
        $size = filesize($file);

        return $size === false ? null : $size;
    }

    #[\Override]
    public function files(): iterable
    {
        $this->check(false);
        try {
            foreach ((new Finder())->files()->in($this->root)->sortByName() as $file) {
                yield new StoredFile($file->getRelativePathname(), (int) $file->getSize());
            }
        } catch (AccessDeniedException|\UnexpectedValueException $e) {
            throw new StorageException($e->getMessage(), 0, $e);
        }
    }

    #[\Override]
    public function folders(string $folder): array
    {
        $path = rtrim($this->localPath($folder), '/').'/';
        $entries = is_dir($path) && is_readable($path) ? scandir($path) : false;
        if ($entries === false) {
            throw new StorageException(sprintf('The folder "%s" does not exist or cannot be read', $path));
        }
        $folders = array_values(array_filter($entries, static fn (string $entry): bool => !str_starts_with($entry, '.') && is_dir($path.$entry)));
        natcasesort($folders);

        return array_values($folders);
    }

    #[\Override]
    public function localPath(string $path): string
    {
        return $this->root.ltrim($path, '/');
    }

    #[\Override]
    public function download(string $path, string $destination): void
    {
        $this->run(fn () => $this->filesystem->copy($this->localPath($path), $destination, true));
    }

    #[\Override]
    public function write(string $source, string $path): void
    {
        $this->run(function () use ($source, $path): void {
            $this->assertFree($path);
            $target = $this->localPath($path);
            $this->filesystem->mkdir(dirname($target));
            // Another library may be on another disk: the file only gets its name once it is complete
            $temporary = dirname($target).'/.'.bin2hex(random_bytes(6)).'.part';
            try {
                // On the same disk, a second name for the file: instant, however large it is
                if (!@link($source, $temporary)) {
                    $this->filesystem->copy($source, $temporary, true);
                }
                $this->assertFree($path);
                $this->filesystem->rename($temporary, $target);
            } finally {
                $this->filesystem->remove($temporary);
            }
        });
    }

    #[\Override]
    public function move(string $from, string $to): void
    {
        $this->run(function () use ($from, $to): void {
            $this->assertFree($to);
            $target = $this->localPath($to);
            $this->filesystem->mkdir(dirname($target));
            $this->filesystem->rename($this->localPath($from), $target);
        });
    }

    #[\Override]
    public function delete(string $path): void
    {
        $this->run(fn () => $this->filesystem->remove($this->localPath($path)));
    }

    #[\Override]
    public function removeEmptyFolders(string $folder): void
    {
        $root = rtrim($this->root, '/');
        $folder = rtrim($this->localPath($folder), '/');
        while ($folder !== $root && str_starts_with($folder, $root.'/') && is_dir($folder) && scandir($folder) === ['.', '..']) {
            rmdir($folder);
            $folder = dirname($folder);
        }
    }

    private function assertFree(string $path): void
    {
        if (file_exists($this->localPath($path))) {
            throw new StorageException(sprintf('There is already a file at "%s"', $path));
        }
    }

    private function run(callable $action): void
    {
        try {
            $action();
        } catch (IOException $e) {
            throw new StorageException($e->getMessage(), 0, $e);
        }
    }
}
