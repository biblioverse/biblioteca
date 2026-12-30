<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Book;
use App\Entity\Library;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Library>
 */
class LibraryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Library::class);
    }

    /**
     * @return list<Library> the default one first, then by name
     */
    public function findSorted(): array
    {
        return $this->findBy([], ['defaultLibrary' => 'DESC', 'name' => 'ASC']);
    }

    public function findDefault(): ?Library
    {
        return $this->findOneBy(['defaultLibrary' => true]);
    }

    /**
     * @return array<int, int> number of books by library id
     */
    public function countBooks(): array
    {
        /** @var list<array{library: int|string, books: int|string}> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(book.library) AS library', 'COUNT(book.id) AS books')
            ->from(Book::class, 'book')
            ->where('book.library IS NOT NULL')
            ->groupBy('book.library')
            ->getQuery()
            ->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['library']] = (int) $row['books'];
        }

        return $counts;
    }
}
