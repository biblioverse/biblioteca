<?php

namespace App\Service;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\User;
use App\Enum\ReadingList;
use App\Enum\ReadStatus;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Figures shown at the top of the dashboard: library size, books read, reading activity per month.
 */
final readonly class ReadingStatsService
{
    public function __construct(private EntityManagerInterface $entityManager, private ClockInterface $clock)
    {
    }

    /**
     * @return array{
     *     libraryCount: int,
     *     addedLast30Days: int,
     *     finishedThisYear: int,
     *     finishedLastYearSamePeriod: int,
     *     inProgress: int,
     *     toRead: int,
     *     months: list<array{date: \DateTimeImmutable, count: int}>,
     * }
     */
    public function getStats(User $user): array
    {
        $now = $this->clock->now();
        $startOfYear = $now->setDate((int) $now->format('Y'), 1, 1)->setTime(0, 0);
        $startOfLastYear = $startOfYear->modify('-1 year');
        $sameDayLastYear = $now->modify('-1 year');
        $firstMonth = $now->setDate((int) $now->format('Y'), (int) $now->format('n'), 1)->setTime(0, 0)->modify('-11 months');

        $since = min($startOfLastYear, $firstMonth);
        /** @var list<array{finishedDate: \DateTimeImmutable}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('i.finishedDate')
            ->from(BookInteraction::class, 'i')
            ->where('i.user = :user')
            ->andWhere('i.readStatus = :finished')
            ->andWhere('i.finishedDate >= :since')
            ->setParameter('user', $user)
            ->setParameter('finished', ReadStatus::Finished)
            ->setParameter('since', $since)
            ->getQuery()
            ->getResult();

        $months = [];
        for ($i = 0; $i < 12; ++$i) {
            $month = $firstMonth->modify("+{$i} months");
            $months[$month->format('Y-m')] = ['date' => $month, 'count' => 0];
        }

        $finishedThisYear = 0;
        $finishedLastYear = 0;
        foreach ($rows as $row) {
            $date = $row['finishedDate'];
            if ($date >= $startOfYear && $date <= $now) {
                ++$finishedThisYear;
            } elseif ($date >= $startOfLastYear && $date <= $sameDayLastYear) {
                ++$finishedLastYear;
            }
            $key = $date->format('Y-m');
            if (isset($months[$key])) {
                ++$months[$key]['count'];
            }
        }

        return [
            'libraryCount' => $this->count(Book::class, 'b', []),
            'addedLast30Days' => $this->count(Book::class, 'b', ['b.created >= :date' => ['date', $now->modify('-30 days')]]),
            'finishedThisYear' => $finishedThisYear,
            'finishedLastYearSamePeriod' => $finishedLastYear,
            'inProgress' => $this->count(BookInteraction::class, 'i', [
                'i.user = :user' => ['user', $user],
                'i.readStatus = :status' => ['status', ReadStatus::Started],
                'i.readingList != :ignored' => ['ignored', ReadingList::Ignored],
            ]),
            'toRead' => $this->count(BookInteraction::class, 'i', [
                'i.user = :user' => ['user', $user],
                'i.readingList = :list' => ['list', ReadingList::ToRead],
                'i.readStatus != :status' => ['status', ReadStatus::Finished],
            ]),
            'months' => array_values($months),
        ];
    }

    /**
     * @param class-string $entity
     * @param array<string, array{string, mixed}> $conditions DQL condition => [parameter name, value]
     */
    private function count(string $entity, string $alias, array $conditions): int
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select("count({$alias}.id)")
            ->from($entity, $alias);
        foreach ($conditions as $condition => [$name, $value]) {
            $qb->andWhere($condition)->setParameter($name, $value);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }
}
