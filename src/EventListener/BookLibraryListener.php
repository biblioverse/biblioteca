<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Book;
use App\Entity\Library;
use App\Repository\LibraryRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;

/**
 * Books are always in a library, the default one unless another is given: readers limited to some libraries do not see
 * the books without any.
 */
#[AsEntityListener(event: Events::prePersist, method: 'prePersist', entity: Book::class)]
final readonly class BookLibraryListener
{
    public function __construct(private LibraryRepository $libraries)
    {
    }

    public function prePersist(Book $book): void
    {
        if (!$book->getLibrary() instanceof Library) {
            $book->setLibrary($this->libraries->findDefault());
        }
    }
}
