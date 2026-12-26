<?php

namespace App\Service;

use App\Entity\Book;
use App\Entity\Shelf;
use App\Entity\User;
use App\Security\BookAccess;
use App\Service\Search\SearchHelper;
use Symfony\Bundle\SecurityBundle\Security;

class ShelfManager
{
    public function __construct(protected SearchHelper $searchHelper, private readonly BookAccess $bookAccess, private readonly Security $security)
    {
    }

    /**
     * The books of the shelf the current user may see.
     *
     * @return array<Book>
     */
    public function getBooksInShelf(Shelf $shelf): array
    {
        if ($shelf->getQueryString() === null && $shelf->getQueryFilter() === null) {
            $user = $this->security->getUser();
            $user = $user instanceof User ? $user : null;

            return array_values(array_filter($shelf->getBooks()->toArray(), fn (Book $book): bool => $this->bookAccess->allows($user, $book)));
        }

        $this->searchHelper->prepareQuery(
            in_array($shelf->getQueryString(), [null, ''], true) ? '*' : $shelf->getQueryString(),
            $shelf->getQueryFilter() ?? '',
            $shelf->getQueryOrder() ?? '',
            200
        )->execute();

        return $this->searchHelper->getBooks();
    }

    public function getBooksInShelves(array $shelves): array
    {
        $books = [];
        foreach ($shelves as $shelf) {
            // TODO: Use multi-search (when ready) to avoid many queries
            $shelfBooks = $this->getBooksInShelf($shelf);
            foreach ($shelfBooks as $book) {
                $books[(int) $book->getId()] = $book;
            }
        }

        return $books;
    }
}
