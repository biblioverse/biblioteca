<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Book;
use App\Entity\Library;
use App\Repository\BookRepository;
use App\Tests\TestCaseHelperTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The commands on two libraries in temporary folders.
 */
class LibraryCommandsTest extends KernelTestCase
{
    use TestCaseHelperTrait;

    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->dir = sys_get_temp_dir().'/biblioteca-library-commands-'.uniqid();
        // A PDF that cannot be read is still a book, named after its file
        (new Filesystem())->dumpFile($this->dir.'/novels/zz novel.pdf', 'novel');
        (new Filesystem())->dumpFile($this->dir.'/novels/zz comic.cbz', 'comic');
        (new Filesystem())->mkdir($this->dir.'/comics');
        foreach (['Zz Novels' => '/novels', 'Zz Comics' => '/comics'] as $name => $path) {
            $this->getEntityManager()->persist((new Library())->setName($name)->setPath($this->dir.$path));
        }
        $this->getEntityManager()->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->getEntityManager();
        $em->clear();
        $libraries = $em->getRepository(Library::class)->findBy(['name' => ['Zz Novels', 'Zz Comics']]);
        foreach ($this->getService(BookRepository::class)->findBy(['library' => $libraries]) as $book) {
            $em->remove($book);
        }
        $em->flush();
        array_map($em->remove(...), $libraries);
        $em->flush();
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    public function testScanMoveAndCleanUp(): void
    {
        $this->runConsole('books:scan', ['--library' => 'Zz Novels']);
        self::assertSame(['zz comic.cbz', 'zz novel.pdf'], $this->paths('Zz Novels'));

        $output = $this->runConsole('books:move', ['from' => 'Zz Novels', 'to' => 'Zz Comics', '--extension' => ['cbz']]);
        self::assertStringContainsString('1 books to move', $output);
        self::assertSame([], $this->paths('Zz Comics'), 'Only a dry run');

        $this->runConsole('books:move', ['from' => 'Zz Novels', 'to' => 'Zz Comics', '--extension' => ['cbz'], '--force' => true]);
        self::assertSame(['zz novel.pdf'], $this->paths('Zz Novels'));
        self::assertCount(1, $this->paths('Zz Comics'));
        self::assertFileExists($this->dir.'/comics/'.$this->paths('Zz Comics')[0]);
        self::assertFileDoesNotExist($this->dir.'/novels/zz comic.cbz');

        // The disk of a library is not mounted: its books are not orphans
        (new Filesystem())->rename($this->dir.'/comics', $this->dir.'/unmounted');
        $output = $this->runConsole('books:cleanup', ['--delete' => true]);
        self::assertStringContainsString('"Zz Comics" are not checked', $output);
        self::assertCount(1, $this->paths('Zz Comics'));
        self::assertStringContainsString('cannot be read', $this->runConsole('books:relocate', []));

        // One of its books is really gone
        unlink($this->dir.'/novels/zz novel.pdf');
        $this->runConsole('books:cleanup', ['--delete' => true]);
        self::assertSame([], $this->paths('Zz Novels'));
        self::assertCount(1, $this->paths('Zz Comics'));
    }

    public function testBooksOfAReadOnlyLibraryStay(): void
    {
        $this->runConsole('books:scan', ['--library' => 'Zz Novels']);
        $this->getEntityManager()->getRepository(Library::class)->findOneBy(['name' => 'Zz Novels'])?->setRelocation(false);
        $this->getEntityManager()->flush();

        $this->runConsole('books:move', ['from' => 'Zz Novels', 'to' => 'Zz Comics', '--force' => true], 1);
        $this->runConsole('books:move', ['from' => 'Zz Comics', 'to' => 'Zz Novels', '--force' => true], 1);
        $this->runConsole('books:relocate', []);
        self::assertSame(['zz comic.cbz', 'zz novel.pdf'], $this->paths('Zz Novels'));
        self::assertFileExists($this->dir.'/novels/zz comic.cbz');
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runConsole(string $command, array $input, int $status = 0): string
    {
        self::assertInstanceOf(KernelInterface::class, self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find($command));
        self::assertSame($status, $tester->execute($input), $tester->getDisplay());

        return $tester->getDisplay();
    }

    /**
     * @return list<string>
     */
    private function paths(string $library): array
    {
        $this->getEntityManager()->clear();
        $library = $this->getEntityManager()->getRepository(Library::class)->findOneBy(['name' => $library]);
        $paths = array_map(static fn (Book $book): string => $book->getFilePath(), $this->getService(BookRepository::class)->findBy(['library' => $library]));
        sort($paths);

        return $paths;
    }
}
