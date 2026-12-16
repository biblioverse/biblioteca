<?php

declare(strict_types=1);

namespace App\Tests\Service\Search;

use App\Service\Search\SearchCriteria;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class SearchCriteriaTest extends TestCase
{
    public function testFiltersAreSanitized(): void
    {
        $criteria = new SearchCriteria(' dune ', [
            'authors' => ['Frank Herbert', 'Frank Herbert', '', ['nested']],
            'tags' => 'Sci`Fi',
            'title' => ['not a facet'],
        ], 'title:asc');

        self::assertSame('dune', $criteria->query);
        self::assertSame(['authors' => ['Frank Herbert'], 'tags' => ['SciFi']], $criteria->filters);
        self::assertSame('', $criteria->sort);
    }

    public function testFilterBy(): void
    {
        $criteria = new SearchCriteria('', ['tags' => ['A', 'B'], 'authors' => ['X']]);

        // Facet order is fixed, values of a facet are OR-ed
        self::assertSame('authors:=[`X`] && tag_paths:=[`A`,`B`]', $criteria->toFilterBy());
        self::assertSame('', (new SearchCriteria())->toFilterBy());
    }

    public function testToggle(): void
    {
        $criteria = (new SearchCriteria('q'))->withToggledFilter('tags', 'A')->withToggledFilter('tags', 'B');
        self::assertSame(['tags' => ['A', 'B']], $criteria->filters);
        self::assertSame('q', $criteria->query);

        $criteria = $criteria->withToggledFilter('tags', 'A')->withToggledFilter('tags', 'B');
        self::assertSame([], $criteria->filters);
        self::assertFalse($criteria->hasFilters());
    }

    public function testUrlParametersRoundTrip(): void
    {
        $criteria = new SearchCriteria('dune', ['serie' => ['Dune']], 'updated:desc');
        $params = $criteria->toUrlParameters();
        self::assertSame(['query' => 'dune', 'filters' => ['serie' => ['Dune']], 'sort' => 'updated:desc'], $params);

        $fromRequest = SearchCriteria::fromRequest(Request::create('/all', Request::METHOD_GET, $params));
        self::assertEquals($criteria, $fromRequest);
        self::assertSame([], (new SearchCriteria())->toUrlParameters());
    }

    public function testLegacyFilterQueries(): void
    {
        self::assertSame(['authors' => ['Homer']], SearchCriteria::filtersFromFilterQuery('authors:=`Homer` '));
        self::assertSame(['serie' => ['Dune'], 'tags' => ['A', 'B']], SearchCriteria::filtersFromFilterQuery('tags:=`A` tags:=`B` && serie:=`Dune`'));
        self::assertSame(['tags' => ['A', 'B']], SearchCriteria::filtersFromFilterQuery('tags:=[`A`, `B`]'));
        self::assertSame([], SearchCriteria::filtersFromFilterQuery(''));

        // Anything the UI can't represent
        self::assertNull(SearchCriteria::filtersFromFilterQuery('verified:true'));
        self::assertNull(SearchCriteria::filtersFromFilterQuery('authors:=`Homer` || tags:=`A`'));
        self::assertNull(SearchCriteria::filtersFromFilterQuery('title:=`X`'));
    }

    public function testFlags(): void
    {
        $criteria = new SearchCriteria('', [
            'status' => ['unread', 'favorite', 'bogus'],
            'attention' => ['missing_tags', 'missing_summary'],
        ]);
        self::assertSame(['status' => ['unread', 'favorite'], 'attention' => ['missing_tags', 'missing_summary']], $criteria->filters);

        self::assertSame('read:!=[7] && favorite:=[7] && (tags_empty:true || summary_empty:true)', $criteria->toFilterBy(7));
        // Without a user, the reading status can't be filtered
        self::assertSame('(tags_empty:true || summary_empty:true)', $criteria->toFilterBy());

        // "Read" replaces "Unread"
        self::assertSame(['favorite', 'read'], $criteria->withToggledFilter('status', 'read')->filters['status']);
    }

    public function testPublisherAndFormatAreFiltersButNotFacets(): void
    {
        self::assertArrayNotHasKey('publisher', SearchCriteria::FACETS);
        self::assertArrayNotHasKey('extension', SearchCriteria::FACETS);
        self::assertSame('extension:=[`epub`]', (new SearchCriteria('', ['extension' => ['epub']]))->toFilterBy());
        $criteria = new SearchCriteria('', ['publisher' => ['Penguin']]);
        self::assertSame(['publisher' => ['Penguin']], $criteria->filters);
        self::assertSame('publisher:=[`Penguin`]', $criteria->toFilterBy());
        self::assertSame('search.facet.publisher', SearchCriteria::fieldLabelKey('publisher'));
    }

    public function testFlagLabels(): void
    {
        self::assertSame('search.flag.unread', SearchCriteria::valueLabelKey('status', 'unread'));
        self::assertSame('enum.agecategories.adult', SearchCriteria::valueLabelKey('age', 'enum.agecategories.adult'));
        self::assertNull(SearchCriteria::valueLabelKey('authors', 'Homer'));
        self::assertSame('search.facet.attention', SearchCriteria::fieldLabelKey('attention'));
    }

    public function testLegacyFlagFilters(): void
    {
        self::assertSame(
            ['attention' => ['missing_tags', 'missing_summary']],
            SearchCriteria::filtersFromFilterQuery('tags_empty:true || summary_empty:true'),
        );
        self::assertSame(
            ['authors' => ['Homer'], 'status' => ['unread', 'favorite'], 'attention' => ['not_verified']],
            SearchCriteria::filtersFromFilterQuery('authors:=[`Homer`] && read:!=[7] && favorite:=[7] && verified:false', 7),
        );

        // Round trip
        $criteria = new SearchCriteria('', ['tags' => ['A'], 'status' => ['read'], 'attention' => ['not_verified', 'missing_tags']]);
        self::assertSame($criteria->filters, SearchCriteria::filtersFromFilterQuery($criteria->toFilterBy(7), 7));

        // Another user's reading status
        self::assertNull(SearchCriteria::filtersFromFilterQuery('read:=[8]', 7));
        self::assertNull(SearchCriteria::filtersFromFilterQuery('favorite:!=[7]', 7));
    }
}
