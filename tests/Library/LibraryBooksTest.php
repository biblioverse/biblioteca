<?php

declare(strict_types=1);

namespace App\Tests\Library;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\Library;
use App\Entity\User;
use App\Exception\BookAlreadyAdded;
use App\Library\Libraries;
use App\Library\LibraryMover;
use App\Library\SecretCipher;
use App\Library\Storage\StorageException;
use App\Library\Storage\StorageType;
use App\Library\Storage\StoredFile;
use App\Repository\BookRepository;
use App\Repository\UserRepository;
use App\Service\BookFileSystemManager;
use App\Service\BookManager;
use App\Tests\TemporaryLibraryTrait;
use App\Tests\TestCaseHelperTrait;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Books added, scanned, imported, renamed and moved in several libraries: the built-in one, a folder inside it
 * ("comics"), a folder elsewhere and a bucket.
 */
class LibraryBooksTest extends KernelTestCase
{
    use TemporaryLibraryTrait;
    use TestCaseHelperTrait;

    private string $dir;
    private FakeS3 $s3;
    private Libraries $libraries;
    private BookFileSystemManager $fileSystem;
    private BookManager $manager;
    private int $lastBook = 0;
    private string $errorLog = '';

    /** @var list<int> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        // php-ebook logs that these are not real books
        $this->errorLog = (string) ini_set('error_log', '/dev/null');
        $this->dir = sys_get_temp_dir().'/biblioteca-libraries-test-'.uniqid();
        (new Filesystem())->mkdir([$this->dir.'/books/consume', $this->dir.'/books/comics', $this->dir.'/covers', $this->dir.'/elsewhere']);
        $this->s3 = new FakeS3();
        $this->libraries = $this->librariesIn($this->dir, $this->s3->client());
        $this->fileSystem = $this->fileSystemManagerIn($this->dir, '{author}', '{title}', $this->libraries);
        $this->manager = new BookManager($this->fileSystem, $this->getEntityManager(), $this->getService(BookRepository::class), true, $this->libraries, new NullLogger());
        $last = $this->getEntityManager()->createQuery('SELECT MAX(b.id) FROM '.Book::class.' b')->getSingleScalarResult();
        $this->lastBook = is_numeric($last) ? (int) $last : 0;

        $user = $this->getService(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->getService(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->getService(EntityManagerInterface::class);
        $em->clear();
        foreach ($this->newBooks() as $book) {
            $em->remove($book);
        }
        $em->flush();
        foreach ($this->created as $id) {
            $library = $em->find(Library::class, $id);
            if ($library instanceof Library) {
                $em->remove($library);
            }
        }
        $em->flush();
        (new Filesystem())->remove($this->dir);
        ini_set('error_log', $this->errorLog);
        parent::tearDown();
    }

    public function testEachLibraryHasItsFormats(): void
    {
        $library = (new Library())->setName('Formats')->setPath($this->dir.'/elsewhere')->setFolderFormat('{authorFirst}/{author}')->setSerieFolderFormat('series/{serie-raw}')->setSerieFileFormat('{serieIndex}-{title}');
        $book = $this->book('Moby Dick');

        self::assertSame('herman-melville/moby-dick.epub', $this->calculated($book, $this->libraries->default()));
        self::assertSame('h/herman-melville/moby-dick.epub', $this->calculated($book, $library));
        $book->setSerie('Sea Stories');
        $book->setSerieIndex(2);
        self::assertSame('herman-melville/moby-dick.epub', $this->calculated($book, $this->libraries->default()));
        self::assertSame('series/Sea Stories/2-Moby-Dick.epub', str_replace('moby-dick', 'Moby-Dick', $this->calculated($book, $library)));

        // The titles come from the files
        $book->setSerie('../../../etc/./x');
        self::assertSame('series/etc/x/', $this->fileSystem->getCalculatedFilePath($book, $library));
    }

    public function testScanAddsEachFileOnceInItsLibrary(): void
    {
        $this->file('books/a/one.epub', 'one');
        $this->file('books/comics/two.cbz', 'two');
        $this->file('books/notes.txt', 'not a book');
        $this->file('books/.hidden/three.epub', 'hidden');
        $this->file('books/consume/four.epub', 'waiting');

        $this->scan($this->libraries->default());
        self::assertSame(['a/one.epub', 'comics/two.cbz'], $this->paths());

        // The comics get their own library: their books follow, without new ones
        $two = $this->bookAt('comics/two.cbz');
        $two->setSummary('Kept');
        $this->getEntityManager()->flush();
        $comics = $this->library('Comics', $this->dir.'/books/comics');
        self::assertSame(['comics/'], $this->libraries->nested($this->libraries->default()));
        $this->scan($comics);
        $this->scan($this->libraries->default());
        self::assertSame(['a/one.epub', 'two.cbz'], $this->paths());
        self::assertSame($comics, $two->getLibrary());
        self::assertSame('Kept', $two->getSummary());
        self::assertTrue($this->fileSystem->fileExist($two));

        $found = $this->libraries->containing($this->dir.'/books/comics/two.cbz');
        self::assertSame([$comics, 'two.cbz'], [$found['library'] ?? null, $found['path'] ?? null]);
    }

    public function testTheSameFileInTwoLibrariesIsOneBook(): void
    {
        $this->file('books/one.epub', 'one');
        $this->scan($this->libraries->default());
        $elsewhere = $this->library('Elsewhere', $this->dir.'/elsewhere');
        $this->file('elsewhere/copy.epub', 'one');

        self::assertStringContainsString('copy.epub', $this->scan($elsewhere));
        self::assertSame(['one.epub'], $this->paths());

        // Moved there by hand
        unlink($this->dir.'/books/one.epub');
        $this->scan($elsewhere);
        self::assertSame(['copy.epub'], $this->paths());
        self::assertSame($elsewhere, $this->bookAt('copy.epub')->getLibrary());
    }

    public function testImportIntoALibrary(): void
    {
        $elsewhere = $this->library('Elsewhere', $this->dir.'/elsewhere');
        $source = $this->file('books/consume/New one.epub', 'new one');
        $book = $this->manager->import(new \SplFileInfo($source), $elsewhere);

        self::assertSame($elsewhere, $book->getLibrary());
        self::assertFileExists($this->dir.'/elsewhere/'.$book->getFilePath());
        self::assertFileDoesNotExist($source);

        // The same file again is refused, and stays for the admin to decide
        $this->file('books/consume/again.epub', 'new one');
        try {
            $this->manager->import(new \SplFileInfo($this->dir.'/books/consume/again.epub'));
            self::fail('The book exists');
        } catch (BookAlreadyAdded $e) {
            self::assertSame($book, $e->book);
        }
        self::assertFileExists($this->dir.'/books/consume/again.epub');
    }

    public function testARemoteLibrary(): void
    {
        $remote = $this->remote();
        $this->s3->objects = ['shelf/x/remote.epub' => 'remote book'];
        $this->scan($remote);
        $book = $this->bookAt('x/remote.epub');
        self::assertSame(11, $book->getFileSize());
        self::assertSame(11, $this->fileSystem->getBookSize($book));
        self::assertTrue($this->fileSystem->isOnThisServer($book), 'Downloaded to read its metadata');

        // Scanned again: no download
        $this->s3->requests = [];
        $this->scan($remote);
        self::assertSame(['GET'], $this->s3->requests);

        // Replaced in the bucket
        $this->s3->objects['shelf/x/remote.epub'] = 'remote book, second edition';
        $this->scan($remote);
        self::assertSame(27, $book->getFileSize());
        self::assertSame(sha1('remote book, second edition'), $book->getChecksum());
        self::assertSame('remote book, second edition', file_get_contents($this->fileSystem->getBookFile($book)->getPathname()));

        // Renamed in the bucket
        self::assertTrue($this->fileSystem->needsRelocation($book));
        $this->fileSystem->renameFiles($book);
        self::assertSame(['shelf/'.$book->getFilePath() => 'remote book, second edition'], $this->s3->objects);
        self::assertFalse($this->fileSystem->needsRelocation($book));

        $this->fileSystem->deleteBookFiles($book);
        self::assertSame([], $this->s3->objects);
    }

    public function testABucketThatDoesNotAnswerHasNoMissingBooks(): void
    {
        $remote = $this->remote();
        self::assertSame([], $this->fileSystem->preloadLibraries());
        $this->s3->failures = ['GET' => 503, 'HEAD' => 503];
        self::assertArrayHasKey('Remote', $this->fileSystem->preloadLibraries());

        $book = $this->book('Moby Dick')->setLibrary($remote);
        $book->setBookPath('');
        $book->setBookFilename('a.epub');
        $this->expectException(StorageException::class);
        $this->fileSystem->fileExist($book);
    }

    public function testMovesBetweenLibraries(): void
    {
        $remote = $this->remote();
        $this->file('books/a/one.epub', 'one');
        $this->scan($this->libraries->default());
        $book = $this->bookAt('a/one.epub');
        $this->file('covers/a/one.jpg', 'cover');
        $book->setImagePath('a/');
        $book->setImageFilename('one.jpg');
        $book->setImageExtension('jpg');

        $this->mover()->move($book, $remote);
        self::assertSame($remote, $book->getLibrary());
        self::assertSame(['shelf/'.$book->getFilePath() => 'one'], $this->s3->objects);
        self::assertSame(3, $book->getFileSize());
        self::assertDirectoryDoesNotExist($this->dir.'/books/a');
        self::assertStringStartsWith('library-'.$remote->getId().'/', (string) $book->getImagePath());
        self::assertTrue($this->fileSystem->coverExist($book));

        // And back
        $this->mover()->move($book, $this->libraries->default());
        self::assertSame([], $this->s3->objects);
        self::assertNull($book->getFileSize());
        self::assertSame('one', file_get_contents($this->dir.'/books/'.$book->getFilePath()));
        self::assertTrue($this->fileSystem->coverExist($book));
    }

    public function testAFailedMoveKeepsTheBookWhereItIs(): void
    {
        $remote = $this->remote();
        $this->file('books/a/one.epub', 'one');
        $this->scan($this->libraries->default());
        $book = $this->bookAt('a/one.epub');
        $this->s3->failures = ['PUT' => 403];
        try {
            $this->mover()->move($book, $remote);
            self::fail('The bucket refused the file');
        } catch (StorageException) {
        }
        self::assertSame('a/one.epub', $book->getFilePath());
        self::assertSame($this->libraries->default(), $book->getLibrary());
        self::assertSame('one', file_get_contents($this->dir.'/books/a/one.epub'));
    }

    public function testMovesToTheLibraryItsFileIsAlreadyIn(): void
    {
        $this->file('books/comics/two.cbz', 'two');
        $this->scan($this->libraries->default());
        $book = $this->bookAt('comics/two.cbz');
        $comics = $this->library('Comics', $this->dir.'/books/comics');

        $this->mover()->move($book, $comics);
        self::assertSame(['two.cbz', $comics], [$book->getFilePath(), $book->getLibrary()]);
        self::assertSame('two', file_get_contents($this->dir.'/books/comics/two.cbz'));
    }

    private function mover(): LibraryMover
    {
        return new LibraryMover($this->libraries, $this->fileSystem, $this->getEntityManager(), new NullLogger());
    }

    private function scan(Library $library): string
    {
        $output = new BufferedOutput();
        $this->manager->scan($library, new SymfonyStyle(new ArrayInput([]), $output));

        return $output->fetch();
    }

    private function file(string $path, string $content): string
    {
        (new Filesystem())->dumpFile($this->dir.'/'.$path, $content);

        return $this->dir.'/'.$path;
    }

    private function library(string $name, string $path): Library
    {
        return $this->saved((new Library())->setName($name)->setPath($path));
    }

    private function remote(): Library
    {
        return $this->saved((new Library())->setName('Remote')->setType(StorageType::S3)->setEndpoint(FakeS3::ENDPOINT)->setBucket(FakeS3::BUCKET)->setPath('shelf')
            ->setAccessKey('access')->setSecretKey((new SecretCipher('test-secret'))->encrypt('secret')));
    }

    private function saved(Library $library): Library
    {
        $this->getEntityManager()->persist($library);
        $this->getEntityManager()->flush();
        $this->created[] = (int) $library->getId();

        return $library;
    }

    private function book(string $title): Book
    {
        $book = new Book();
        $book->setTitle($title);
        $book->setAuthors(['Herman Melville']);
        $book->setExtension('epub');

        return $book;
    }

    private function calculated(Book $book, Library $library): string
    {
        return $this->fileSystem->getCalculatedFilePath($book, $library).$this->fileSystem->getCalculatedFileName($book, $library);
    }

    private function bookAt(string $path): Book
    {
        $file = new StoredFile($path, 0);
        $book = $this->getService(BookRepository::class)->findOneBy(['bookPath' => $file->folder(), 'bookFilename' => $file->name()]);
        self::assertInstanceOf(Book::class, $book, $path);

        return $book;
    }

    /**
     * @return list<Book>
     */
    private function newBooks(): array
    {
        /** @var list<Book> $books */
        $books = $this->getService(BookRepository::class)->createQueryBuilder('b')->where('b.id > :last')->setParameter('last', $this->lastBook)->getQuery()->getResult();

        return $books;
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        $paths = array_map(static fn (Book $book): string => $book->getFilePath(), $this->newBooks());
        sort($paths);

        return $paths;
    }
}
