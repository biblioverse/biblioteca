<?php

declare(strict_types=1);

namespace App\Metadata\Tags;

use App\Entity\Book;
use App\Entity\Tag;
use App\Entity\TagKind;
use Biblioverse\TypesenseBundle\Client\ClientInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Changes the tag catalog (kinds, nesting) and re-indexes the books whose tags it changes.
 */
class TagEditor
{
    private const int BATCH_SIZE = 250;

    /** Cache key set when the kinds' rules changed: every book must be re-indexed (see reindexAll()) */
    private const string REINDEX_NEEDED = 'tags.reindex_needed';

    /** @var array<string, string>|null tags to re-index at the end of deferred(), by key */
    private ?array $pending = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TagCatalog $catalog,
        private readonly ClientInterface $client,
        private readonly LoggerInterface $logger,
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * A new kind, after the others.
     *
     * @throws \InvalidArgumentException when the name is empty or a kind already has it
     */
    public function createKind(string $name, bool $required = false, bool $single = false, bool $leafOnly = false): TagKind
    {
        $kind = (new TagKind($name, $required, $single))->setLeafOnly($leafOnly);
        if ($kind->getName() === '') {
            throw new \InvalidArgumentException('A kind needs a name');
        }
        $kinds = $this->catalog->kinds();
        foreach ($kinds as $existing) {
            if (mb_strtolower($existing['name']) === mb_strtolower($kind->getName())) {
                throw new \InvalidArgumentException(sprintf('The kind "%s" already exists', $existing['name']));
            }
        }
        $kind->setPosition(count($kinds));
        $this->entityManager->persist($kind);
        $this->entityManager->flush();
        $this->catalog->reset();
        if ($required || $single || $leafOnly) {
            $this->markReindexNeeded();
        }

        return $kind;
    }

    /**
     * The kinds' rules changed: the search marks of every book are out of date until reindexAll() went through them.
     */
    public function markReindexNeeded(): void
    {
        $this->cache->save($this->cache->getItem(self::REINDEX_NEEDED)->set(true));
    }

    public function isReindexNeeded(): bool
    {
        return $this->cache->getItem(self::REINDEX_NEEDED)->isHit();
    }

    /**
     * Runs several changes and re-indexes the affected books once at the end.
     *
     * @template T
     *
     * @param callable(): T $changes
     *
     * @return T
     */
    public function deferred(callable $changes): mixed
    {
        if ($this->pending !== null) {
            return $changes();
        }
        $this->pending = [];
        try {
            $result = $changes();
        } finally {
            /** @var array<string, string> $pending filled by reindex() during the changes */
            $pending = $this->pending;
            $this->pending = null;
        }
        $this->reindex(array_values($pending));

        return $result;
    }

    public function find(string $name): ?Tag
    {
        return $this->entityManager->getRepository(Tag::class)->findOneBy(['nameKey' => Tag::key(Book::normalizeTag($name))]);
    }

    public function findOrCreate(string $name): Tag
    {
        $tag = $this->find($name);
        if (!$tag instanceof Tag) {
            $tag = new Tag($name);
            $this->entityManager->persist($tag);
        }

        return $tag;
    }

    /**
     * Gives a tag its kind and parent (null: none; the parent is created if needed). A sub-tag takes the kind of its parent,
     * and passes its kind on to its own sub-tags.
     *
     * @throws \InvalidArgumentException when the parent is the tag or one of its sub-tags
     */
    public function assign(string $name, ?TagKind $kind, ?string $parentName): Tag
    {
        $tag = $this->findOrCreate($name);
        $previousParent = $tag->getParent()?->getName();
        $parent = null;
        if ($parentName !== null && trim($parentName) !== '') {
            $parentKey = Tag::key(Book::normalizeTag($parentName));
            if ($parentKey === $tag->getNameKey() || in_array($parentKey, array_map(Tag::key(...), $this->catalog->descendants($tag->getName())), true)) {
                throw new \InvalidArgumentException(sprintf('"%s" cannot be nested under itself or one of its sub-tags.', $parentName));
            }
            $parent = $this->findOrCreate($parentName);
            if (!$parent->getKind() instanceof TagKind) {
                $parent->setKind($kind);
            }
            $kind = $parent->getKind();
        }
        $tag->setParent($parent);
        $tag->setKind($kind);
        $this->entityManager->flush();
        $this->catalog->reset();
        foreach ($this->catalog->descendants($tag->getName()) as $descendant) {
            $this->find($descendant)?->setKind($kind);
        }
        $this->entityManager->flush();
        $this->catalog->reset();

        $this->reindex(array_values(array_filter([$tag->getName(), $previousParent, $parent?->getName()], is_string(...))));

        return $tag;
    }

    /**
     * Forgets a tag: its sub-tags move up to its parent. Books keep the tag.
     */
    public function delete(string $name): void
    {
        $tag = $this->find($name);
        if (!$tag instanceof Tag) {
            return;
        }
        $parent = $tag->getParent();
        $affected = [$tag->getName(), ...$this->catalog->children($tag->getName())];
        foreach ($this->entityManager->getRepository(Tag::class)->findBy(['parent' => $tag]) as $child) {
            $child->setParent($parent);
        }
        $this->entityManager->remove($tag);
        $this->entityManager->flush();
        $this->catalog->reset();
        $this->reindex(array_values(array_filter([...$affected, $parent?->getName()], is_string(...))));
    }

    /**
     * Tags merged or renamed on the books: the kept tag keeps (or takes over) what the library knew of them.
     *
     * @param list<string> $tags
     */
    public function merged(array $tags, ?string $into): void
    {
        // Removed from the books: a parent tag is still a parent, keep what is known
        if ($into === null || trim($into) === '') {
            return;
        }
        $rows = array_values(array_filter(array_map($this->find(...), $tags)));
        if ($rows === []) {
            return;
        }
        $target = $this->find($into);
        if (!$target instanceof Tag) {
            $target = array_shift($rows);
            $target->setName($into);
        }
        foreach ($rows as $row) {
            if ($row === $target) {
                continue;
            }
            foreach ($this->entityManager->getRepository(Tag::class)->findBy(['parent' => $row]) as $child) {
                $child->setParent($target === $child ? null : $target);
            }
            if ($target->getKind() === null) {
                $target->setKind($row->getKind());
            }
            $this->entityManager->remove($row);
        }
        $this->entityManager->flush();
        $this->catalog->reset();
        $this->reindex([$target->getName()]);
    }

    /**
     * Kinds deleted: their tags become unsorted.
     */
    public function deleteKind(TagKind $kind): void
    {
        $names = array_map(static fn (Tag $tag): string => $tag->getName(), $this->entityManager->getRepository(Tag::class)->findBy(['kind' => $kind]));
        $this->entityManager->remove($kind);
        $this->entityManager->flush();
        $this->catalog->reset();
        $this->reindex($names);
    }

    /**
     * Re-indexes the books tagged with these tags or one of their sub-tags.
     *
     * @param list<string> $tags
     *
     * @return int the number of books re-indexed
     */
    public function reindex(array $tags): int
    {
        if ($this->pending !== null) {
            foreach ($tags as $tag) {
                $this->pending[Tag::key($tag)] = $tag;
            }

            return 0;
        }
        $keys = [];
        foreach ($tags as $tag) {
            $keys[Tag::key($tag)] = true;
            foreach ($this->catalog->descendants($tag) as $descendant) {
                $keys[Tag::key($descendant)] = true;
            }
        }
        if ($keys === []) {
            return 0;
        }
        $affected = [];
        foreach ($this->bookTags() as $row) {
            foreach ($row['tags'] ?? [] as $bookTag) {
                if (isset($keys[Tag::key($bookTag)])) {
                    $affected[] = $row;
                    break;
                }
            }
        }
        foreach (array_chunk($affected, self::BATCH_SIZE) as $batch) {
            $this->updateIndex($batch);
        }

        return count($affected);
    }

    /**
     * Re-indexes the tags of the books after this id (all the books, a batch at a time).
     *
     * @return array{done: int, last: ?int} last: the id to continue after, null when finished
     */
    public function reindexAll(int $after, int $limit): array
    {
        $rows = $this->bookTags($after, $limit);
        $this->updateIndex($rows);
        $last = $rows === [] ? null : $rows[array_key_last($rows)]['id'];
        if (count($rows) < $limit) {
            $this->cache->deleteItem(self::REINDEX_NEEDED);
        }

        return ['done' => count($rows), 'last' => count($rows) < $limit ? null : $last];
    }

    /**
     * @return list<array{id: int, tags: array<string>|null}>
     */
    private function bookTags(int $after = 0, ?int $limit = null): array
    {
        $query = $this->entityManager->createQueryBuilder()->select('b.id', 'b.tags')->from(Book::class, 'b');
        if ($limit !== null) {
            $query->where('b.id > :after')->setParameter('after', $after)->orderBy('b.id')->setMaxResults($limit);
        } else {
            $query->where('b.tags IS NOT NULL');
        }

        /** @var list<array{id: int, tags: array<string>|null}> $rows */
        $rows = $query->getQuery()->getArrayResult();

        return $rows;
    }

    /**
     * Updates only the tag fields of the books' search documents, in one request: sending the whole document
     * would compute its embedding again.
     *
     * @param list<array{id: int, tags: array<string>|null}> $rows
     */
    private function updateIndex(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $documents = [];
        foreach ($rows as $row) {
            $tags = array_values($row['tags'] ?? []);
            $documents[] = ['id' => (string) $row['id'], 'tag_paths' => $this->catalog->paths($tags), 'tag_marks' => $this->catalog->marks($tags), 'tag_kinds' => $this->catalog->kindIds($tags)];
        }
        try {
            $this->client->getCollection($this->collectionName())->documents->import($documents, ['action' => 'update']);
        } catch (\Throwable $e) {
            // The search index must never prevent organizing tags; the next populate fixes it
            $this->logger->warning('Could not update the tags in the search index: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    private function collectionName(): string
    {
        $env = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? 'dev';

        return $env === 'test' ? 'books_test' : 'books';
    }
}
