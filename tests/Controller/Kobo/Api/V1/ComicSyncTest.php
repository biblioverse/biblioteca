<?php

declare(strict_types=1);

namespace App\Tests\Controller\Kobo\Api\V1;

use App\DataFixtures\BookFixture;
use App\DataFixtures\KoboFixture;
use App\Entity\Book;
use App\Kobo\Response\MetadataResponseService;
use App\Service\BookFileSystemManagerInterface;
use App\Tests\Controller\Kobo\KoboControllerTestCase;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Query\Parameter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Comics on a synced shelf are announced as KEPUB and converted when the device downloads them.
 */
class ComicSyncTest extends KoboControllerTestCase
{
    private const string FILENAME = 'kobo-comic-test.cbz';

    private string $path = '';

    /** @var array{string, string} */
    private array $original;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->getKoboStoreProxy()->setClient(null);
        $this->getKoboProxyConfiguration()->setEnabled(false);
        $this->deleteAllSyncedBooks();

        // The book of the fixtures becomes a comic, for the time of the test
        $book = $this->getBook();
        $this->original = [$book->getExtension(), $book->getBookFilename()];
        $directory = $this->getService(BookFileSystemManagerInterface::class)->getBookFile($book)->getPath();
        $this->path = $directory.'/'.self::FILENAME;
        $image = new \Imagick();
        $image->newImage(40, 60, 'red');
        $image->setImageFormat('jpeg');
        $zip = new \ZipArchive();
        $zip->open($this->path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('1.jpg', $image->getImageBlob());
        $zip->close();
        $this->changeFile('cbz', self::FILENAME);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->changeFile(...$this->original);
        unlink($this->path);
        $this->deleteAllSyncedBooks();
        $this->getKoboDevice()->setLastSyncToken(null);
        $this->getEntityManager()->flush();
        parent::tearDown();
    }

    public function testComicIsSyncedAsKepub(): void
    {
        // Without kepubify too
        $kepubify = $this->getKepubifyEnabler()->disable();
        try {
            self::getClient()?->request('GET', '/kobo/'.KoboFixture::ACCESS_KEY.'/v1/library/sync?force=1');
            $response = self::getJsonResponse();
        } finally {
            $this->getKepubifyEnabler()->setKepubifyBinary($kepubify);
        }

        $urls = [];
        foreach ($response as $item) {
            $metadata = is_array($item) && is_array($item['NewEntitlement'] ?? null) ? $item['NewEntitlement']['BookMetadata'] ?? null : null;
            if (is_array($metadata) && $metadata['EntitlementId'] === BookFixture::UUID) {
                $urls = $metadata['DownloadUrls'];
            }
        }
        self::assertIsArray($urls);
        self::assertCount(1, $urls, 'The comic is not in the sync');
        self::assertIsArray($urls[0]);
        self::assertSame(MetadataResponseService::KEPUB_FORMAT, $urls[0]['Format']);
        self::assertIsString($urls[0]['Url']);
        self::assertStringEndsWith('/v1/download/1.kepub.epub', $urls[0]['Url']);
    }

    public function testComicIsDownloadedAsEpub(): void
    {
        self::getClient()?->request('GET', sprintf('/kobo/%s/v1/download/%d.kepub.epub', KoboFixture::ACCESS_KEY, BookFixture::ID));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/x-kobo-epub+zip');
        self::assertStringContainsString('kobo-comic-test.kepub.epub', (string) self::getRawResponse()->headers->get('Content-Disposition'));
        $content = (string) self::getClient()?->getInternalResponse()->getContent();
        self::assertStringStartsWith("PK\x03\x04", $content);
        self::assertStringContainsString('mimetypeapplication/epub+zip', $content);
        self::assertResponseHeaderSame('Content-Length', (string) strlen($content));
        $response = self::getRawResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertFileDoesNotExist($response->getFile()->getPathname(), 'The converted file is removed once sent');
    }

    private function changeFile(string $extension, string $filename): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(Book::class, 'b')
            ->set('b.extension', ':extension')
            ->set('b.bookFilename', ':filename')
            ->where('b.id = :id')
            ->setParameters(new ArrayCollection([
                new Parameter('extension', $extension),
                new Parameter('filename', $filename),
                new Parameter('id', BookFixture::ID),
            ]))
            ->getQuery()
            ->execute();
        $this->getEntityManager()->clear();
    }
}
