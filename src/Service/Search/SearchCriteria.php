<?php

namespace App\Service\Search;

use Symfony\Component\HttpFoundation\Request;

/**
 * A search as the user builds it in the UI: free text, facet values and an order.
 * The Typesense filter is always generated from it, never typed by the user.
 */
final readonly class SearchCriteria
{
    /**
     * Facet fields the UI can filter on, with their translation key.
     */
    public const array FACETS = [
        'authors' => 'book.authors',
        'serie' => 'book.serie',
        'tags' => 'book.tags',
    ];

    /**
     * Fields that can be filtered on (links from a book, the publishers page, saved shelves) without being shown as a facet
     * (the library is one when there are several, see SearchHelper::getFacetGroups()).
     */
    public const array FILTERS = [
        'extension' => 'search.facet.extension',
        'publisher' => 'search.facet.publisher',
        'library' => 'search.facet.library',
    ];

    /**
     * Index field of a facet, when not the same: tags are filtered with their parents, so that a parent tag finds its sub-tags.
     */
    public const array INDEX_FIELDS = ['tags' => 'tag_paths', 'library' => 'library_id'];

    /**
     * Filters that aren't plain facet values: per-user reading status and metadata quality.
     * Each value maps to its translation key.
     */
    public const array FLAGS = [
        'status' => [
            'label' => 'search.facet.status',
            'values' => [
                'unread' => 'search.flag.unread',
                'read' => 'search.flag.read',
                'favorite' => 'search.flag.favorite',
            ],
        ],
        'attention' => [
            'label' => 'search.facet.attention',
            'values' => [
                'not_verified' => 'search.flag.not-verified',
                'missing_tags' => 'search.flag.missing-tags',
                'tags_parent' => 'search.flag.tags-parent',
                'tags_missing' => 'search.flag.tags-missing',
                'tags_several' => 'search.flag.tags-several',
                'tags_unsorted' => 'search.flag.tags-unsorted',
                'missing_summary' => 'search.flag.missing-summary',
            ],
        ],
    ];

    /**
     * Typesense clause of each "needs attention" value.
     */
    private const array ATTENTION_CLAUSES = [
        'not_verified' => 'verified:false',
        'missing_tags' => 'tags_empty:true',
        'tags_parent' => 'tag_marks:=[`parent`]',
        'tags_missing' => 'tag_marks:=[`missing`]',
        'tags_several' => 'tag_marks:=[`several`]',
        'tags_unsorted' => 'tag_marks:=[`unsorted`]',
        'missing_summary' => 'summary_empty:true',
    ];

    /**
     * Allowed orders. Empty means "best match" for text searches and the index default otherwise.
     */
    public const array SORTS = [
        '' => 'search.order.relevance',
        'updated:desc' => 'search.order.updated-desc',
        'updated:asc' => 'search.order.updated-asc',
        'serieIndex:asc' => 'search.order.serie-index-asc',
        'serieIndex:desc' => 'search.order.serie-index-desc',
    ];

    /**
     * @var array<string, list<string>>
     */
    public array $filters;

    public string $query;

    public string $sort;

    /**
     * @param array<mixed> $filters
     */
    public function __construct(string $query = '', array $filters = [], string $sort = '')
    {
        $this->query = trim($query);
        $this->filters = $this->sanitizeFilters($filters);
        $this->sort = array_key_exists($sort, self::SORTS) ? $sort : '';
    }

    public static function fromRequest(Request $request): self
    {
        return new self(
            $request->query->getString('query'),
            $request->query->all('filters'),
            $request->query->getString('sort'),
        );
    }

    /**
     * Keep only known facets with non-empty, unique string values.
     *
     * @param array<mixed> $filters
     *
     * @return array<string, list<string>>
     */
    private function sanitizeFilters(array $filters): array
    {
        $result = [];
        foreach ([...array_keys(self::FACETS), ...array_keys(self::FILTERS), ...array_keys(self::FLAGS)] as $field) {
            $values = $filters[$field] ?? [];
            if (!is_array($values)) {
                $values = [$values];
            }
            $clean = [];
            foreach ($values as $value) {
                if (!is_scalar($value)) {
                    continue;
                }
                // Backticks delimit values in Typesense filters and cannot be escaped
                $value = trim(str_replace('`', '', (string) $value));
                if (isset(self::FLAGS[$field]) && !isset(self::FLAGS[$field]['values'][$value])) {
                    continue;
                }
                if ($value !== '' && !in_array($value, $clean, true)) {
                    $clean[] = $value;
                }
            }
            if ($clean !== []) {
                $result[$field] = $clean;
            }
        }

        return $result;
    }

    public function hasFilters(): bool
    {
        return $this->filters !== [];
    }

    public function isEmpty(): bool
    {
        return $this->query === '' && !$this->hasFilters();
    }

    public function hasFilter(string $field, string $value): bool
    {
        return in_array($value, $this->filters[$field] ?? [], true);
    }

    public function withToggledFilter(string $field, string $value): self
    {
        $filters = $this->filters;
        if ($this->hasFilter($field, $value)) {
            $filters[$field] = array_values(array_filter($filters[$field], static fn (string $v) => $v !== $value));
        } else {
            // "Read" and "Unread" exclude each other
            $exclusive = ['read' => 'unread', 'unread' => 'read'];
            if ($field === 'status' && isset($exclusive[$value])) {
                $filters[$field] = array_values(array_filter($filters[$field] ?? [], static fn (string $v) => $v !== $exclusive[$value]));
            }
            $filters[$field][] = $value;
        }

        return new self($this->query, $filters, $this->sort);
    }

    /**
     * Translation key of a filter value, or null when the value is shown as is.
     */
    public static function valueLabelKey(string $field, string $value): ?string
    {
        return self::FLAGS[$field]['values'][$value] ?? null;
    }

    public static function fieldLabelKey(string $field): string
    {
        return self::FACETS[$field] ?? self::FILTERS[$field] ?? self::FLAGS[$field]['label'] ?? $field;
    }

    /**
     * Values of one facet are OR-ed, facets are AND-ed. Reading-status values are AND-ed.
     *
     * @param ?int $userId owner of the reading status; status filters are ignored without it
     * @param ?\Closure(string): string $tagGroup group of a tag (its kind): tags of different groups are AND-ed
     */
    public function toFilterBy(?int $userId = null, ?\Closure $tagGroup = null): string
    {
        $clauses = [];
        foreach ($this->filters as $field => $values) {
            if ($field === 'status') {
                if ($userId === null) {
                    continue;
                }
                foreach ($values as $value) {
                    $clauses[] = match ($value) {
                        'read' => sprintf('read:=[%d]', $userId),
                        'unread' => sprintf('read:!=[%d]', $userId),
                        default => sprintf('favorite:=[%d]', $userId),
                    };
                }
                continue;
            }
            if ($field === 'attention') {
                $attention = array_map(static fn (string $v) => self::ATTENTION_CLAUSES[$v], $values);
                $clauses[] = count($attention) > 1 ? '('.implode(' || ', $attention).')' : $attention[0];
                continue;
            }
            $groups = $field === 'tags' && $tagGroup instanceof \Closure ? array_values(array_reduce($values, static function (array $carry, string $v) use ($tagGroup): array {
                $carry[$tagGroup($v)][] = $v;

                return $carry;
            }, [])) : [$values];
            foreach ($groups as $group) {
                $clauses[] = sprintf('%s:=[%s]', self::INDEX_FIELDS[$field] ?? $field, implode(',', array_map(static fn (string $v) => '`'.$v.'`', $group)));
            }
        }

        return implode(' && ', $clauses);
    }

    /**
     * Query-string parameters for the results page.
     *
     * @return array{query?: string, filters?: array<string, list<string>>, sort?: string}
     */
    public function toUrlParameters(): array
    {
        return array_filter([
            'query' => $this->query,
            'filters' => $this->filters,
            'sort' => $this->sort,
        ], static fn ($value) => $value !== '' && $value !== []);
    }

    /**
     * Convert a filter generated by this class or by older versions (e.g. "authors:=`Homer` && tags:=[`a`,`b`]") into UI filters.
     * Returns null when the filter uses anything else, as it can't be represented in the UI.
     *
     * @param ?int $userId the user the reading-status clauses must belong to
     *
     * @return array<string, list<string>>|null
     */
    public static function filtersFromFilterQuery(string $filterQuery, ?int $userId = null): ?array
    {
        $filters = [];

        // Facet values
        $fields = implode('|', [...array_keys(self::FACETS), ...array_keys(self::FILTERS), ...self::INDEX_FIELDS]);
        $value = '`[^`]*`';
        $facetClause = sprintf('(%s):=\s*(%s|\[\s*%s(?:\s*,\s*%s)*\s*\])', $fields, $value, $value, $value);
        $rest = preg_replace_callback('/'.$facetClause.'/', static function (array $match) use (&$filters): string {
            preg_match_all('/`([^`]*)`/', $match[2], $values);
            $indexed = array_search($match[1], self::INDEX_FIELDS, true);
            $field = is_string($indexed) ? $indexed : $match[1];
            foreach ($values[1] as $v) {
                $filters[$field][] = $v;
            }

            return '';
        }, $filterQuery) ?? '';

        // "Needs attention": one or several OR-ed clauses, possibly in parentheses
        $attention = implode('|', array_map(preg_quote(...), self::ATTENTION_CLAUSES));
        $rest = preg_replace_callback(sprintf('/\(?\s*(?:%1$s)(?:\s*\|\|\s*(?:%1$s))*\s*\)?/', $attention), static function (array $match) use (&$filters): string {
            foreach (self::ATTENTION_CLAUSES as $flag => $clause) {
                if (str_contains($match[0], $clause)) {
                    $filters['attention'][] = $flag;
                }
            }

            return '';
        }, $rest) ?? '';

        // Reading status of the given user
        $rest = preg_replace_callback('/\b(read|favorite):(!?=)\[(\d+)\]/', static function (array $match) use (&$filters, $userId): string {
            // Other users' status and "not favorite" can't be shown in the UI
            if ((int) $match[3] !== $userId || ($match[1] === 'favorite' && $match[2] === '!=')) {
                return $match[0];
            }
            $filters['status'][] = match (true) {
                $match[1] === 'favorite' => 'favorite',
                $match[2] === '!=' => 'unread',
                default => 'read',
            };

            return '';
        }, $rest) ?? '';

        // Only "&&" and whitespace may remain between the clauses
        if (trim(str_replace('&&', '', $rest)) !== '') {
            return null;
        }

        return (new self('', $filters))->filters;
    }
}
