<?php

namespace App\Service;

use App\Entity\BookInteraction;
use App\Entity\User;
use App\Repository\BookInteractionRepository;
use App\Repository\BookRepository;

/**
 * The books a user finished, grouped by month, loaded by chunks (infinite scroll of the timeline page).
 *
 * @phpstan-type TimelineGroup array{key: string, year: int|null, month: \DateTimeImmutable|null, yearStart: bool, continues: bool, items: list<BookInteraction>}
 */
final readonly class ReadingTimeline
{
    public const int PER_PAGE = 36;

    public function __construct(private BookInteractionRepository $bookInteractionRepository)
    {
    }

    /**
     * @return array<int|string, int> year (or '' for books without a date) => number of books, most recent first
     */
    public function countPerYear(User $user, string $type): array
    {
        return $this->bookInteractionRepository->countFinishedPerYear($user, BookRepository::extensionsFromType($type));
    }

    /**
     * Position of the first book of a year in the timeline.
     *
     * @param array<int|string, int> $countPerYear
     */
    public function offsetOfYear(array $countPerYear, int|string $year): int
    {
        $offset = 0;
        foreach ($countPerYear as $countedYear => $count) {
            if ((string) $countedYear === (string) $year) {
                return $offset;
            }
            $offset += $count;
        }

        return 0;
    }

    /**
     * @return array{groups: list<TimelineGroup>, nextOffset: int|null}
     */
    public function chunk(User $user, string $type, int $offset): array
    {
        $offset = max(0, $offset);
        // One more book before the chunk tells whether it continues the previous month, one more after whether there is a next chunk
        $rows = $this->bookInteractionRepository->getFinished(
            $user,
            BookRepository::extensionsFromType($type),
            max(0, $offset - 1),
            self::PER_PAGE + ($offset > 0 ? 2 : 1),
        );
        $previous = $offset > 0 ? array_shift($rows) : null;
        $hasMore = count($rows) > self::PER_PAGE;
        $rows = array_slice($rows, 0, self::PER_PAGE);

        $previousKey = $previous instanceof BookInteraction ? $this->monthKey($previous) : null;
        $previousYear = $previous instanceof BookInteraction ? $previous->getFinishedDate()?->format('Y') ?? '' : null;

        $groups = [];
        foreach ($rows as $interaction) {
            $key = $this->monthKey($interaction);
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['key'] === $key) {
                $groups[$last]['items'][] = $interaction;
                continue;
            }

            $date = $interaction->getFinishedDate();
            $year = $date?->format('Y') ?? '';
            $groups[] = [
                'key' => $key,
                'year' => $date instanceof \DateTimeImmutable ? (int) $year : null,
                'month' => $date?->modify('first day of this month'),
                'yearStart' => $year !== $previousYear,
                'continues' => $key === $previousKey,
                'items' => [$interaction],
            ];
            $previousYear = $year;
            $previousKey = $key;
        }

        return [
            'groups' => $groups,
            'nextOffset' => $hasMore ? $offset + self::PER_PAGE : null,
        ];
    }

    private function monthKey(BookInteraction $interaction): string
    {
        return $interaction->getFinishedDate()?->format('Y-m') ?? 'none';
    }
}
