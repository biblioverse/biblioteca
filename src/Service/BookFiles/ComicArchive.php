<?php

namespace App\Service\BookFiles;

use Archive7z\Archive7z;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * The images of a comic book archive (CBR/CBZ): RAR archives go through unrar, the others (ZIP, 7z) through 7-Zip.
 */
final readonly class ComicArchive
{
    public const array IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    private function __construct(private string $path, private ?Archive7z $archive)
    {
    }

    public static function open(\SplFileInfo $file): ?self
    {
        $path = $file->getRealPath();
        if ($path === false) {
            return null;
        }
        // unrar lists nothing for an archive that is not a RAR one
        if (is_string(shell_exec('unrar lb '.escapeshellarg($path).' 2>/dev/null'))) {
            return new self($path, null);
        }
        $archive = new Archive7z($path);

        return $archive->isValid() ? new self($path, $archive) : null;
    }

    /**
     * @return list<string> paths of the images in the archive, sorted
     */
    public function images(): array
    {
        if ($this->archive instanceof Archive7z) {
            $entries = array_map(static fn ($entry): string => $entry->getPath(), $this->archive->getEntries());
        } else {
            $entries = explode(PHP_EOL, (string) shell_exec('unrar lb '.escapeshellarg($this->path).' 2>/dev/null'));
        }

        $images = array_values(array_filter($entries, static fn (string $entry): bool => in_array(strtolower(pathinfo($entry, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)));
        sort($images);

        return $images;
    }

    /**
     * Extracts an entry of the archive to a file (created or replaced).
     */
    public function extractTo(string $entry, string $target): bool
    {
        $filesystem = new Filesystem();
        $directory = $filesystem->tempnam(sys_get_temp_dir(), 'biblioteca-archive-');
        $filesystem->remove($directory);
        $filesystem->mkdir($directory);

        try {
            if ($this->archive instanceof Archive7z) {
                $this->archive->setOutputDirectory($directory)->extractEntry($entry);
            } else {
                shell_exec('unrar e -ep '.escapeshellarg($this->path).' '.escapeshellarg($entry).' '.escapeshellarg($directory.'/').' -y 2>/dev/null');
            }

            $extracted = null;
            foreach ((new Finder())->files()->in($directory) as $file) {
                $extracted = $file->getPathname();
            }
            if ($extracted === null) {
                return false;
            }
            $filesystem->mkdir(dirname($target));
            $filesystem->rename($extracted, $target, true);

            return true;
        } finally {
            $filesystem->remove($directory);
        }
    }
}
