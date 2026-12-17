<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\BookFiles\BookImageExtractor;
use App\Service\BookFiles\Relocation;
use App\Service\BookFileSystemManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * The books not where the naming format puts them, on a temporary library: the fixtures' files are not there, so
 * they are "missing", and the test book is the one to move.
 */
class RelocationTest extends KernelTestCase
{
    private string $dir;
    private Book $book;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->dir = sys_get_temp_dir().'/biblioteca-relocation-test-'.uniqid();
        (new Filesystem())->dumpFile($this->dir.'/books/consume/Some File.epub', 'book');

        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $tokenStorage = static::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $book = new Book();
        $book->setTitle('Relocation Test');
        $book->setAuthors(['Relocation Tester']);
        $book->setExtension('epub');
        $book->setBookPath('consume/');
        $book->setBookFilename('Some File.epub');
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
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    public function testScanMoveAndCleanUp(): void
    {
        $relocation = $this->relocation();

        $scan = $relocation->scan();
        self::assertCount(1, $scan['misplaced']);
        self::assertSame((int) $this->book->getId(), $scan['misplaced'][0]['id']);
        self::assertSame(['consume/Some File.epub', 'r/relocation-tester/relocation-test/relocation-test.epub'], [$scan['misplaced'][0]['current'], $scan['misplaced'][0]['expected']]);
        self::assertSame($scan['books'] - 1, count($scan['missing']));

        $result = $relocation->relocate([(int) $this->book->getId()]);
        self::assertSame(['moved' => 1, 'failed' => []], $result);
        self::assertFileExists($this->dir.'/books/r/relocation-tester/relocation-test/relocation-test.epub');
        self::assertSame([], $relocation->scan()['misplaced'], 'The kept scan no longer lists the moved book');

        $relocation->removeEmptyFolders();
        self::assertDirectoryDoesNotExist($this->dir.'/books/consume');

        // Scanned again from the database: still in place
        self::assertSame([], $relocation->scan(refresh: true)['misplaced']);
    }

    private function relocation(): Relocation
    {
        $container = static::getContainer();
        $security = $container->get(Security::class);
        $slugger = $container->get(SluggerInterface::class);
        $clock = $container->get(ClockInterface::class);
        self::assertInstanceOf(Security::class, $security);
        self::assertInstanceOf(SluggerInterface::class, $slugger);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $fileSystem = new BookFileSystemManager($security, $this->dir, '{authorFirst}/{author}/{title}', '{title}', $slugger, new NullLogger(), new BookImageExtractor(new NullLogger()));

        return new Relocation($this->em(), $fileSystem, new ArrayAdapter(), $clock);
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
