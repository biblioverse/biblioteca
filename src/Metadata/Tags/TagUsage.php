<?php

declare(strict_types=1);

namespace App\Metadata\Tags;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\ReadingList;
use App\Enum\ReadStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * How the books use the tags, read once per request: books per tag (directly, and with its sub-tags) and per kind.
 * For a reader (forReader()), only the books their age category allows, and the ones they finished or set aside.
 */
class TagUsage implements ResetInterface
{
    /** @var array<int|string, int> books tagged with the tag itself, by key (numeric tags become int keys) */
    private array $direct = [];

    /** @var array<int|string, int> books tagged with the tag or one of its sub-tags, by key */
    private array $total = [];

    /** @var array<int|string, string> how the books spell each tag, by key */
    private array $names = [];

    /** @var array<int, int> books with at least one tag of the kind, by kind id */
    private array $kinds = [];

    /** @var array<int|string, list<int>> ids of the books under each tag (tag or sub-tag), by key */
    private array $books = [];

    /** @var array<int|string, int> books under each tag the reader finished or set aside, by key */
    private array $finished = [];

    private int $bookCount = 0;

    private bool $loaded = false;

    private ?User $reader = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TagCatalog $catalog,
    ) {
    }

    /**
     * Counts only what this reader may see, and what they read.
     */
    public function forReader(?User $reader): static
    {
        if ($reader !== $this->reader) {
            $this->reset();
            $this->reader = $reader;
        }

        return $this;
    }

    /**
     * Books with the tag or one of its sub-tags the reader finished or set aside.
     */
    public function finished(string $tag): int
    {
        $this->load();

        return $this->finished[Tag::key($tag)] ?? 0;
    }

    public function bookCount(): int
    {
        $this->load();

        return $this->bookCount;
    }

    public function direct(string $tag): int
    {
        $this->load();

        return $this->direct[Tag::key($tag)] ?? 0;
    }

    /**
     * Books with the tag or one of its sub-tags.
     */
    public function total(string $tag): int
    {
        $this->load();

        return $this->total[Tag::key($tag)] ?? 0;
    }

    /**
     * Books having a tag of this kind.
     */
    public function kindBooks(int $kind): int
    {
        $this->load();

        return $this->kinds[$kind] ?? 0;
    }

    /**
     * @return array<int|string, string> every tag the books use, by key (numeric tags become int keys)
     */
    public function names(): array
    {
        $this->load();

        return $this->names;
    }

    /**
     * @return list<int> ids of the books with the tag or one of its sub-tags, the latest first
     */
    public function bookIds(string $tag, int $limit): array
    {
        $this->load();

        return array_slice(array_reverse($this->books[Tag::key($tag)] ?? []), 0, $limit);
    }

    public function reset(): void
    {
        $this->direct = $this->total = $this->names = $this->kinds = $this->books = $this->finished = [];
        $this->bookCount = 0;
        $this->loaded = false;
        $this->reader = null;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;
        $books = $this->entityManager->createQueryBuilder()->select('COUNT(b.id)')->from(Book::class, 'b');
        $tagged = $this->entityManager->createQueryBuilder()->select('b.id', 'b.tags')->from(Book::class, 'b')
            ->where('b.tags IS NOT NULL')->orderBy('b.id');
        $done = [];
        if ($this->reader instanceof User) {
            foreach ([$books, $tagged] as $query) {
                $query->andWhere('COALESCE(b.ageCategory,1) <= COALESCE(:ageCategory,10)')->setParameter('ageCategory', $this->reader->getMaxAgeCategory());
            }
            /** @var list<array{id: int|string}> $interactions */
            $interactions = $this->entityManager->createQueryBuilder()->select('IDENTITY(i.book) AS id')->from(BookInteraction::class, 'i')
                ->where('i.user = :user')->andWhere('i.readStatus = :finished OR i.readingList = :ignored')
                ->setParameter('user', $this->reader)->setParameter('finished', ReadStatus::Finished)->setParameter('ignored', ReadingList::Ignored)
                ->getQuery()->getArrayResult();
            foreach ($interactions as $interaction) {
                $done[(int) $interaction['id']] = true;
            }
        }
        $this->bookCount = (int) $books->getQuery()->getSingleScalarResult();
        /** @var list<array{id: int, tags: array<string>|null}> $rows */
        $rows = $tagged->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $tags = [];
            foreach ($row['tags'] ?? [] as $tag) {
                if (trim($tag) !== '') {
                    $tags[Tag::key($tag)] = $tag;
                }
            }
            $kinds = [];
            foreach ($tags as $key => $tag) {
                $this->direct[$key] = ($this->direct[$key] ?? 0) + 1;
                $this->names[$key] ??= $tag;
                $kind = $this->catalog->kindOf($tag);
                if ($kind !== null) {
                    $kinds[$kind] = true;
                }
            }
            foreach (array_keys($kinds) as $kind) {
                $this->kinds[$kind] = ($this->kinds[$kind] ?? 0) + 1;
            }
            $under = [];
            foreach ($this->catalog->paths(array_values($tags)) as $path) {
                $under[Tag::key($path)] = true;
            }
            foreach (array_keys($under) as $key) {
                $this->total[$key] = ($this->total[$key] ?? 0) + 1;
                $this->books[$key][] = $row['id'];
                if (isset($done[$row['id']])) {
                    $this->finished[$key] = ($this->finished[$key] ?? 0) + 1;
                }
            }
        }
    }
}
