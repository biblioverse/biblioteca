<?php

namespace App\Service\BookFiles;

use Archive7z\Archive7z;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

/**
 * The images of a comic book archive (CBZ/CBR, whatever the extension says): ZIP archives are read by PHP itself, RAR
 * ones through unrar and the others through 7-Zip. Entries are read one by one, without extracting the archive, unless
 * all of them are needed (extractAll()).
 */
final readonly class ComicArchive
{
    public const array IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    private const string ZIP = 'zip';
    private const string RAR = 'rar';
    private const string SEVEN_ZIP = '7z';

    private function __construct(private string $path, private string $format)
    {
    }

    public static function open(\SplFileInfo $file): ?self
    {
        $path = $file->getRealPath();
        if ($path === false || !is_file($path) || filesize($path) === 0) {
            return null;
        }
        $handle = fopen($path, 'r');
        $magic = $handle === false ? '' : (string) fread($handle, 8);
        if ($handle !== false) {
            fclose($handle);
        }

        $format = match (true) {
            str_starts_with($magic, "PK\x03\x04") => self::ZIP,
            str_starts_with($magic, 'Rar!') => self::RAR,
            default => self::SEVEN_ZIP,
        };
        if ($format === self::SEVEN_ZIP && !(new Archive7z($path))->isValid()) {
            return null;
        }

        return new self($path, $format);
    }

    /**
     * @return list<string> paths of the images in the archive, in reading order
     */
    public function images(): array
    {
        $entries = match ($this->format) {
            self::ZIP => $this->zipEntries(),
            self::RAR => explode("\n", str_replace("\r", '', (string) shell_exec('unrar lb '.escapeshellarg($this->path).' 2>/dev/null'))),
            default => array_map(static fn ($entry): string => $entry->getPath(), (new Archive7z($this->path))->getEntries()),
        };

        return self::inReadingOrder($entries);
    }

    /**
     * Extracts the whole archive at once: reading the entries of a solid archive one by one decompresses it each time.
     *
     * @return list<string> paths of the extracted images, in reading order
     */
    public function extractAll(string $directory): array
    {
        match ($this->format) {
            self::ZIP => $this->extractZip($directory),
            // The pages that can be read are kept when others are damaged. "-p-": do not ask for a password
            self::RAR => (new Process(['unrar', 'x', '-inul', '-o+', '-y', '-p-', $this->path, rtrim($directory, '/').'/'], timeout: null))->run(),
            default => (new Archive7z($this->path, timeout: null))->setOutputDirectory($directory)->extract(),
        };

        $files = [];
        foreach ((new Finder())->files()->ignoreDotFiles(false)->ignoreVCS(false)->ignoreUnreadableDirs()->in($directory) as $file) {
            // A link could lead to any file of the server
            if (!$file->isLink()) {
                $files[] = $file->getRelativePathname();
            }
        }

        return array_map(static fn (string $entry): string => $directory.'/'.$entry, self::inReadingOrder($files));
    }

    /**
     * The content of an entry, null when it can't be read.
     */
    public function read(string $entry): ?string
    {
        $content = match ($this->format) {
            self::ZIP => $this->readZip($entry),
            self::RAR => shell_exec('unrar p -inul '.escapeshellarg($this->path).' '.escapeshellarg($entry)),
            default => (new Archive7z($this->path))->getContent($entry),
        };

        return is_string($content) && $content !== '' ? $content : null;
    }

    /**
     * Writes an entry of the archive to a file (created or replaced).
     */
    public function extractTo(string $entry, string $target): bool
    {
        $content = $this->read($entry);
        if ($content === null) {
            return false;
        }
        (new Filesystem())->dumpFile($target, $content);

        return true;
    }

    /**
     * @param array<string> $entries
     *
     * @return list<string> the images among these entries
     */
    private static function inReadingOrder(array $entries): array
    {
        $images = array_filter($entries, static fn (string $entry): bool => in_array(strtolower(pathinfo($entry, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)
            && !str_contains($entry, '__MACOSX/'));
        // "page2" before "page10"
        natcasesort($images);

        return array_values($images);
    }

    private function extractZip(string $directory): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($this->path, \ZipArchive::RDONLY) !== true) {
            return;
        }
        // One by one: extracting them together stops at the first damaged one
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = $zip->getNameIndex($i);
            if (is_string($name)) {
                @$zip->extractTo($directory, $name);
            }
        }
        $zip->close();
    }

    /**
     * @return list<string>
     */
    private function zipEntries(): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($this->path, \ZipArchive::RDONLY) !== true) {
            return [];
        }
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = $zip->getNameIndex($i);
            if (is_string($name) && !str_ends_with($name, '/')) {
                $entries[] = $name;
            }
        }
        $zip->close();

        return $entries;
    }

    private function readZip(string $entry): ?string
    {
        $zip = new \ZipArchive();
        if ($zip->open($this->path, \ZipArchive::RDONLY) !== true) {
            return null;
        }
        $content = $zip->getFromName($entry);
        $zip->close();

        return $content === false ? null : $content;
    }
}
