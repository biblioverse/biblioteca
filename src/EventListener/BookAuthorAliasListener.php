<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Book;
use App\Metadata\Authors\AuthorAliases;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * Books get the kept spelling of their authors, whatever saves them (import, edition, MCP clients…).
 */
#[AsEntityListener(event: Events::prePersist, method: 'prePersist', entity: Book::class)]
#[AsEntityListener(event: Events::preUpdate, method: 'preUpdate', entity: Book::class)]
final readonly class BookAuthorAliasListener
{
    public function __construct(private AuthorAliases $aliases)
    {
    }

    public function prePersist(Book $book): void
    {
        $book->setAuthors($this->aliases->canonicalize($book->getAuthors()));
    }

    public function preUpdate(Book $book, PreUpdateEventArgs $args): void
    {
        if (!$args->hasChangedField('authors')) {
            return;
        }
        $authors = $book->getAuthors();
        $book->setAuthors($this->aliases->canonicalize($authors));
        if ($book->getAuthors() !== $authors) {
            $args->setNewValue('authors', $book->getAuthors());
        }
    }
}
