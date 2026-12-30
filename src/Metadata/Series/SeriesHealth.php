<?php

namespace App\Metadata\Series;

use App\Entity\Book;
use App\Metadata\Authors\AuthorNames;
use App\Repository\MissingBookRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What is wrong with a series: missing or doubled volume numbers, books without a number, titles that are only the
 * volume number, authors of only some volumes; and the series written in several ways in the library.
 * The volumes recorded as missing (MissingBook) count too, also after the last one the library has.
 *
 * @phpstan-type VolumeInfo array{id: int, title: string, index: ?float, authors: list<string>}
 * @phpstan-type SeriesReport array{volumes: int, highest: int, owned: int, missing: list<int>, unidentified: list<int>, duplicates: array<int, int>, unnumbered: int, volumeOnlyTitles: int, occasionalAuthors: array<string, int>}
 */
final readonly class SeriesHealth
{
    public function __construct(private EntityManagerInterface $entityManager, private MissingBookRepository $missingBooks)
    {
    }

    /**
     * @param iterable<Book> $books the books of one series
     * @param list<float> $known the numbers recorded as missing (MissingBookRepository::openNumbers())
     *
     * @return SeriesReport
     */
    public function forBooks(iterable $books, array $known = []): array
    {
        $volumes = [];
        foreach ($books as $book) {
            $volumes[] = ['id' => (int) $book->getId(), 'title' => $book->getTitle(), 'index' => $book->getSerieIndex(), 'authors' => array_values($book->getAuthors())];
        }

        return $this->report($volumes, $known);
    }

    /**
     * Every series with an issue, and the series names that are probably the same series.
     *
     * @return array{series: array<int|string, SeriesReport>, spellings: list<list<array{name: string, books: int}>>}
     */
    public function library(): array
    {
        /** @var list<array{id: int, title: string, serie: string, serieIndex: ?float, authors: array<string>|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('book.id', 'book.title', 'book.serie', 'book.serieIndex', 'book.authors')
            ->from(Book::class, 'book')
            ->where('book.serie IS NOT NULL')
            ->getQuery()
            ->getArrayResult();

        /** @var array<int|string, list<VolumeInfo>> $bySeries (PHP makes numeric names integer keys) */
        $bySeries = [];
        foreach ($rows as $row) {
            $bySeries[$row['serie']][] = ['id' => $row['id'], 'title' => $row['title'], 'index' => $row['serieIndex'], 'authors' => array_values($row['authors'] ?? [])];
        }

        $known = [];
        foreach ($this->missingBooks->findOpen() as $missing) {
            $known[mb_strtolower((string) $missing->getSerie())][] = (float) $missing->getSerieIndex();
        }

        $series = [];
        $byKey = [];
        foreach ($bySeries as $name => $volumes) {
            $name = (string) $name;
            $report = $this->report($volumes, $known[mb_strtolower($name)] ?? []);
            if (self::hasIssue($report)) {
                $series[$name] = $report;
            }
            $byKey[AuthorNames::key($name)][] = ['name' => $name, 'books' => count($volumes)];
        }
        ksort($series, SORT_NATURAL | SORT_FLAG_CASE);

        $spellings = array_values(array_filter($byKey, static fn (array $names, int|string $key): bool => $key !== '' && count($names) > 1, ARRAY_FILTER_USE_BOTH));
        foreach ($spellings as &$names) {
            usort($names, static fn (array $a, array $b): int => [$b['books'], $a['name']] <=> [$a['books'], $b['name']]);
        }

        return ['series' => $series, 'spellings' => $spellings];
    }

    /**
     * @param SeriesReport $report
     */
    public static function hasIssue(array $report): bool
    {
        return $report['missing'] !== [] || $report['duplicates'] !== [] || $report['unnumbered'] > 0 || $report['volumeOnlyTitles'] > 0 || $report['occasionalAuthors'] !== [];
    }

    /**
     * @param list<VolumeInfo> $volumes
     * @param list<float> $known
     *
     * @return SeriesReport
     */
    private function report(array $volumes, array $known): array
    {
        $counts = [];
        $unnumbered = 0;
        $volumeOnly = 0;
        /** @var array<int|string, int> $authorCounts */
        $authorCounts = [];
        foreach ($volumes as $volume) {
            $index = $volume['index'];
            if ($index === null || $index <= 0.0) {
                ++$unnumbered;
            } elseif (floor($index) === $index) {
                $counts[(int) $index] = ($counts[(int) $index] ?? 0) + 1;
            }
            if (Book::isVolumeOnlyTitle($volume['title'])) {
                ++$volumeOnly;
            }
            foreach (array_unique($volume['authors']) as $author) {
                $authorCounts[$author] = ($authorCounts[$author] ?? 0) + 1;
            }
        }

        $highest = $counts === [] ? 0 : max(array_keys($counts));
        $gaps = $highest === 0 ? [] : array_values(array_diff(range(1, $highest), array_keys($counts)));
        $known = array_map(intval(...), array_filter($known, static fn (float $number): bool => floor($number) === $number && !isset($counts[(int) $number])));
        $missing = array_values(array_unique([...$gaps, ...$known]));
        sort($missing);

        // In a series of 4 books or more, authors of a quarter of the volumes or less (often a wrong author)
        $occasional = [];
        $total = count($volumes);
        if ($total >= 4 && count($authorCounts) > 1) {
            foreach ($authorCounts as $author => $count) {
                if ($count <= $total / 4) {
                    $occasional[(string) $author] = $count;
                }
            }
        }

        return [
            'volumes' => $total,
            'highest' => $highest,
            'owned' => count($counts),
            'missing' => $missing,
            // Nobody recorded which books these are
            'unidentified' => array_values(array_diff($gaps, $known)),
            'duplicates' => array_filter($counts, static fn (int $count): bool => $count > 1),
            'unnumbered' => $unnumbered,
            'volumeOnlyTitles' => $volumeOnly,
            'occasionalAuthors' => $occasional,
        ];
    }
}
