<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Entity\Book;
use App\Entity\MissingBook;
use App\Metadata\Authors\AuthorAliases;
use App\Metadata\Authors\AuthorNames;
use App\Repository\MissingBookRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The books to find that are not a volume of a series. Without a number, they are recognised by their title (without
 * case, accents nor punctuation) and one of their authors.
 */
final readonly class StandaloneMissingBooks
{
    public function __construct(private MissingBookRepository $missingBooks, private EntityManagerInterface $entityManager, private AuthorAliases $authorAliases)
    {
    }

    /**
     * Those the library does not have yet, whoever may see its book.
     *
     * @return list<MissingBook> by title
     */
    public function findOpen(): array
    {
        $recorded = $this->missingBooks->findStandalone();

        return array_values(array_diff_key($recorded, $this->owned($recorded)));
    }

    /**
     * The books of the library that are one of these.
     *
     * @param array<int, MissingBook> $missing
     *
     * @return array<int, array{id: int, title: string}> by the key of the missing book
     */
    public function owned(array $missing): array
    {
        if ($missing === []) {
            return [];
        }
        $wanted = [];
        foreach ($missing as $key => $book) {
            $wanted[self::titleKey($book->getTitle())][] = $key;
        }

        // Titles are compared in PHP: the database would tell "L’Épée : 1" and "L'Épée: 1" apart
        /** @var list<array{id: int, title: string}> $titles */
        $titles = $this->entityManager->createQueryBuilder()->select('book.id', 'book.title')->from(Book::class, 'book')->getQuery()->getArrayResult();
        $candidates = [];
        foreach ($titles as $row) {
            if (isset($wanted[self::titleKey($row['title'])])) {
                $candidates[] = $row['id'];
            }
        }
        if ($candidates === []) {
            return [];
        }

        /** @var list<array{id: int, title: string, authors: array<string>}> $books */
        $books = $this->entityManager->createQueryBuilder()
            ->select('book.id', 'book.title', 'book.authors')
            ->from(Book::class, 'book')
            ->where('book.id IN (:ids)')->setParameter('ids', $candidates)
            ->orderBy('book.id')
            ->getQuery()
            ->getArrayResult();
        $owned = [];
        foreach ($books as $book) {
            foreach ($wanted[self::titleKey($book['title'])] ?? [] as $key) {
                if (!isset($owned[$key]) && $this->shareAnAuthor($missing[$key]->getAuthors(), $book['authors'])) {
                    $owned[$key] = ['id' => $book['id'], 'title' => $book['title']];
                }
            }
        }

        return $owned;
    }

    public function isSame(MissingBook $a, MissingBook $b): bool
    {
        return self::titleKey($a->getTitle()) === self::titleKey($b->getTitle()) && $this->shareAnAuthor($a->getAuthors(), $b->getAuthors());
    }

    /**
     * @param array<string> $a
     * @param array<string> $b
     */
    private function shareAnAuthor(array $a, array $b): bool
    {
        // The books have the kept spelling of the merged authors, a missing book may have a former one
        $keys = fn (array $names): array => array_map(AuthorNames::key(...), $this->authorAliases->canonicalize($names));

        return array_intersect($keys($a), $keys($b)) !== [];
    }

    private static function titleKey(string $title): string
    {
        $ascii = (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $title);
        $key = trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii));

        // A title of symbols only ("!!!"); the space keeps numeric titles from becoming integer keys
        return ' '.($key === '' ? mb_strtolower(trim($title)) : $key);
    }
}
