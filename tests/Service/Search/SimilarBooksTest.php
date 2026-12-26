<?php

namespace App\Tests\Service\Search;

use App\Entity\Book;
use App\Entity\User;
use App\Metadata\Tags\TagCatalog;
use App\Security\BookAccess;
use App\Service\Search\SimilarBooks;
use Biblioverse\TypesenseBundle\Exception\SearchException;
use Biblioverse\TypesenseBundle\Query\SearchQuery;
use Biblioverse\TypesenseBundle\Search\Results\SearchResultsHydrated;
use Biblioverse\TypesenseBundle\Search\SearchCollectionInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class SimilarBooksTest extends TestCase
{
    /**
     * @param list<string>|null $tags
     * @param list<string> $authors
     */
    private function book(int $id, ?string $serie = null, ?string $summary = 'A summary', ?array $tags = null, array $authors = ['Someone']): Book
    {
        $book = new Book();
        $book->setAuthors($authors);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, $id);
        $book->setSerie($serie);
        $book->setSummary($summary);
        $book->setTags($tags);

        return $book;
    }

    private function user(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    public function testQueryAndRankingOrder(): void
    {
        $queries = [];
        $collection = self::createStub(SearchCollectionInterface::class);
        $collection->method('search')->willReturnCallback(function (SearchQuery $query) use (&$queries) {
            $queries[] = $query->toArray();

            // Typesense ranks 3 before 2; the hydration returns them by id
            /** @var SearchResultsHydrated<Book> $results */
            $results = SearchResultsHydrated::fromPayloadAndCollection(
                ['found' => 2, 'hits' => [['document' => ['id' => '3']], ['document' => ['id' => '2']]]],
                [2 => $this->book(2, authors: ['A']), 3 => $this->book(3, authors: ['B'])],
            );

            return $results;
        });

        $similar = (new SimilarBooks($collection, new NullLogger(), new BookAccess(self::createStub(TagCatalog::class))))->find($this->book(1, 'Dune `Saga`'), $this->user(5));

        self::assertSame([3, 2], array_map(fn (Book $b) => $b->getId(), $similar));
        self::assertSame('embedding:([], id: 1)', $queries[0]['vector_query'] ?? null);
        self::assertSame('(tags_empty:false || summary_empty:false) && serie:!=`Dune Saga` && hidden:!=[5]', $queries[0]['filter_by'] ?? null);
        self::assertSame(36, $queries[0]['per_page'] ?? null);
    }

    public function testBooksWithoutContentHaveNoSimilarBooks(): void
    {
        $collection = self::createMock(SearchCollectionInterface::class);
        $collection->expects(self::never())->method('search');

        self::assertSame([], (new SimilarBooks($collection, new NullLogger(), new BookAccess(self::createStub(TagCatalog::class))))->find($this->book(1, summary: null)));
    }

    public function testSearchErrorsAreSwallowed(): void
    {
        $collection = self::createStub(SearchCollectionInterface::class);
        $collection->method('search')->willThrowException(new SearchException('Field `embedding` not found'));

        self::assertSame([], (new SimilarBooks($collection, new NullLogger(), new BookAccess(self::createStub(TagCatalog::class))))->find($this->book(1, tags: ['sf'])));
    }

    public function testAtMostTwoBooksPerAuthor(): void
    {
        $authors = [10 => ['Patterson'], 11 => ['patterson'], 12 => ['Patterson', 'Sullivan'], 13 => ['Thilliez'], 14 => ['Sullivan'], 15 => ['Sullivan']];
        $collection = self::createStub(SearchCollectionInterface::class);
        $collection->method('search')->willReturnCallback(function () use ($authors) {
            $books = [];
            foreach ($authors as $id => $names) {
                $books[$id] = $this->book($id, authors: $names);
            }

            /** @var SearchResultsHydrated<Book> $results */
            $results = SearchResultsHydrated::fromPayloadAndCollection(
                ['found' => count($books), 'hits' => array_map(static fn (int $id) => ['document' => ['id' => (string) $id]], array_keys($books))],
                $books,
            );

            return $results;
        });

        $similar = (new SimilarBooks($collection, new NullLogger(), new BookAccess(self::createStub(TagCatalog::class))))->find($this->book(1), limit: 4);

        // 12 is skipped: it would be the third book by Patterson (names compared case-insensitively)
        self::assertSame([10, 11, 13, 14], array_map(fn (Book $b) => $b->getId(), $similar));
    }
}
