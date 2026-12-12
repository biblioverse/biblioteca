<?php

namespace App\EventListener;

use App\Entity\Book;
use App\Service\Search\Group\GroupIndexer;
use App\Service\Search\Group\GroupType;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps the authors/series search collections in sync with the books.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
class BookGroupIndexListener
{
    /**
     * @var array<string, array<string, true>> group names to re-index, per group type
     */
    private array $pending = [];

    public function __construct(
        private readonly GroupIndexer $indexer,
        #[Autowire(param: 'app.search_groups_auto_update')]
        private readonly bool $enabled = true,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if (!$this->enabled) {
            return;
        }
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();

        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityDeletions()] as $entity) {
            if ($entity instanceof Book) {
                $this->addBook($entity);
            }
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Book) {
                continue;
            }
            $changes = $unitOfWork->getEntityChangeSet($entity);
            if (array_intersect_key($changes, array_flip(['authors', 'serie', 'serieIndex', 'imageFilename', 'imagePath'])) === []) {
                continue;
            }
            // Both the previous and the new groups change
            $this->addBook($entity);
            foreach ((array) ($changes['authors'][0] ?? []) as $author) {
                $this->add(GroupType::Authors, $author);
            }
            $this->add(GroupType::Series, $changes['serie'][0] ?? null);
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $type => $names) {
            $this->indexer->reindex(GroupType::from($type), array_map(strval(...), array_keys($names)));
        }
    }

    private function addBook(Book $book): void
    {
        foreach ($book->getAuthors() as $author) {
            $this->add(GroupType::Authors, $author);
        }
        $this->add(GroupType::Series, $book->getSerie());
    }

    private function add(GroupType $type, mixed $name): void
    {
        if (is_string($name) && trim($name) !== '') {
            $this->pending[$type->value][trim($name)] = true;
        }
    }
}
