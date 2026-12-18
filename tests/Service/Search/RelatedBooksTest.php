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

class RelatedBooksTest extends TestCase
{
    public function testSearchesTheOtherBooksOfTheAuthorsOutsideTheSerie(): void
    {
        $book = $this->book(42, ['Frank Herbert'], 'Dune');
        $other = $this->book(7, ['Frank Herbert']);

        $searchBooks = $this->createMock(SearchCollectionInterface::class);
        $searchBooks->expects($this->once())->method('multiSearch')
            ->with(self::callback(function (array $queries): bool {
                self::assertCount(1, $queries);
                self::assertInstanceOf(SearchQuery::class, $queries[0]);
                self::assertSame('authors:=[`Frank Herbert`] && id:!=`42` && serie:!=`Dune`', $queries[0]->getFilterBy());

                return true;
            }))
            ->willReturn([$this->hydrated([$other])]);

        $related = (new RelatedBooks($searchBooks, $this->mapping(withEmbedding: false)))->find($book);

        self::assertSame([], $related['similar']);
        self::assertSame([$other], $related['byAuthors']);
    }

    public function testAlsoSearchesSimilarBooksWhenEmbeddingsAreEnabled(): void
    {
        $book = $this->book(42, ['Frank Herbert']);
        $similar = $this->book(3, ['Isaac Asimov']);
        $other = $this->book(7, ['Frank Herbert']);

        $searchBooks = $this->createMock(SearchCollectionInterface::class);
        $searchBooks->expects($this->once())->method('multiSearch')
            ->with(self::callback(function (array $queries): bool {
                self::assertCount(2, $queries);
                self::assertInstanceOf(SearchQuery::class, $queries[0]);
                self::assertSame('authors:=[`Frank Herbert`] && id:!=`42`', $queries[0]->getFilterBy());
                self::assertInstanceOf(SearchQuery::class, $queries[1]);
                self::assertSame('embedding:([], id: 42)', $queries[1]->toArray()['vector_query'] ?? null);

                return true;
            }))
            ->willReturn([$this->hydrated([$other]), $this->hydrated([$similar])]);

        $related = (new RelatedBooks($searchBooks, $this->mapping(withEmbedding: true)))->find($book);

        self::assertSame([$similar], $related['similar']);
        self::assertSame([$other], $related['byAuthors']);
    }

    public function testDoesNotSearchWithoutAuthorsNorEmbeddings(): void
    {
        $searchBooks = $this->createMock(SearchCollectionInterface::class);
        $searchBooks->expects($this->never())->method('multiSearch');

        $related = (new RelatedBooks($searchBooks, $this->mapping(withEmbedding: false)))->find($this->book(42, []));

        self::assertSame(['similar' => [], 'byAuthors' => []], $related);
    }

    public function testReturnsNothingWhenTheSearchFails(): void
    {
        $searchBooks = self::createStub(SearchCollectionInterface::class);
        $searchBooks->method('multiSearch')->willThrowException(new SearchException('Typesense is down'));

        $related = (new RelatedBooks($searchBooks, $this->mapping(withEmbedding: true)))->find($this->book(42, ['Frank Herbert']));

        self::assertSame(['similar' => [], 'byAuthors' => []], $related);
    }

    /**
     * @param list<string> $authors
     */
    private function book(int $id, array $authors, ?string $serie = null): Book
    {
        $book = new Book();
        $book->setAuthors($authors);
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

    private function mapping(bool $withEmbedding): MappingGeneratorInterface
    {
        $mapping = new Mapping();
        $mapping->add(name: 'title', type: 'string');
        if ($withEmbedding) {
            $mapping->add(name: 'embedding', type: 'float[]');
        }

        $mappingGenerator = self::createStub(MappingGeneratorInterface::class);
        $mappingGenerator->method('getMapping')->willReturn($mapping);

        return $mappingGenerator;
    }
}
