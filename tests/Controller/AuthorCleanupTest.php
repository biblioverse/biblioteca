<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\AuthorAlias;
use App\Entity\AuthorDuplicateDismissal;
use App\Entity\Book;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/**
 * The authors cleanup page: names written in several ways are merged, and the merged spellings are remembered.
 */
class AuthorCleanupTest extends WebTestCase
{
    private const string PREFIX = 'author-cleanup-test';

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        foreach (['J. R. R. Tolkien', 'Tolkien, J.R.R.', 'J.R.R. Tolkien', 'J.R.R. Tolkien', 'Fyodor Dostoevsky', 'Fyodor Dostoyevsky', 'Collectif'] as $index => $author) {
            $this->book($index, $author);
        }
        $this->em()->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($em->getRepository(Book::class)->findAll() as $book) {
            if (str_starts_with($book->getTitle(), self::PREFIX)) {
                $em->remove($book);
            }
        }
        foreach ([AuthorAlias::class, AuthorDuplicateDismissal::class] as $class) {
            foreach ($em->getRepository($class)->findAll() as $entity) {
                $em->remove($entity);
            }
        }
        $em->flush();
        parent::tearDown();
    }

    public function testOnlyLibrariansSeeThePage(): void
    {
        $this->client->loginUser($this->user(UserFixture::CHILD_USERNAME));
        $this->client->request(Request::METHOD_GET, '/librarian/authors');
        self::assertResponseStatusCodeSame(403);
    }

    public function testFindsSpellingsSimilarNamesAndProblems(): void
    {
        $crawler = $this->page();

        self::assertCount(1, $crawler->filter('#same [data-author-group="J.R.R. Tolkien|J. R. R. Tolkien|Tolkien, J.R.R."]'));
        self::assertCount(1, $crawler->filter('#similar [data-author-group*="Fyodor Dostoevsky"][data-author-group*="Fyodor Dostoyevsky"]'));
        self::assertCount(1, $crawler->filter('#problems [data-author-problem="placeholder"]:contains("Collectif")'));
    }

    public function testMergeRemembersTheSpellings(): void
    {
        $crawler = $this->page();
        $form = $crawler->filter('#same [data-author-merge]')->form();
        $this->client->submit($form);
        self::assertResponseRedirects('/librarian/authors');

        self::assertSame(['J.R.R. Tolkien' => 4], $this->tolkienSpellings());
        self::assertSame(['j. r. r. tolkien' => 'J.R.R. Tolkien', 'tolkien, j.r.r.' => 'J.R.R. Tolkien'], $this->aliases());

        // A new book with a merged spelling gets the kept one, and so does an edited book
        $this->book(10, 'Tolkien, J.R.R.');
        $this->em()->flush();
        $edited = $this->em()->getRepository(Book::class)->findOneBy(['title' => self::PREFIX.' 4']);
        self::assertInstanceOf(Book::class, $edited);
        $edited->setAuthors(['J. R. R. Tolkien']);
        $this->em()->flush();
        // 4 merged, the new one and the edited one (it was by Dostoevsky)
        self::assertSame(['J.R.R. Tolkien' => 6], $this->tolkienSpellings());

        // Merging the kept name again: the remembered spellings follow
        $this->client->request(Request::METHOD_POST, '/librarian/authors/merge', [
            '_token' => $this->token(),
            'names' => ['J.R.R. Tolkien'],
            'into_custom' => 'John Ronald Reuel Tolkien',
        ]);
        self::assertSame([
            'j. r. r. tolkien' => 'John Ronald Reuel Tolkien',
            'j.r.r. tolkien' => 'John Ronald Reuel Tolkien',
            'tolkien, j.r.r.' => 'John Ronald Reuel Tolkien',
        ], $this->aliases());
    }

    public function testNotTheSamePersonIsRemembered(): void
    {
        $crawler = $this->page();
        $form = $crawler->filter('#similar [data-author-group*="Dostoevsky"] [data-author-dismiss]')->form();
        $form->getNode()->setAttribute('action', '/librarian/authors/dismiss');
        $this->client->submit($form);

        $crawler = $this->page();
        self::assertCount(0, $crawler->filter('#similar [data-author-group*="Dostoevsky"]'));
    }

    public function testForgedRequestsAreRefused(): void
    {
        $this->client->loginUser($this->user(UserFixture::USER_USERNAME));
        $this->client->request(Request::METHOD_POST, '/librarian/authors/merge', ['_token' => 'forged', 'names' => ['Collectif'], 'into' => 'Someone']);
        self::assertResponseStatusCodeSame(403);
    }

    private function page(): Crawler
    {
        $this->client->loginUser($this->user(UserFixture::USER_USERNAME));
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/authors');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function token(): string
    {
        $token = $this->page()->filter('#same input[name=_token], #similar input[name=_token]')->first()->attr('value');
        self::assertIsString($token);

        return $token;
    }

    /**
     * @return array<string, int> author => number of test books
     */
    private function tolkienSpellings(): array
    {
        $this->em()->clear();
        $counts = [];
        foreach ($this->em()->getRepository(Book::class)->findAll() as $book) {
            if (!str_starts_with($book->getTitle(), self::PREFIX)) {
                continue;
            }
            foreach ($book->getAuthors() as $author) {
                if (str_contains(strtolower($author), 'tolkien')) {
                    $counts[$author] = ($counts[$author] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /**
     * @return array<string, string>
     */
    private function aliases(): array
    {
        $this->em()->clear();
        $aliases = [];
        foreach ($this->em()->getRepository(AuthorAlias::class)->findBy([], ['aliasKey' => 'ASC']) as $alias) {
            $aliases[$alias->getAliasKey()] = $alias->getCanonical();
        }

        return $aliases;
    }

    private function book(int $index, string $author): void
    {
        $book = new Book();
        $book->setTitle(self::PREFIX.' '.$index);
        $book->setAuthors([$author]);
        $book->setExtension('epub');
        $book->setBookPath('');
        $book->setBookFilename(self::PREFIX.'-'.$index.'.epub');
        $book->setChecksum(md5(self::PREFIX.uniqid('', true)));
        $this->em()->persist($book);
    }

    private function user(string $username): User
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
