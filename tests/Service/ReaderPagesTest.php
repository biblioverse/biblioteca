<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Book;
use App\Service\BookFiles\BookImageExtractor;
use App\Service\BookFiles\ReaderPages;
use App\Service\BookFileSystemManager;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Pages of comics and PDF for the reader: listed in reading order, extracted one by one on demand.
 */
class ReaderPagesTest extends KernelTestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->dir = sys_get_temp_dir().'/biblioteca-reader-test-'.uniqid();
        (new Filesystem())->mkdir($this->dir.'/books');
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    public function testComicPagesInReadingOrderAndExtractedOnDemand(): void
    {
        $book = $this->book('cbz', $this->comic(['b/page10.jpg' => 'jpg', 'a/page2.png' => 'png', 'b/page1.jpg' => 'jpg', 'notes.txt' => null, '__MACOSX/a/._page2.png' => 'png']));
        $pages = $this->pages();

        self::assertSame(['a/page2.png', 'b/page1.jpg', 'b/page10.jpg'], array_column($pages->pages($book), 'entry'));
        self::assertDirectoryDoesNotExist($this->dir.'/cache', 'Nothing is extracted to list the pages');

        $page = $pages->page($book, 1);
        self::assertNotNull($page);
        self::assertSame('image/png', $page['mimeType']);
        self::assertSame($this->image('png'), file_get_contents($page['path']));
        $extracted = glob($this->dir.'/cache/*/*');
        self::assertIsArray($extracted);
        self::assertCount(1, $extracted, 'Only the page asked is extracted');

        self::assertSame('image/jpeg', $pages->page($book, 3)['mimeType'] ?? null);
        self::assertNull($pages->page($book, 4));
    }

    public function testPdfPagesAreRenderedOnDemand(): void
    {
        $pdf = new \Imagick();
        for ($i = 0; $i < 3; ++$i) {
            $pdf->newImage(20, 30, 'white');
            $pdf->setImageFormat('pdf');
        }
        $book = $this->book('pdf', $pdf->getImagesBlob());
        $pages = $this->pages();

        self::assertCount(3, $pages->pages($book));
        $page = $pages->page($book, 2);
        self::assertNotNull($page);
        self::assertSame('image/jpeg', $page['mimeType']);
        self::assertFileExists($page['path']);
    }

    private function pages(): ReaderPages
    {
        $security = static::getContainer()->get(Security::class);
        $slugger = static::getContainer()->get(SluggerInterface::class);
        self::assertInstanceOf(Security::class, $security);
        self::assertInstanceOf(SluggerInterface::class, $slugger);
        $extractor = new BookImageExtractor(new NullLogger());

        return new ReaderPages(new BookFileSystemManager($security, $this->dir, '{author}', '{title}', $slugger, new NullLogger(), $extractor), $extractor, new ArrayAdapter(), $this->dir.'/cache');
    }

    private function book(string $extension, string $content): Book
    {
        file_put_contents($this->dir.'/books/book.'.$extension, $content);
        $book = new Book();
        $book->setTitle('Reader');
        $book->setExtension($extension);
        $book->setBookPath('');
        $book->setBookFilename('book.'.$extension);
        $book->setChecksum(md5($content));
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 7);

        return $book;
    }

    private function image(string $format): string
    {
        $image = new \Imagick();
        $image->newImage(4, 6, 'red');
        $image->setImageFormat($format);

        return $image->getImageBlob();
    }

    /**
     * @param array<string, string|null> $entries path => image format (null: a text file)
     */
    private function comic(array $entries): string
    {
        $path = $this->dir.'/'.uniqid().'.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($entries as $name => $format) {
            $zip->addFromString($name, $format === null ? 'text' : $this->image($format));
        }
        $zip->close();

        return (string) file_get_contents($path);
    }
}
