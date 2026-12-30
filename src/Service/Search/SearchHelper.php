<?php

namespace App\Service\Search;

use App\Entity\Book;
use App\Entity\Tag;
use App\Entity\User;
use App\Library\Libraries;
use App\Metadata\Tags\TagCatalog;
use App\Security\BookAccess;
use Biblioverse\TypesenseBundle\Exception\SearchException;
use Biblioverse\TypesenseBundle\Mapper\MappingGeneratorInterface;
use Biblioverse\TypesenseBundle\Query\SearchQuery;
use Biblioverse\TypesenseBundle\Search\Results\SearchResultsHydrated;
use Biblioverse\TypesenseBundle\Search\SearchCollectionInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class SearchHelper
{
    /** @var ?SearchResultsHydrated<Book> */
    public ?SearchResultsHydrated $response = null;
    public ?SearchQuery $query = null;
    public int $maxFacetValues = self::DEFAULT_MAX_FACET_VALUES;

    public const int DEFAULT_MAX_FACET_VALUES = 30;
    public const string SORT_RELEVANCE = '_text_match:desc,updated:desc';

    /**
     * Searched fields and their relative weight: matches in the title/authors outrank a word buried in a summary.
     */
    private const array QUERY_FIELDS = ['title' => 10, 'display_title' => 10, 'authors' => 9, 'serie' => 8, 'tags' => 4, 'summary' => 1];

    /**
     * Weight of the semantic score in hybrid search (0 = keyword only, 1 = semantic only).
     */
    private const float HYBRID_ALPHA = 0.3;

    // Private-use characters: survive strip_tags/htmlspecialchars, never appear in real text
    private const string HIGHLIGHT_START = "\u{E000}";
    private const string HIGHLIGHT_END = "\u{E001}";

    private ?bool $hasEmbedding = null;
    private bool $hybridEnabled = true;
    private bool $flagFacetsEnabled = true;

    /**
     * @var array{string, ?string, ?string, int, int}|null
     */
    private ?array $lastPrepareArgs = null;

    /**
     * @param SearchCollectionInterface<Book> $searchBooks
     */
    public function __construct(
        protected SearchCollectionInterface $searchBooks,
        protected MappingGeneratorInterface $mappingGeneratorBooks,
        #[Autowire(param: 'TYPESENSE_EMBED_DISTANCE_THRESHOLD')]
        private readonly float $embedDistanceThreshold,
        private readonly LoggerInterface $logger,
        private readonly TagCatalog $tagCatalog,
        private readonly Security $security,
        private readonly BookAccess $bookAccess,
        private readonly Libraries $libraries,
    ) {
    }

    /**
     * Fields faceted for the "status", "needs attention" and library filters.
     */
    private const array FLAG_FACET_FIELDS = ['read', 'favorite', 'verified', 'tags_empty', 'summary_empty', 'tag_marks', 'library_id'];

    /**
     * Search as built in the UI: facet filters are converted to a Typesense filter here.
     *
     * @param ?int $userId the current user, for the reading status filters
     * @param bool $excludeHidden exclude the books the user has hidden
     */
    public function prepareCriteria(SearchCriteria $criteria, int $perPage, int $page = 1, ?int $userId = null, bool $excludeHidden = true): SearchHelper
    {
        $filters = array_filter([
            $criteria->toFilterBy($userId, $this->tagCatalog->filterGroup(...)),
            $excludeHidden && $userId !== null ? sprintf('hidden:!=[%d]', $userId) : '',
        ], static fn (string $filter) => $filter !== '');

        return $this->prepareQuery($criteria->query === '' ? '*' : $criteria->query, implode(' && ', $filters), $criteria->sort, $perPage, $page);
    }

    public function prepareQuery(string $q, ?string $filterBy = null, ?string $sortBy = null, int $perPage = 16, int $page = 1): SearchHelper
    {
        $this->lastPrepareArgs = [$q, $filterBy, $sortBy, $perPage, $page];
        $isTextQuery = self::isTextQuery($q);

        $fields = self::QUERY_FIELDS;
        $vectorQuery = null;
        if ($isTextQuery && $this->hybridEnabled && $this->hasEmbedding()) {
            // Hybrid search: keyword relevance fused with semantic similarity
            $fields['embedding'] = 1;
            $vectorQuery = sprintf('embedding:([], alpha: %s, distance_threshold: %s)', self::HYBRID_ALPHA, $this->embedDistanceThreshold);
        }

        // Without an explicit order, rank text searches by relevance
        if (($sortBy === null || $sortBy === '') && $isTextQuery) {
            $sortBy = self::SORT_RELEVANCE;
        }

        // Readers limited to some tags only find their books, whatever the search
        $user = $this->security->getUser();
        $access = $this->bookAccess->filterBy($user instanceof User ? $user : null, $this->flagFacetsEnabled);
        if ($access !== null) {
            $filterBy = $filterBy === null || $filterBy === '' ? $access : $access.' && '.$filterBy;
        }

        if (!$this->flagFacetsEnabled && $filterBy !== null) {
            $filterBy = str_replace('tag_paths:', 'tags:', $filterBy);
            // Nothing tells the library of the books: find none rather than the ones of libraries the reader may not see
            $filterBy = (string) preg_replace('/library_id:=\[[^\]]*\]/', 'id:=[0]', $filterBy);
        }

        $this->query = new SearchQuery(
            q: $q,
            queryBy: implode(',', array_keys($fields)),
            filterBy: $filterBy,
            sortBy: $sortBy === '' ? null : $sortBy,
            vectorQuery: $vectorQuery,
            prioritizeExactMatch: true,
            prioritizeTokenPosition: true,
            highlightAffixNumTokens: 12,
            maxFacetValues: $this->maxFacetValues,
            numTypos: 2,
            page: $page,
            perPage: $perPage,
            excludeFields: 'embedding',
            // An index built before a field existed works without it (degrade()) until the next populate
            facetBy: implode(',', [...array_map(fn (string $field): string => $this->flagFacetsEnabled ? SearchCriteria::INDEX_FIELDS[$field] ?? $field : $field, array_keys(SearchCriteria::FACETS)), ...($this->flagFacetsEnabled ? self::FLAG_FACET_FIELDS : [])]),
            highlightEndTag: self::HIGHLIGHT_END,
            highlightFields: implode(',', array_keys(self::QUERY_FIELDS)),
            highlightStartTag: self::HIGHLIGHT_START,
            queryByWeights: implode(',', $fields),
            textMatchType: 'max_weight',
            facetStrategy: 'exhaustive',
        );

        return $this;
    }

    public static function isTextQuery(string $q): bool
    {
        $q = trim($q);

        return $q !== '' && $q !== '*';
    }

    private function hasEmbedding(): bool
    {
        if ($this->hasEmbedding === null) {
            $this->hasEmbedding = false;
            foreach ($this->mappingGeneratorBooks->getMapping()->getFields() as $field) {
                if ($field->getName() === 'embedding') {
                    $this->hasEmbedding = true;
                    break;
                }
            }
        }

        return $this->hasEmbedding;
    }

    public function execute(): SearchHelper
    {
        if (!$this->query instanceof SearchQuery) {
            return $this;
        }

        try {
            while (true) {
                try {
                    $this->response = $this->searchBooks->search($this->query);

                    return $this;
                } catch (SearchException $e) {
                    if ($this->lastPrepareArgs === null || !$this->degrade($e)) {
                        throw $e;
                    }
                    $this->prepareQuery(...$this->lastPrepareArgs);
                }
            }
        } finally {
            $this->hybridEnabled = true;
            $this->flagFacetsEnabled = true;
        }
    }

    /**
     * Turn off an optional part of the query that caused the failure.
     *
     * @return bool whether the query can be retried
     */
    private function degrade(SearchException $e): bool
    {
        // Index built before the reading-status filters existed: works without them until the next populate
        if ($this->flagFacetsEnabled && (str_contains($e->getMessage(), 'facet field') || str_contains($e->getMessage(), 'tag_paths') || str_contains($e->getMessage(), 'tag_kinds') || str_contains($e->getMessage(), 'library_id'))) {
            $this->logger->warning('The books index is outdated, run biblioverse:typesense:populate: {message}', ['message' => $e->getMessage()]);
            $this->flagFacetsEnabled = false;

            return true;
        }

        // The embedding model may be unreachable: fall back to a keyword-only search
        if ($this->hybridEnabled && isset($this->query?->toArray()['vector_query'])) {
            $this->logger->warning('Hybrid search failed, falling back to keyword search: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            $this->hybridEnabled = false;

            return true;
        }

        return false;
    }

    /**
     * @return Book[]
     */
    public function getBooks(): array
    {
        if (!$this->response instanceof SearchResultsHydrated) {
            return [];
        }

        return self::orderedBooks($this->response);
    }

    /**
     * Hydrated books in the order returned by Typesense.
     * The bundle hydrates entities with a "WHERE id IN (...)" query, which loses the ranking.
     *
     * @param SearchResultsHydrated<Book> $response
     *
     * @return array<int|string, Book> keyed by id
     */
    public static function orderedBooks(SearchResultsHydrated $response): array
    {
        $books = $response->getResults();
        $sorted = [];
        foreach (self::hitIds($response) as $id) {
            if (isset($books[$id])) {
                $sorted[$id] = $books[$id];
                unset($books[$id]);
            }
        }

        return $sorted + $books;
    }

    /**
     * Book ids in the order returned by Typesense.
     *
     * @param SearchResultsHydrated<Book> $response
     *
     * @return list<int>
     */
    private static function hitIds(SearchResultsHydrated $response): array
    {
        $hits = $response->toArray()['hits'] ?? [];
        if (!is_array($hits)) {
            return [];
        }

        $ids = [];
        foreach (array_values($hits) as $hit) {
            $ids[] = is_array($hit) && is_array($hit['document'] ?? null) && is_scalar($hit['document']['id'] ?? null) ? (int) $hit['document']['id'] : 0;
        }

        return $ids;
    }

    /**
     * Safe HTML snippets of the matched text, per book id and field.
     *
     * @return array<int, array<string, string>>
     */
    public function getHighlights(): array
    {
        if (!$this->response instanceof SearchResultsHydrated) {
            return [];
        }

        $hits = $this->response->toArray()['hits'] ?? [];

        $result = [];
        foreach (is_array($hits) ? $hits : [] as $hit) {
            if (!is_array($hit) || !is_array($hit['document'] ?? null) || !is_scalar($hit['document']['id'] ?? null) || !is_array($hit['highlights'] ?? null)) {
                continue;
            }
            $bookId = (int) $hit['document']['id'];
            foreach ($hit['highlights'] as $highlight) {
                if (!is_array($highlight) || !is_string($highlight['field'] ?? null)) {
                    continue;
                }
                // Array fields (authors, tags) return "snippets" instead of "snippet"
                $snippets = $highlight['snippets'] ?? [$highlight['snippet'] ?? null];
                $snippets = array_filter(is_array($snippets) ? $snippets : [], static fn ($s) => is_string($s) && str_contains($s, self::HIGHLIGHT_START));
                if ($snippets !== []) {
                    $result[$bookId][$highlight['field']] = self::snippetToHtml(implode(', ', $snippets));
                }
            }
        }

        return $result;
    }

    public static function snippetToHtml(string $snippet): string
    {
        $text = htmlspecialchars(strip_tags($snippet), ENT_QUOTES | ENT_SUBSTITUTE);

        return str_replace([self::HIGHLIGHT_START, self::HIGHLIGHT_END], ['<mark>', '</mark>'], $text);
    }

    public function getFacets(): array
    {
        if (!$this->response instanceof SearchResultsHydrated) {
            return [];
        }

        return $this->response->getFacetCounts();
    }

    /**
     * Facet counts in display order, flagged with the values currently selected.
     * "label" is a translation key when "translate" is true.
     *
     * @return list<array{field: string, label: string, counts: list<array{value: string, label: string, translate: bool, count: int, active: bool, indent?: int}>}>
     */
    public function getFacetGroups(SearchCriteria $criteria, ?int $userId = null): array
    {
        /** @var array<string, array<array-key, int>> $byField */
        $byField = [];
        foreach ($this->getFacets() as $facet) {
            if (!is_array($facet) || !is_string($facet['field_name'] ?? null) || !is_array($facet['counts'] ?? null)) {
                continue;
            }
            foreach ($facet['counts'] as $count) {
                if (is_array($count) && is_scalar($count['value'] ?? null) && (string) $count['value'] !== '') {
                    $byField[$facet['field_name']][(string) $count['value']] = is_int($count['count'] ?? null) ? $count['count'] : 0;
                }
            }
        }

        $groups = [];
        $this->addLibraryGroup($groups, $criteria, $byField['library_id'] ?? []);
        foreach (array_keys(SearchCriteria::FACETS) as $field) {
            if ($field === 'tags') {
                $this->addTagGroups($groups, $criteria, $byField['tag_paths'] ?? $byField['tags'] ?? []);
                continue;
            }
            $counts = $byField[$field] ?? [];
            // Selected values are always shown, even when the current results don't contain them
            foreach (array_reverse($criteria->filters[$field] ?? []) as $value) {
                if (!isset($counts[$value])) {
                    $counts = [$value => 0] + $counts;
                }
            }
            $this->addGroup($groups, $criteria, $field, $counts);
        }

        $found = $this->response instanceof SearchResultsHydrated ? $this->response->getFound() : 0;
        if ($userId !== null) {
            $read = $byField['read'][(string) $userId] ?? 0;
            $this->addGroup($groups, $criteria, 'status', [
                'unread' => $found - $read,
                'read' => $read,
                'favorite' => $byField['favorite'][(string) $userId] ?? 0,
            ]);
        }
        $this->addGroup($groups, $criteria, 'attention', [
            'not_verified' => $byField['verified']['false'] ?? 0,
            'missing_tags' => $byField['tags_empty']['true'] ?? 0,
            'tags_parent' => $byField['tag_marks']['parent'] ?? 0,
            'tags_missing' => $byField['tag_marks']['missing'] ?? 0,
            'tags_several' => $byField['tag_marks']['several'] ?? 0,
            'tags_unsorted' => $byField['tag_marks']['unsorted'] ?? 0,
            'missing_summary' => $byField['summary_empty']['true'] ?? 0,
        ]);

        return $groups;
    }

    /**
     * The libraries by name, when the reader has several. Once one is chosen, the others stay listed, to change or add one.
     *
     * @param list<array{field: string, label: string, counts: list<array{value: string, label: string, translate: bool, count: int, active: bool, indent?: int}>}> $groups
     * @param array<int|string, int> $counts by id
     */
    private function addLibraryGroup(array &$groups, SearchCriteria $criteria, array $counts): void
    {
        $user = $this->security->getUser();
        $libraries = $this->libraries->visibleTo($user instanceof User ? $user : null);
        $filtered = isset($criteria->filters['library']);
        if (count($libraries) < 2 && !$filtered) {
            return;
        }
        $rows = [];
        foreach ($libraries as $library) {
            $value = (string) $library->getId();
            $count = $counts[$value] ?? 0;
            if ($count > 0 || $filtered) {
                $rows[] = ['value' => $value, 'label' => $library->getName(), 'translate' => false, 'count' => $count, 'active' => $criteria->hasFilter('library', $value)];
            }
        }
        if ($rows !== []) {
            $groups[] = ['field' => 'library', 'label' => SearchCriteria::fieldLabelKey('library'), 'counts' => $rows];
        }
    }

    /**
     * Tags as one group per kind (then the tags without kind), each a tree: sub-tags under their parent.
     *
     * @param list<array{field: string, label: string, counts: list<array{value: string, label: string, translate: bool, count: int, active: bool, indent?: int}>}> $groups
     * @param array<int|string, int> $counts numeric tags become int keys
     */
    private function addTagGroups(array &$groups, SearchCriteria $criteria, array $counts): void
    {
        /** @var array<int|string, array{name: string, count: int}> $byKey numeric tags become int keys */
        $byKey = [];
        foreach ($counts as $tag => $count) {
            $byKey[Tag::key((string) $tag)] = ['name' => (string) $tag, 'count' => $count];
        }
        // Selected tags are always shown, even when the current results don't contain them
        foreach ($criteria->filters['tags'] ?? [] as $tag) {
            $byKey[Tag::key($tag)] ??= ['name' => $tag, 'count' => 0];
        }
        $byGroup = [];
        foreach ($byKey as $key => $entry) {
            $byGroup[$this->tagCatalog->filterGroup($entry['name'])][(string) $key] = $entry;
        }
        $labels = [];
        foreach ($this->tagCatalog->kinds() as $id => $kind) {
            $labels['k'.$id] = $kind['name'];
        }
        $labels['other'] = SearchCriteria::fieldLabelKey('tags');
        foreach ($labels as $group => $label) {
            $entries = $byGroup[$group] ?? [];
            if ($entries === []) {
                continue;
            }
            $rows = [];
            $add = function (array $keys, int $depth) use (&$add, &$rows, $entries, $criteria): void {
                usort($keys, static fn (string $a, string $b): int => [$entries[$b]['count'], $a] <=> [$entries[$a]['count'], $b]);
                foreach ($keys as $key) {
                    $name = $entries[$key]['name'];
                    $rows[] = ['value' => $name, 'label' => $name, 'translate' => false, 'count' => $entries[$key]['count'], 'active' => $criteria->hasFilter('tags', $name), 'indent' => $depth];
                    $children = array_values(array_filter(array_map(Tag::key(...), $this->tagCatalog->children($name)), static fn (string $child): bool => isset($entries[$child])));
                    if ($depth < 6) {
                        $add($children, $depth + 1);
                    }
                }
            };
            // Roots: tags whose parent is not listed
            $add(array_values(array_filter(array_map(strval(...), array_keys($entries)), function (string $key) use ($entries): bool {
                $parent = $this->tagCatalog->get($entries[$key]['name'])['parent'] ?? null;

                return $parent === null || !isset($entries[$parent]);
            })), 0);
            $groups[] = ['field' => 'tags', 'label' => $label, 'counts' => $rows];
        }
    }

    /**
     * @param list<array{field: string, label: string, counts: list<array{value: string, label: string, translate: bool, count: int, active: bool, indent?: int}>}> $groups
     * @param array<int|string, int> $counts numeric values become int keys
     */
    private function addGroup(array &$groups, SearchCriteria $criteria, string $field, array $counts): void
    {
        $result = [];
        foreach ($counts as $value => $count) {
            $value = (string) $value;
            $active = $criteria->hasFilter($field, $value);
            // Flags without any matching book are only useful when selected
            if ($count === 0 && !$active && isset(SearchCriteria::FLAGS[$field])) {
                continue;
            }
            $labelKey = SearchCriteria::valueLabelKey($field, $value);
            $result[] = ['value' => $value, 'label' => $labelKey ?? $value, 'translate' => $labelKey !== null, 'count' => $count, 'active' => $active];
        }
        if ($result !== []) {
            $groups[] = ['field' => $field, 'label' => SearchCriteria::fieldLabelKey($field), 'counts' => $result];
        }
    }

    public function getPagination(): array
    {
        if (!$this->response instanceof SearchResultsHydrated) {
            return [
                'page' => 1,
                'total' => 0,
                'lastPage' => 1,
                'nextPage' => null,
                'previousPage' => null,
            ];
        }

        $perPage = $this->response->getPerPage() ?? 1;
        $totalPages = $this->response->getTotalPage();

        return [
            'page' => $this->response->getPage(),
            'pages' => $this->response->getTotalPage(),
            'perPage' => $perPage,
            'total' => $this->response->getFound(),
            'lastPage' => $totalPages,
            'nextPage' => $this->response->getPage() < $totalPages ? ($this->response->getPage() ?? 1) + 1 : null,
            'previousPage' => $this->response->getPage() > 1 ? $this->response->getPage() - 1 : null,
        ];
    }
}
