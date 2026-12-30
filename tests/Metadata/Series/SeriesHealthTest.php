<?php

declare(strict_types=1);

namespace App\Tests\Metadata\Series;

use App\Entity\Book;
use App\Metadata\Series\SeriesHealth;
use App\Repository\MissingBookRepository;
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

        $report = $this->health()->forBooks($books);

        self::assertSame(6, $report['volumes']);
        self::assertSame(4, $report['highest']);
        self::assertSame(3, $report['owned']);
        self::assertSame([3], $report['missing']);
        self::assertSame([3], $report['unidentified']);
        self::assertSame([4 => 2], $report['duplicates']);
        self::assertSame(1, $report['unnumbered']);
        self::assertSame(2, $report['volumeOnlyTitles']);
        self::assertSame(['Unknown' => 1], $report['occasionalAuthors']);
        self::assertTrue(SeriesHealth::hasIssue($report));
    }

    public function testACompleteSeriesHasNoIssue(): void
    {
        $books = [(new Book())->setTitle('One')->setSerieIndex(1), (new Book())->setTitle('Two')->setSerieIndex(2)];

        self::assertFalse(SeriesHealth::hasIssue($this->health()->forBooks($books)));
    }

    public function testRecordedVolumesCountAsMissing(): void
    {
        $books = [(new Book())->setTitle('One')->setSerieIndex(1), (new Book())->setTitle('Four')->setSerieIndex(4)];

        // 2 and the later 6 are recorded, 2.5 is not a volume number, 4 is in the library since
        $report = $this->health()->forBooks($books, [2.0, 2.5, 4.0, 6.0]);

        self::assertSame(4, $report['highest']);
        self::assertSame(2, $report['owned']);
        self::assertSame([2, 3, 6], $report['missing']);
        self::assertSame([3], $report['unidentified']);
    }

    private function health(): SeriesHealth
    {
        return new SeriesHealth(self::createStub(EntityManagerInterface::class), self::createStub(MissingBookRepository::class));
    }
}
