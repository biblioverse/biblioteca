<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Book;
use App\Metadata\Tags\TagCatalog;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;

/**
 * Books index their tags with what the library knows of them (parents, kinds): give them the tag catalog.
 */
#[AsEntityListener(event: Events::postLoad, method: 'attach', entity: Book::class)]
#[AsEntityListener(event: Events::prePersist, method: 'attach', entity: Book::class)]
final readonly class BookTagCatalogListener
{
    public function __construct(private TagCatalog $catalog)
    {
    }

    public function attach(): void
    {
        Book::setTagCatalog($this->catalog);
    }
}
