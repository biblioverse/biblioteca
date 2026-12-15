<?php

namespace App\EventListener;

use App\Entity\Book;
use App\Metadata\Thema\ThemaTagMappings;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Books added with a mapped tag, or given one, get the tag's Thema codes.
 */
#[AsEntityListener(event: Events::prePersist, method: 'prePersist', entity: Book::class)]
#[AsDoctrineListener(event: Events::onFlush)]
final readonly class BookThemaFromTagsListener
{
    public function __construct(private ThemaTagMappings $mappings)
    {
    }

    public function prePersist(Book $book): void
    {
        $this->mappings->applyTo($book);
    }

    /**
     * Updated books: preUpdate can't change a field that did not change already (thema), onFlush can.
     */
    public function onFlush(OnFlushEventArgs $args): void
    {
        $entityManager = $args->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Book || !array_key_exists('tags', $unitOfWork->getEntityChangeSet($entity))) {
                continue;
            }
            if ($this->mappings->applyTo($entity)) {
                $unitOfWork->recomputeSingleEntityChangeSet($entityManager->getClassMetadata(Book::class), $entity);
            }
        }
    }
}
