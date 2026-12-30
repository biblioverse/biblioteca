<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Book;
use App\Entity\MissingBook;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Series are compared by the database, without case nor accents, as BookRepository::findBySerie() does.
 *
 * @extends ServiceEntityRepository<MissingBook>
 */
class MissingBookRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MissingBook::class);
    }

    /**
     * The volumes still to find: those whose number no book of the series has, whoever may see that book. The books that
     * are not in a series are in StandaloneMissingBooks::findOpen().
     *
     * @return list<MissingBook> by series, then number
     */
    public function findOpen(?string $serie = null): array
    {
        $query = $this->createQueryBuilder('missing')
            ->where('missing.serie IS NOT NULL')
            ->orderBy('missing.serie')->addOrderBy('missing.serieIndex');
        // From the books to the few missing ones, through their unique index: a NOT EXISTS reads every book for each of
        // them (seconds on a large library)
        $owned = $this->getEntityManager()->createQueryBuilder()
            ->select('DISTINCT missing.id')
            ->from(Book::class, 'book')
            ->innerJoin(MissingBook::class, 'missing', Join::WITH, 'missing.serie = book.serie AND missing.serieIndex = book.serieIndex');
        if ($serie !== null) {
            $query->andWhere('missing.serie = :serie')->setParameter('serie', $serie);
            $owned->where('missing.serie = :serie')->setParameter('serie', $serie);
        }

        /** @var list<MissingBook> $recorded */
        $recorded = $query->getQuery()->getResult();
        if ($recorded === []) {
            return [];
        }
        $ownedIds = array_flip(array_map(intval(...), array_filter($owned->getQuery()->getSingleColumnResult(), is_numeric(...))));

        return array_values(array_filter($recorded, static fn (MissingBook $missing): bool => !isset($ownedIds[(int) $missing->getId()])));
    }

    /**
     * The recorded books that are not in a series, also those the library has since.
     *
     * @return list<MissingBook> by title
     */
    public function findStandalone(): array
    {
        return $this->findBy(['serie' => null], ['title' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * The numbers of the volumes still to find.
     *
     * @return list<float>
     */
    public function openNumbers(string $serie): array
    {
        return array_map(static fn (MissingBook $missing): float => (float) $missing->getSerieIndex(), $this->findOpen($serie));
    }
}
