<?php

declare(strict_types=1);

namespace App\Service\BookFiles;

/**
 * An image taken from a book file, in a temporary file that the caller moves or removes.
 */
final readonly class ExtractedImage
{
    public function __construct(public string $path, public string $extension)
    {
    }
}
