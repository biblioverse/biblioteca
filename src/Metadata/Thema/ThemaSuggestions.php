<?php

declare(strict_types=1);

namespace App\Metadata\Thema;

use App\Entity\Book;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Thema codes to suggest for books: the codes of the classified books of the same series, then of the same authors.
 */
final readonly class ThemaSuggestions
{
    public const int LIMIT = 5;

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param list<Book> $books
     *
     * @return array<int, list<array{code: string, source: 'serie'|'author', books: int}>> by book id
     */
    public function forBooks(array $books): array
    {
        $series = array_values(array_unique(array_filter(array_map(static fn (Book $book): ?string => $book->getSerie(), $books), static fn (?string $serie): bool => $serie !== null && $serie !== '')));
        $authors = array_values(array_unique(array_merge(...array_map(static fn (Book $book): array => array_values($book->getAuthors()), $books))));

        $qb = $this->entityManager->createQueryBuilder()
            ->select('b.id', 'b.serie', 'b.authors', 'b.thema')
            ->from(Book::class, 'b')
            ->where('b.thema IS NOT NULL');
        $or = $qb->expr()->orX();
        if ($series !== []) {
            $or->add('b.serie IN (:series)');
            $qb->setParameter('series', $series);
        }
        foreach ($authors as $i => $author) {
            $or->add(sprintf('JSON_CONTAINS(b.authors, :author%d) = 1', $i));
            $qb->setParameter('author'.$i, (string) json_encode($author));
        }
        if ($or->count() === 0) {
            return [];
        }
        /** @var list<array{id: int, serie: ?string, authors: array<string>|null, thema: array<string>|null}> $rows */
        $rows = $qb->andWhere($or)->getQuery()->getArrayResult();

        $result = [];
        foreach ($books as $book) {
            // Numeric codes become int keys
            /** @var array<int|string, int> $bySerie */
            $bySerie = [];
            /** @var array<int|string, int> $byAuthor */
            $byAuthor = [];
            foreach ($rows as $row) {
                if ($row['id'] === $book->getId()) {
                    continue;
                }
                if ($book->getSerie() !== null && $book->getSerie() !== '' && $row['serie'] === $book->getSerie()) {
                    foreach ($row['thema'] ?? [] as $code) {
                        $bySerie[$code] = ($bySerie[$code] ?? 0) + 1;
                    }
                } elseif (array_intersect($book->getAuthors(), $row['authors'] ?? []) !== []) {
                    foreach ($row['thema'] ?? [] as $code) {
                        $byAuthor[$code] = ($byAuthor[$code] ?? 0) + 1;
                    }
                }
            }
            arsort($bySerie);
            arsort($byAuthor);
            $suggestions = [];
            foreach (['serie' => $bySerie, 'author' => $byAuthor] as $source => $counts) {
                foreach ($counts as $code => $count) {
                    $code = (string) $code;
                    if (!in_array($code, $book->getThema(), true) && !in_array($code, array_column($suggestions, 'code'), true)) {
                        $suggestions[] = ['code' => $code, 'source' => $source, 'books' => $count];
                    }
                }
            }
            $result[(int) $book->getId()] = array_slice($suggestions, 0, self::LIMIT);
        }

        return $result;
    }
}
