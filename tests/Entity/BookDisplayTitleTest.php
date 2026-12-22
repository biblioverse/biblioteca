<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Book;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BookDisplayTitleTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string, ?float, string}>
     */
    public static function titles(): iterable
    {
        yield 'T05' => ['T05', 'Astérix', 5.0, 'Astérix #5'];
        yield 'Tome 12' => ['Tome 12', 'Blacksad', 12.0, 'Blacksad #12'];
        yield 'Vol. 3' => ['Vol. 3', 'One Piece', 3.0, 'One Piece #3'];
        yield 'volume 2' => ['volume 2', 'Saga', 2.0, 'Saga #2'];
        yield '#7' => ['#7', 'Spirou', 7.0, 'Spirou #7'];
        yield 'number only' => ['07', 'Tintin', 7.0, 'Tintin #7'];
        yield 'n° 4' => ['n° 4', 'Lucky Luke', 4.0, 'Lucky Luke #4'];
        yield 'half volume' => ['T1.5', 'Saga', 1.5, 'Saga #1.5'];
        yield 'number from the title without index' => ['T09', 'Astérix', null, 'Astérix #9'];
        yield 'real title' => ['Le Tour de Gaule', 'Astérix', 5.0, 'Le Tour de Gaule'];
        yield 'title with a number' => ['Astérix T05 - Le Tour de Gaule', 'Astérix', 5.0, 'Astérix T05 - Le Tour de Gaule'];
        yield 'no series' => ['T05', null, null, 'T05'];
        yield 'a year is a title' => ['1984', 'Some series', 1.0, '1984'];
    }

    #[DataProvider('titles')]
    public function testDisplayTitle(string $title, ?string $serie, ?float $index, string $expected): void
    {
        $book = new Book();
        $book->setTitle($title);
        $book->setSerie($serie);
        $book->setSerieIndex($index);

        self::assertSame($expected, $book->getDisplayTitle());
    }
}
