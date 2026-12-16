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
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Changes on many books at once (merges, bulk edits): the books are not sent to the search index one request each when
 * they are saved, but by batches at the end. One request per book (each computing its embedding again) overloads
 * Typesense on large libraries.
 */
#[AsDoctrineListener(event: Events::onFlush)]
class BookBulkIndexer
{
    public const int BATCH_SIZE = 100;

    private int $depth = 0;

    /** @var array<int, Book> books saved during the changes, by object id */
    private array $saved = [];

    /** @var array<int|string, true> ids of the books deleted during the changes (numeric keys become int) */
    private array $deleted = [];

    public function __construct(
        private readonly IndexCollectionSubscriber $autoIndex,
        private readonly MapperLocatorInterface $mappers,
        private readonly EntityIdentifierInterface $identifiers,
        private readonly ClientInterface $client,
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'biblioverse_typesense.config.auto_update')]
        private readonly bool $autoUpdate,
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
                $this->autoIndex->setEnabled(true);
                $saved = array_values($this->saved);
                $deleted = array_map(strval(...), array_keys($this->deleted));
                $this->saved = $this->deleted = [];
                $this->index($saved, $deleted);
            }
        }

        return $result;
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if ($this->depth === 0) {
            return;
        }
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityUpdates()] as $entity) {
            if ($entity instanceof Book) {
                $this->saved[spl_object_id($entity)] = $entity;
            }
        }
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Book && $entity->getId() !== null) {
                $this->deleted[(string) $entity->getId()] = true;
                unset($this->saved[spl_object_id($entity)]);
            }
        }
    }

    /**
     * @param list<Book> $books
     * @param list<string> $deleted
     */
    private function index(array $books, array $deleted): void
    {
        foreach ($this->mappers->getEntityTransformers(Book::class) as $collection => $transformer) {
            try {
                $documents = $this->client->getCollection($collection)->documents;
                foreach (array_chunk($books, self::BATCH_SIZE) as $batch) {
                    $data = [];
                    foreach ($batch as $book) {
                        if ($book->getId() !== null && $transformer->support($book)) {
                            $data[] = $this->identifiers->getIdentifiersValue($book) + $transformer->transform($book);
                        }
                    }
                    if ($data !== []) {
                        $documents->import($data, ['action' => 'upsert']);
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
