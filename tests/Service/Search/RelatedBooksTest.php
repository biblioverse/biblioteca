<?php

declare(strict_types=1);

namespace App\Tests\Service\Search;

use App\Entity\Book;
use App\Service\Search\RelatedBooks;
use Biblioverse\TypesenseBundle\Exception\SearchException;
use Biblioverse\TypesenseBundle\Mapper\Mapping\Mapping;
use Biblioverse\TypesenseBundle\Mapper\MappingGeneratorInterface;
use Biblioverse\TypesenseBundle\Query\SearchQuery;
use Biblioverse\TypesenseBundle\Search\Results\SearchResults;
use Biblioverse\TypesenseBundle\Search\Results\SearchResultsHydrated;
use Biblioverse\TypesenseBundle\Search\SearchCollectionInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class RelatedBooksTest extends TestCase
{
    public function testSearchesTheOtherBooksOfTheAuthorsOutsideTheSerie(): void
    {
        $other = $this->book(7, ['Frank Herbert']);

        $searchBooks = $this->createMock(SearchCollectionInterface::class);
        $searchBooks->expects($this->once())->method('multiSearch')
            ->with(self::callback(function (array $queries): bool {
                self::assertSame(['authors:=[`Frank Herbert`] && id:!=`42` && serie:!=`Dune`'], $this->filters($queries));

                return true;
            }))
            ->willReturn([$this->hydrated([$other])]);

        $related = $this->relatedBooks($searchBooks, withEmbedding: false)->find($this->book(42, ['Frank Herbert'], 'Dune'));

        self::assertSame(['similar' => [], 'byAuthors' => [$other]], $related);
    }

    public function testSearchesEachAuthorOnce(): void
    {
        $searchBooks = $this->createMock(SearchCollectionInterface::class);
        $searchBooks->expects($this->once())->method('multiSearch')
            ->with(self::callback(function (array $queries): bool {
                self::assertSame(['authors:=[`Frank Herbert`] && id:!=`42`'], $this->filters($queries));

                return true;
            }))
            ->willReturn([$this->hydrated([])]);

        $this->relatedBooks($searchBooks, withEmbedding: false)->find($this->book(42, ['Frank Herbert', 'Frank Herbert', '']));
    }

    public function testAlsoSearchesSimilarBooksWhenEmbeddingsAreEnabled(): void
    {
        $similar = $this->book(3, ['Isaac Asimov']);
        $other = $this->book(7, ['Frank Herbert']);

        $searchBooks = $this->createMock(SearchCollectionInterface::class);
        $searchBooks->expects($this->once())->method('multiSearch')
            ->with(self::callback(function (array $queries): bool {
                self::assertSame(['authors:=[`Frank Herbert`] && id:!=`42`', null], $this->filters($queries));
                self::assertInstanceOf(SearchQuery::class, $queries[1]);
                $similarQuery = $queries[1]->toArray();
                self::assertSame('embedding:([], id: 42)', $similarQuery['vector_query'] ?? null);
                self::assertSame('embedding', $similarQuery['exclude_fields'] ?? null);
                self::assertSame(12, $similarQuery['per_page'] ?? null);

                return true;
            }))
            ->willReturn([$this->hydrated([$other]), $this->hydrated([$similar])]);

        $related = $this->relatedBooks($searchBooks, withEmbedding: true)->find($this->book(42, ['Frank Herbert']));

        self::assertSame(['similar' => [$similar], 'byAuthors' => [$other]], $related);
    }

    public function testExcludesTheSerieFromBothSearches(): void
    {
        $searchBooks = $this->createMock(SearchCollectionInterface::class);
        $searchBooks->expects($this->once())->method('multiSearch')
            ->with(self::callback(function (array $queries): bool {
                self::assertSame(['authors:=[`Frank Herbert`] && id:!=`42` && serie:!=`Dune`', 'serie:!=`Dune`'], $this->filters($queries));

                return true;
            }))
            ->willReturn([$this->hydrated([]), $this->hydrated([])]);

        $this->relatedBooks($searchBooks, withEmbedding: true)->find($this->book(42, ['Frank Herbert'], 'Dune'));
    }

    public function testDoesNotSearchWithoutAuthorsNorEmbeddings(): void
    {
        $searchBooks = $this->createMock(SearchCollectionInterface::class);
        $searchBooks->expects($this->never())->method('multiSearch');

        $related = $this->relatedBooks($searchBooks, withEmbedding: false)->find($this->book(42, []));

        self::assertSame(['similar' => [], 'byAuthors' => []], $related);
    }

    public function testFallsBackToTheAuthorsWhenTheSimilarSearchFails(): void
    {
        $other = $this->book(7, ['Frank Herbert']);

        $searchBooks = $this->createMock(SearchCollectionInterface::class);
        $searchBooks->expects($this->exactly(2))->method('multiSearch')
            ->willReturnCallback(fn (array $queries): array => match (count($queries)) {
                2 => throw new SearchException('Multi-search sub-result error at 1: Document referenced in vector query does not contain a valid vector field.', 400),
                default => [$this->hydrated([$other])],
            });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $related = $this->relatedBooks($searchBooks, withEmbedding: true, logger: $logger)->find($this->book(42, ['Frank Herbert']));

        self::assertSame(['similar' => [], 'byAuthors' => [$other]], $related);
    }

    public function testReturnsNothingWhenTheSearchFails(): void
    {
        $searchBooks = self::createStub(SearchCollectionInterface::class);
        $searchBooks->method('multiSearch')->willThrowException(new SearchException('Typesense is down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->atLeastOnce())->method('warning');

        $related = $this->relatedBooks($searchBooks, withEmbedding: true, logger: $logger)->find($this->book(42, ['Frank Herbert']));

        self::assertSame(['similar' => [], 'byAuthors' => []], $related);
    }

    /**
     * @param SearchCollectionInterface<Book> $searchBooks
     */
    private function relatedBooks(SearchCollectionInterface $searchBooks, bool $withEmbedding, ?LoggerInterface $logger = null): RelatedBooks
    {
        $mapping = new Mapping();
        $mapping->add(name: 'title', type: 'string');
        if ($withEmbedding) {
            $mapping->add(name: 'embedding', type: 'float[]');
        }
        $mappingGenerator = self::createStub(MappingGeneratorInterface::class);
        $mappingGenerator->method('getMapping')->willReturn($mapping);

        return new RelatedBooks($searchBooks, $mappingGenerator, $logger ?? new NullLogger());
    }

    /**
     * @param array<mixed> $queries
     *
     * @return list<?string>
     */
    private function filters(array $queries): array
    {
        return array_values(array_map(static fn (mixed $query): ?string => $query instanceof SearchQuery ? $query->getFilterBy() : 'not a SearchQuery', $queries));
    }

    /**
     * @param list<string> $authors Stored as is, like the authors already in the database
     */
    private function book(int $id, array $authors, ?string $serie = null): Book
    {
        $book = new Book();
        (new \ReflectionProperty(Book::class, 'authors'))->setValue($book, $authors);
        $book->setSerie($serie);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, $id);

        return $book;
    }

    /**
     * @param list<Book> $books
     *
     * @return SearchResultsHydrated<Book>
     */
    private function hydrated(array $books): SearchResultsHydrated
    {
        /** @var SearchResultsHydrated<Book> $results */
        $results = SearchResultsHydrated::fromResultAndCollection(new SearchResults(['found' => count($books)]), $books);

        return $results;
    }
}
