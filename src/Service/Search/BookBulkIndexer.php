<?php

declare(strict_types=1);

namespace App\Service\Search;

use App\Entity\Book;
use Biblioverse\TypesenseBundle\Client\ClientInterface;
use Biblioverse\TypesenseBundle\EventSubscriber\IndexCollectionSubscriber;
use Biblioverse\TypesenseBundle\Mapper\Entity\Identifier\EntityIdentifierInterface;
use Biblioverse\TypesenseBundle\Mapper\Locator\MapperLocatorInterface;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Indexes the books by batches instead of one request each (the bundle's IndexCollectionSubscriber):
 * - changes on many books at once (merges, bulk edits) go through deferred(): the books are indexed at the end;
 * - while an admin paused the embeddings (EmbeddingPause), every saved book is indexed here, without its embedding
 *   source: Typesense keeps the embedding it has instead of computing it again.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
class BookBulkIndexer
{
    public const int BATCH_SIZE = 100;
    private const string EMBEDDING_SOURCE = 'embedding_source';

    private int $depth = 0;

    /** @var array<int, Book> books updated, by object id */
    private array $updated = [];

    /** @var array<int, Book> books created, by object id: they need an embedding */
    private array $created = [];

    /** @var array<int|string, true> ids of the books deleted (numeric keys become int) */
    private array $deleted = [];

    public function __construct(
        private readonly IndexCollectionSubscriber $autoIndex,
        private readonly MapperLocatorInterface $mappers,
        private readonly EntityIdentifierInterface $identifiers,
        private readonly ClientInterface $client,
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'biblioverse_typesense.config.auto_update')]
        private readonly bool $autoUpdate,
        private readonly EmbeddingPause $pause,
    ) {
    }

    /**
     * Runs the changes, then indexes the books they saved by batches.
     *
     * @template T
     *
     * @param callable(): T $changes
     *
     * @return T
     */
    public function deferred(callable $changes): mixed
    {
        // Without automatic indexing (tests), the books are not indexed on save either
        if (!$this->autoUpdate) {
            return $changes();
        }
        if ($this->depth++ === 0) {
            $this->autoIndex->setEnabled(false);
        }
        try {
            $result = $changes();
        } finally {
            if (--$this->depth === 0) {
                // Paused: the bundle stays off, the saved books are indexed here
                $this->autoIndex->setEnabled(!$this->pause->isPaused());
                $this->flushPending();
            }
        }

        return $result;
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if (!$this->collecting()) {
            return;
        }
        // Paused embeddings: the books are indexed here, not by the bundle (it indexes them after the flush)
        $this->autoIndex->setEnabled(false);
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Book) {
                $this->created[spl_object_id($entity)] = $entity;
            }
        }
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Book && !isset($this->created[spl_object_id($entity)])) {
                $this->updated[spl_object_id($entity)] = $entity;
            }
        }
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Book && $entity->getId() !== null) {
                $this->deleted[(string) $entity->getId()] = true;
                unset($this->updated[spl_object_id($entity)], $this->created[spl_object_id($entity)]);
            }
        }
    }

    /**
     * Paused embeddings: outside deferred(), each save is indexed right away.
     */
    public function postFlush(PostFlushEventArgs $args): void
    {
        if ($this->depth === 0 && $this->collecting()) {
            $this->flushPending();
        }
    }

    private function collecting(): bool
    {
        return $this->depth > 0 || ($this->autoUpdate && $this->pause->isPaused());
    }

    private function flushPending(): void
    {
        $updated = array_values($this->updated);
        $created = array_values($this->created);
        $deleted = array_map(strval(...), array_keys($this->deleted));
        $this->updated = $this->created = $this->deleted = [];
        if ($updated !== [] || $created !== [] || $deleted !== []) {
            $this->index($updated, $created, $deleted);
        }
    }

    /**
     * @param list<Book> $updated
     * @param list<Book> $created
     * @param list<string> $deleted
     */
    private function index(array $updated, array $created, array $deleted): void
    {
        $paused = $this->pause->isPaused();
        foreach ($this->mappers->getEntityTransformers(Book::class) as $collection => $transformer) {
            try {
                $documents = $this->client->getCollection($collection)->documents;
                // Paused: the books already indexed keep their embedding (no source sent, "update" keeps the rest)
                foreach ([[$updated, $paused], [$created, false]] as [$books, $keepEmbedding]) {
                    foreach (array_chunk($books, self::BATCH_SIZE) as $batch) {
                        $data = [];
                        foreach ($batch as $book) {
                            if ($book->getId() !== null && $transformer->support($book)) {
                                $document = $this->identifiers->getIdentifiersValue($book) + $transformer->transform($book);
                                if ($keepEmbedding) {
                                    unset($document[self::EMBEDDING_SOURCE]);
                                }
                                $data[] = $document;
                            }
                        }
                        if ($data !== []) {
                            $documents->import($data, ['action' => $keepEmbedding ? 'update' : 'upsert']);
                        }
                    }
                }
                foreach (array_chunk($deleted, self::BATCH_SIZE) as $batch) {
                    $documents->delete(['filter_by' => 'id:['.implode(',', $batch).']']);
                }
            } catch (\Throwable $e) {
                // The search index must never prevent saving books; the next populate fixes it
                $this->logger->warning('Could not update the books in the search index: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }
}
