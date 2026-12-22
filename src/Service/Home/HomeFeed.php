<?php

declare(strict_types=1);

namespace App\Service\Home;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\ReadingList;
use App\Enum\ReadStatus;
use App\Metadata\Tags\TagCatalog;
use App\Repository\BookRepository;
use App\Security\BookAccess;
use App\Service\Search\SimilarBooks;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What the home page offers a reader: the books they are reading, what to read next (the next volume of their series,
 * their reading list, new books in the genres they read) and books close to the last one they finished.
 *
 * @phpstan-type State array{status: ReadStatus, list: ReadingList, created: \DateTimeImmutable, activity: int, finished: int, serie: ?string, tags: array<string>|null}
 * @phpstan-type UpNext array{book: Book, reason: 'series'|'list'|'genre', serie?: string, index?: string, count?: int, since?: \DateTimeImmutable, tag?: string}
 */
class HomeFeed implements ResetInterface
{
    public const int CONTINUE_LIMIT = 10;
    public const int UP_NEXT_LIMIT = 12;
    public const int SIMILAR_LIMIT = 6;

    /** Series and reading list books at most in "up next": the rest is left to the new books of the reader's genres */
    private const int SERIES_LIMIT = 5;
    private const int LIST_LIMIT = 4;

    /** Books read (finished or started) whose tags tell what the reader likes */
    private const int TASTE_BOOKS = 60;
    private const int TASTE_TAGS = 8;

    /** Latest books added looked at for the genre suggestions */
    private const int NEW_BOOKS = 400;

    /** @var array<int, State>|null */
    private ?array $states = null;

    private ?int $statesUser = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BookRepository $bookRepository,
        private readonly BookAccess $bookAccess,
        private readonly TagCatalog $catalog,
        private readonly SimilarBooks $similarBooks,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Books being read, the most recently read first.
     *
     * @return list<BookInteraction>
     */
    public function continueReading(User $user): array
    {
        /** @var list<BookInteraction> $interactions */
        $interactions = $this->entityManager->createQueryBuilder()
            ->select('i', 'b')
            ->from(BookInteraction::class, 'i')
            ->join('i.book', 'b')
            ->where('i.user = :user')
            ->andWhere('i.readStatus = :started')
            ->andWhere('i.readingList != :ignored')
            ->setParameter('user', $user)
            ->setParameter('started', ReadStatus::Started)
            ->setParameter('ignored', ReadingList::Ignored)
            ->orderBy('i.updated', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->setMaxResults(self::CONTINUE_LIMIT)
            ->getQuery()
            ->getResult();

        return array_values(array_filter($interactions, fn (BookInteraction $interaction): bool => $this->bookAccess->allows($user, $interaction->getBook())));
    }

    /**
     * Days since the reader last read the book (0: today).
     */
    public function daysSince(BookInteraction $interaction): int
    {
        $last = $interaction->getUpdated() ?? $interaction->getCreated();
        $today = $this->clock->now()->setTime(0, 0);

        return max(0, (int) $last->setTime(0, 0)->diff($today)->days);
    }

    /**
     * What to read next: the next volume of the series the reader is in, their reading list (oldest first),
     * then new books in the genres they read.
     *
     * @param list<int> $exclude ids of books already shown
     *
     * @return list<UpNext>
     */
    public function upNext(User $user, array $exclude = []): array
    {
        $shown = array_fill_keys($exclude, true);
        $result = [];
        foreach ([...$this->nextInSeries($user, $shown), ...$this->readingList($user, $shown)] as $entry) {
            $result[] = $entry;
            $shown[(int) $entry['book']->getId()] = true;
        }

        return [...$result, ...$this->newInGenres($user, $shown, self::UP_NEXT_LIMIT - count($result))];
    }

    /**
     * Books close to the last book the reader finished (by their tags and summary), that they did not read.
     *
     * @param list<int> $exclude ids of books already shown
     *
     * @return array{book: Book, books: list<Book>}|null
     */
    public function becauseYouRead(User $user, array $exclude = []): ?array
    {
        $states = $this->states($user);
        $finished = array_filter($states, static fn (array $state): bool => $state['status'] === ReadStatus::Finished);
        uasort($finished, static fn (array $a, array $b): int => [$b['finished'], $b['activity']] <=> [$a['finished'], $a['activity']]);
        $finished = $this->bookRepository->findBy(['id' => array_slice(array_keys($finished), 0, 5)]);
        usort($finished, static fn (Book $a, Book $b): int => [$states[(int) $b->getId()]['finished'], $states[(int) $b->getId()]['activity']] <=> [$states[(int) $a->getId()]['finished'], $states[(int) $a->getId()]['activity']]);
        foreach ($finished as $book) {
            if (($book->isTagsEmpty() && $book->isSummaryEmpty()) || !$this->bookAccess->allows($user, $book)) {
                continue;
            }
            $candidates = $this->similarBooks->find($book, $user, self::SIMILAR_LIMIT * 3);
            $shown = array_fill_keys($exclude, true);
            $books = array_values(array_filter($candidates, static function (Book $candidate) use ($states, $shown): bool {
                $id = (int) $candidate->getId();

                return !isset($shown[$id]) && !self::isRead($states[$id] ?? null);
            }));

            return $books === [] ? null : ['book' => $book, 'books' => array_slice($books, 0, self::SIMILAR_LIMIT)];
        }

        return null;
    }

    /**
     * @param array<int, true> $shown
     *
     * @return list<UpNext>
     */
    private function nextInSeries(User $user, array $shown): array
    {
        $states = $this->states($user);
        $activity = [];
        foreach ($states as $state) {
            $serie = trim((string) $state['serie']);
            if ($serie !== '' && $state['status'] !== ReadStatus::NotStarted) {
                $activity[$serie] = max($activity[$serie] ?? 0, $state['activity']);
            }
        }
        arsort($activity);
        $names = array_map(strval(...), array_slice(array_keys($activity), 0, self::SERIES_LIMIT * 3));
        if ($names === []) {
            return [];
        }

        $query = $this->bookRepository->createQueryBuilder('b')->where('b.serie IN (:series)')->setParameter('series', $names);
        $this->bookAccess->restrict($query, 'b', $user);
        /** @var list<Book> $books */
        $books = $query->getQuery()->getResult();
        $bySerie = [];
        foreach ($books as $book) {
            $bySerie[mb_strtolower((string) $book->getSerie())][] = $book;
        }

        $result = [];
        foreach ($names as $name) {
            $volumes = $bySerie[mb_strtolower($name)] ?? [];
            unset($bySerie[mb_strtolower($name)]);
            usort($volumes, static fn (Book $a, Book $b): int => self::volumeOrder($a) <=> self::volumeOrder($b));
            foreach ($volumes as $volume) {
                $state = $states[(int) $volume->getId()] ?? null;
                if (self::isRead($state)) {
                    continue;
                }
                // Being read: it is in "continue reading", the series waits
                if ($state !== null && $state['status'] === ReadStatus::Started) {
                    break;
                }
                if (!isset($shown[(int) $volume->getId()])) {
                    $index = $volume->getSerieIndex();
                    $result[] = ['book' => $volume, 'reason' => 'series', 'serie' => (string) $volume->getSerie(), 'index' => $index !== null && $index > 0 ? (string) $index : '', 'count' => count($volumes)];
                }
                break;
            }
            if (count($result) >= self::SERIES_LIMIT) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param array<int, true> $shown
     *
     * @return list<UpNext>
     */
    private function readingList(User $user, array $shown): array
    {
        $listed = array_filter($this->states($user), static fn (array $state): bool => $state['list'] === ReadingList::ToRead && $state['status'] === ReadStatus::NotStarted);
        uasort($listed, static fn (array $a, array $b): int => $a['created'] <=> $b['created']);
        $ids = array_slice(array_keys(array_diff_key($listed, $shown)), 0, self::LIST_LIMIT * 3);
        $books = [];
        foreach ($ids === [] ? [] : $this->bookRepository->findBy(['id' => $ids]) as $book) {
            $books[(int) $book->getId()] = $book;
        }

        $result = [];
        foreach ($ids as $id) {
            $book = $books[$id] ?? null;
            if (!$book instanceof Book || !$this->bookAccess->allows($user, $book)) {
                continue;
            }
            $result[] = ['book' => $book, 'reason' => 'list', 'since' => $listed[$id]['created']];
            if (count($result) >= self::LIST_LIMIT) {
                break;
            }
        }

        return $result;
    }

    /**
     * The latest books added with the tags the reader reads most (rare tags weigh more than the ones on every book),
     * one per series.
     *
     * @param array<int, true> $shown
     *
     * @return list<UpNext>
     */
    private function newInGenres(User $user, array $shown, int $limit): array
    {
        $taste = $this->taste($user);
        if ($taste === [] || $limit <= 0) {
            return [];
        }

        $query = $this->entityManager->createQueryBuilder()
            ->select('b.id', 'b.tags', 'b.serie')
            ->from(Book::class, 'b')
            ->where('b.tags IS NOT NULL')
            ->orderBy('b.id', 'DESC')
            ->setMaxResults(self::NEW_BOOKS);
        $this->bookAccess->restrict($query, 'b', $user);
        /** @var list<array{id: int, tags: array<string>|null, serie: ?string}> $rows */
        $rows = $query->getQuery()->getArrayResult();
        $states = $this->states($user);

        $picks = [];
        foreach ($rows as $position => $row) {
            if (isset($shown[$row['id']]) || isset($states[$row['id']]) && ($states[$row['id']]['status'] !== ReadStatus::NotStarted || $states[$row['id']]['list'] === ReadingList::Ignored)) {
                continue;
            }
            $score = 0.0;
            $best = null;
            foreach ($this->catalog->paths(array_values(array_filter($row['tags'] ?? [], static fn (string $tag): bool => trim($tag) !== ''))) as $path) {
                $weight = $taste[Tag::key($path)] ?? null;
                if ($weight !== null) {
                    $score += $weight['weight'];
                    $best = $best === null || $weight['weight'] > $best['weight'] ? $weight : $best;
                }
            }
            if ($best !== null) {
                $picks[] = ['id' => $row['id'], 'serie' => mb_strtolower(trim((string) $row['serie'])), 'score' => $score, 'position' => $position, 'tag' => $best['name']];
            }
        }
        usort($picks, static fn (array $a, array $b): int => [$b['score'], $a['position']] <=> [$a['score'], $b['position']]);

        $chosen = [];
        $series = [];
        foreach ($picks as $pick) {
            if ($pick['serie'] !== '' && isset($series[$pick['serie']])) {
                continue;
            }
            $series[$pick['serie']] = true;
            $chosen[$pick['id']] = $pick['tag'];
            if (count($chosen) >= $limit) {
                break;
            }
        }
        if ($chosen === []) {
            return [];
        }

        $books = [];
        foreach ($this->bookRepository->findBy(['id' => array_keys($chosen)]) as $book) {
            $books[(int) $book->getId()] = $book;
        }
        $result = [];
        foreach ($chosen as $id => $tag) {
            if (isset($books[$id])) {
                $result[] = ['book' => $books[$id], 'reason' => 'genre', 'tag' => $tag];
            }
        }

        return $result;
    }

    /**
     * The tags of the books the reader read, weighted by how rare they are in the library.
     *
     * @return array<int|string, array{name: string, weight: float}> the strongest ones, by key
     */
    private function taste(User $user): array
    {
        $read = array_filter($this->states($user), static fn (array $state): bool => $state['status'] !== ReadStatus::NotStarted && $state['tags'] !== null);
        uasort($read, static fn (array $a, array $b): int => $b['activity'] <=> $a['activity']);
        $read = array_slice($read, 0, self::TASTE_BOOKS);
        if ($read === []) {
            return [];
        }

        /** @var array<int|string, int> $counts by key (numeric tags become int keys) */
        $counts = [];
        foreach ($read as $row) {
            foreach (array_unique(array_map(Tag::key(...), array_filter($row['tags'], static fn (string $tag): bool => trim($tag) !== ''))) as $key) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        $library = [];
        $total = 1;
        foreach ($this->bookRepository->getAllTags() as $group) {
            if ($group['item'] !== null) {
                $library[Tag::key($group['item'])] = ['name' => $group['item'], 'books' => $group['bookCount']];
                $total = max($total, $group['bookCount']);
            }
        }

        $taste = [];
        foreach ($counts as $key => $count) {
            $name = $library[$key]['name'] ?? (string) $key;
            // A parent of sub-tags only says little: its books get a sub-tag
            if ($count < 2 || $this->catalog->mustUseSubtag($name)) {
                continue;
            }
            $taste[$key] = ['name' => $this->catalog->get($name)['name'] ?? $name, 'weight' => $count * log(1 + $total / max(1, $library[$key]['books'] ?? 1))];
        }
        uasort($taste, static fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);

        return array_slice($taste, 0, self::TASTE_TAGS, true);
    }

    /**
     * The reader's books (finished, started, on their list or set aside), read once.
     *
     * @return array<int, State> by book id
     */
    private function states(User $user): array
    {
        if ($this->states !== null && $this->statesUser === $user->getId()) {
            return $this->states;
        }
        /** @var list<array{id: int|string, readStatus: ReadStatus, readingList: ReadingList, created: \DateTimeImmutable, updated: ?\DateTimeImmutable, finishedDate: ?\DateTimeImmutable, serie: ?string, tags: array<string>|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(i.book) AS id', 'i.readStatus', 'i.readingList', 'i.created', 'i.updated', 'i.finishedDate', 'b.serie', 'b.tags')
            ->from(BookInteraction::class, 'i')
            ->join('i.book', 'b')
            ->where('i.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getArrayResult();
        $states = [];
        foreach ($rows as $row) {
            $states[(int) $row['id']] = [
                'status' => $row['readStatus'],
                'list' => $row['readingList'],
                'created' => $row['created'],
                'activity' => ($row['updated'] ?? $row['created'])->getTimestamp(),
                'finished' => $row['finishedDate']?->getTimestamp() ?? 0,
                'serie' => $row['serie'],
                'tags' => $row['tags'],
            ];
        }
        $this->statesUser = $user->getId();

        return $this->states = $states;
    }

    public function reset(): void
    {
        $this->states = null;
        $this->statesUser = null;
    }

    /**
     * @param State|null $state
     */
    private static function isRead(?array $state): bool
    {
        return $state !== null && ($state['status'] === ReadStatus::Finished || $state['list'] === ReadingList::Ignored);
    }

    /**
     * @return array{bool, float, string} numbered volumes first, by number, then by title
     */
    private static function volumeOrder(Book $book): array
    {
        $index = $book->getSerieIndex();

        return [$index === null || $index <= 0.0, (float) $index, $book->getTitle()];
    }
}
