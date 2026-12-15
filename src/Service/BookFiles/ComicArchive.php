<?php

namespace App\Service\BookFiles;

use Archive7z\Archive7z;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The images of a comic book archive (CBZ/CBR, whatever the extension says): ZIP archives are read by PHP itself, RAR
 * ones through unrar and the others through 7-Zip. Entries are read one by one, without extracting the archive.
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

        $images = array_values(array_filter($entries, static fn (string $entry): bool => in_array(strtolower(pathinfo($entry, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)
            && !str_contains($entry, '__MACOSX/')));
        // "page2" before "page10"
        natcasesort($images);

        return array_values($images);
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
