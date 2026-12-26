<?php

declare(strict_types=1);

namespace App\Service\BookFiles;

use Kiwilan\Ebook\Ebook;

/**
 * kiwilan/php-ebook, without its side effect on empty files: its archive reader opens them in "create" mode and
 * closing an empty ZIP archive deletes the file. Every read of a book file goes through here.
 */
final class SafeEbook
{
    public static function read(string $path): ?Ebook
    {
        return self::canOpen($path) ? Ebook::read($path) : null;
    }

    public static function isValid(string $path): bool
    {
        return self::canOpen($path) && Ebook::isValid($path);
    }

    private static function canOpen(string $path): bool
    {
        clearstatcache(true, $path);

        return is_file($path) && filesize($path) > 0;
    }
}
