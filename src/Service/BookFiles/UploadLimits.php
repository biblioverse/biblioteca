<?php

namespace App\Service\BookFiles;

/**
 * The PHP upload limits, as configured (upload_max_filesize, post_max_size), to tell why an upload was refused.
 */
final readonly class UploadLimits
{
    public function __construct(public string $uploadMaxFilesize, public string $postMaxSize)
    {
    }

    public static function fromIni(): self
    {
        return new self((string) ini_get('upload_max_filesize'), (string) ini_get('post_max_size'));
    }
}
