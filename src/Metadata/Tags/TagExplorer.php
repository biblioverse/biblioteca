<?php

declare(strict_types=1);

namespace App\Metadata\Tags;

use App\Entity\Tag;

/**
 * What the tags explorers show (the librarian page and the readers' tags page): the tags of each kind as trees,
 * tiles of a tag and its sub-tags. Readers (withoutEmpty()) only see the tags some book they may read has.
 *
 * @phpstan-import-type Kind from TagCatalog
 *
 * @phpstan-type Node array{name: string, total: int, direct: int, finished: int, isParent: bool, subtagsOnly: bool, selected: bool, open: bool, children: list<mixed>}
 * @phpstan-type Tile array{name: string, total: int, direct: int, finished: int, isParent: bool, subtagsOnly: bool, children: list<string>, childCount: int}
 */
class TagExplorer
{
    private bool $withEmpty = true;

    public function __construct(
        private readonly TagCatalog $catalog,
        private readonly TagUsage $usage,
    ) {
    }

    /**
     * Without the tags no book has (directly or through a sub-tag).
     */
    public function withoutEmpty(): static
    {
        $explorer = clone $this;
        $explorer->withEmpty = false;

        return $explorer;
    }

    /**
     * Every tag (the ones the books use and the ones only the catalog knows), by kind.
     *
     * @return array{kinds: array<int, array<string, string>>, unsorted: array<string, string>} names by key
     */
    public function byKind(): array
    {
        $kinds = $this->catalog->kinds();
        $names = [];
        foreach ($this->usage->names() as $key => $name) {
            $names[(string) $key] = $name;
        }
        foreach ($this->catalog->all() as $key => $entry) {
            $names[(string) $key] = $entry['name'];
        }
        $result = ['kinds' => [], 'unsorted' => []];
        foreach ($names as $key => $name) {
            if (!$this->withEmpty && $this->usage->total($name) === 0) {
                continue;
            }
            $kind = $this->catalog->kindOf($name);
            if ($kind !== null && isset($kinds[$kind])) {
                $result['kinds'][$kind][$key] = $name;
            } else {
                $result['unsorted'][$key] = $name;
            }
        }
        foreach ($result['kinds'] as &$inKind) {
            uasort($inKind, strnatcasecmp(...));
        }
        unset($inKind);
        uasort($result['unsorted'], strnatcasecmp(...));

        return $result;
    }

    /**
     * One tree by kind: the tags without a parent of the same kind, their sub-tags below.
     *
     * @param array<int, array<string, string>> $byKind names by key
     *
     * @return list<array{kind: Kind, nodes: list<Node>}>
     */
    public function tree(array $byKind, ?string $selected): array
    {
        $open = [];
        if ($selected !== null) {
            foreach ($this->catalog->ancestors($selected) as $ancestor) {
                $open[Tag::key($ancestor)] = true;
            }
        }
        $trees = [];
        foreach ($this->catalog->kinds() as $id => $kind) {
            $inKind = $byKind[$id] ?? [];
            $trees[] = ['kind' => $kind, 'nodes' => $this->nodes($this->roots($inKind), $inKind, $open, $selected, [])];
        }

        return $trees;
    }

    /**
     * Flat nodes (tags without kind).
     *
     * @param array<string, string> $names
     *
     * @return list<Node>
     */
    public function flatNodes(array $names, ?string $selected): array
    {
        return array_map(fn (string $name): array => $this->node($name, $selected, false, []), array_values($names));
    }

    /**
     * The tags of a kind without a parent of the same kind, the most used first.
     *
     * @param array<string, string> $inKind names by key
     *
     * @return list<Tile>
     */
    public function rootTiles(array $inKind): array
    {
        return $this->sortTiles(array_map($this->tile(...), $this->roots($inKind)));
    }

    /**
     * @return list<Tile> the sub-tags of a tag, the most used first
     */
    public function childTiles(string $name): array
    {
        return $this->sortTiles(array_map($this->tile(...), $this->children($name)));
    }

    /**
     * @return Tile
     */
    public function tile(string $name): array
    {
        $children = $this->children($name);
        usort($children, fn (string $a, string $b): int => [$this->usage->total($b), $a] <=> [$this->usage->total($a), $b]);

        return [
            'name' => $name,
            'total' => $this->usage->total($name),
            'direct' => $this->usage->direct($name),
            'finished' => $this->usage->finished($name),
            'isParent' => $this->catalog->isParent($name),
            'subtagsOnly' => $this->catalog->mustUseSubtag($name),
            'children' => array_slice($children, 0, 6),
            'childCount' => count($children),
        ];
    }

    /**
     * @return list<string> the sub-tags shown
     */
    private function children(string $name): array
    {
        return array_values(array_filter($this->catalog->children($name), fn (string $child): bool => $this->withEmpty || $this->usage->total($child) > 0));
    }

    /**
     * @param array<string, string> $inKind
     *
     * @return list<string>
     */
    private function roots(array $inKind): array
    {
        $roots = [];
        foreach ($inKind as $name) {
            $parent = $this->catalog->get($name)['parent'] ?? null;
            if ($parent === null || !isset($inKind[$parent])) {
                $roots[] = $name;
            }
        }

        return $roots;
    }

    /**
     * @param list<string> $names
     * @param array<string, string> $inKind
     * @param array<string, bool> $open
     * @param array<string, bool> $seen guards against loops
     *
     * @return list<Node>
     */
    private function nodes(array $names, array $inKind, array $open, ?string $selected, array $seen): array
    {
        natcasesort($names);
        $nodes = [];
        foreach ($names as $name) {
            $key = Tag::key($name);
            if (isset($seen[$key])) {
                continue;
            }
            $children = array_values(array_filter($this->catalog->children($name), static fn (string $child): bool => isset($inKind[Tag::key($child)])));
            $node = $this->node($name, $selected, isset($open[$key]), $this->nodes($children, $inKind, $open, $selected, $seen + [$key => true]));
            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * @param list<Node> $children
     *
     * @return Node
     */
    private function node(string $name, ?string $selected, bool $open, array $children): array
    {
        return [
            'name' => $name,
            'total' => $this->usage->total($name),
            'direct' => $this->usage->direct($name),
            'finished' => $this->usage->finished($name),
            'isParent' => $this->catalog->isParent($name),
            'subtagsOnly' => $this->catalog->mustUseSubtag($name),
            'selected' => $selected !== null && Tag::key($selected) === Tag::key($name),
            'open' => $open,
            'children' => $children,
        ];
    }

    /**
     * @param list<Tile> $tiles
     *
     * @return list<Tile>
     */
    private function sortTiles(array $tiles): array
    {
        usort($tiles, static fn (array $a, array $b): int => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);

        return $tiles;
    }
}
