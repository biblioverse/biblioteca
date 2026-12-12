<?php

namespace App\Tests\Service\Search;

use App\Entity\Book;
use App\EventListener\BookGroupIndexListener;
use App\Repository\BookRepository;
use App\Service\Search\Group\GroupAggregator;
use App\Service\Search\Group\GroupIndexer;
use App\Service\Search\Group\GroupSearch;
use App\Service\Search\Group\GroupType;
use Biblioverse\TypesenseBundle\Client\ClientInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class GroupSearchTest extends KernelTestCase
{
    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function get(string $class): object
    {
        $service = static::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    public function testAggregate(): void
    {
        $authors = $this->get(GroupAggregator::class)->aggregate(GroupType::Authors, ['Charles Dickens', 'Nobody']);
        self::assertSame(['Charles Dickens'], array_keys($authors));
        self::assertSame(3, $authors['Charles Dickens']['book_count']);
        self::assertSame(['test'], $authors['Charles Dickens']['related']);
        self::assertSame(md5('Charles Dickens'), $authors['Charles Dickens']['id']);

        $series = $this->get(GroupAggregator::class)->aggregate(GroupType::Series);
        self::assertSame(['test'], array_keys($series));
        self::assertSame(3, $series['test']['book_count']);
        self::assertContains('Charles Dickens', $series['test']['related']);
        self::assertSame([], $this->get(GroupAggregator::class)->aggregate(GroupType::Series, []));
    }

    public function testSearch(): void
    {
        $result = $this->get(GroupSearch::class)->search('dickens');
        self::assertArrayHasKey('authors', $result);
        self::assertSame('Charles Dickens', $result['authors'][0]['name']);
        self::assertSame('Charles <mark>Dickens</mark>', $result['authors'][0]['nameHtml']);
        self::assertSame(3, $result['authors'][0]['bookCount']);
        self::assertSame('authors', $result['authors'][0]['field']);
        // Charles Dickens is an author of the "test" series
        self::assertSame('test', $result['series'][0]['name'] ?? null);

        // Typos are tolerated
        self::assertSame('Charles Dickens', $this->get(GroupSearch::class)->search('dikens')['authors'][0]['name'] ?? null);

        self::assertSame([], $this->get(GroupSearch::class)->search('*'));
        self::assertSame([], $this->get(GroupSearch::class)->search('d'));
        self::assertSame([], $this->get(GroupSearch::class)->search('zzzzzzzzzzzzzz'));
    }

    public function testIndexerRemovesGroupsWithoutBooks(): void
    {
        $documents = $this->get(ClientInterface::class)->getCollection(GroupType::Authors->collectionName())->documents;
        $documents->upsert(['id' => GroupType::Authors->documentId('Ghost Writer'), 'name' => 'Ghost Writer', 'book_count' => 1, 'related' => [], 'cover' => '']);

        $this->get(GroupIndexer::class)->reindex(GroupType::Authors, ['Ghost Writer', 'Homer']);

        self::assertSame([], $this->get(GroupSearch::class)->search('ghost writer'));
        self::assertSame('Homer', $this->get(GroupSearch::class)->search('homer')['authors'][0]['name'] ?? null);
    }

    public function testListenerCollectsPreviousAndNewGroups(): void
    {
        $entityManager = $this->get(EntityManagerInterface::class);
        $book = $this->get(BookRepository::class)->findOneBy(['title' => 'Dracula']);
        self::assertInstanceOf(Book::class, $book);

        $reindexed = [];
        $indexer = self::createStub(GroupIndexer::class);
        $indexer->method('reindex')->willReturnCallback(function (GroupType $type, array $names) use (&$reindexed): void {
            $reindexed[$type->value] = $names;
        });

        $book->setSerie('Another serie');
        $book->setAuthors(['Someone Else']);
        $entityManager->getUnitOfWork()->computeChangeSets();

        $listener = new BookGroupIndexListener($indexer, true);
        $listener->onFlush(new OnFlushEventArgs($entityManager));
        $listener->postFlush(new PostFlushEventArgs($entityManager));
        $entityManager->clear();

        self::assertEqualsCanonicalizing(['Someone Else', 'Bram Stoker'], $reindexed['authors'] ?? []);
        self::assertEqualsCanonicalizing(['Another serie', 'test'], $reindexed['series'] ?? []);
    }
}
