<?php

declare(strict_types=1);

namespace App\Tests\Metadata;

use App\Entity\Book;
use App\Metadata\FileMetadataComparison;
use App\Service\BookFiles\BookImageExtractor;
use App\Service\BookFileSystemManager;
use App\Service\BookManager;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Books compared with the metadata of their file: here comics with a ComicInfo.xml, imported as "T05".
 */
class FileMetadataComparisonTest extends KernelTestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->dir = sys_get_temp_dir().'/biblioteca-metadata-test-'.uniqid();
        (new Filesystem())->mkdir($this->dir.'/books');
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    public function testDifferencesAndApply(): void
    {
        $book = $this->comic('asterix-05.cbz', '<?xml version="1.0"?><ComicInfo><Title>Le Tour de Gaule</Title><Series>Astérix</Series><Number>5</Number><Writer>René Goscinny</Writer><Penciller>Albert Uderzo</Penciller><Summary>Astérix et Obélix font le tour de la Gaule.</Summary><Publisher>Dargaud</Publisher><LanguageISO>fr</LanguageISO></ComicInfo>');
        $comparison = $this->comparison();

        $differences = $comparison->differences($book);

        self::assertSame(['title', 'authors', 'publisher', 'language', 'summary'], array_keys($differences));
        self::assertSame(['current' => 'T05', 'file' => 'Le Tour de Gaule'], $differences['title']);
        self::assertSame('René Goscinny, Albert Uderzo', $differences['authors']['file']);

        $comparison->apply($book, ['title', 'authors']);

        self::assertSame('Le Tour de Gaule', $book->getTitle());
        self::assertSame(['René Goscinny', 'Albert Uderzo'], $book->getAuthors());
        self::assertNull($book->getPublisher());
        self::assertSame(['publisher', 'language', 'summary'], array_keys($comparison->differences($book)));
    }

    public function testAFileWithoutMetadataHasNothingToOffer(): void
    {
        $book = $this->comic('T05.cbz', null);

        self::assertSame([], $this->comparison()->differences($book));
    }

    private function comparison(): FileMetadataComparison
    {
        $security = static::getContainer()->get(Security::class);
        $slugger = static::getContainer()->get(SluggerInterface::class);
        $bookManager = static::getContainer()->get(BookManager::class);
        self::assertInstanceOf(Security::class, $security);
        self::assertInstanceOf(SluggerInterface::class, $slugger);
        self::assertInstanceOf(BookManager::class, $bookManager);
        $fileSystem = new BookFileSystemManager($security, $this->dir, '{author}', '{title}', $slugger, new NullLogger(), new BookImageExtractor(new NullLogger()));

        return new FileMetadataComparison($bookManager, $fileSystem);
    }

    private function comic(string $filename, ?string $comicInfo): Book
    {
        $zip = new \ZipArchive();
        $zip->open($this->dir.'/books/'.$filename, \ZipArchive::CREATE);
        if ($comicInfo !== null) {
            $zip->addFromString('ComicInfo.xml', $comicInfo);
        }
        $image = new \Imagick();
        $image->newImage(4, 6, 'red');
        $image->setImageFormat('jpg');
        $zip->addFromString('001.jpg', $image->getImageBlob());
        $zip->close();

        $book = new Book();
        $book->setTitle('T05');
        $book->setAuthors(['unknown']);
        $book->setSerie('Astérix');
        $book->setSerieIndex(5);
        $book->setExtension('cbz');
        $book->setBookPath('');
        $book->setBookFilename($filename);

        return $book;
    }
}
