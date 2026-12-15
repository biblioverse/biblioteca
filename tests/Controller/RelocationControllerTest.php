<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * The relocation page (librarians). Only a book created by the test is moved: the fixtures' files stay where they are.
 */
class RelocationControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private Book $book;
    private string $library;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $dir = static::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($dir);
        $this->library = $dir.'/tests/Resources/books/';
        (new Filesystem())->dumpFile($this->library.'relocation-controller-test/file.epub', 'book');

        $book = new Book();
        $book->setTitle('Zz Relocation Controller');
        $book->setAuthors(['Zz Mover']);
        $book->setExtension('epub');
        $book->setBookPath('relocation-controller-test/');
        $book->setBookFilename('file.epub');
        $book->setChecksum(md5(uniqid('', true)));
        $this->em()->persist($book);
        $this->em()->flush();
        $this->book = $book;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $book = $this->em()->find(Book::class, $this->book->getId());
        if ($book instanceof Book) {
            $this->em()->remove($book);
            $this->em()->flush();
        }
        // The test book's folders: its former one, and the one of the naming format ({authorFirst}/{author}/...)
        (new Filesystem())->remove([$this->library.'relocation-controller-test', $this->library.'z']);
        parent::tearDown();
    }

    public function testListsAndMovesABook(): void
    {
        $crawler = $this->page(true);
        self::assertSelectorExists('[data-relocation-summary]');
        $row = $crawler->filter('[data-relocation-row="'.$this->book->getId().'"]');
        self::assertCount(1, $row);

        $this->client->submit($row->filter('form')->form());
        self::assertResponseRedirects();

        $this->em()->clear();
        $book = $this->em()->find(Book::class, $this->book->getId());
        self::assertInstanceOf(Book::class, $book);
        self::assertSame('z/zz-mover/zz-relocation-controller/', $book->getBookPath());
        self::assertFileExists($this->library.$book->getBookPath().$book->getBookFilename());

        $crawler = $this->page();
        self::assertCount(0, $crawler->filter('[data-relocation-row="'.$this->book->getId().'"]'));
    }

    public function testOnlyLibrariansWithAToken(): void
    {
        $this->login(UserFixture::CHILD_USERNAME);
        $this->client->request(Request::METHOD_GET, '/librarian/relocation');
        self::assertResponseStatusCodeSame(403);

        $this->login(UserFixture::USER_USERNAME);
        $this->client->request(Request::METHOD_POST, '/librarian/relocation/move', ['_token' => 'forged', 'ids' => [$this->book->getId()]]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request(Request::METHOD_POST, '/librarian/relocation/batch', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
    }

    private function page(bool $rescan = false): Crawler
    {
        $this->login(UserFixture::USER_USERNAME);
        if ($rescan) {
            $this->client->request(Request::METHOD_GET, '/librarian/relocation?rescan=1');
            self::assertResponseRedirects('/librarian/relocation');
        }
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/relocation');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function login(string $username): void
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user);
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
