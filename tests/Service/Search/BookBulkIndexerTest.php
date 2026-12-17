<?php

declare(strict_types=1);

namespace App\Tests\Service\Search;

use App\Entity\Book;
use App\Service\Search\BookBulkIndexer;
use App\Service\Search\EmbeddingPause;
use Biblioverse\TypesenseBundle\Client\ClientInterface;
use Biblioverse\TypesenseBundle\EventSubscriber\IndexCollectionSubscriber;
use Biblioverse\TypesenseBundle\Mapper\Entity\Identifier\EntityIdentifierInterface;
use Biblioverse\TypesenseBundle\Mapper\Locator\MapperLocatorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Books changed in bulk are indexed by batches at the end, not one request each.
 */
class BookBulkIndexerTest extends KernelTestCase
{
    /** @var array<int, ?array<string>> */
    private array $original = [];

    private ?BookBulkIndexer $indexer = null;

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Back in the database and in the index
        $restore = function () use ($em): void {
            foreach ($this->original as $id => $tags) {
                $this->book($id)->setTags($tags);
            }
            $em->flush();
        };
        if ($this->indexer instanceof BookBulkIndexer) {
            $em->getEventManager()->addEventListener(Events::onFlush, $this->indexer);
            $this->indexer->deferred($restore);
            $em->getEventManager()->removeEventListener(Events::onFlush, $this->indexer);
        } else {
            $restore();
        }
        // Automatic indexing stays off in tests
        $this->service(IndexCollectionSubscriber::class)->setEnabled(false);
        parent::tearDown();
    }

    public function testTheChangedBooksAreIndexedAtTheEnd(): void
    {
        self::bootKernel();
        $client = $this->service(ClientInterface::class);
        $this->indexer = $indexer = new BookBulkIndexer(
            $this->service(IndexCollectionSubscriber::class),
            $this->service(MapperLocatorInterface::class),
            $this->service(EntityIdentifierInterface::class),
            $client,
            new NullLogger(),
            true,
            $this->service(EmbeddingPause::class),
        );
        $em = $this->em();
        $em->getEventManager()->addEventListener(Events::onFlush, $indexer);

        $indexer->deferred(function () use ($em): void {
            foreach ([1, 2] as $id) {
                $this->original[$id] = $this->book($id)->getTags();
                $this->book($id)->setTags(['Zz Bulk Indexed']);
            }
            $em->flush();
        });
        $em->getEventManager()->removeEventListener(Events::onFlush, $indexer);

        $result = $client->getCollection('books_test')->documents->search(['q' => '*', 'filter_by' => 'tags:=[`Zz Bulk Indexed`]', 'include_fields' => 'id']);
        $ids = array_map(static fn (array $hit): string => $hit['document']['id'], $result['hits']);
        sort($ids);
        self::assertSame(['1', '2'], $ids);
    }

    private function book(int $id): Book
    {
        $book = $this->em()->find(Book::class, $id);
        self::assertInstanceOf(Book::class, $book);

        return $book;
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = static::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
