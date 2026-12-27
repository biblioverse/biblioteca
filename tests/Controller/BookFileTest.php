<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\BookFixture;
use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\EreaderEmail;
use App\Entity\OpdsAccess;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\TestCaseHelperTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email;

/**
 * The files of the books are only sent to the users who may see these books.
 */
class BookFileTest extends WebTestCase
{
    use TestCaseHelperTrait;

    private const string TOKEN = 'book-file-token';

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $access = new OpdsAccess($this->user(UserFixture::CHILD_USERNAME));
        $access->setToken(self::TOKEN);
        $this->getEntityManager()->persist($access);
        $this->getEntityManager()->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->getEntityManager();
        $em->clear();
        foreach ([...$em->getRepository(OpdsAccess::class)->findBy(['token' => self::TOKEN]), ...$em->getRepository(EreaderEmail::class)->findAll()] as $entity) {
            $em->remove($entity);
        }
        $this->user(UserFixture::CHILD_USERNAME)->setAllowedLibraries([]);
        $em->flush();
        parent::tearDown();
    }

    public function testTheReaderGetsTheFile(): void
    {
        $url = $this->fileUrl(BookFixture::ID);
        $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseRedirects();

        $this->client->loginUser($this->user(UserFixture::CHILD_USERNAME));
        $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/epub+zip');
        $response = $this->client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame(BookFixture::BOOK_ODYSSEY_FILENAME, $response->getFile()->getFilename());
        self::assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
    }

    public function testNotTheBooksHiddenFromThem(): void
    {
        $hidden = (int) $this->getBook(['title' => 'Moby Dick'])->getId();
        $this->client->loginUser($this->user(UserFixture::CHILD_USERNAME));
        $this->client->request(Request::METHOD_GET, $this->fileUrl($hidden));
        self::assertResponseStatusCodeSame(403);

        $this->client->request(Request::METHOD_GET, sprintf('/opds/%s/download/%d/book.epub', self::TOKEN, $hidden));
        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        $this->client->request(Request::METHOD_GET, sprintf('/opds/%s/download/%d/book.epub', self::TOKEN, BookFixture::ID));
        self::assertResponseIsSuccessful();
        self::assertInstanceOf(BinaryFileResponse::class, $this->client->getResponse());
        $this->client->request(Request::METHOD_GET, sprintf('/opds/not-valid/download/%d/book.epub', BookFixture::ID));
        self::assertResponseStatusCodeSame(401);
    }

    public function testNotTheBooksOfTheOtherLibraries(): void
    {
        $child = $this->user(UserFixture::CHILD_USERNAME)->setAllowedLibraries([999999]);
        $this->getEntityManager()->flush();
        $this->client->loginUser($child);
        $this->client->request(Request::METHOD_GET, $this->fileUrl(BookFixture::ID));
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheOpdsLinksAreDownloads(): void
    {
        $this->client->request(Request::METHOD_GET, '/opds/'.self::TOKEN.'/group/authors/Homer');
        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        self::assertMatchesRegularExpression('#/opds/'.self::TOKEN.'/download/\d+/#', $content);
        self::assertStringNotContainsString('.epub"', preg_replace('#/opds/'.self::TOKEN.'/download/[^"]+"#', '', $content) ?? '', 'No link to the file itself');
    }

    public function testSendsTheFileToAnEreader(): void
    {
        $user = $this->user(UserFixture::USER_USERNAME);
        $address = new EreaderEmail();
        $address->setName('Kindle');
        $address->setEmail('kindle@example.com');
        $address->setUser($user);
        $this->getEntityManager()->persist($address);
        $this->getEntityManager()->flush();
        $this->client->loginUser($user);
        $book = $this->getBook();
        $crawler = $this->client->request(Request::METHOD_GET, sprintf('/books/%d/%s', $book->getId(), $book->getSlug()));
        $this->client->submit($crawler->filter('form[action$="/send-to-ereader/'.$address->getId().'"]')->form());
        self::assertResponseRedirects();

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertCount(1, $email->getAttachments());
        self::assertSame(BookFixture::BOOK_ODYSSEY_FILENAME, $email->getAttachments()[0]->getFilename());
        self::assertSame([], self::getMailerEvents()[0]->isQueued() ? ['queued'] : [], 'Sent before its temporary file is deleted');
    }

    private function fileUrl(int $id): string
    {
        $book = $this->getEntityManager()->find(Book::class, $id);
        self::assertInstanceOf(Book::class, $book);

        return sprintf('/books/%d/%s/file', $id, $book->getSlug());
    }

    private function user(string $username): User
    {
        $user = $this->getService(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}
