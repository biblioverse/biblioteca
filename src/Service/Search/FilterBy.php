<?php

declare(strict_types=1);

namespace App\Service\Search;

use App\Enum\AgeCategory;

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
     * Books without age category are allowed, as in BookVoter and BookRepository.
     */
    public static function ageCategoryAtMost(AgeCategory $maxAgeCategory): string
    {
        $allowed = array_filter(AgeCategory::cases(), static fn (AgeCategory $ageCategory): bool => $ageCategory->value <= $maxAgeCategory->value);

        return self::in('age', [AgeCategory::getLabel(null), ...array_map(static fn (AgeCategory $ageCategory): string => $ageCategory->label(), array_values($allowed))]);
    }

    /**
     * @param list<string> $values
     */
    public static function in(string $field, array $values): string
    {
        return $field.':=['.implode(',', array_map(self::escape(...), $values)).']';
    }
}
