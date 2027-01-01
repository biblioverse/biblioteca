<?php

declare(strict_types=1);

namespace App\Tests\Kobo;

use App\Entity\Book;
use App\Kobo\Comic\ComicConversionFailed;
use App\Kobo\Comic\ComicEpubConverter;
use Archive7z\Archive7z;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

class ComicEpubConverterTest extends TestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/biblioteca-comic-epub-test-'.uniqid();
        (new Filesystem())->mkdir($this->dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testOnlyComicsAreSupported(): void
    {
        foreach (['cbz' => true, 'CBR' => true, 'cb7' => true, 'epub' => false, 'pdf' => false] as $extension => $expected) {
            self::assertSame($expected, ComicEpubConverter::supports($this->book($extension)), $extension);
        }
    }

    public function testPagesAreKeptInReadingOrder(): void
    {
        $first = $this->image('png', 40, 60);
        $second = $this->image('jpeg', 30, 50);
        $last = $this->image('jpeg', 80, 50);
        $epub = $this->convert($this->zip(['b/page10.jpg' => $last, 'b/page2.jpg' => $second, 'a/cover.png' => $first, 'notes.txt' => 'text', '__MACOSX/a/._cover.png' => $first]));

        self::assertSame('mimetype', $epub->getNameIndex(0));
        self::assertSame('application/epub+zip', $epub->getFromIndex(0));
        self::assertSame(\ZipArchive::CM_STORE, $epub->statIndex(0)['comp_method'] ?? null);

        self::assertSame($first, $epub->getFromName('OEBPS/images/0001.png'), 'The images are not compressed again');
        self::assertSame($second, $epub->getFromName('OEBPS/images/0002.jpg'));
        self::assertSame($last, $epub->getFromName('OEBPS/images/0003.jpg'));
        self::assertFalse($epub->getFromName('OEBPS/images/0004.jpg'));

        $package = $this->xml($epub, 'OEBPS/content.opf');
        self::assertSame('pre-paginated', $package->evaluate('string(//opf:meta[@property="rendition:layout"])'));
        self::assertSame('Tom & "Jerry" <1>', $package->evaluate('string(//dc:title)'));
        self::assertSame('images/0001.png', $package->evaluate('string(//opf:item[@properties="cover-image"]/@href)'));
        self::assertSame('ltr', $package->evaluate('string(//opf:spine/@page-progression-direction)'));
        self::assertSame(3.0, $package->evaluate('count(//opf:itemref)'));

        $page = $this->xml($epub, 'OEBPS/page-0003.xhtml');
        self::assertSame('width=80, height=50', $page->evaluate('string(//html:meta[@name="viewport"]/@content)'));
        self::assertSame('images/0003.jpg', $page->evaluate('string(//html:img/@src)'));
        $this->xml($epub, 'OEBPS/nav.xhtml');
        $this->xml($epub, 'OEBPS/toc.ncx');
    }

    public function testImagesUnknownToTheDevicesAreConverted(): void
    {
        // Also when the extension is wrong
        $epub = $this->convert($this->zip(['1.webp' => $this->image('webp', 40, 60), '2.jpg' => $this->image('webp', 40, 60), '3.jpg' => $this->image('png', 40, 60)]));

        foreach (['0001.jpg' => 'image/jpeg', '0002.jpg' => 'image/jpeg', '0003.png' => 'image/png'] as $name => $mimeType) {
            $info = getimagesizefromstring((string) $epub->getFromName('OEBPS/images/'.$name));
            self::assertIsArray($info, $name);
            self::assertSame([40, 60, $mimeType], [$info[0], $info[1], $info['mime']], $name);
        }
        self::assertStringNotContainsString('webp', (string) $epub->getFromName('OEBPS/content.opf'));
    }

    public function testMangaIsReadFromRightToLeft(): void
    {
        $epub = $this->convert($this->zip(['1.png' => $this->image('png', 4, 6), 'ComicInfo.xml' => '<?xml version="1.0"?><ComicInfo><Manga>YesAndRightToLeft</Manga></ComicInfo>']));

        self::assertSame('rtl', $this->xml($epub, 'OEBPS/content.opf')->evaluate('string(//opf:spine/@page-progression-direction)'));
    }

    public function testSevenZipArchive(): void
    {
        $image = $this->image('png', 4, 6);
        file_put_contents($this->dir.'/1.png', $image);
        $archive = new Archive7z($this->dir.'/comic.7z');
        $archive->addEntry($this->dir.'/1.png');

        self::assertSame($image, $this->convert($this->dir.'/comic.7z')->getFromName('OEBPS/images/0001.png'));
    }

    public function testUnreadablePagesAreLeftOut(): void
    {
        $image = $this->image('png', 4, 6);
        $epub = $this->convert($this->zip(['1.jpg' => 'not an image', '2.png' => $image]));

        self::assertSame($image, $epub->getFromName('OEBPS/images/0001.png'));
        self::assertSame(1.0, $this->xml($epub, 'OEBPS/content.opf')->evaluate('count(//opf:itemref)'));
    }

    public function testComicWithoutPagesFailsAndLeavesNothingBehind(): void
    {
        $before = glob(sys_get_temp_dir().'/comic_epub_*');
        try {
            $this->convert($this->zip(['1.jpg' => 'not an image']));
            self::fail('The conversion should fail');
        } catch (ComicConversionFailed $e) {
            self::assertStringContainsString('no readable page', $e->getMessage());
        }
        self::assertSame($before, glob(sys_get_temp_dir().'/comic_epub_*'));
    }

    public function testFileThatIsNotAnArchive(): void
    {
        file_put_contents($this->dir.'/comic.cbz', 'text');

        $this->expectException(ComicConversionFailed::class);
        $this->convert($this->dir.'/comic.cbz');
    }

    private function convert(string $comic): \ZipArchive
    {
        $path = (new ComicEpubConverter(new NullLogger()))->convert($this->book('cbz'), new \SplFileInfo($comic));
        self::assertDirectoryDoesNotExist(substr($path, 0, -strlen('.epub')), 'The extracted pages are removed');
        rename($path, $this->dir.'/result.epub');
        $epub = new \ZipArchive();
        self::assertTrue($epub->open($this->dir.'/result.epub', \ZipArchive::CHECKCONS));

        return $epub;
    }

    private function book(string $extension): Book
    {
        $book = new Book();
        $book->setTitle('Tom & "Jerry" <1>');
        $book->addAuthor('Author & Co');
        $book->setExtension($extension);

        return $book;
    }

    private function xml(\ZipArchive $epub, string $name): \DOMXPath
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML((string) $epub->getFromName($name)), $name.' is not valid XML');
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('opf', 'http://www.idpf.org/2007/opf');
        $xpath->registerNamespace('dc', 'http://purl.org/dc/elements/1.1/');
        $xpath->registerNamespace('html', 'http://www.w3.org/1999/xhtml');

        return $xpath;
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function image(string $format, int $width, int $height): string
    {
        $image = new \Imagick();
        $image->newImage($width, $height, 'red');
        $image->setImageFormat($format);

        return $image->getImageBlob();
    }

    /**
     * @param array<string, string> $entries
     */
    private function zip(array $entries): string
    {
        $path = $this->dir.'/'.uniqid().'.cbz';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }
}
