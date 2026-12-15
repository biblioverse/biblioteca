<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Uploads larger than the PHP limits are refused with a message, not an error page.
 */
class BookUploadTest extends WebTestCase
{
    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user);
    }

    public function testShowsTheLimits(): void
    {
        $this->client->request(Request::METHOD_GET, '/books/new/consume/upload');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('form', (string) ini_get('upload_max_filesize'));
    }

    public function testARequestOverPostMaxSize(): void
    {
        // PHP drops the body of a request over post_max_size: nothing but its length arrives
        $this->client->request(Request::METHOD_POST, '/books/new/consume/upload', server: ['CONTENT_LENGTH' => '123656389']);

        self::assertResponseRedirects('/books/new/consume/upload');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'larger than the upload limit');
    }

    public function testAFileOfARefusedType(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/books/new/consume/upload');
        $token = $crawler->filter('input[name="form[_token]"]')->attr('value');
        $path = tempnam(sys_get_temp_dir(), 'upload');
        self::assertIsString($path);
        file_put_contents($path, 'not a book');

        $this->client->request(Request::METHOD_POST, '/books/new/consume/upload', ['form' => ['_token' => $token]], ['form' => ['file' => [new UploadedFile($path, 'notes.txt', null, null, true)]]]);

        self::assertResponseRedirects('/books/new/consume/upload');
        @unlink($path);
    }

    public function testAFileOverUploadMaxFilesize(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/books/new/consume/upload');
        $token = $crawler->filter('input[name="form[_token]"]')->attr('value');
        $path = tempnam(sys_get_temp_dir(), 'upload');
        self::assertIsString($path);

        $this->client->request(Request::METHOD_POST, '/books/new/consume/upload', ['form' => ['_token' => $token]], ['form' => ['file' => [new UploadedFile($path, 'big.cbr', null, UPLOAD_ERR_INI_SIZE, true)]]]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'The file is too large');
        @unlink($path);
    }
}
