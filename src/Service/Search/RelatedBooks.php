<?php

declare(strict_types=1);

namespace App\Service\Search;

use App\Entity\Book;
use Biblioverse\TypesenseBundle\Exception\SearchException;
use Biblioverse\TypesenseBundle\Mapper\Fields\FieldMappingInterface;
use Biblioverse\TypesenseBundle\Mapper\MappingGeneratorInterface;
use Biblioverse\TypesenseBundle\Query\SearchQuery;
use Biblioverse\TypesenseBundle\Search\SearchCollectionInterface;
use Psr\Log\LoggerInterface;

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
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{similar: list<Book>, byAuthors: list<Book>}
     */
    public function find(Book $book): array
    {
        $queries = [];
        if ($book->getDistinctAuthors() !== []) {
            $queries['byAuthors'] = $this->byAuthorsQuery($book);
        }
        if ($this->hasEmbeddings()) {
            $queries['similar'] = $this->similarQuery($book);
        }

        $related = $this->search($queries);
        if ($related === null && count($queries) > 1 && isset($queries['byAuthors'])) {
            $related = $this->search(['byAuthors' => $queries['byAuthors']]);
        }

        return ['similar' => $related['similar'] ?? [], 'byAuthors' => $related['byAuthors'] ?? []];
    }

    /**
     * @param array<'similar'|'byAuthors', SearchQuery> $queries
     *
     * @return ?array<'similar'|'byAuthors', list<Book>> null when the search failed
     */
    private function search(array $queries): ?array
    {
        if ($queries === []) {
            return [];
        }

        try {
            $results = $this->searchBooks->multiSearch(array_values($queries));
        } catch (SearchException $searchException) {
            $this->logger->warning('Searching the related books failed: {message}', ['message' => $searchException->getMessage(), 'searches' => array_keys($queries), 'exception' => $searchException]);

            return null;
        }

        $related = [];
        foreach (array_keys($queries) as $index => $name) {
            $related[$name] = array_values($results[$index]->getResults());
        }

        return $related;
    }

    private function byAuthorsQuery(Book $book): SearchQuery
    {
        $filters = [
            FilterBy::in('authors', $book->getDistinctAuthors()),
            FilterBy::notEqual('id', (string) $book->getId()),
            ...$this->commonFilters($book),
        ];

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
        $filters = $this->commonFilters($book);

        return new SearchQuery(
            q: '*',
            queryBy: 'title',
            filterBy: $filters === [] ? null : implode(' && ', $filters),
            vectorQuery: 'embedding:([], id: '.$book->getId().')',
            perPage: self::LIMIT,
            excludeFields: 'embedding',
        );
    }

    /**
     * @return list<string>
     */
    private function commonFilters(Book $book): array
    {
        $filters = [];
        if ($book->getSerie() !== null) {
            $filters[] = FilterBy::notEqual('serie', $book->getSerie());
        }

        return $filters;
    }

    private function hasEmbeddings(): bool
    {
        $fields = $this->mappingGeneratorBooks->getMapping()->getFields();

        return array_any($fields, static fn (FieldMappingInterface $field): bool => $field->getName() === 'embedding');
    }
}
