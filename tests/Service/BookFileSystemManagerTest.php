<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\BookFiles\BookImageExtractor;
use App\Service\BookFileSystemManager;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * The on-disk layout of books and covers, exercised on a temporary directory with generated EPUB, CBZ and PDF files.
 */
class BookFileSystemManagerTest extends KernelTestCase
{
    private string $dir;
    private Filesystem $filesystem;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->filesystem = new Filesystem();
        $this->dir = sys_get_temp_dir().'/biblioteca-fs-test-'.uniqid();
        $this->filesystem->mkdir([$this->dir.'/books', $this->dir.'/covers']);

        // The reader folder and relocation depend on the user
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $tokenStorage = static::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->filesystem->remove($this->dir);
        parent::tearDown();
    }

    public function testCalculatedPaths(): void
    {
        $manager = $this->manager();
        $book = $this->book('epub');

        self::assertSame('h/herman-melville/sea-stories/moby-dick/', $manager->getCalculatedFilePath($book, false));
        self::assertSame($this->dir.'/books/h/herman-melville/sea-stories/moby-dick/', $manager->getCalculatedFilePath($book, true));
        self::assertSame('sea-stories-2-moby-dick.epub', $manager->getCalculatedFileName($book));
        self::assertSame($this->dir.'/covers/h/herman-melville/sea-stories/moby-dick/', $manager->getCalculatedImagePath($book, true));

        $book->setBookPath('/some//path/');
        $book->setBookFilename('file.epub');
        self::assertSame($this->dir.'/books/some/path/file.epub', $manager->getBookFilename($book));
        self::assertSame('/books/some/path/file.epub', $manager->getBookPublicPath($book));
        self::assertNull($manager->getCoverFilename($book));
    }

    public function testRelocationMovesTheBookAndItsCover(): void
    {
        $manager = $this->manager();
        $book = $this->book('epub');
        $this->filesystem->dumpFile($this->dir.'/books/consume/old name.epub', 'book');
        $book->setBookPath('consume/');
        $book->setBookFilename('old name.epub');
        $this->filesystem->dumpFile($this->dir.'/covers/old/cover.jpg', 'cover');
        $book->setImagePath('old');
        $book->setImageFilename('cover.jpg');
        $book->setImageExtension('jpg');

        $manager->renameFiles($book);

        self::assertSame('h/herman-melville/sea-stories/moby-dick/', $book->getBookPath());
        self::assertSame('sea-stories-2-moby-dick.epub', $book->getBookFilename());
        self::assertFileExists($this->dir.'/books/h/herman-melville/sea-stories/moby-dick/sea-stories-2-moby-dick.epub');
        self::assertFileDoesNotExist($this->dir.'/books/consume/old name.epub');
        self::assertTrue($manager->fileExist($book));
        self::assertSame(4, $manager->getBookSize($book));
        self::assertSame('h/herman-melville/sea-stories/moby-dick/', $book->getImagePath());
        self::assertSame('sea-stories-2-moby-dick.jpg', $book->getImageFilename());
        self::assertTrue($manager->coverExist($book));

        // The emptied folder goes away, the books directory stays
        self::assertFalse($manager->removeEmptySubFolders());
        self::assertDirectoryDoesNotExist($this->dir.'/books/consume');
        self::assertDirectoryExists($this->dir.'/books');
    }

    public function testCoverUploadAndBookDeletion(): void
    {
        $manager = $this->manager();
        $book = $this->placedBook('epub', 'book');

        $upload = $this->dir.'/upload.png';
        $this->filesystem->dumpFile($upload, $this->image('png'));
        $checksum = md5_file($upload);
        $manager->uploadBookCover(new UploadedFile($upload, 'my cover.png', test: true), $book);

        self::assertSame('png', $book->getImageExtension());
        self::assertSame('h/herman-melville/sea-stories/moby-dick/', $book->getImagePath());
        self::assertSame($checksum.'sea-stories-2-moby-dick.png', $book->getImageFilename());
        self::assertTrue($manager->coverExist($book));

        $manager->deleteBookFiles($book);
        self::assertFalse($manager->fileExist($book));
        self::assertFalse($manager->coverExist($book));
        self::assertDirectoryDoesNotExist($this->dir.'/books/h');
        self::assertDirectoryDoesNotExist($this->dir.'/covers/h');
    }

    public function testConsumeUploadsOnlyAcceptBooks(): void
    {
        $manager = $this->manager();
        $this->filesystem->dumpFile($this->dir.'/a.epub', 'book');
        $manager->uploadFilesToConsumeDirectory([new UploadedFile($this->dir.'/a.epub', 'A book.epub', test: true)]);
        self::assertFileExists($this->dir.'/books/consume/A book.epub');
        self::assertCount(1, iterator_to_array($manager->getAllBooksFiles(true)));

        $this->filesystem->dumpFile($this->dir.'/b.exe', 'binary');
        $this->expectException(\InvalidArgumentException::class);
        $manager->uploadFilesToConsumeDirectory([new UploadedFile($this->dir.'/b.exe', 'b.exe', test: true)]);
    }

    public function testCoverOfAnEpub(): void
    {
        $manager = $this->manager();
        $book = $this->placedBook('epub', $this->epub());

        $manager->extractCover($book);

        self::assertSame('png', $book->getImageExtension());
        self::assertSame('sea-stories-2-moby-dick.png', $book->getImageFilename());
        self::assertTrue($manager->coverExist($book));
        self::assertSame($this->image('png'), file_get_contents((string) $manager->getCoverFilename($book)));
    }

    public function testCoverOfAComicArchiveIsItsFirstImage(): void
    {
        $manager = $this->manager();
        $book = $this->placedBook('cbz', $this->comic(['pages/b.jpg' => 'jpg', 'pages/a.png' => 'png', 'notes.txt' => null]));

        $manager->extractCover($book);

        self::assertTrue($manager->coverExist($book));
        self::assertSame($this->image('png'), file_get_contents((string) $manager->getCoverFilename($book)));
        self::assertStringEndsWith('sea-stories-2-moby-dick.'.$book->getImageExtension(), (string) $book->getImageFilename());
    }

    public function testCoverOfAPdfIsItsFirstPage(): void
    {
        $manager = $this->manager();
        $book = $this->placedBook('pdf', $this->pdf(2));

        $manager->extractCover($book);

        self::assertSame('jpg', $book->getImageExtension());
        self::assertTrue($manager->coverExist($book));
    }

    public function testReaderPagesOfAComicArchive(): void
    {
        $manager = $this->manager();
        $book = $this->placedBook('cbz', $this->comic(['b/2.jpg' => 'jpg', 'a/1.png' => 'png', 'c/d/3.jpg' => 'jpg', 'readme.txt' => null]));

        $files = $manager->extractFilesToRead($book);

        self::assertSame([
            '/tmp/reader/'.UserFixture::USER_USERNAME.'/moby-dick-42-000.png',
            '/tmp/reader/'.UserFixture::USER_USERNAME.'/moby-dick-42-001.jpg',
            '/tmp/reader/'.UserFixture::USER_USERNAME.'/moby-dick-42-002.jpg',
        ], $files);
        foreach ($files as $file) {
            self::assertFileExists($this->dir.$file);
        }

        // Asked again, the pages are already there
        self::assertSame($files, $manager->extractFilesToRead($book));
    }

    public function testReaderPagesOfAPdf(): void
    {
        $manager = $this->manager();
        $book = $this->placedBook('pdf', $this->pdf(3));

        $files = $manager->extractFilesToRead($book);

        self::assertCount(3, $files);
        self::assertStringEndsWith('moby-dick-42-002.jpg', $files[2]);
    }

    private function manager(): BookFileSystemManager
    {
        $security = static::getContainer()->get(Security::class);
        self::assertInstanceOf(Security::class, $security);
        $slugger = static::getContainer()->get(SluggerInterface::class);
        self::assertInstanceOf(SluggerInterface::class, $slugger);

        return new BookFileSystemManager($security, $this->dir, '{authorFirst}/{author}/{serie}/{title}', '{serie}-{serieIndex}-{title}', $slugger, new NullLogger(), new BookImageExtractor(new NullLogger()));
    }

    private function book(string $extension): Book
    {
        $book = new Book();
        $book->setTitle('Moby Dick');
        $book->setAuthors(['Herman Melville']);
        $book->setSerie('Sea Stories');
        $book->setSerieIndex(2);
        $book->setExtension($extension);
        $book->setSlug('moby-dick');
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 42);

        return $book;
    }

    /**
     * A book whose file is at its calculated place.
     */
    private function placedBook(string $extension, string $content): Book
    {
        $book = $this->book($extension);
        $manager = $this->manager();
        $book->setBookPath($manager->getCalculatedFilePath($book, false));
        $book->setBookFilename($manager->getCalculatedFileName($book));
        $this->filesystem->dumpFile($manager->getCalculatedFilePath($book, true).$manager->getCalculatedFileName($book), $content);

        return $book;
    }

    private function image(string $format): string
    {
        $image = new \Imagick();
        $image->newImage(4, 6, $format === 'png' ? 'red' : 'blue');
        $image->setImageFormat($format);

        return $image->getImageBlob();
    }

    private function pdf(int $pages): string
    {
        $pdf = new \Imagick();
        for ($i = 0; $i < $pages; ++$i) {
            $pdf->newImage(20, 30, 'white');
            $pdf->setImageFormat('pdf');
        }

        return $pdf->getImagesBlob();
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

    private function epub(): string
    {
        $path = $this->dir.'/'.uniqid().'.epub';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');
        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0" encoding="UTF-8"?>
<package xmlns="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="id">
  <metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf">
    <dc:title>Moby Dick</dc:title><dc:creator>Herman Melville</dc:creator><dc:identifier id="id">test</dc:identifier><dc:language>en</dc:language>
    <meta name="cover" content="cover-image"/>
  </metadata>
  <manifest>
    <item id="cover-image" href="images/cover.png" media-type="image/png"/>
    <item id="chapter" href="chapter.xhtml" media-type="application/xhtml+xml"/>
  </manifest>
  <spine><itemref idref="chapter"/></spine>
</package>');
        $zip->addFromString('OEBPS/chapter.xhtml', '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>1</title></head><body><p>Call me Ishmael.</p></body></html>');
        $zip->addFromString('OEBPS/images/cover.png', $this->image('png'));
        $zip->close();

        return (string) file_get_contents($path);
    }
}
