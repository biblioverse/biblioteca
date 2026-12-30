<?php

declare(strict_types=1);

namespace App\Library;

/**
 * The placeholders of the naming formats (BookFileSystemManager gives them their values).
 */
final class NamingFormat
{
    public const array PLACEHOLDERS = [
        '{author}', '{author-uc}', '{author-raw}', '{authorFirst}', '{title}', '{title-uc}', '{title-raw}',
        '{serie}', '{serie-uc}', '{serie-raw}', '{serieIndex}', '{language}', '{extension}',
    ];

    /**
     * @return list<string> what looks like a placeholder but is not one
     */
    public static function unknownPlaceholders(string $format): array
    {
        preg_match_all('/\{[^{}\/]*\}/', $format, $matches);

        return array_values(array_diff($matches[0], self::PLACEHOLDERS));
    }
}
