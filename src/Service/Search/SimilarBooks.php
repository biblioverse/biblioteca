<?php

declare(strict_types=1);

namespace App\Service\Search;

use App\Entity\Book;
use App\Entity\User;
use App\Security\BookAccess;
use Biblioverse\TypesenseBundle\Exception\SearchException;
use Biblioverse\TypesenseBundle\Query\SearchQuery;
use Biblioverse\TypesenseBundle\Search\SearchCollectionInterface;
use Psr\Log\LoggerInterface;

/**
 * Books whose content (tags and summary, see the "embedding" field) is close to a given book.
 */
class SimilarBooks
{
    /**
     * Many summaries name their author: without a cap, "similar" mostly means "same author".
     */
    public const int MAX_PER_AUTHOR = 2;

    /**
     * Candidates fetched per book shown, to still fill the list after the per-author cap.
     */
    private const int CANDIDATES_FACTOR = 3;

    /**
     * @param SearchCollectionInterface<Book> $searchBooks
     */
    public function __construct(
        private readonly SearchCollectionInterface $searchBooks,
        private readonly LoggerInterface $logger,
        private readonly BookAccess $bookAccess,
    ) {
    }

    /**
     * @return list<Book> most similar first
     */
    public function find(Book $book, ?User $user = null, int $limit = 12): array
    {
        // Without tags nor summary, the embedding says nothing about the book
        if ($book->isTagsEmpty() && $book->isSummaryEmpty()) {
            return [];
        }

        $filters = [
            // Only books that have content to compare
            '(tags_empty:false || summary_empty:false)',
        ];
        $serie = str_replace('`', '', (string) $book->getSerie());
        if ($serie !== '') {
            // The rest of the series is already listed on the page
            $filters[] = 'serie:!=`'.$serie.'`';
        }
        if ($user instanceof User && $user->getId() !== null) {
            $filters[] = sprintf('hidden:!=[%d]', $user->getId());
        }
        $access = $this->bookAccess->filterBy($user);
        if ($access !== null) {
            $filters[] = $access;
        }

        $query = new SearchQuery(
            q: '*',
            queryBy: 'title',
            filterBy: implode(' && ', $filters),
            vectorQuery: sprintf('embedding:([], id: %d)', $book->getId()),
            perPage: $limit * self::CANDIDATES_FACTOR,
            excludeFields: 'embedding',
        );

        try {
            $response = $this->searchBooks->search($query);
        } catch (SearchException $e) {
            // e.g. no embedding model configured, or the book isn't indexed yet
            $this->logger->info('No similar books for book {id}: {message}', ['id' => $book->getId(), 'message' => $e->getMessage()]);

            return [];
        }

        return $this->diversify(array_values(SearchHelper::orderedBooks($response)), $limit);
    }

    /**
     * Keep the ranking, with at most MAX_PER_AUTHOR books by the same author.
     *
     * @param list<Book> $books
     *
     * @return list<Book>
     */
    private function diversify(array $books, int $limit): array
    {
        $perAuthor = [];
        $result = [];
        foreach ($books as $book) {
            $authors = array_map(mb_strtolower(...), $book->getAuthors());
            if (array_filter($authors, static fn (string $author) => ($perAuthor[$author] ?? 0) >= self::MAX_PER_AUTHOR) !== []) {
                continue;
            }
            foreach ($authors as $author) {
                $perAuthor[$author] = ($perAuthor[$author] ?? 0) + 1;
            }
            $result[] = $book;
            if (count($result) === $limit) {
                break;
            }
        }

        return $result;
    }
}
