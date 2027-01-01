<?php

declare(strict_types=1);

namespace App\Kobo\Comic;

class ComicConversionFailed extends \RuntimeException
{
    public function __construct(string $originalPath, string $reason, ?\Throwable $previous = null)
    {
        parent::__construct(sprintf('The comic %s could not be converted to EPUB: %s', $originalPath, $reason), 0, $previous);
    }
}
