<?php

declare(strict_types=1);

namespace App\Library\Storage;

/**
 * A file of a library: its path from the root of the library ("a/b/book.epub") and its size in bytes.
 */
final readonly class StoredFile
{
    public function __construct(public string $path, public int $size)
    {
    }

    public function name(): string
    {
        return basename($this->path);
    }

    /**
     * As books save it: "a/b/", empty at the root.
     */
    public function folder(): string
    {
        $folder = dirname($this->path);

        return $folder === '.' ? '' : $folder.'/';
    }
}
