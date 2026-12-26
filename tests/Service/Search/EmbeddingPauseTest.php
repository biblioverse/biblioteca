<?php

declare(strict_types=1);

namespace App\Tests\Service\Search;

use App\Config\ConfigValue;
use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Search\BookBulkIndexer;
use App\Service\Search\EmbeddingPause;
use Biblioverse\TypesenseBundle\Client\ClientInterface;
use Biblioverse\TypesenseBundle\EventSubscriber\IndexCollectionSubscriber;
use Biblioverse\TypesenseBundle\Mapper\Entity\Identifier\EntityIdentifierInterface;
use Biblioverse\TypesenseBundle\Mapper\Locator\MapperLocatorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Typesense\Collection;

/**
 * Admins pause the embeddings for a lot of work on books: books stay indexed, and a warning shows until the next populate.
 */
class EmbeddingPauseTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var array<int, ?array<string>> */
    private array $original = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $pause = $this->service(EmbeddingPause::class);
        $pause->resume();
        $pause->populated();
        $em = $this->service(EntityManagerInterface::class);
        $em->clear();
        foreach ($this->original as $id => $tags) {
            $book = $em->find(Book::class, $id);
            self::assertInstanceOf(Book::class, $book);
            $book->setTags($tags);
        }
        $em->flush();
        $this->service(IndexCollectionSubscriber::class)->setEnabled(false);
        parent::tearDown();
    }

    public function testPauseWarnUntilThePopulate(): void
    {
        // Without embedding model (tests), there is nothing to pause
        $crawler = $this->client->request(Request::METHOD_GET, '/configuration');
        self::assertCount(0, $crawler->filter('[data-search-index-warning]'));
        self::assertCount(1, $crawler->filter('[data-search-index-none]'));

        $this->service(EmbeddingPause::class)->pause();
        $crawler = $this->client->request(Request::METHOD_GET, '/configuration');
        self::assertSame('paused', $crawler->filter('[data-search-index-warning]')->attr('data-search-index-warning'));
        self::assertCount(1, $crawler->filter('[data-search-index-toggle]'));

        // On every page, with the button to resume
        $crawler = $this->client->request(Request::METHOD_GET, '/');
        self::assertCount(1, $crawler->filter('[data-search-index-warning="paused"]'));
        $this->client->submit($crawler->filter('[data-search-index-resume]')->form());
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('[data-search-index-warning="stale"]'));

        // A successful populate computed the embeddings again
        $command = new Command(EmbeddingPause::POPULATE_COMMAND);
        $this->service(EmbeddingPause::class)->onCommandEnd(new ConsoleTerminateEvent($command, new ArrayInput([]), new NullOutput(), Command::SUCCESS));
        $crawler = $this->client->request(Request::METHOD_GET, '/');
        self::assertCount(0, $crawler->filter('[data-search-index-warning]'));
    }

    public function testAnIndexOlderThanTheEmbeddingSourceIsReported(): void
    {
        $this->service(EmbeddingPause::class)->pause();
        $crawler = $this->client->request(Request::METHOD_GET, '/');
        self::assertCount(1, $crawler->filter('[data-search-index-warning="paused"]'));

        // An index created before the embedding source computes the embeddings from the tags and the summary
        foreach ([[['tags', 'summary'], false], [[EmbeddingPause::EMBEDDING_SOURCE], true]] as [$from, $keeps]) {
            $collection = self::createStub(Collection::class);
            $collection->method('retrieve')->willReturn(['fields' => [['name' => 'title'], ['name' => 'embedding', 'embed' => ['from' => $from]]]]);
            $client = self::createStub(ClientInterface::class);
            $client->method('getCollection')->willReturn($collection);
            $pause = new EmbeddingPause($this->service(ConfigValue::class), $client, $this->service(MapperLocatorInterface::class), new NullLogger());
            self::assertSame($keeps, $pause->indexKeepsEmbeddings());
        }
    }

    public function testBooksStayIndexedWhilePaused(): void
    {
        $this->service(EmbeddingPause::class)->pause();
        // Automatic indexing on, as in production
        $indexer = new BookBulkIndexer(
            $this->service(IndexCollectionSubscriber::class),
            $this->service(MapperLocatorInterface::class),
            $this->service(EntityIdentifierInterface::class),
            $this->service(ClientInterface::class),
            new NullLogger(),
            true,
            $this->service(EmbeddingPause::class),
        );
        $em = $this->service(EntityManagerInterface::class);
        $em->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], $indexer);

        $book = $em->find(Book::class, 1);
        self::assertInstanceOf(Book::class, $book);
        $this->original[1] = $book->getTags();
        $book->setTags(['Zz Paused Embedding']);
        $em->flush();
        $em->getEventManager()->removeEventListener([Events::onFlush, Events::postFlush], $indexer);

        $result = $this->service(ClientInterface::class)->getCollection('books_test')->documents->search(['q' => '*', 'filter_by' => 'tags:=[`Zz Paused Embedding`]', 'include_fields' => 'id']);
        self::assertSame(['1'], array_map(static fn (array $hit): string => $hit['document']['id'], $result['hits']));

        // Back in the index
        $em->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], $indexer);
        $book->setTags($this->original[1]);
        $em->flush();
        $em->getEventManager()->removeEventListener([Events::onFlush, Events::postFlush], $indexer);
        $this->original = [];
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
