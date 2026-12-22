<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\User;
use App\Enum\ReadStatus;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The series and authors explorers (/groups/serie, /groups/authors), with a made-up series.
 */
class GroupExplorerTest extends WebTestCase
{
    private const string SERIE = 'Zz Explorer Saga';

    private KernelBrowser $client;

    /** @var array<int, array{?string, ?float, ?array<string>}> the fixtures' series, index and tags */
    private array $original = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        foreach ([13, 14, 15] as $volume => $id) {
            $book = $this->book($id);
            $this->original[$id] = [$book->getSerie(), $book->getSerieIndex(), $book->getTags()];
            // Volumes 1, 2 and 4: the third is missing
            $book->setSerie(self::SERIE)->setSerieIndex($volume === 2 ? 4.0 : $volume + 1.0)->setTags(['Zz Saga Tag']);
        }
        $this->em()->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($this->original as $id => [$serie, $index, $tags]) {
            $this->book($id)->setSerie($serie)->setSerieIndex($index)->setTags($tags);
        }
        $em->createQueryBuilder()->delete(BookInteraction::class, 'i')->getQuery()->execute();
        $em->flush();
        parent::tearDown();
    }

    public function testSeriesOverviewListsAndFilters(): void
    {
        $admin = $this->login(UserFixture::USER_USERNAME);
        $this->em()->persist((new BookInteraction())->setUser($admin)->setBook($this->book(13))->setReadStatus(ReadStatus::Finished));
        $this->em()->flush();

        // Started: in "Continue", with its next volume
        $crawler = $this->client->request(Request::METHOD_GET, '/groups/serie');
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-group-section="groups.section.continue-series"] [data-group-card="'.self::SERIE.'"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('#2', $card->filter('[data-group-next]')->text());
        self::assertSame('1/3', $card->filter('[data-group-progress]')->text());
        // A librarian sees the missing volume
        self::assertCount(1, $card->filter('[data-group-badge]'));

        $crawler = $this->client->request(Request::METHOD_GET, '/groups/serie?status=in_progress');
        self::assertSame([self::SERIE], $crawler->filter('[data-group-grid] [data-group-card]')->each(static fn ($node): ?string => $node->attr('data-group-card')));
        $crawler = $this->client->request(Request::METHOD_GET, '/groups/serie?tag=zz%20saga%20tag');
        self::assertSame([self::SERIE], $crawler->filter('[data-group-grid] [data-group-card]')->each(static fn ($node): ?string => $node->attr('data-group-card')));
        $crawler = $this->client->request(Request::METHOD_GET, '/groups/serie?q=explorer');
        self::assertCount(1, $crawler->filter('[data-group-grid] [data-group-card]'));

        // The former pages by letter lead to the whole list
        $this->client->request(Request::METHOD_GET, '/groups/serie/z');
        self::assertResponseRedirects('/groups/serie?view=all');
    }

    public function testAuthorsOfTheBooksTheReaderMaySee(): void
    {
        $this->login(UserFixture::USER_USERNAME);
        $crawler = $this->client->request(Request::METHOD_GET, '/groups/authors?view=all');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-group-card="Herman Melville"]'));
        self::assertCount(1, $crawler->filter('[data-group-card="Leo Tolstoy"]'));

        // The child may not see Moby Dick (for adults), nor its author; no librarian badges
        $this->login(UserFixture::CHILD_USERNAME);
        $crawler = $this->client->request(Request::METHOD_GET, '/groups/authors?view=all');
        self::assertCount(0, $crawler->filter('[data-group-card="Herman Melville"]'));
        self::assertCount(1, $crawler->filter('[data-group-card="Leo Tolstoy"]'));
        self::assertCount(0, $crawler->filter('[data-group-badge]'));
    }

    private function login(string $username): User
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user);

        return $user;
    }

    private function book(int $id): Book
    {
        $book = $this->em()->find(Book::class, $id);
        self::assertInstanceOf(Book::class, $book);

        return $book;
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
