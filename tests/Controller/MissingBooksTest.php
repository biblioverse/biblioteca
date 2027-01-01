<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\InstanceConfiguration;
use App\Entity\MissingBook;
use App\Entity\User;
use App\Mcp\Tool\AddMissingBooksTool;
use App\Mcp\Tool\ListMissingBooksTool;
use App\Mcp\Tool\RemoveMissingBooksTool;
use App\Metadata\BookListMerger;
use App\Metadata\Series\IndexerLinks;
use App\Metadata\StandaloneMissingBooks;
use App\Repository\MissingBookRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The books to find: recorded by the MCP tools, shown to the librarians until the library has them.
 * The test series "Missing Test" has volumes 1 and 4.
 */
class MissingBooksTest extends WebTestCase
{
    private const string PREFIX = 'missing-books-test';
    private const string SERIE = 'Missing Test';

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->book(self::SERIE, 1.0);
        $this->book(self::SERIE, 4.0);
        $this->em()->flush();
        $this->actAs(UserFixture::USER_USERNAME);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($em->getRepository(Book::class)->findAll() as $book) {
            if (str_starts_with($book->getBookFilename(), self::PREFIX)) {
                $em->remove($book);
            }
        }
        $em->flush();
        $em->createQueryBuilder()->delete(MissingBook::class, 'm')->getQuery()->execute();
        $em->createQueryBuilder()->delete(InstanceConfiguration::class, 'c')->where('c.name IN (:names)')->setParameter('names', array_keys(IndexerLinks::SERVICES))->getQuery()->execute();
        parent::tearDown();
    }

    public function testRecordAndCorrect(): void
    {
        $result = $this->add([
            ['serieIndex' => 2, 'title' => ' The Second ', 'authors' => ['Jane Doe', ''], 'isbn' => '978-0-306-40615-7', 'year' => 1999, 'note' => 'First edition'],
            ['serieIndex' => 4, 'title' => 'Owned'],
            ['serieIndex' => 0, 'title' => 'No position'],
            ['serieIndex' => 3, 'title' => 'Invented ISBN', 'isbn' => '978-0-306-40615-8'],
            ['serieIndex' => 5],
            'nonsense',
        ], 'missing TEST');

        self::assertIsArray($result['recorded']);
        self::assertCount(1, $result['recorded']);
        self::assertIsArray($result['refused']);
        self::assertCount(5, $result['refused']);
        self::assertStringContainsString('/librarian/missing-books', is_string($result['url']) ? $result['url'] : '');

        $missing = $this->open();
        self::assertCount(1, $missing);
        self::assertSame(self::SERIE, $missing[0]->getSerie(), 'The spelling of the library');
        self::assertSame('The Second', $missing[0]->getTitle());
        self::assertSame(['Jane Doe'], $missing[0]->getAuthors());
        self::assertSame('9780306406157', $missing[0]->getIsbn());

        // Again: corrects the entry, keeps what is not given
        $this->add([['serieIndex' => 2, 'title' => 'Second', 'year' => 2001]]);
        $corrected = $this->open();
        self::assertCount(1, $corrected);
        self::assertSame($missing[0]->getId(), $corrected[0]->getId());
        self::assertSame('Second', $corrected[0]->getTitle());
        self::assertSame(2001, $corrected[0]->getYear());
        self::assertSame('First edition', $corrected[0]->getNote());
    }

    public function testUnknownSeriesIsRefused(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessageIsOrContains('No series');
        $this->add([['serieIndex' => 2, 'title' => 'Second']], 'Never heard of');
    }

    public function testStandaloneBooks(): void
    {
        $this->book(self::SERIE, 7.0, 'L\'Épée : une histoire');
        $this->em()->flush();

        $result = $this->add([
            ['title' => 'Alone', 'authors' => ['Doe, Jane'], 'year' => 1999, 'note' => 'Hardcover'],
            ['title' => 'Volume 1', 'authors' => ['Somebody Else']],
            ['title' => 'L’épée: une Histoire', 'authors' => ['TESTER, Missing']],
            ['title' => 'No author'],
            ['title' => 'Numbered', 'authors' => ['Jane Doe'], 'serieIndex' => 2],
        ], '');
        self::assertIsArray($result['recorded']);
        self::assertSame(['Alone', 'Volume 1'], array_column($result['recorded'], 'title'), 'The same title by another author is another book');
        self::assertSame([null, null], array_column($result['recorded'], 'serie'));
        self::assertIsArray($result['refused']);
        self::assertSame(['L’épée: une Histoire', 'No author', 'Numbered'], array_column($result['refused'], 'title'));
        self::assertStringContainsString('the library has this book', json_encode($result['refused'], JSON_THROW_ON_ERROR));

        // Again: corrects the entry
        $this->add([['title' => 'ALONE', 'authors' => ['Jane Doe'], 'year' => 2001]], '');
        $this->add([['serieIndex' => 2, 'title' => 'Second']]);
        $list = ($this->service(ListMissingBooksTool::class))();
        self::assertSame(3, $list['missing_book_count']);
        self::assertIsArray($list['missing_books']);
        self::assertSame(['ALONE', 'Volume 1', 'Second'], array_column($list['missing_books'], 'title'));
        self::assertSame([2001, null, null], array_column($list['missing_books'], 'year'));
        self::assertSame(['Hardcover', null, null], array_column($list['missing_books'], 'note'));
        self::assertSame(1, ($this->service(ListMissingBooksTool::class))(self::SERIE)['missing_book_count']);

        // Series merges leave them alone
        $this->service(BookListMerger::class)->mergeSeries(['Whatever'], self::SERIE);

        $this->login(UserFixture::USER_USERNAME);
        $this->client->request(Request::METHOD_GET, '/librarian/missing-books');
        self::assertSelectorExists('[data-missing-books="series"] [data-missing-serie]');
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/missing-books?tab=standalone');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-missing-books-summary]', '3 books to find: 1 to complete 1 series, 2 standalone.');
        self::assertSame(['Jane Doe', 'Somebody Else'], $crawler->filter('[data-missing-author]')->extract(['data-missing-author']));
        self::assertCount(2, $crawler->filter('[data-missing-standalone] [data-missing-book]'));
        self::assertSelectorTextContains('[data-missing-standalone] details', 'Hardcover');
        $this->client->request(Request::METHOD_GET, '/series/'.self::SERIE);
        self::assertResponseIsSuccessful();
        $this->client->request(Request::METHOD_GET, '/librarian/series');
        self::assertResponseIsSuccessful();

        // Added to the library: no longer missing
        $this->book('Another series', 1.0, 'Alone', 'Jane Doe');
        $this->em()->flush();
        self::assertSame(['Volume 1'], array_map(static fn (MissingBook $m): string => $m->getTitle(), $this->service(StandaloneMissingBooks::class)->findOpen()));
    }

    public function testListGapsAndRemove(): void
    {
        $list = $this->service(ListMissingBooksTool::class);
        self::assertSame([['serie' => self::SERIE, 'books' => 2, 'highest' => 4, 'number_count' => 2, 'numbers' => [2, 3]]], $list(self::SERIE)['gaps']);

        $this->add([['serieIndex' => 2, 'title' => 'Second'], ['serieIndex' => 3, 'title' => 'Third'], ['serieIndex' => 5, 'title' => 'Fifth']]);
        $result = $list(self::SERIE);
        self::assertSame([], $result['gaps'], 'Every number is identified');
        self::assertSame(3, $result['missing_book_count']);

        $id = (int) $this->open()[0]->getId();
        $removed = ($this->service(RemoveMissingBooksTool::class))([$id, 999999]);
        self::assertSame([999999], $removed['not_found']);
        self::assertSame([3.0, 5.0], $this->numbers());
    }

    public function testSeriesNamedWithANumber(): void
    {
        // PHP makes these names integer keys
        $this->book('19840', 3.0);
        $this->em()->flush();
        $this->add([['serieIndex' => 1, 'title' => 'First']], '19840');

        $gaps = ($this->service(ListMissingBooksTool::class))('19840')['gaps'];
        self::assertSame([['serie' => '19840', 'books' => 1, 'highest' => 3, 'number_count' => 1, 'numbers' => [2]]], $gaps);

        $this->login(UserFixture::USER_USERNAME);
        $this->client->request(Request::METHOD_GET, '/librarian/missing-books');
        self::assertSelectorExists('[data-missing-serie="19840"] a[href="/series/19840"]');
        $this->client->request(Request::METHOD_GET, '/librarian/series');
        self::assertResponseIsSuccessful();
    }

    public function testABookOfTheLibraryIsNoLongerMissing(): void
    {
        $this->add([['serieIndex' => 2, 'title' => 'Second'], ['serieIndex' => 5, 'title' => 'Fifth']]);
        $this->book(self::SERIE, 2.0);
        $this->em()->flush();

        self::assertSame([5.0], $this->numbers());
    }

    public function testMergedSeriesKeepTheirMissingBooks(): void
    {
        $this->book('Missing-Test', 1.0);
        $this->em()->flush();
        $this->add([['serieIndex' => 2, 'title' => 'Kept']]);
        $this->add([['serieIndex' => 2, 'title' => 'Dropped'], ['serieIndex' => 3, 'title' => 'Moved']], 'Missing-Test');

        $merger = $this->service(BookListMerger::class);
        $merger->mergeSeries(['Missing-Test'], self::SERIE, dryRun: true);
        self::assertCount(2, $this->service(MissingBookRepository::class)->findOpen('Missing-Test'));

        $merger->mergeSeries(['Missing-Test'], self::SERIE);
        self::assertSame(['Kept', 'Moved'], array_map(static fn (MissingBook $m): string => $m->getTitle(), $this->open()));
        self::assertCount(2, $this->service(MissingBookRepository::class)->findAll());
    }

    public function testOnlyAdministrators(): void
    {
        $this->actAs(UserFixture::CHILD_USERNAME);
        $calls = [
            fn (): array => $this->add([['serieIndex' => 2, 'title' => 'Second']]),
            fn (): array => ($this->service(ListMissingBooksTool::class))(),
            fn (): array => ($this->service(RemoveMissingBooksTool::class))([1]),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('A reader used a librarian tool');
            } catch (ToolCallException $e) {
                self::assertStringContainsString('Only an administrator', $e->getMessage());
            }
        }

        $this->login(UserFixture::CHILD_USERNAME);
        $this->client->request(Request::METHOD_GET, '/librarian/missing-books');
        self::assertResponseStatusCodeSame(403);
    }

    public function testPages(): void
    {
        $this->add([['serieIndex' => 2, 'title' => 'The <Second>', 'authors' => ['Jane Doe'], 'year' => 1999], ['serieIndex' => 2.5, 'title' => 'In between'], ['serieIndex' => 5, 'title' => 'Fifth']]);
        $this->login(UserFixture::USER_USERNAME);

        $crawler = $this->client->request(Request::METHOD_GET, '/series/'.self::SERIE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-series-summary]', '2 of 5 volumes');
        self::assertSelectorTextContains('[data-series-missing]', '2, 3, 5');
        $rows = $crawler->filter('[data-series-missing-book]');
        self::assertCount(3, $rows);
        self::assertStringContainsString('The <Second>', $rows->first()->text());
        self::assertStringContainsString('Jane Doe · 1999', $rows->first()->text());

        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/missing-books');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-missing-books-summary]', '3 books to find to complete 1 series.');
        self::assertCount(3, $crawler->filter('[data-missing-serie="'.self::SERIE.'"] [data-missing-book]'));
        self::assertCount(1, $crawler->filter('[data-missing-serie] a[href="/series/'.rawurlencode(self::SERIE).'"]'));

        $this->client->submit($crawler->filter('[data-missing-book-remove]')->first()->form());
        self::assertResponseRedirects('/librarian/missing-books?tab=series');
        self::assertSame([2.5, 5.0], $this->numbers());

        $id = $this->open()[0]->getId();
        $this->client->request(Request::METHOD_POST, '/librarian/missing-books/'.$id.'/remove', ['_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);

        // Readers see the gap as before, not what the librarians look for
        $this->login(UserFixture::CHILD_USERNAME);
        $this->client->request(Request::METHOD_GET, '/series/'.self::SERIE);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-series-missing-book]');
        self::assertSelectorTextContains('[data-series-summary]', '2 of 4 volumes');
    }

    public function testListOfManyMissingBooks(): void
    {
        $this->book('Another Missing', 2.0);
        $this->em()->flush();
        $this->add(array_map(static fn (int $number): array => ['serieIndex' => $number, 'title' => 'Title '.$number, 'authors' => ['Jane Doe']], [2, 3, 5, 6, 7, 9]));
        $this->add([['serieIndex' => 1, 'title' => 'Première']], 'Another Missing');
        $this->add([['title' => 'B', 'authors' => ['Jane Doe']], ['title' => 'A', 'authors' => ['Doe, Jane']], ['title' => 'C', 'authors' => ['Abel']]], '');
        $this->login(UserFixture::USER_USERNAME);

        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/missing-books?sort=most');
        self::assertSame([self::SERIE, 'Another Missing'], $crawler->filter('[data-missing-serie]')->extract(['data-missing-serie']));
        self::assertSelectorTextSame('[data-missing-numbers]', '2, 3, 5–7, 9');
        self::assertSelectorTextSame('[data-missing-owned]', '2 / 8');
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/missing-books');
        self::assertSame(['Another Missing', self::SERIE], $crawler->filter('[data-missing-serie]')->extract(['data-missing-serie']));

        // Searched without accents, in the books too
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/missing-books?q=premiere');
        self::assertSame(['Another Missing'], $crawler->filter('[data-missing-serie]')->extract(['data-missing-serie']));
        $this->client->request(Request::METHOD_GET, '/librarian/missing-books?q=nothing+like+that');
        self::assertSelectorExists('[data-missing-none]');

        // An author written in two ways is listed once
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/missing-books?tab=standalone');
        self::assertCount(2, $crawler->filter('[data-missing-author]'));
        self::assertSame('Abel', $crawler->filter('[data-missing-author]')->first()->attr('data-missing-author'));

        // The selected books are removed, and the list stays as it was
        $ids = array_map(static fn (MissingBook $missing): int => (int) $missing->getId(), array_slice($this->open(), 0, 4));
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/missing-books?sort=most');
        $form = $crawler->filter('[data-missing-remove-selected]')->form();
        $this->client->request(Request::METHOD_POST, $form->getUri(), ['_token' => 'wrong', 'ids' => $ids]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request(Request::METHOD_POST, $form->getUri(), ['_token' => $form->getPhpValues()['_token'], 'ids' => $ids]);
        self::assertResponseRedirects('/librarian/missing-books?tab=series&sort=most');
        self::assertSame([7.0, 9.0], $this->numbers());
    }

    public function testSearchLinks(): void
    {
        $this->add([['serieIndex' => 2, 'title' => 'Tout commence mal… (1/2)', 'authors' => ['Jane Doe', 'John Doe']], ['serieIndex' => 3, 'title' => 'T03']]);
        $this->login(UserFixture::USER_USERNAME);
        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/missing-books');
        self::assertCount(0, $crawler->filter('[data-missing-book-search]'));
        self::assertSelectorExists('[data-missing-books-setup]');

        // Not a web address: refused
        $crawler = $this->client->request(Request::METHOD_GET, '/configuration');
        $form = $crawler->filter('[data-indexers-save]')->form(['PROWLARR_URL' => 'javascript:alert(1)//{query}']);
        $this->client->submit($form);
        self::assertSame(['PROWLARR_URL' => '', 'JACKETT_URL' => ''], $this->service(IndexerLinks::class)->addresses());

        $crawler = $this->client->request(Request::METHOD_GET, '/configuration');
        $this->client->submit($crawler->filter('[data-indexers-save]')->form(['PROWLARR_URL' => 'http://nas:9696/', 'JACKETT_URL' => 'http://nas:9117/UI/Dashboard#search']));
        self::assertResponseRedirects('/configuration#indexers');

        $crawler = $this->client->request(Request::METHOD_GET, '/librarian/missing-books');
        self::assertSelectorNotExists('[data-missing-books-setup]');
        self::assertSame([
            'http://nas:9696/search?query=Tout%20commence%20mal%201%202%20Jane%20Doe',
            'http://nas:9696/search?query=Missing%20Test%202',
            // A title that is only a number is not worth a search
            'http://nas:9696/search?query=Missing%20Test%203',
        ], $crawler->filter('[data-missing-book-search="Prowlarr"] a')->extract(['href']));
        self::assertSame('http://nas:9117/UI/Dashboard#search=Missing%20Test%202', $crawler->filter('[data-missing-book-search="Jackett"] a[data-search-by="number"]')->attr('href'));
    }

    public function testSearchAddressWithAPlaceholder(): void
    {
        $links = IndexerLinks::forBook(new MissingBook('Tome 2.5', 'L’Épée', 2.5), ['Prowlarr' => 'https://example.org/search?query={query}&categories=7000']);

        self::assertSame(['Prowlarr' => ['number' => 'https://example.org/search?query=L%27%C3%89p%C3%A9e%202.5&categories=7000']], $links);

        $standalone = IndexerLinks::forBook(new MissingBook('1984')->setAuthors(['George Orwell']), ['Jackett' => 'http://nas/#search={query}']);
        self::assertSame(['Jackett' => ['title' => 'http://nas/#search=1984%20George%20Orwell']], $standalone);
    }

    /**
     * @param list<mixed> $books
     *
     * @return array<string, mixed>
     */
    private function add(array $books, string $serie = self::SERIE): array
    {
        return ($this->service(AddMissingBooksTool::class))($books, $serie);
    }

    /**
     * @return list<MissingBook>
     */
    private function open(): array
    {
        return $this->service(MissingBookRepository::class)->findOpen(self::SERIE);
    }

    /**
     * @return list<float>
     */
    private function numbers(): array
    {
        return $this->service(MissingBookRepository::class)->openNumbers(self::SERIE);
    }

    private function user(string $username): User
    {
        $user = $this->service(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    /** For the tools called without a request */
    private function actAs(string $username): void
    {
        $user = $this->user($username);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'mcp', $user->getRoles()));
    }

    private function login(string $username): void
    {
        $this->client->loginUser($this->user($username));
    }

    private function book(string $serie, float $index, ?string $title = null, string $author = 'Missing Tester'): void
    {
        $book = new Book();
        $book->setTitle($title ?? 'Volume '.$index);
        $book->setAuthors([$author]);
        $book->setSerie($serie);
        $book->setSerieIndex($index);
        $book->setExtension('epub');
        $book->setBookPath('');
        $book->setBookFilename(self::PREFIX.'-'.$serie.'-'.$index.'.epub');
        $book->setChecksum(md5(self::PREFIX.uniqid('', true)));
        $this->em()->persist($book);
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = static::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
