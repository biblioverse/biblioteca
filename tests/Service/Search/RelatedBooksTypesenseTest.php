<?php

declare(strict_types=1);

namespace App\Tests\Service\Search;

use App\Entity\Book;
use App\Repository\BookRepository;
use App\Service\Search\RelatedBooks;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class RelatedBooksTypesenseTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{int, list<int>}>
     */
    public static function bookProvider(): iterable
    {
        yield 'book in a serie' => [4, [11, 20]];
        yield 'book without serie' => [11, [4, 20]];
        yield 'only book of its author' => [1, []];
    }

    /**
     * @param list<int> $expectedIds
     */
    #[DataProvider('bookProvider')]
    public function testFindsTheOtherBooksOfTheAuthors(int $bookId, array $expectedIds): void
    {
        self::bootKernel();
        $book = self::getContainer()->get(BookRepository::class)->find($bookId);
        self::assertInstanceOf(Book::class, $book);

        $related = self::getContainer()->get(RelatedBooks::class)->find($book);

        $ids = array_map(static fn (Book $book): ?int => $book->getId(), $related['byAuthors']);
        sort($ids);
        self::assertSame($expectedIds, $ids);
        self::assertNotContains($book, $related['similar']);
    }
}
