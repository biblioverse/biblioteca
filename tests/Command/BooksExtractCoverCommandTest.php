<?php

namespace App\Tests\Command;

use App\Entity\Book;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

class BooksExtractCoverCommandTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    /** @var list<Book> */
    private array $books = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->books as $book) {
            $this->entityManager->remove($book);
        }
        $this->entityManager->flush();
        parent::tearDown();
    }

    public function testOnlyBooksWithTheExtension(): void
    {
        $this->createBook('missing/', 'missing.djvu', 'djvu');
        $this->createBook('missing/', 'missing.epub', 'epub');

        $tester = $this->execute(['book-id' => 'all', '--extension' => '.DJVU']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $output = $tester->getDisplay();
        self::assertStringContainsString('Processing: 1 book(s)', $output);
        self::assertStringContainsString('missing/missing.djvu', $output);
        self::assertStringNotContainsString('missing/missing.epub', $output);
    }

    public function testReportsBooksWhoseFileHasNoCover(): void
    {
        $book = $this->createBook('', 'fake-Dracula.epub', 'epub');

        $tester = $this->execute(['book-id' => (string) $book->getId()]);

        $tester->assertCommandIsSuccessful();
        $output = $tester->getDisplay();
        self::assertStringContainsString('1 book(s) still have no cover', $output);
        self::assertStringContainsString('fake-Dracula.epub', $output);
        self::assertNull($book->getImageFilename());
    }

    /**
     * @param array<string, string> $input
     */
    private function execute(array $input): CommandTester
    {
        self::assertInstanceOf(KernelInterface::class, self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('books:extract-cover'));
        $tester->execute($input);

        return $tester;
    }

    private function createBook(string $path, string $filename, string $extension): Book
    {
        $book = new Book();
        $book->setTitle('Extract Cover Test');
        $book->setBookPath($path);
        $book->setBookFilename($filename);
        $book->setExtension($extension);
        $book->setChecksum('test-checksum-'.uniqid());
        $book->addAuthor('Test Author');

        $this->entityManager->persist($book);
        $this->entityManager->flush();
        $this->books[] = $book;

        return $book;
    }
}
