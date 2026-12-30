<?php

declare(strict_types=1);

namespace App\Metadata\Groups;

use App\Entity\Tag;
use App\Entity\User;
use App\Metadata\Authors\AuthorDuplicateFinder;
use App\Metadata\Series\SeriesHealth;
use App\Metadata\Tags\TagCatalog;
use App\Metadata\Tags\TagExplorer;
use App\Metadata\Tags\TagUsage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What the series and authors explorers show: overview sections, filtered and sorted cards, the rail (reading status,
 * tag trees counted in series or authors).
 *
 * @phpstan-import-type Group from BookGroups
 *
 * @phpstan-type Card array{name: string, url: string, count: int, finished: int, status: string, covers: list<string>, related: list<string>, tags: list<string>, next: ?array{id: int, title: string, index: ?float}, badge: ?string, badgeUrl: ?string}
 * @phpstan-type Filters array{status: string, tag: string, q: string, sort: string}
 */
class GroupExplorer
{
    public const array STATUSES = ['in_progress', 'not_started', 'finished'];
    public const array SORTS = ['name', 'added', 'books', 'progress', 'activity'];
    public const int PER_PAGE = 48;
    private const int SECTION = 8;
    private const int GENRE_SECTIONS = 3;

    public function __construct(
        private readonly BookGroups $groups,
        private readonly TagCatalog $catalog,
        private readonly TagUsage $usage,
        private readonly TagExplorer $tagExplorer,
        private readonly SeriesHealth $seriesHealth,
        private readonly AuthorDuplicateFinder $authorDuplicates,
        private readonly UrlGeneratorInterface $router,
    ) {
    }

    /**
     * @param BookGroups::SERIES|BookGroups::AUTHORS $type
     * @param Filters $filters
     *
     * @return array<string, mixed> parameters of templates/group/explorer.html.twig
     */
    public function explore(string $type, ?User $reader, array $filters, int $page, bool $librarian): array
    {
        $this->groups->forReader($reader);
        $this->usage->forReader($reader);
        $all = $this->groups->all($type);
        $badges = $librarian ? $this->badges($type, $all) : [];

        $parameters = [
            'type' => $type,
            'filters' => $filters,
            'total' => count($all),
            'statusCounts' => array_count_values(array_map(static fn (array $group): string => $group['status'], $all)) + array_fill_keys(self::STATUSES, 0),
            'tree' => $this->tree($all, $filters['tag']),
        ];

        $filtered = array_filter($filters, static fn (string $value, string $key): bool => $key !== 'sort' && $value !== '', ARRAY_FILTER_USE_BOTH);
        if ($filtered === [] && $filters['sort'] === '' && $page === 1) {
            return $parameters + ['view' => 'overview', 'sections' => array_map(fn (array $section): array => ['title' => $section['title'], 'translate' => $section['translate'], 'link' => $section['link'], 'cards' => $this->cards($type, $section['groups'], $badges)], $this->sections($type, $all))];
        }

        $matching = array_values(array_filter($all, fn (array $group): bool => $this->matches($group, $filters)));
        $sorted = $this->sort($matching, $filters['sort'] === '' ? 'name' : $filters['sort']);

        return $parameters + [
            'view' => 'list',
            'cards' => $this->cards($type, array_slice($sorted, ($page - 1) * self::PER_PAGE, self::PER_PAGE), $badges),
            'found' => count($sorted),
            'page' => $page,
            'pages' => max(1, (int) ceil(count($sorted) / self::PER_PAGE)),
        ];
    }

    /**
     * @param Group $group
     * @param Filters $filters
     */
    private function matches(array $group, array $filters): bool
    {
        return ($filters['status'] === '' || $group['status'] === $filters['status'])
            && ($filters['tag'] === '' || BookGroups::hasTag($group, $filters['tag']))
            && ($filters['q'] === '' || str_contains(self::fold($group['name'].' '.implode(' ', $group['related'])), self::fold($filters['q'])));
    }

    /**
     * @param list<Group> $all
     * @param \Closure(Group): bool $filter
     *
     * @return list<Group>
     */
    private function pick(array $all, \Closure $filter, string $sort): array
    {
        $picked = [];
        foreach ($all as $group) {
            if ($filter($group)) {
                $picked[] = $group;
            }
        }

        return array_slice($this->sort($picked, $sort), 0, self::SECTION);
    }

    /**
     * @param BookGroups::SERIES|BookGroups::AUTHORS $type
     * @param list<Group> $groups
     * @param array<int|string, array{label: string, url: string}> $badges
     *
     * @return list<Card>
     */
    private function cards(string $type, array $groups, array $badges): array
    {
        $cards = [];
        foreach ($groups as $group) {
            $cards[] = $this->card($type, $group, $badges);
        }

        return $cards;
    }

    /**
     * @param list<Group> $groups
     *
     * @return list<Group>
     */
    private function sort(array $groups, string $sort): array
    {
        usort($groups, match ($sort) {
            'added' => static fn (array $a, array $b): int => [$b['added'], $a['name']] <=> [$a['added'], $b['name']],
            'books' => static fn (array $a, array $b): int => [$b['count'], $a['name']] <=> [$a['count'], $b['name']],
            'progress' => static fn (array $a, array $b): int => [$b['finished'] / max(1, $b['count']), $b['finished'], $a['name']] <=> [$a['finished'] / max(1, $a['count']), $a['finished'], $b['name']],
            'activity' => static fn (array $a, array $b): int => [$b['activity'], $a['name']] <=> [$a['activity'], $b['name']],
            default => static fn (array $a, array $b): int => strnatcasecmp(self::fold($a['name']), self::fold($b['name'])),
        });

        return $groups;
    }

    /**
     * Overview: where the reader is, what to start, what is new, then their favourite genres.
     *
     * @param BookGroups::SERIES|BookGroups::AUTHORS $type
     * @param array<int|string, Group> $all
     *
     * @return list<array{title: string, translate: bool, link: array<string, string>, groups: list<Group>}>
     */
    private function sections(string $type, array $all): array
    {
        $all = array_values($all);
        $pick = fn (\Closure $filter, string $sort): array => $this->pick($all, $filter, $sort);
        $favourites = $this->favouriteGenres($all);
        $sections = $type === BookGroups::SERIES ? [
            ['title' => 'groups.section.continue-series', 'translate' => true, 'link' => ['status' => 'in_progress', 'sort' => 'activity'], 'groups' => $pick(static fn (array $g): bool => $g['status'] === 'in_progress', 'activity')],
            ['title' => 'groups.section.start-series', 'translate' => true, 'link' => ['status' => 'not_started', 'sort' => 'books'], 'groups' => $pick(static fn (array $g): bool => $g['status'] === 'not_started', 'books')],
        ] : [
            ['title' => 'groups.section.most-read', 'translate' => true, 'link' => ['sort' => 'progress'], 'groups' => $pick(static fn (array $g): bool => $g['finished'] > 0, 'books')],
            ['title' => 'groups.section.waiting', 'translate' => true, 'link' => ['status' => 'in_progress', 'sort' => 'activity'], 'groups' => $pick(static fn (array $g): bool => $g['status'] === 'in_progress', 'activity')],
            ['title' => 'groups.section.new-to-you', 'translate' => true, 'link' => ['status' => 'not_started', 'sort' => 'books'], 'groups' => $pick(static fn (array $g): bool => $g['status'] === 'not_started' && array_filter($favourites, static fn (string $tag): bool => BookGroups::hasTag($g, $tag)) !== [], 'books')],
        ];
        $sections[] = ['title' => 'groups.section.recent', 'translate' => true, 'link' => ['sort' => 'added'], 'groups' => $pick(static fn (array $g): bool => true, 'added')];
        foreach ($favourites as $tag) {
            $sections[] = ['title' => $tag, 'translate' => false, 'link' => ['tag' => $tag, 'sort' => 'books'], 'groups' => $pick(static fn (array $g): bool => $g['status'] !== 'finished' && BookGroups::hasTag($g, $tag), 'books')];
        }

        return array_values(array_filter($sections, static fn (array $section): bool => $section['groups'] !== []));
    }

    /**
     * The top tags of the first required kind (the genre) the reader read most, or the library has most of.
     *
     * @param list<Group> $all
     *
     * @return list<string>
     */
    private function favouriteGenres(array $all): array
    {
        $kind = null;
        foreach ($this->catalog->kinds() as $candidate) {
            if ($candidate['required']) {
                $kind = $candidate['id'];
                break;
            }
        }
        if ($kind === null) {
            return [];
        }
        $read = [];
        $size = [];
        foreach ($all as $group) {
            foreach (array_keys($group['tags']) as $tag) {
                $tag = (string) $tag;
                if ($this->catalog->kindOf($tag) !== $kind || $this->catalog->ancestors($tag) !== []) {
                    continue;
                }
                $read[$tag] = ($read[$tag] ?? 0) + $group['finished'];
                $size[$tag] = ($size[$tag] ?? 0) + 1;
            }
        }
        $weights = array_sum($read) > 0 ? array_filter($read, static fn (int $count): bool => $count > 0) : $size;
        arsort($weights);

        return array_slice(array_map(strval(...), array_keys($weights)), 0, self::GENRE_SECTIONS);
    }

    /**
     * The tag trees of the kinds, counted in series or authors (hidden when none has the tag).
     *
     * @param array<int|string, Group> $all
     *
     * @return list<array{kind: array{id: int, name: string, required: bool, single: bool, leafOnly: bool}, nodes: list<array<string, mixed>>}>
     */
    private function tree(array $all, string $selected): array
    {
        $counts = [];
        foreach ($all as $group) {
            foreach (array_keys($group['tags']) as $tag) {
                $key = Tag::key((string) $tag);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        $explorer = $this->tagExplorer->withoutEmpty();
        $trees = [];
        foreach ($explorer->tree($explorer->byKind()['kinds'], $selected === '' ? null : $selected) as $section) {
            $nodes = $this->recount($section['nodes'], $counts);
            if ($nodes !== []) {
                $trees[] = ['kind' => $section['kind'], 'nodes' => $nodes];
            }
        }

        return $trees;
    }

    /**
     * @param list<mixed> $nodes
     * @param array<string, int> $counts
     *
     * @return list<array<string, mixed>>
     */
    private function recount(array $nodes, array $counts): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if (!is_array($node) || !is_string($node['name'] ?? null)) {
                continue;
            }
            $count = $counts[Tag::key($node['name'])] ?? 0;
            if ($count === 0) {
                continue;
            }
            $children = is_array($node['children'] ?? null) ? array_values($node['children']) : [];
            $result[] = ['total' => $count, 'direct' => 0, 'children' => $this->recount($children, $counts)] + $node;
        }

        return $result;
    }

    /**
     * Problems a librarian may fix: series with missing or doubled volumes, authors with several spellings.
     *
     * @param BookGroups::SERIES|BookGroups::AUTHORS $type
     * @param array<int|string, Group> $all
     *
     * @return array<int|string, array{label: string, url: string}>
     */
    private function badges(string $type, array $all): array
    {
        $badges = [];
        if ($type === BookGroups::SERIES) {
            foreach (array_keys($this->seriesHealth->library()['series']) as $name) {
                $badges[$name] = ['label' => 'groups.badge.series-issues', 'url' => $this->router->generate('app_series_editor', ['name' => $name])];
            }

            return $badges;
        }
        $found = $this->authorDuplicates->find(array_map(static fn (array $group): int => $group['count'], $all));
        foreach ([...$found['same'], ...$found['similar']] as $duplicates) {
            foreach ($duplicates['names'] as $author) {
                $badges[$author['name']] = ['label' => 'groups.badge.similar-names', 'url' => $this->router->generate('app_author_cleanup')];
            }
        }

        return $badges;
    }

    /**
     * @param BookGroups::SERIES|BookGroups::AUTHORS $type
     * @param Group $group
     * @param array<int|string, array{label: string, url: string}> $badges
     *
     * @return Card
     */
    private function card(string $type, array $group, array $badges): array
    {
        $badge = $badges[$group['name']] ?? null;

        return [
            'name' => $group['name'],
            'url' => $this->router->generate($type === BookGroups::SERIES ? 'app_serie_detail' : 'app_author_detail', ['name' => $group['name']]),
            'count' => $group['count'],
            'finished' => $group['finished'],
            'status' => $group['status'],
            'covers' => $group['covers'],
            'related' => array_slice($group['related'], 0, 2),
            'tags' => $this->groups->mainTags($group),
            'next' => $group['status'] === 'in_progress' ? $group['next'] : null,
            'badge' => $badge['label'] ?? null,
            'badgeUrl' => $badge['url'] ?? null,
        ];
    }

    private static function fold(string $text): string
    {
        return (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', trim($text));
    }
}
