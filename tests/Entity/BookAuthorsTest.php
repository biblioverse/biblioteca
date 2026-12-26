<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Book;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BookAuthorsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function authorsStringProvider(): iterable
    {
        yield 'one author' => ['Frank Herbert', ['Frank Herbert']];
        yield 'spaces around the commas' => ['Frank Herbert , Brian Herbert', ['Frank Herbert', 'Brian Herbert']];
        yield 'duplicates' => ['Frank Herbert,Frank Herbert', ['Frank Herbert']];
        yield 'empty values' => ['Frank Herbert,, ,', ['Frank Herbert']];
        yield 'empty string' => ['', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('authorsStringProvider')]
    public function testSetAuthorsStringStoresEachAuthorOnce(string $authors, array $expected): void
    {
        $book = (new Book())->setAuthorsString($authors);

        self::assertSame($expected, $book->getAuthors());
    }

    public function testDistinctAuthorsSkipDuplicatesAndEmptyValues(): void
    {
        $book = new Book();
        (new \ReflectionProperty(Book::class, 'authors'))->setValue($book, ['Frank Herbert', 'Frank Herbert', '', 'Brian Herbert']);

        self::assertSame(['Frank Herbert', 'Brian Herbert'], $book->getDistinctAuthors());
    }
}
