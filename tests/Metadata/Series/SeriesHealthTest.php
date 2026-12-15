<?php

declare(strict_types=1);

namespace App\Tests\Metadata\Series;

use App\Entity\Book;
use App\Metadata\Series\SeriesHealth;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

class SeriesHealthTest extends TestCase
{
    public function testReport(): void
    {
        $books = [];
        foreach ([[1.0, 'T01', ['Goscinny', 'Uderzo']], [2.0, 'Astérix gladiateur', ['Goscinny', 'Uderzo']], [4.0, 'T04', ['Goscinny', 'Uderzo']], [4.0, 'Astérix et les Goths', ['Goscinny', 'Uderzo', 'Unknown']], [null, 'Hors-série', ['Goscinny']], [2.5, 'Le petit tome', ['Goscinny', 'Uderzo']]] as [$index, $title, $authors]) {
            $books[] = (new Book())->setTitle($title)->setSerieIndex($index)->setAuthors($authors);
        }

        $report = (new SeriesHealth(self::createStub(EntityManagerInterface::class)))->forBooks($books);

        self::assertSame(6, $report['volumes']);
        self::assertSame(4, $report['highest']);
        self::assertSame([3], $report['missing']);
        self::assertSame([4 => 2], $report['duplicates']);
        self::assertSame(1, $report['unnumbered']);
        self::assertSame(2, $report['volumeOnlyTitles']);
        self::assertSame(['Unknown' => 1], $report['occasionalAuthors']);
        self::assertTrue(SeriesHealth::hasIssue($report));
    }

    public function testACompleteSeriesHasNoIssue(): void
    {
        $books = [(new Book())->setTitle('One')->setSerieIndex(1), (new Book())->setTitle('Two')->setSerieIndex(2)];

        self::assertFalse(SeriesHealth::hasIssue((new SeriesHealth(self::createStub(EntityManagerInterface::class)))->forBooks($books)));
    }
}
