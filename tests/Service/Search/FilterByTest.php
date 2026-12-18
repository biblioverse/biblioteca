<?php

declare(strict_types=1);

namespace App\Tests\Service\Search;

use App\Enum\AgeCategory;
use App\Service\Search\FilterBy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FilterByTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function escapeProvider(): iterable
    {
        yield 'single word' => ['Foo', '`Foo`'];
        yield 'multiple words' => ['Bar Baz', '`Bar Baz`'];
        yield 'parentheses' => ['Batman (Detective Comics)', '`Batman (Detective Comics)`'];
        yield 'filter operators' => ['A && B || [C, D]', '`A && B || [C, D]`'];
        yield 'backticks' => ['The `Quoted` saga', '`The \`Quoted\` saga`'];
    }

    #[DataProvider('escapeProvider')]
    public function testEscape(string $value, string $expected): void
    {
        self::assertSame($expected, FilterBy::escape($value));
    }

    public function testNotEqual(): void
    {
        self::assertSame('serie:!=`Bar Baz`', FilterBy::notEqual('serie', 'Bar Baz'));
    }

    public function testAgeCategoryAtMostAllowsTheLowerCategoriesAndBooksWithoutCategory(): void
    {
        self::assertSame(
            'age:=[`enum.agecategories.notset`,`enum.agecategories.everyone`,`enum.agecategories.tenplus`]',
            FilterBy::ageCategoryAtMost(AgeCategory::TenPlus),
        );
    }

    public function testIn(): void
    {
        self::assertSame('authors:=[`Frank Herbert`,`Brian (Jr), Herbert`]', FilterBy::in('authors', ['Frank Herbert', 'Brian (Jr), Herbert']));
    }
}
