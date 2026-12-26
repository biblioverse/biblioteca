<?php

declare(strict_types=1);

namespace App\Service\Search;

final class FilterBy
{
    public static function escape(string $value): string
    {
        return '`'.str_replace('`', '\\`', $value).'`';
    }

    public static function notEqual(string $field, string $value): string
    {
        return $field.':!='.self::escape($value);
    }

    /**
     * @param list<string> $values
     */
    public static function in(string $field, array $values): string
    {
        return $field.':=['.implode(',', array_map(self::escape(...), $values)).']';
    }
}
