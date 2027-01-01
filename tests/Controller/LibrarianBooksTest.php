<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/**
 * The books to work on: the views, and the changes on the selected books. The test books are in two folders.
 */
class LibrarianBooksTest extends WebTestCase
{
    private const string PREFIX = 'librarian-books-test';

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->login(UserFixture::USER_USERNAME);
        for ($i = 1; $i <= 3; ++$i) {
            $this->book('Zz '.$i, $i < 3 ? 'zz-one/' : 'zz-two/', $i);
        }
        $this->em()->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->books() as $book) {
            $this->em()->remove($book);
        }
        $this->em()->flush();
        parent::tearDown();
    }

    public function testFormerAddress(): void
    {
        $this->client->request(Request::METHOD_GET, '/not-verified');
        self::assertResponseRedirects('/librarian/books', 301);
    }

    public function testBooksNotVerifiedByFolder(): void
    {
        $crawler = $this->list(['q' => 'zz écrivain']);
        self::assertSelectorTextContains('[data-worklist-view="not_verified"]', '3');
        self::assertSelectorTextContains('[data-worklist-view="all"]', 'Every book');
        self::assertSame(['Zz 1', 'Zz 2', 'Zz 3'], $this->titles($crawler));
        self::assertSame(['zz-one/', 'zz-two/'], $crawler->filter('[data-worklist-section]')->extract(['data-worklist-section']));
        self::assertStringContainsString('2 books', $crawler->filter('[data-worklist-section="zz-one/"]')->text());

        self::assertSame(['Zz 3'], $this->titles($this->list(['folder' => 'zz-two/'])));
        self::assertSame(['Zz 1', 'Zz 2', 'Zz 3'], $this->titles($this->list(['author' => 'ecrivain zz'])));
        self::assertSame([], $this->titles($this->list(['q' => 'zz', 'serie' => 'Never heard of'])));
        self::assertSelectorExists('[data-worklist-empty]');

        // Only the books with work of this kind
        self::assertSame(['Zz 1', 'Zz 2', 'Zz 3'], $this->titles($this->list(['q' => 'zz ecrivain', 'view' => 'missing_summary'])));
        self::assertSame(['Zz 3'], $this->titles($this->list(['q' => 'zz ecrivain', 'view' => 'missing_tags'])));
        // Every book, verified or not
        self::assertNotSame([], $this->titles($this->list(['q' => 'odyssey', 'view' => 'all'])));
    }

    public function testSorts(): void
    {
        $this->book('Zz 0', 'zz-two/', 7, 'Another Zz Ecrivain');
        $this->em()->flush();
        $titles = [
            'path' => ['Zz 1', 'Zz 2', 'Zz 3', 'Zz 0'],
            'title' => ['Zz 0', 'Zz 1', 'Zz 2', 'Zz 3'],
            'serie' => ['Zz 1', 'Zz 2', 'Zz 3', 'Zz 0'],
            'author' => ['Zz 0', 'Zz 1', 'Zz 2', 'Zz 3'],
        ];
        foreach ($titles as $sort => $expected) {
            self::assertSame($expected, $this->titles($this->list(['q' => 'zz ecrivain', 'sort' => $sort])), $sort);
        }
        // Remembered
        self::assertSame($titles['author'], $this->titles($this->list(['q' => 'zz ecrivain'])));
        // Unknown values: the default ones
        $crawler = $this->list(['q' => 'zz ecrivain', 'sort' => 'nonsense', 'view' => 'nonsense', 'page' => 99]);
        self::assertSame($titles['path'], $this->titles($crawler));
    }

    public function testChangeManyBooks(): void
    {
        $ids = $this->ids();
        $this->client->request(Request::METHOD_GET, '/librarian/books/ids', ['q' => 'zz ecrivain']);
        self::assertSame(['ids' => $ids], $this->json());

        self::assertSame(['done' => 3, 'failed' => []], $this->apply('add_tags', $ids, ['zz new']));
        $this->apply('remove_tags', $ids, ['Zz Tag']);
        self::assertSame([['Zz New'], ['Zz New'], ['Zz New']], array_map(static fn (Book $book): ?array => $book->getTags(), $this->books()));
        $this->apply('set_tags', $ids, ['Zz Other']);
        $this->apply('set_serie', $ids, ['Zz Series']);
        $this->apply('set_publisher', $ids, ['Zz Publisher']);
        $this->apply('set_authors', $ids, ['Zz Author', 'Other Author']);
        foreach ($this->books() as $book) {
            self::assertSame([['Zz Other'], 'Zz Series', 'Zz Publisher', ['Zz Author', 'Other Author']], [$book->getTags(), $book->getSerie(), $book->getPublisher(), $book->getAuthors()]);
        }

        $this->apply('verify', array_slice($ids, 0, 2), extra: ['last' => 1, 'before' => 5]);
        $crawler = $this->list(['q' => 'zz author']);
        self::assertSame(['Zz 3'], $this->titles($crawler));
        self::assertStringContainsString('7 books done', $crawler->text(), 'The batches before count too');
        $this->apply('unverify', $ids);
        self::assertCount(3, $this->titles($this->list(['q' => 'zz author'])));
    }

    public function testFailuresAreReported(): void
    {
        $ids = $this->ids();
        // No such file
        $result = $this->apply('covers', [$ids[0]], extra: ['last' => 1]);
        self::assertSame(0, $result['done']);
        self::assertIsArray($result['failed']);
        self::assertSame(['Zz 1'], array_column($result['failed'], 'title'));

        self::assertStringNotContainsString('books done', $this->list([])->text());

        $this->apply('add_tags', $ids, [' ']);
        self::assertResponseStatusCodeSame(400);
        $this->apply('nonsense', $ids);
        self::assertResponseStatusCodeSame(400);
        $this->apply('verify', range(1, 101));
        self::assertResponseStatusCodeSame(400);

        $this->client->request(Request::METHOD_POST, '/librarian/books/apply', ['_token' => 'wrong', 'action' => 'verify', 'ids' => $ids]);
        self::assertResponseStatusCodeSame(403);
        self::assertCount(3, $this->titles($this->list(['q' => 'zz ecrivain'])));
    }

    public function testVolumeNumberOfTheTitleIsSuggested(): void
    {
        $this->book('Zz Tome 12', 'zz-two/', 7);
        $this->em()->flush();
        $this->list(['q' => 'zz ecrivain']);
        self::assertSelectorTextContains('[data-live-action-param="acceptIndex"]', '12');
    }

    public function testEditionDialog(): void
    {
        $this->client->request(Request::METHOD_GET, '/librarian/books/'.$this->ids()[0].'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('dialog form input[value="Zz 1"]');
    }

    public function testOnlyAdministrators(): void
    {
        $ids = $this->ids();
        $this->login(UserFixture::CHILD_USERNAME);
        foreach (['/librarian/books', '/librarian/books/ids', '/librarian/books/'.$ids[0].'/edit'] as $url) {
            $this->client->request(Request::METHOD_GET, $url);
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request(Request::METHOD_POST, '/librarian/books/apply', ['action' => 'verify', 'ids' => $ids]);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param array<string, string|int> $query
     */
    private function list(array $query): Crawler
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/books', $query);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * @return list<string>
     */
    private function titles(Crawler $crawler): array
    {
        return array_values($crawler->filter('[data-worklist-book] input')->extract(['aria-label']));
    }

    /**
     * @param list<int> $ids
     * @param list<string> $values
     * @param array<string, int> $extra
     *
     * @return array<mixed>
     */
    private function apply(string $action, array $ids, array $values = [], array $extra = []): array
    {
        $token = $this->list(['view' => 'all'])->filter('[data-worklist-token-value]')->attr('data-worklist-token-value');
        $this->client->request(Request::METHOD_POST, '/librarian/books/apply', ['_token' => $token, 'action' => $action, 'ids' => $ids, 'values' => $values, ...$extra]);

        return $this->json();
    }

    /**
     * @return array<mixed>
     */
    private function json(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private function login(string $username): void
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertNotNull($user);
        $this->client->loginUser($user);
    }

    private function book(string $title, string $folder, int $index, string $author = 'Écrivain Zz'): void
    {
        $book = new Book();
        $book->setTitle($title);
        $book->setAuthors([$author]);
        $book->setSerie('Zz Test');
        $book->setSerieIndex($index);
        $book->setTags($index === 3 ? [] : ['Zz Tag']);
        $book->setExtension('epub');
        $book->setBookPath($folder);
        $book->setBookFilename(self::PREFIX.'-'.$index.'.epub');
        $book->setChecksum(md5(self::PREFIX.$index));
        $this->em()->persist($book);
    }

    /**
     * @return list<Book>
     */
    private function books(): array
    {
        $this->em()->clear();
        /** @var list<Book> $books */
        $books = $this->em()->getRepository(Book::class)->createQueryBuilder('book')
            ->where('book.bookFilename LIKE :prefix')->setParameter('prefix', self::PREFIX.'%')->orderBy('book.title')
            ->getQuery()->getResult();

        return $books;
    }

    /**
     * @return list<int>
     */
    private function ids(): array
    {
        return array_map(static fn (Book $book): int => (int) $book->getId(), $this->books());
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
