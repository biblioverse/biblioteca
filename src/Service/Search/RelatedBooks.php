<?php

declare(strict_types=1);

namespace App\Service\Search;

use App\Entity\Book;
use Biblioverse\TypesenseBundle\Exception\SearchException;
use Biblioverse\TypesenseBundle\Mapper\Fields\FieldMappingInterface;
use Biblioverse\TypesenseBundle\Mapper\MappingGeneratorInterface;
use Biblioverse\TypesenseBundle\Query\SearchQuery;
use Biblioverse\TypesenseBundle\Search\SearchCollectionInterface;

/**
 * Finds the books to suggest next to a book, in a single Typesense request.
 */
final readonly class RelatedBooks
{
    private const int LIMIT = 12;

    /**
     * @param SearchCollectionInterface<Book> $searchBooks
     */
    public function __construct(
        private SearchCollectionInterface $searchBooks,
        private MappingGeneratorInterface $mappingGeneratorBooks,
    ) {
    }

    /**
     * @return array{similar: list<Book>, byAuthors: list<Book>}
     */
    public function find(Book $book): array
    {
        $queries = [];
        if ($book->getAuthors() !== []) {
            $queries['byAuthors'] = $this->byAuthorsQuery($book);
        }
        if ($this->hasEmbeddings()) {
            $queries['similar'] = $this->similarQuery($book);
        }

        $related = ['similar' => [], 'byAuthors' => []];
        if ($queries === []) {
            return $related;
        }

        try {
            $results = $this->searchBooks->multiSearch(array_values($queries));
        } catch (SearchException) {
            return $related;
        }

        foreach (array_keys($queries) as $index => $name) {
            $related[$name] = array_values($results[$index]->getResults());
        }

        return $related;
    }

    private function byAuthorsQuery(Book $book): SearchQuery
    {
        $filters = [
            FilterBy::in('authors', array_values($book->getAuthors())),
            FilterBy::notEqual('id', (string) $book->getId()),
        ];
        if ($book->getSerie() !== null) {
            $filters[] = FilterBy::notEqual('serie', $book->getSerie());
        }

        return new SearchQuery(
            q: '*',
            queryBy: 'title',
            filterBy: implode(' && ', $filters),
            sortBy: 'sortable_id:desc',
            perPage: self::LIMIT,
            excludeFields: 'embedding',
        );
    }

    private function similarQuery(Book $book): SearchQuery
    {
        $filter = null;
        if ($book->getSerie() !== null) {
            $filter = FilterBy::notEqual('serie', $book->getSerie());
        }

        return new SearchQuery(
            q: '*',
            queryBy: 'title',
            filterBy: $filter,
            vectorQuery: 'embedding:([], id: '.$book->getId().')',
            limit: self::LIMIT,
        );
    }

    private function hasEmbeddings(): bool
    {
        $fields = $this->mappingGeneratorBooks->getMapping()->getFields();

        return array_any($fields, static fn (FieldMappingInterface $field): bool => $field->getName() === 'embedding');
    }
}
