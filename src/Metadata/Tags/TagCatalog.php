<?php

declare(strict_types=1);

namespace App\Metadata\Tags;

use App\Entity\Tag;
use App\Entity\TagKind;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The tags the library knows, read once per request: their kind and the tag they are nested under.
 * Tags are compared without case. A tag with sub-tags is a parent; in a kind of sub-tags only, books should get a sub-tag instead.
 *
 * @phpstan-type Entry array{name: string, kind: ?int, parent: ?string}
 * @phpstan-type Kind array{id: int, name: string, required: bool, single: bool, leafOnly: bool}
 * @phpstan-type Issue array{type: 'parent', tag: string, subtags: list<string>}|array{type: 'missing', kind: string}|array{type: 'several', kind: string, tags: list<string>}|array{type: 'unsorted', tags: list<string>}
 */
class TagCatalog implements ResetInterface
{
    /** @var array<int|string, Entry>|null by key (numeric tags become int keys) */
    private ?array $tags = null;

    /** @var array<string, list<string>> keys of the sub-tags, by parent key */
    private array $children = [];

    /** @var array<int, Kind>|null in display order */
    private ?array $kinds = null;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * @return array<int, Kind> by id, in display order
     */
    public function kinds(): array
    {
        if ($this->kinds === null) {
            $this->kinds = [];
            foreach ($this->entityManager->getRepository(TagKind::class)->findBy([], ['position' => 'ASC', 'id' => 'ASC']) as $kind) {
                $this->kinds[(int) $kind->getId()] = ['id' => (int) $kind->getId(), 'name' => $kind->getName(), 'required' => $kind->isRequired(), 'single' => $kind->isSingle(), 'leafOnly' => $kind->isLeafOnly()];
            }
        }

        return $this->kinds;
    }

    /**
     * @return Kind|null
     */
    public function kind(?int $id): ?array
    {
        return $id === null ? null : $this->kinds()[$id] ?? null;
    }

    /**
     * @return Entry|null
     */
    public function get(string $tag): ?array
    {
        return $this->tags()[Tag::key($tag)] ?? null;
    }

    /**
     * @return array<int|string, Entry> by key (numeric tags become int keys)
     */
    public function all(): array
    {
        return $this->tags();
    }

    public function kindOf(string $tag): ?int
    {
        return $this->get($tag)['kind'] ?? null;
    }

    /**
     * A parent tag of a kind of sub-tags only: books should get one of its sub-tags instead.
     */
    public function mustUseSubtag(string $tag): bool
    {
        return $this->isParent($tag) && ($this->kind($this->kindOf($tag))['leafOnly'] ?? false);
    }

    public function isParent(string $tag): bool
    {
        $this->tags();

        return ($this->children[Tag::key($tag)] ?? []) !== [];
    }

    /**
     * @return list<string> names of the direct sub-tags
     */
    public function children(string $tag): array
    {
        $tags = $this->tags();

        return array_map(static fn (string $key): string => $tags[$key]['name'], $this->children[Tag::key($tag)] ?? []);
    }

    /**
     * @return list<string> names of the sub-tags at every level
     */
    public function descendants(string $tag): array
    {
        $tags = $this->tags();
        $result = [];
        $queue = $this->children[Tag::key($tag)] ?? [];
        while ($queue !== []) {
            $key = array_shift($queue);
            if (isset($result[$key]) || $key === Tag::key($tag)) {
                continue;
            }
            $result[$key] = $tags[$key]['name'];
            array_push($queue, ...($this->children[$key] ?? []));
        }

        return array_values($result);
    }

    /**
     * @return list<string> names of the parents, the top one first
     */
    public function ancestors(string $tag): array
    {
        $tags = $this->tags();
        $result = [];
        $seen = [Tag::key($tag)];
        $parent = $tags[Tag::key($tag)]['parent'] ?? null;
        while ($parent !== null && isset($tags[$parent]) && !in_array($parent, $seen, true)) {
            $seen[] = $parent;
            array_unshift($result, $tags[$parent]['name']);
            $parent = $tags[$parent]['parent'];
        }

        return $result;
    }

    /**
     * What a book's tags are indexed under: the tags and all their parents, so searching a parent finds the books of its sub-tags.
     *
     * @param array<string> $tags
     *
     * @return list<string>
     */
    public function paths(array $tags): array
    {
        $result = [];
        foreach ($tags as $tag) {
            foreach ([...$this->ancestors($tag), $tag] as $name) {
                $result[Tag::key($name)] ??= $name;
            }
        }

        return array_values($result);
    }

    /**
     * The kinds a book's tags belong to, for the readers limited to some tags (BookAccess).
     *
     * @param array<string> $tags
     *
     * @return list<string> kind ids, as strings for the search index
     */
    public function kindIds(array $tags): array
    {
        $kinds = [];
        foreach ($tags as $tag) {
            $kind = $this->kindOf($tag);
            if ($kind !== null) {
                $kinds[$kind] = (string) $kind;
            }
        }

        return array_values($kinds);
    }

    /**
     * @return list<string> names of the tags of a kind
     */
    public function tagsOfKind(int $kind): array
    {
        $names = [];
        foreach ($this->tags() as $entry) {
            if ($entry['kind'] === $kind) {
                $names[] = $entry['name'];
            }
        }

        return $names;
    }

    /**
     * Search marks of what is wrong with a book's tags (see issues()): "parent", "missing", "several", "unsorted".
     *
     * @param array<string> $tags
     *
     * @return list<string>
     */
    public function marks(array $tags): array
    {
        return array_values(array_unique(array_map(static fn (array $issue): string => $issue['type'], $this->issues($tags))));
    }

    /**
     * What is wrong with a book's tags.
     *
     * @param array<string> $tags
     *
     * @return list<Issue>
     */
    public function issues(array $tags): array
    {
        $issues = [];
        $byKind = [];
        $unsorted = [];
        foreach ($tags as $tag) {
            if ($this->mustUseSubtag($tag)) {
                $issues[] = ['type' => 'parent', 'tag' => $tag, 'subtags' => $this->children($tag)];
            }
            $kind = $this->kindOf($tag);
            if ($kind !== null && $this->kind($kind) !== null) {
                $byKind[$kind][] = $tag;
            } else {
                $unsorted[] = $tag;
            }
        }
        foreach ($this->kinds() as $id => $kind) {
            if ($kind['required'] && !isset($byKind[$id])) {
                $issues[] = ['type' => 'missing', 'kind' => $kind['name']];
            }
            if ($kind['single'] && count($byKind[$id] ?? []) > 1) {
                $issues[] = ['type' => 'several', 'kind' => $kind['name'], 'tags' => $byKind[$id]];
            }
        }
        if ($unsorted !== []) {
            $issues[] = ['type' => 'unsorted', 'tags' => $unsorted];
        }

        return $issues;
    }

    /**
     * @return list<int>
     */
    public function requiredKindIds(): array
    {
        return array_keys(array_filter($this->kinds(), static fn (array $kind): bool => $kind['required']));
    }

    /**
     * Search filters: tags of a kind are OR-ed, kinds are AND-ed.
     */
    public function filterGroup(string $tag): string
    {
        $kind = $this->kindOf($tag);

        return $kind !== null && $this->kind($kind) !== null ? 'k'.$kind : 'other';
    }

    public function reset(): void
    {
        $this->tags = null;
        $this->children = [];
        $this->kinds = null;
    }

    /**
     * @return array<int|string, Entry>
     */
    private function tags(): array
    {
        if ($this->tags === null) {
            /** @var list<array{name: string, nameKey: string, kind: int|string|null, parent: ?string}> $rows */
            $rows = $this->entityManager->createQueryBuilder()
                ->select('t.name', 't.nameKey', 'IDENTITY(t.kind) AS kind', 'p.nameKey AS parent')
                ->from(Tag::class, 't')
                ->leftJoin('t.parent', 'p')
                ->orderBy('t.name')
                ->getQuery()->getArrayResult();
            $this->tags = [];
            $this->children = [];
            foreach ($rows as $row) {
                $this->tags[$row['nameKey']] = ['name' => $row['name'], 'kind' => $row['kind'] === null ? null : (int) $row['kind'], 'parent' => $row['parent']];
                if ($row['parent'] !== null) {
                    $this->children[$row['parent']][] = $row['nameKey'];
                }
            }
        }

        return $this->tags;
    }
}
