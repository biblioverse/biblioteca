<?php

declare(strict_types=1);

namespace App\Metadata;

/**
 * Text compared without case nor accents, fast enough for every book of a large library: the transliterator is created
 * once, and most names do not need it.
 */
final class FoldedText
{
    private static ?\Transliterator $transliterator = null;

    public static function of(string $text): string
    {
        $text = trim($text);
        if (mb_check_encoding($text, 'ASCII')) {
            return strtolower($text);
        }
        self::$transliterator ??= \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');

        return (string) self::$transliterator?->transliterate($text);
    }
}
