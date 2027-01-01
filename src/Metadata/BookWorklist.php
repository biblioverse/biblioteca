<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Entity\Book;
use App\Entity\Library;
use App\Entity\Tag;
use App\Entity\User;
use App\Metadata\Tags\TagCatalog;
use App\Security\BookAccess;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The books the librarians work on (LibrarianBookController): the ones not verified, without summary or tags, or whose
 * tags break the rules of their kinds. Read from the database in one pass over light rows, not from the search index:
 * the lists are right as soon as a book is saved, and every view is counted.
 *
 * @phpstan-type Filters array{q: string, author: string, serie: string, tag: string, folder: string, library: ?Library}
 * @phpstan-type Row array{id: int, title: string, serie: ?string, authors: array<string>|null, tags: array<string>|null, bookPath: string, bookFilename: string, verified: bool, withoutSummary: int|string}
 */
final readonly class BookWorklist
{
    public const string ALL = 'all';

    /** The "needs attention" values (SearchCriteria::FLAGS), then every book */
    public const array VIEWS = ['not_verified', 'missing_summary', 'missing_tags', 'tags_parent', 'tags_missing', 'tags_several', 'tags_unsorted', self::ALL];

    /** Sort => what its books are grouped by */
    public const array SORTS = ['path' => 'folder', 'serie' => 'serie', 'author' => 'author', 'title' => null, 'added' => null];

    public function __construct(private EntityManagerInterface $entityManager, private TagCatalog $tagCatalog, private BookAccess $bookAccess)
    {
    }

    /**
     * @param Filters $filters
     *
     * @return array{counts: array<string, int>, ids: list<int>, groups: array<int|string, int>} books per view with these filters, the ids of the view in order, and the books per group (groupKey())
     */
    public function find(string $view, string $sort, array $filters, ?User $user): array
    {
        $counts = array_fill_keys(self::VIEWS, 0);
        $ids = [];
        $groups = [];
        $words = array_filter(explode(' ', FoldedText::of($filters['q'])), static fn (string $word): bool => $word !== '');
        foreach ($this->rows($sort, $filters, $user) as $row) {
            if (!$this->matches($row, $filters, $words)) {
                continue;
            }
            $views = $this->views($row);
            foreach ($views as $name) {
                ++$counts[$name];
            }
            if (!in_array($view, $views, true)) {
                continue;
            }
            $key = self::groupKey($sort, $row['bookPath'], $row['serie'], $row['authors'] ?? []);
            if ($key !== null) {
                $groups[$key] = ($groups[$key] ?? 0) + 1;
            }
            $ids[] = ['id' => $row['id'], 'key' => $key];
        }
        // JSON: the database would sort the accents by their code
        if ($sort === 'author') {
            usort($ids, static fn (array $a, array $b): int => [$a['key'] === '', $a['key']] <=> [$b['key'] === '', $b['key']]);
        }

        return ['counts' => $counts, 'ids' => array_column($ids, 'id'), 'groups' => $groups];
    }

    /**
     * @param list<int> $ids
     *
     * @return list<Book> the ones the user may see, in this order
     */
    public function books(array $ids, ?User $user): array
    {
        if ($ids === []) {
            return [];
        }
        $query = $this->entityManager->createQueryBuilder()->select('book')->from(Book::class, 'book')
            ->where('book.id IN (:ids)')->setParameter('ids', $ids);
        $this->bookAccess->restrict($query, 'book', $user);
        /** @var list<Book> $books */
        $books = $query->getQuery()->getResult();
        $order = array_flip($ids);
        usort($books, static fn (Book $a, Book $b): int => $order[(int) $a->getId()] <=> $order[(int) $b->getId()]);

        return $books;
    }

    /**
     * What the book is listed under with this sort, null without groups.
     *
     * @param array<string> $authors
     */
    public static function groupKey(string $sort, string $folder, ?string $serie, array $authors): ?string
    {
        return match (self::SORTS[$sort] ?? null) {
            'folder' => $folder,
            'serie' => FoldedText::of((string) $serie),
            'author' => FoldedText::of((string) reset($authors)),
            default => null,
        };
    }

    /**
     * @param Filters $filters
     *
     * @return iterable<Row>
     */
    private function rows(string $sort, array $filters, ?User $user): iterable
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('book.id', 'book.title', 'book.serie', 'book.authors', 'book.tags', 'book.bookPath', 'book.bookFilename', 'book.verified')
            ->addSelect("CASE WHEN book.summary IS NULL OR book.summary = '' THEN 1 ELSE 0 END AS withoutSummary")
            ->from(Book::class, 'book');
        $this->bookAccess->restrict($query, 'book', $user);
        if ($filters['library'] instanceof Library) {
            // Books without library are in the default one
            $query->andWhere($filters['library']->isDefaultLibrary() ? 'book.library = :library OR book.library IS NULL' : 'book.library = :library')
                ->setParameter('library', $filters['library']);
        }
        match ($sort) {
            'title' => $query->orderBy('book.title'),
            'added' => $query->orderBy('book.created', 'DESC'),
            'serie', 'author' => $query->addSelect("CASE WHEN book.serie IS NULL OR book.serie = '' THEN 1 ELSE 0 END AS HIDDEN withoutSerie")
                ->orderBy('withoutSerie')->addOrderBy('book.serie')->addOrderBy('book.serieIndex')->addOrderBy('book.title'),
            default => $query->orderBy('book.bookPath')->addOrderBy('book.serie')->addOrderBy('book.serieIndex')->addOrderBy('book.bookFilename'),
        };

        /** @var iterable<Row> $rows */
        $rows = $query->addOrderBy('book.id')->getQuery()->toIterable([], AbstractQuery::HYDRATE_ARRAY);

        return $rows;
    }

    /**
     * @param Row $row
     * @param Filters $filters
     * @param array<string> $words
     */
    private function matches(array $row, array $filters, array $words): bool
    {
        if ($filters['folder'] !== '' && $row['bookPath'] !== $filters['folder']) {
            return false;
        }
        if ($filters['serie'] !== '' && FoldedText::of((string) $row['serie']) !== FoldedText::of($filters['serie'])) {
            return false;
        }
        if ($filters['author'] !== '' && !in_array(FoldedText::of($filters['author']), array_map(FoldedText::of(...), $row['authors'] ?? []), true)) {
            return false;
        }
        // A parent tag finds the books of its sub-tags
        if ($filters['tag'] !== '' && !in_array(Tag::key($filters['tag']), array_map(Tag::key(...), $this->tagCatalog->paths($row['tags'] ?? [])), true)) {
            return false;
        }
        if ($words === []) {
            return true;
        }
        $text = FoldedText::of(implode(' ', [$row['title'], $row['serie'], ...($row['authors'] ?? []), ...($row['tags'] ?? []), $row['bookPath'], $row['bookFilename']]));

        return array_all($words, static fn (string $word): bool => str_contains($text, $word));
    }

    /**
     * @param Row $row
     *
     * @return list<string>
     */
    private function views(array $row): array
    {
        $views = [self::ALL];
        if (!$row['verified']) {
            $views[] = 'not_verified';
        }
        if ((int) $row['withoutSummary'] === 1) {
            $views[] = 'missing_summary';
        }
        if (!array_any($row['tags'] ?? [], static fn (string $tag): bool => trim($tag) !== '')) {
            $views[] = 'missing_tags';
        }
        foreach ($this->tagCatalog->marks($row['tags'] ?? []) as $mark) {
            $views[] = 'tags_'.$mark;
        }

        return $views;
    }
}
