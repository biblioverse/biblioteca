<?php

declare(strict_types=1);

namespace App\Metadata\Groups;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\ReadingList;
use App\Enum\ReadStatus;
use App\Metadata\Tags\TagCatalog;
use App\Security\BookAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The series and the authors of the books a reader may see (BookAccess), read once per request: their books, covers,
 * tags (with their parents), when they were added, and how far the reader is.
 *
 * @phpstan-type Group array{
 *     name: string,
 *     books: list<int>,
 *     count: int,
 *     finished: int,
 *     started: bool,
 *     status: 'finished'|'in_progress'|'not_started',
 *     added: int,
 *     activity: int,
 *     covers: list<string>,
 *     related: list<string>,
 *     tags: array<int|string, int>,
 *     next: ?array{id: int, title: string, index: ?float},
 * }
 */
class BookGroups implements ResetInterface
{
    public const string SERIES = 'series';
    public const string AUTHORS = 'authors';
    private const int COVERS = 4;

    /** @var array{series: array<int|string, Group>, authors: array<int|string, Group>}|null */
    private ?array $groups = null;

    private ?User $reader = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TagCatalog $catalog,
        private readonly BookAccess $bookAccess,
    ) {
    }

    public function forReader(?User $reader): static
    {
        if ($reader !== $this->reader) {
            $this->reset();
            $this->reader = $reader;
        }

        return $this;
    }

    /**
     * @param self::SERIES|self::AUTHORS $type
     *
     * @return array<int|string, Group> by name (numeric names become int keys)
     */
    public function all(string $type): array
    {
        return $this->load()[$type];
    }

    /**
     * @param self::SERIES|self::AUTHORS $type
     *
     * @return Group|null
     */
    public function get(string $type, string $name): ?array
    {
        return $this->load()[$type][$name] ?? null;
    }

    public function reset(): void
    {
        $this->groups = null;
        $this->reader = null;
    }

    /**
     * @return array{series: array<int|string, Group>, authors: array<int|string, Group>}
     */
    private function load(): array
    {
        if ($this->groups !== null) {
            return $this->groups;
        }
        $query = $this->entityManager->createQueryBuilder()
            ->select('b.id', 'b.title', 'b.authors', 'b.serie', 'b.serieIndex', 'b.tags', 'b.created', 'b.imagePath', 'b.imageFilename')
            ->from(Book::class, 'b');
        $this->bookAccess->restrict($query, 'b', $this->reader);
        /** @var list<array{id: int, title: string, authors: array<string>|null, serie: ?string, serieIndex: ?float, tags: array<string>|null, created: \DateTimeInterface, imagePath: ?string, imageFilename: ?string}> $rows */
        $rows = $query->getQuery()->getArrayResult();

        // The reader's books: finished or set aside, started, and when they last read them
        $done = [];
        $started = [];
        $activity = [];
        if ($this->reader instanceof User) {
            /** @var list<array{id: int|string, readStatus: ReadStatus, readingList: ReadingList, created: \DateTimeInterface, updated: ?\DateTimeInterface}> $interactions */
            $interactions = $this->entityManager->createQueryBuilder()
                ->select('IDENTITY(i.book) AS id', 'i.readStatus', 'i.readingList', 'i.created', 'i.updated')
                ->from(BookInteraction::class, 'i')->where('i.user = :user')->setParameter('user', $this->reader)
                ->getQuery()->getArrayResult();
            foreach ($interactions as $interaction) {
                $id = (int) $interaction['id'];
                if ($interaction['readStatus'] === ReadStatus::Finished || $interaction['readingList'] === ReadingList::Ignored) {
                    $done[$id] = true;
                } elseif ($interaction['readStatus'] === ReadStatus::Started) {
                    $started[$id] = true;
                }
                $activity[$id] = ($interaction['updated'] ?? $interaction['created'])->getTimestamp();
            }
        }

        /** @var array<string, GroupAccumulator> $series */
        $series = [];
        /** @var array<string, GroupAccumulator> $authors */
        $authors = [];
        foreach ($rows as $row) {
            $paths = $this->catalog->paths(array_values(array_filter($row['tags'] ?? [], static fn (string $tag): bool => trim($tag) !== '')));
            $book = [
                'id' => $row['id'],
                'title' => $row['title'],
                'index' => $row['serieIndex'],
                'created' => $row['created']->getTimestamp(),
                'cover' => $row['imageFilename'] !== null ? $row['imagePath'].$row['imageFilename'] : null,
                'done' => isset($done[$row['id']]),
            ];
            $serie = trim((string) $row['serie']);
            $bookAuthors = array_values(array_unique(array_filter(array_map(trim(...), $row['authors'] ?? []), static fn (string $author): bool => $author !== '')));
            if ($serie !== '') {
                $series['s'.$serie] ??= new GroupAccumulator($serie);
                $this->add($series['s'.$serie], $book, $paths, isset($started[$row['id']]), $activity[$row['id']] ?? 0, $bookAuthors);
            }
            foreach ($bookAuthors as $author) {
                $authors['a'.$author] ??= new GroupAccumulator($author);
                $this->add($authors['a'.$author], $book, $paths, isset($started[$row['id']]), $activity[$row['id']] ?? 0, $serie === '' ? [] : [$serie]);
            }
        }

        $groups = [self::SERIES => [], self::AUTHORS => []];
        foreach ($series as $group) {
            $groups[self::SERIES][$group->name] = $this->finish($group, true);
        }
        foreach ($authors as $group) {
            $groups[self::AUTHORS][$group->name] = $this->finish($group, false);
        }

        return $this->groups = $groups;
    }

    /**
     * @param array{id: int, title: string, index: ?float, created: int, cover: ?string, done: bool} $book
     * @param list<string> $paths
     * @param list<string> $related
     */
    private function add(GroupAccumulator $group, array $book, array $paths, bool $started, int $activity, array $related): void
    {
        $group->books[] = $book;
        foreach ($related as $other) {
            if ($other !== $group->name) {
                $group->related[$other] = ($group->related[$other] ?? 0) + 1;
            }
        }
        foreach ($paths as $path) {
            $group->tags[$path] = ($group->tags[$path] ?? 0) + 1;
        }
        $group->finished += $book['done'] ? 1 : 0;
        $group->started = $group->started || $started;
        $group->added = max($group->added, $book['created']);
        $group->activity = max($group->activity, $activity);
    }

    /**
     * @return Group
     */
    private function finish(GroupAccumulator $group, bool $isSeries): array
    {
        $books = $group->books;
        // Series: reading order (numbered volumes first); authors: the latest books first
        usort($books, $isSeries
            ? static fn (array $a, array $b): int => [$a['index'] === null || $a['index'] <= 0.0, $a['index'], $a['title']] <=> [$b['index'] === null || $b['index'] <= 0.0, $b['index'], $b['title']]
            : static fn (array $a, array $b): int => [$b['created'], $b['id']] <=> [$a['created'], $a['id']]);
        $next = null;
        foreach ($books as $book) {
            if (!$book['done']) {
                $next = ['id' => $book['id'], 'title' => $book['title'], 'index' => $book['index']];
                break;
            }
        }
        $related = $group->related;
        arsort($related);
        $count = count($books);
        $covers = [];
        foreach ($books as $book) {
            if ($book['cover'] !== null && count($covers) < self::COVERS) {
                $covers[] = $book['cover'];
            }
        }

        return [
            'name' => $group->name,
            'books' => array_map(static fn (array $book): int => $book['id'], $books),
            'count' => $count,
            'finished' => $group->finished,
            'started' => $group->started,
            'status' => $group->finished >= $count ? 'finished' : ($group->finished > 0 || $group->started ? 'in_progress' : 'not_started'),
            'added' => $group->added,
            'activity' => $group->activity,
            'covers' => $covers,
            'related' => array_map(strval(...), array_keys($related)),
            'tags' => $group->tags,
            'next' => $next,
        ];
    }

    /**
     * The tags of a group that say most about it: the most precise ones (not the parents of another of its tags), the most used first.
     *
     * @param Group $group
     *
     * @return list<string>
     */
    public function mainTags(array $group, int $limit = 3): array
    {
        $covered = [];
        foreach (array_keys($group['tags']) as $name) {
            foreach ($this->catalog->ancestors((string) $name) as $ancestor) {
                $covered[Tag::key($ancestor)] = true;
            }
        }
        $tags = [];
        foreach ($group['tags'] as $name => $count) {
            $name = (string) $name;
            if (!isset($covered[Tag::key($name)])) {
                $tags[] = ['name' => $name, 'count' => $count];
            }
        }
        usort($tags, static fn (array $a, array $b): int => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return array_slice(array_map(static fn (array $tag): string => $tag['name'], $tags), 0, $limit);
    }

    /**
     * Whether the tag (or one of its sub-tags) is on one of the group's books.
     *
     * @param array<mixed> $group a Group
     */
    public static function hasTag(array $group, string $tag): bool
    {
        $key = Tag::key($tag);
        foreach (array_keys(is_array($group['tags'] ?? null) ? $group['tags'] : []) as $name) {
            if (Tag::key((string) $name) === $key) {
                return true;
            }
        }

        return false;
    }
}
