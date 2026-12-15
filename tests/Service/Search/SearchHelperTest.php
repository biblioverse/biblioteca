<?php

namespace App\Tests\Service\Search;

use App\Entity\Book;
use App\Metadata\Thema\ThemaScheme;
use App\Service\Search\SearchCriteria;
use App\Service\Search\SearchHelper;
use Biblioverse\TypesenseBundle\Exception\SearchException;
use Biblioverse\TypesenseBundle\Mapper\Fields\FieldMappingInterface;
use Biblioverse\TypesenseBundle\Mapper\Mapping\MappingInterface;
use Biblioverse\TypesenseBundle\Mapper\MappingGeneratorInterface;
use Biblioverse\TypesenseBundle\Query\SearchQuery;
use Biblioverse\TypesenseBundle\Search\Results\SearchResultsHydrated;
use Biblioverse\TypesenseBundle\Search\SearchCollectionInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\IdentityTranslator;

class SearchHelperTest extends KernelTestCase
{
    private function getHelper(): SearchHelper
    {
        $helper = static::getContainer()->get(SearchHelper::class);
        self::assertInstanceOf(SearchHelper::class, $helper);

        return $helper;
    }

    public function testIsTextQuery(): void
    {
        self::assertFalse(SearchHelper::isTextQuery(''));
        self::assertFalse(SearchHelper::isTextQuery(' * '));
        self::assertTrue(SearchHelper::isTextQuery('homer'));
    }

    public function testSnippetIsEscapedAndHighlighted(): void
    {
        $html = SearchHelper::snippetToHtml("<b>bold</b> <script>x</script> & \u{E000}dragon\u{E001} \"q\"");

        self::assertSame('bold x &amp; <mark>dragon</mark> &quot;q&quot;', $html);
    }

    public function testTextQueryIsSortedByRelevanceByDefault(): void
    {
        $helper = $this->getHelper()->prepareQuery('jane');
        self::assertSame(SearchHelper::SORT_RELEVANCE, $helper->query?->toArray()['sort_by'] ?? null);

        // "Jane Eyre" matches on the title, "Pride and Prejudice" only on its author (Jane Austen)
        $titles = array_values(array_map(fn (Book $book) => $book->getTitle(), $helper->execute()->getBooks()));
        self::assertSame('Jane Eyre', $titles[0] ?? null);
        self::assertContains('Pride and Prejudice', $titles);
    }

    public function testExplicitOrderIsKept(): void
    {
        $helper = $this->getHelper()->prepareQuery('jane', sortBy: 'updated:asc');
        self::assertSame('updated:asc', $helper->query?->toArray()['sort_by'] ?? null);

        $helper = $this->getHelper()->prepareQuery('*');
        self::assertArrayNotHasKey('sort_by', $helper->query?->toArray() ?? []);
    }

    public function testCriteriaBuildFilterAndHiddenExclusion(): void
    {
        $helper = $this->getHelper()->prepareCriteria(new SearchCriteria('', ['authors' => ['Homer', 'Bram Stoker']]), 10, 1, 42);
        $query = $helper->query?->toArray() ?? [];

        self::assertSame('*', $query['q'] ?? null);
        self::assertSame('authors:=[`Homer`,`Bram Stoker`] && hidden:!=[42]', $query['filter_by'] ?? null);
        self::assertCount(2, $helper->execute()->getBooks());
    }

    public function testFacetGroupsKeepSelectedValues(): void
    {
        $criteria = new SearchCriteria('', ['authors' => ['Homer'], 'serie' => ['Not a series']]);
        $groups = $this->getHelper()->prepareCriteria($criteria, 10)->execute()->getFacetGroups($criteria);

        $byField = array_column($groups, null, 'field');
        // No book matches both filters, yet both selected values are still listed (so they can be removed)
        self::assertSame(['value' => 'Homer', 'label' => 'Homer', 'translate' => false, 'count' => 0, 'active' => true], $byField['authors']['counts'][0] ?? null);
        self::assertSame(['value' => 'Not a series', 'label' => 'Not a series', 'translate' => false, 'count' => 0, 'active' => true], $byField['serie']['counts'][0] ?? null);
    }

    public function testTagsAreFilteredOnWithoutAFacet(): void
    {
        $criteria = new SearchCriteria('', ['tags' => ['Not a tag']]);
        $helper = $this->getHelper()->prepareCriteria($criteria, 10);
        self::assertSame('tags:=[`Not a tag`]', $helper->query?->toArray()['filter_by'] ?? null);
        self::assertArrayNotHasKey('tags', array_column($helper->execute()->getFacetGroups($criteria), null, 'field'));
    }

    public function testHighlightsAreKeyedByBookId(): void
    {
        $helper = $this->getHelper()->prepareQuery('homer')->execute();
        $books = $helper->getBooks();
        self::assertCount(1, $books);
        $book = reset($books);
        self::assertInstanceOf(Book::class, $book);

        $highlights = $helper->getHighlights();
        self::assertArrayHasKey((int) $book->getId(), $highlights);
        self::assertStringContainsString('<mark>Homer</mark>', $highlights[(int) $book->getId()]['authors'] ?? '');
    }

    public function testHybridSearchFallsBackToKeywordWhenEmbeddingFails(): void
    {
        $embeddingField = self::createStub(FieldMappingInterface::class);
        $embeddingField->method('getName')->willReturn('embedding');
        $mapping = self::createStub(MappingInterface::class);
        $mapping->method('getFields')->willReturn([$embeddingField]);
        $mappingGenerator = self::createStub(MappingGeneratorInterface::class);
        $mappingGenerator->method('getMapping')->willReturn($mapping);

        $queries = [];
        $collection = self::createStub(SearchCollectionInterface::class);
        $collection->method('search')->willReturnCallback(function (SearchQuery $query) use (&$queries) {
            $queries[] = $query->toArray();
            if (isset($query->toArray()['vector_query'])) {
                throw new SearchException('Embedding model unreachable');
            }

            /** @var SearchResultsHydrated<Book> $results */
            $results = SearchResultsHydrated::fromPayload(['found' => 0, 'hits' => []]);

            return $results;
        });

        $helper = new SearchHelper($collection, $mappingGenerator, 0.6, new NullLogger(), new ThemaScheme(self::createStub(EntityManagerInterface::class)), new IdentityTranslator());
        $helper->prepareQuery('dragons')->execute();

        self::assertCount(2, $queries);
        self::assertSame('title,display_title,authors,serie,tags,summary,embedding', $queries[0]['query_by']);
        self::assertSame('title,display_title,authors,serie,tags,summary', $queries[1]['query_by']);
        self::assertArrayNotHasKey('vector_query', $queries[1]);
        self::assertSame([], $helper->getBooks());

        // Next searches try hybrid again
        $helper->prepareQuery('dragons');
        self::assertArrayHasKey('vector_query', $helper->query?->toArray() ?? []);
    }

    public function testOutdatedIndexFallsBackWithoutFlagFacets(): void
    {
        $mappingGenerator = self::createStub(MappingGeneratorInterface::class);
        $mapping = self::createStub(MappingInterface::class);
        $mapping->method('getFields')->willReturn([]);
        $mappingGenerator->method('getMapping')->willReturn($mapping);

        $queries = [];
        $collection = self::createStub(SearchCollectionInterface::class);
        $collection->method('search')->willReturnCallback(function (SearchQuery $query) use (&$queries) {
            $queries[] = $query->toArray();
            $facetBy = $query->toArray()['facet_by'] ?? '';
            if (is_string($facetBy) && str_contains($facetBy, 'read')) {
                throw new SearchException('Could not find a facet field named `read` in the schema.');
            }

            /** @var SearchResultsHydrated<Book> $results */
            $results = SearchResultsHydrated::fromPayload(['found' => 0, 'hits' => []]);

            return $results;
        });

        $helper = new SearchHelper($collection, $mappingGenerator, 0.6, new NullLogger(), new ThemaScheme(self::createStub(EntityManagerInterface::class)), new IdentityTranslator());
        $helper->prepareQuery('dune')->execute();

        self::assertCount(2, $queries);
        self::assertSame('authors,serie,age,extension,publisher', $queries[1]['facet_by'], 'Without the facets an old index lacks');

        // Not sticky: the next search asks for them again (the index may have been rebuilt)
        $helper->prepareQuery('dune');
        $facetBy = $helper->query?->toArray()['facet_by'] ?? null;
        self::assertIsString($facetBy);
        self::assertStringContainsString('read', $facetBy);
    }
}
