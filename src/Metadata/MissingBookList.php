<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Entity\Book;
use App\Entity\MissingBook;
use App\Metadata\Authors\AuthorNames;
use App\Repository\MissingBookRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The page of the books to find (MissingBookController): the series to complete, and the standalone books by author.
 *
 * @phpstan-type Series array{name: string, books: non-empty-list<MissingBook>, numbers: string, authors: list<string>, known: bool, owned: int}
 * @phpstan-type Section array{author: string, books: list<MissingBook>}
 */
final readonly class MissingBookList
{
    /** Tab => its sorts, the default one first */
    public const array SORTS = [
        'series' => ['name', 'closest', 'most', 'recent'],
        'standalone' => ['author', 'title', 'recent'],
    ];

    public const int SERIES_PER_PAGE = 50;
    public const int BOOKS_PER_PAGE = 100;

    public function __construct(private MissingBookRepository $missingBooks, private StandaloneMissingBooks $standaloneBooks, private EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param ?string $tab null: the series, or the standalone books when no series is to complete
     *
     * @return array{tab: string, sort: string, counts: array{series: int, volumes: int, standalone: int}, found: int, page: int, pages: int, series: list<Series>, sections: list<Section>} counts: without the search; found: the series or books of the tab, with it
     */
    public function find(?string $tab, string $sort, string $search, int $page): array
    {
        $volumes = $this->missingBooks->findOpen();
        $standalone = $this->standaloneBooks->findOpen();
        $tab = $tab !== null && isset(self::SORTS[$tab]) ? $tab : ($volumes === [] && $standalone !== [] ? 'standalone' : 'series');
        $sort = in_array($sort, self::SORTS[$tab], true) ? $sort : self::SORTS[$tab][0];
        $words = array_filter(explode(' ', FoldedText::of($search)), static fn (string $word): bool => $word !== '');
        $bySeries = self::bySeries($volumes);
        $counts = ['series' => count($bySeries), 'volumes' => count($volumes), 'standalone' => count($standalone)];

        $items = $tab === 'series'
            ? self::sortSeries(self::bySeries(self::search($volumes, $words)), $sort)
            : self::sortStandalone(self::search($standalone, $words), $sort);
        $perPage = $tab === 'series' ? self::SERIES_PER_PAGE : self::BOOKS_PER_PAGE;
        $pages = max(1, (int) ceil(count($items) / $perPage));
        $page = max(1, min($pages, $page));
        $result = ['tab' => $tab, 'sort' => $sort, 'counts' => $counts, 'found' => count($items), 'page' => $page, 'pages' => $pages, 'series' => [], 'sections' => []];
        if ($tab === 'series') {
            /* @var list<non-empty-list<MissingBook>> $items */
            $result['series'] = $this->describe(array_slice($items, ($page - 1) * $perPage, $perPage));
        } else {
            /* @var list<MissingBook> $items */
            $result['sections'] = self::sections(array_slice($items, ($page - 1) * $perPage, $perPage), $sort);
        }

        return $result;
    }

    /**
     * "2–4, 7, 9.5"
     *
     * @param list<float> $numbers in order
     */
    public static function ranges(array $numbers): string
    {
        $ranges = [];
        foreach ($numbers as $number) {
            $last = array_key_last($ranges);
            if ($last !== null && $ranges[$last][1] + 1.0 === $number) {
                $ranges[$last][1] = $number;
            } else {
                $ranges[] = [$number, $number];
            }
        }

        return implode(', ', array_map(static fn (array $range): string => match ($range[1] - $range[0]) {
            0.0 => (string) $range[0],
            1.0 => $range[0].', '.$range[1],
            default => $range[0].'–'.$range[1],
        }, $ranges));
    }

    /**
     * @param list<MissingBook> $books
     * @param array<string> $words
     *
     * @return list<MissingBook>
     */
    private static function search(array $books, array $words): array
    {
        if ($words === []) {
            return $books;
        }

        return array_values(array_filter($books, static function (MissingBook $book) use ($words): bool {
            $text = FoldedText::of(implode(' ', [$book->getSerie(), $book->getTitle(), ...$book->getAuthors(), $book->getPublisher(), $book->getYear(), $book->getIsbn(), $book->getNote()]));

            return array_all($words, static fn (string $word): bool => str_contains($text, $word));
        }));
    }

    /**
     * @param list<MissingBook> $volumes
     *
     * @return list<non-empty-list<MissingBook>>
     */
    private static function bySeries(array $volumes): array
    {
        $series = [];
        foreach ($volumes as $missing) {
            $series[mb_strtolower((string) $missing->getSerie())][] = $missing;
        }

        return array_values($series);
    }

    /**
     * @param list<non-empty-list<MissingBook>> $series
     *
     * @return list<non-empty-list<MissingBook>>
     */
    private static function sortSeries(array $series, string $sort): array
    {
        usort($series, static function (array $a, array $b) use ($sort): int {
            $order = match ($sort) {
                'closest' => count($a) <=> count($b),
                'most' => count($b) <=> count($a),
                'recent' => self::latest($b) <=> self::latest($a),
                default => 0,
            };

            return $order !== 0 ? $order : strnatcasecmp(FoldedText::of((string) $a[0]->getSerie()), FoldedText::of((string) $b[0]->getSerie()));
        });

        return $series;
    }

    /**
     * @param list<MissingBook> $books
     *
     * @return list<MissingBook>
     */
    private static function sortStandalone(array $books, string $sort): array
    {
        // An author written in several ways is listed once, under the first spelling
        $names = [];
        foreach ($books as $book) {
            $names[' '.self::authorKey($book)] ??= FoldedText::of($book->getAuthors()[0] ?? '');
        }
        $author = static fn (MissingBook $book): array => [$book->getAuthors() === [], $names[' '.self::authorKey($book)], self::authorKey($book)];
        usort($books, static function (MissingBook $a, MissingBook $b) use ($sort, $author): int {
            $order = match ($sort) {
                'author' => $author($a) <=> $author($b),
                'recent' => [$b->getCreated(), $b->getId()] <=> [$a->getCreated(), $a->getId()],
                default => 0,
            };

            return $order !== 0 ? $order : strnatcasecmp(FoldedText::of($a->getTitle()), FoldedText::of($b->getTitle()));
        });

        return $books;
    }

    /**
     * @param list<MissingBook> $books
     *
     * @return list<Section> one without author when they are not sorted by author
     */
    private static function sections(array $books, string $sort): array
    {
        if ($sort !== 'author') {
            return $books === [] ? [] : [['author' => '', 'books' => $books]];
        }
        $sections = [];
        foreach ($books as $book) {
            $key = ' '.self::authorKey($book);
            $sections[$key] ??= ['author' => $book->getAuthors()[0] ?? '', 'books' => []];
            $sections[$key]['books'][] = $book;
        }

        return array_values($sections);
    }

    /**
     * @param list<non-empty-list<MissingBook>> $series
     *
     * @return list<Series>
     */
    private function describe(array $series): array
    {
        if ($series === []) {
            return [];
        }
        /** @var list<array{serie: string, volumes: int|string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('book.serie', 'COUNT(DISTINCT NULLIF(book.serieIndex, 0)) AS volumes')
            ->from(Book::class, 'book')
            ->where('book.serie IN (:names)')->setParameter('names', array_map(static fn (array $books): string => (string) $books[0]->getSerie(), $series))
            ->groupBy('book.serie')
            ->getQuery()->getArrayResult();
        // Compared as the database does, without case nor accents
        $owned = [];
        foreach ($rows as $row) {
            $owned[' '.FoldedText::of($row['serie'])] = (int) $row['volumes'];
        }

        return array_map(static function (array $books) use ($owned): array {
            $name = (string) $books[0]->getSerie();

            return [
                'name' => $name,
                'books' => $books,
                'numbers' => self::ranges(array_map(static fn (MissingBook $book): float => (float) $book->getSerieIndex(), $books)),
                'authors' => array_slice(array_values(array_unique(array_merge(...array_map(static fn (MissingBook $book): array => $book->getAuthors(), $books)))), 0, 2),
                // A series renamed book by book has no page any more
                'known' => isset($owned[' '.FoldedText::of($name)]),
                'owned' => $owned[' '.FoldedText::of($name)] ?? 0,
            ];
        }, $series);
    }

    /**
     * @param non-empty-list<MissingBook> $books
     */
    private static function latest(array $books): \DateTimeImmutable
    {
        return max(array_map(static fn (MissingBook $book): \DateTimeImmutable => $book->getCreated(), $books));
    }

    /** "Doe, Jane" and "Jane Doe" are the same author */
    private static function authorKey(MissingBook $book): string
    {
        return AuthorNames::key($book->getAuthors()[0] ?? '');
    }
}
