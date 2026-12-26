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
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * The comic reader: the pages are given to the browser at once, which saves the page read in the background.
 * A generated CBZ of 3 pages lives in the test library while the test runs.
 */
class ComicReaderTest extends WebTestCase
{
    private const string FOLDER = 'comic-reader-test/';

    private KernelBrowser $client;
    private Book $book;
    private User $user;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->user = $user;

        $zip = new \ZipArchive();
        (new Filesystem())->mkdir($this->libraryDir().self::FOLDER);
        $zip->open($this->libraryDir().self::FOLDER.'comic.cbz', \ZipArchive::CREATE);
        foreach (['001.jpg', '002.jpg', '003.jpg'] as $name) {
            $image = new \Imagick();
            $image->newImage(10, 15, 'white');
            $image->setImageFormat('jpg');
            $zip->addFromString($name, $image->getImageBlob());
        }
        $zip->close();

        $book = new Book();
        $book->setTitle('Comic reader test');
        $book->setAuthors(['Comic Tester']);
        $book->setExtension('cbz');
        $book->setBookPath(self::FOLDER);
        $book->setBookFilename('comic.cbz');
        $book->setChecksum(md5(uniqid('', true)));
        $this->em()->persist($book);
        $this->em()->flush();
        $this->book = $book;
        $this->client->loginUser($this->user);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $book = $em->find(Book::class, $this->book->getId());
        if ($book instanceof Book) {
            foreach ($book->getBookInteractions() as $interaction) {
                $em->remove($interaction);
            }
            $em->remove($book);
            $em->flush();
        }
        (new Filesystem())->remove($this->libraryDir().self::FOLDER);
        parent::tearDown();
    }

    public function testThePagesAreGivenAtOnce(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, $this->url().'?page=2');

        self::assertResponseIsSuccessful();
        $reader = $crawler->filter('[data-controller="comic-reader"]');
        $pages = json_decode((string) $reader->attr('data-comic-reader-pages-value'), true);
        self::assertIsArray($pages);
        self::assertSame(['/books/'.$this->book->getId().'/pages/1', '/books/'.$this->book->getId().'/pages/2', '/books/'.$this->book->getId().'/pages/3'], $pages);
        self::assertSame('2', $reader->attr('data-comic-reader-page-value'));
        self::assertSame(3, $this->reload()->getPageNumber());
    }

    public function testPagesAreServedOneByOneToTheUsersAllowedToSeeTheBook(): void
    {
        $this->client->request(Request::METHOD_GET, '/books/'.$this->book->getId().'/pages/2');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        self::assertStringContainsString('private', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertNotNull($this->client->getResponse()->headers->get('ETag'));

        $this->client->request(Request::METHOD_GET, '/books/'.$this->book->getId().'/pages/4');
        self::assertResponseStatusCodeSame(404);

        // Not logged in: no page
        $this->client->restart();
        $this->client->request(Request::METHOD_GET, '/books/'.$this->book->getId().'/pages/1');
        self::assertResponseRedirects();
    }

    public function testThePageReadIsSavedAndTheLastOneFinishesTheBook(): void
    {
        $this->save(2);
        $interaction = $this->interaction();
        self::assertSame(2, $interaction?->getReadPages());
        self::assertSame(ReadStatus::Started, $interaction->getReadStatus());

        // Going back does not lose the progress
        $this->save(1);
        self::assertSame(2, $this->interaction()?->getReadPages());

        $response = $this->save(3);
        self::assertTrue($response['finished']);
        $interaction = $this->interaction();
        self::assertSame(ReadStatus::Finished, $interaction?->getReadStatus());
        self::assertNotNull($interaction->getFinishedDate());

        // The reader opens where the reading stopped
        $crawler = $this->client->request(Request::METHOD_GET, $this->url());
        self::assertSame('3', $crawler->filter('[data-controller="comic-reader"]')->attr('data-comic-reader-page-value'));
    }

    public function testAnInvalidPageIsRefused(): void
    {
        $this->client->request(Request::METHOD_POST, $this->url(), server: ['CONTENT_TYPE' => 'application/json'], content: '{"page": 9}');
        self::assertResponseStatusCodeSame(400);
    }

    /**
     * @return array<string, mixed>
     */
    private function save(int $page): array
    {
        $this->client->request(Request::METHOD_POST, $this->url(), server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['page' => $page]));
        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($response);

        return $response;
    }

    private function interaction(): ?BookInteraction
    {
        $this->em()->clear();

        return $this->em()->getRepository(BookInteraction::class)->findOneBy(['book' => $this->book->getId(), 'user' => $this->user->getId()]);
    }

    private function reload(): Book
    {
        $this->em()->clear();
        $book = $this->em()->find(Book::class, $this->book->getId());
        self::assertInstanceOf(Book::class, $book);

        return $book;
    }

    private function url(): string
    {
        return '/books/'.$this->book->getId().'/'.$this->book->getSlug().'/read';
    }

    private function libraryDir(): string
    {
        $dir = static::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($dir);

        return $dir.'/tests/Resources/books/';
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
