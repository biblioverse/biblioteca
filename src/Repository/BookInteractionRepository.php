<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BookInteraction;
use App\Entity\User;
use App\Enum\ReadingList;
use App\Enum\ReadStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @extends ServiceEntityRepository<BookInteraction>
 *
 * @method BookInteraction|null find($id, $lockMode = null, $lockVersion = null)
 * @method BookInteraction|null findOneBy(array $criteria, array $orderBy = null)
 * @method BookInteraction[] findAll()
 * @method BookInteraction[] findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class BookInteractionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly Security $security)
    {
        parent::__construct($registry, BookInteraction::class);
    }

    public function getStartedBooks(): array
    {
        $results = $this->createQueryBuilder('b')
            ->andWhere('b.readPages >0')
            ->andWhere('b.readStatus = :read_status')
            ->andWhere('b.readingList != :reading_list')
            ->andWhere('b.user = :val')
            ->setParameter('val', $this->security->getUser())
            ->setParameter('read_status', ReadStatus::Started)
            ->setParameter('reading_list', ReadingList::Ignored)
            ->orderBy('b.id', 'ASC')
            ->setMaxResults(10)
            ->getQuery()
            ->getResult()
        ;
        if (!is_array($results)) {
            return [];
        }

        return $results;
    }

    /**
     * @return array<BookInteraction>
     */
    public function getFavourite(?int $max = null, bool $hideFinished = true): array
    {
        $qb = $this->createQueryBuilder('b')
            ->andWhere('b.readingList = :to_read');
        $qb->setParameter('to_read', ReadingList::ToRead);
        if ($hideFinished) {
            $qb->andWhere('b.readStatus != :finished');
            $qb->setParameter('finished', ReadStatus::Finished);
        }

        $qb->andWhere('b.readingList != :hidden')
            ->setParameter('hidden', ReadingList::Ignored)
            ->andWhere('b.user = :val')
            ->setParameter('val', $this->security->getUser())
            ->orderBy('b.created', 'ASC')
            ->setMaxResults($max);

        /** @var int|BookInteraction[] $results */
        $results = $qb->getQuery()->getResult();
        if (!is_array($results)) {
            return [];
        }

        return $results;
    }

    /**
     * Books the user finished, most recent first (books without a finished date last).
     *
     * @param array<string> $extensions
     *
     * @return list<BookInteraction>
     */
    public function getFinished(User $user, array $extensions, int $offset, int $limit): array
    {
        /** @var list<BookInteraction> $results */
        $results = $this->createQueryBuilder('i')
            ->addSelect('book')
            ->addSelect('CASE WHEN i.finishedDate IS NULL THEN 1 ELSE 0 END AS HIDDEN withoutDate')
            ->innerJoin('i.book', 'book')
            ->andWhere('i.user = :user')
            ->andWhere('i.readStatus = :finished')
            ->andWhere('book.extension IN (:extensions)')
            ->setParameter('user', $user)
            ->setParameter('finished', ReadStatus::Finished)
            ->setParameter('extensions', $extensions)
            // NULL sorts first in MariaDB: put the books without a date at the end
            ->addOrderBy('withoutDate', 'ASC')
            ->addOrderBy('i.finishedDate', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $results;
    }

    /**
     * Number of finished books per year, most recent first; the key null counts books without a finished date (last).
     *
     * @param array<string> $extensions
     *
     * @return array<int|string, int> year (or '' for no date) => count
     */
    public function countFinishedPerYear(User $user, array $extensions): array
    {
        /** @var list<array{year: int|string|null, total: int|string}> $rows */
        $rows = $this->createQueryBuilder('i')
            ->select('YEAR(i.finishedDate) AS year, COUNT(i.id) AS total')
            ->innerJoin('i.book', 'book')
            ->andWhere('i.user = :user')
            ->andWhere('i.readStatus = :finished')
            ->andWhere('book.extension IN (:extensions)')
            ->setParameter('user', $user)
            ->setParameter('finished', ReadStatus::Finished)
            ->setParameter('extensions', $extensions)
            ->groupBy('year')
            ->getQuery()
            ->getResult();

        $counts = [];
        $withoutDate = null;
        foreach ($rows as $row) {
            if ($row['year'] === null) {
                $withoutDate = (int) $row['total'];
            } else {
                $counts[(int) $row['year']] = (int) $row['total'];
            }
        }
        krsort($counts);
        if ($withoutDate !== null) {
            $counts[''] = $withoutDate;
        }

        return $counts;
    }
}
