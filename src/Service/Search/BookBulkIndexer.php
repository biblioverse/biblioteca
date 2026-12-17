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
 * Indexes the saved books, instead of the bundle's IndexCollectionSubscriber (one full document each, so Typesense
 * computes the embedding again at every save, a slow call to the embedding model):
 * - a book whose embedding source (tags, summary) did not change is sent without it: Typesense keeps its embedding;
 * - while an admin paused the embeddings (EmbeddingPause), no book is sent with it;
 * - changes on many books at once (merges, bulk edits) go through deferred(): the books are indexed by batches at the end.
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

    /** @var array<int, true> object ids of the updated books whose embedding source changed */
    private array $sourceChanged = [];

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
        ++$this->depth;
        try {
            $result = $changes();
        } finally {
            if (--$this->depth === 0) {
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
        // The books are indexed here, not by the bundle (it would index them after the flush)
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
                $changes = $unitOfWork->getEntityChangeSet($entity);
                if (isset($changes['tags']) || isset($changes['summary'])) {
                    $this->sourceChanged[spl_object_id($entity)] = true;
                }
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
     * Outside deferred(), each save is indexed right away.
     */
    public function postFlush(PostFlushEventArgs $args): void
    {
        if ($this->depth === 0 && $this->collecting()) {
            $this->flushPending();
        }
    }

    private function collecting(): bool
    {
        // Without automatic indexing (tests), the books are only indexed in deferred()
        return $this->depth > 0 || $this->autoUpdate;
    }

    private function flushPending(): void
    {
        // Paused: the books already indexed keep their embedding, whatever changed
        $paused = ($this->updated !== [] || $this->created !== []) && $this->pause->isPaused();
        $keep = $refresh = [];
        foreach ($this->updated as $objectId => $book) {
            if ($paused || !isset($this->sourceChanged[$objectId])) {
                $keep[] = $book;
            } else {
                $refresh[] = $book;
            }
        }
        $refresh = [...$refresh, ...array_values($this->created)];
        $deleted = array_map(strval(...), array_keys($this->deleted));
        $this->updated = $this->created = $this->deleted = $this->sourceChanged = [];
        if ($keep !== [] || $refresh !== [] || $deleted !== []) {
            $this->index($keep, $refresh, $deleted);
        }
    }

    /**
     * @param list<Book> $keep indexed books keeping their embedding
     * @param list<Book> $refresh books needing an embedding: created, or with a new embedding source
     * @param list<string> $deleted
     */
    private function index(array $keep, array $refresh, array $deleted): void
    {
        foreach ($this->mappers->getEntityTransformers(Book::class) as $collection => $transformer) {
            try {
                // Without the source, Typesense keeps the embedding ("update" keeps the fields not sent)
                foreach ([[$keep, true], [$refresh, false]] as [$books, $keepEmbedding]) {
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
                            $this->import($collection, $data, $keepEmbedding ? 'update' : 'upsert');
                        }
                    }
                }
                foreach (array_chunk($deleted, self::BATCH_SIZE) as $batch) {
                    $this->client->getCollection($collection)->documents->delete(['filter_by' => 'id:['.implode(',', $batch).']']);
                }
            } catch (\Throwable $e) {
                // The search index must never prevent saving books; the next populate fixes it
                $this->logger->warning('Could not update the books in the search index: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $documents
     */
    protected function import(string $collection, array $documents, string $action): void
    {
        $this->client->getCollection($collection)->documents->import($documents, ['action' => $action]);
    }
}
