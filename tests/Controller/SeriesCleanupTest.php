<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/**
 * Series pages and the librarian tools: the summary and health of a series, its volumes editor, the series cleanup page.
 * The test series "Health Test" has volumes 1, 2 and 4 (twice), titled T01…, and is also written "Health-Test".
 */
class SeriesCleanupTest extends WebTestCase
{
    private const string PREFIX = 'series-cleanup-test';
    private const string SERIE = 'Health Test';

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        foreach ([[1.0, 'T01'], [2.0, 'T02'], [4.0, 'T04'], [4.0, 'Duplicate four']] as $i => [$index, $title]) {
            $this->book($i, self::SERIE, $index, $title);
        }
        $this->book(9, 'Health-Test', 5.0, 'Other spelling');
        $this->em()->flush();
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
        parent::tearDown();
    }

    public function testSeriesPageSummaryAndHealth(): void
    {
        $crawler = $this->get('/series/'.self::SERIE, UserFixture::USER_USERNAME);

        self::assertSelectorTextContains('[data-series-summary]', '3 of 4 volumes');
        self::assertSelectorTextContains('[data-series-missing]', '3');
        self::assertSelectorExists('[data-series-next]');
        self::assertCount(1, $crawler->filter('[data-series-health] [data-series-issue="missing"]'));
        self::assertCount(1, $crawler->filter('[data-series-health] [data-series-issue="duplicate"]'));
        self::assertCount(1, $crawler->filter('[data-series-health] [data-series-issue="volume-titles"]'));

        // Readers see the summary, not the librarian tools
        $this->get('/series/'.self::SERIE, UserFixture::CHILD_USERNAME);
        self::assertSelectorNotExists('[data-series-health]');
    }

    public function testEditorSavesNumbersAndTitles(): void
    {
        $crawler = $this->get('/librarian/series/edit?name='.rawurlencode(self::SERIE), UserFixture::USER_USERNAME);
        self::assertCount(4, $crawler->filter('[data-series-editor-row]'));

        $form = $crawler->filter('[data-series-editor-save]')->form();
        $ids = $this->ids();
        $form['books['.$ids['T01'].'][title]'] = 'Le Tour de Gaule';
        $form['books['.$ids['Duplicate four'].'][index]'] = '3';
        $this->client->submit($form);
        self::assertResponseRedirects('/series/'.rawurlencode(self::SERIE));

        $this->em()->clear();
        self::assertSame('Le Tour de Gaule', $this->em()->find(Book::class, $ids['T01'])?->getTitle());
        self::assertSame(3.0, $this->em()->find(Book::class, $ids['Duplicate four'])?->getSerieIndex());

        // Books of another series are not touched, even when sent
        $other = $this->em()->getRepository(Book::class)->findOneBy(['title' => 'Other spelling']);
        self::assertInstanceOf(Book::class, $other);
        $this->client->request(Request::METHOD_POST, '/librarian/series/edit', [
            '_token' => $form->getValues()['_token'],
            'name' => self::SERIE,
            'books' => [(string) $other->getId() => ['title' => 'Hacked', 'index' => '1']],
        ]);
        $this->em()->clear();
        self::assertSame('Other spelling', $this->em()->find(Book::class, $other->getId())?->getTitle());
    }

    public function testCleanupPageMergesSpellings(): void
    {
        $crawler = $this->get('/librarian/series', UserFixture::USER_USERNAME);
        self::assertCount(1, $crawler->filter('[data-series-row="'.self::SERIE.'"]'));
        $group = $crawler->filter('[data-series-spellings*="Health-Test"]');
        self::assertCount(1, $group);

        $this->client->submit($group->filter('[data-series-merge]')->form());
        self::assertResponseRedirects('/librarian/series');

        $this->em()->clear();
        self::assertCount(5, $this->em()->getRepository(Book::class)->findBy(['serie' => self::SERIE]));
    }

    public function testOnlyLibrarians(): void
    {
        $this->get('/librarian/series', UserFixture::CHILD_USERNAME, 403);
        $this->get('/librarian/series/edit?name='.rawurlencode(self::SERIE), UserFixture::CHILD_USERNAME, 403);
    }

    private function get(string $url, string $username, int $status = 200): Crawler
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user);
        $crawler = $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseStatusCodeSame($status);

        return $crawler;
    }

    /**
     * @return array<string, int> title => id
     */
    private function ids(): array
    {
        $ids = [];
        foreach ($this->em()->getRepository(Book::class)->findBy(['serie' => self::SERIE]) as $book) {
            $ids[$book->getTitle()] = (int) $book->getId();
        }

        return $ids;
    }

    private function book(int $i, string $serie, float $index, string $title): void
    {
        $book = new Book();
        $book->setTitle($title);
        $book->setAuthors(['Series Tester']);
        $book->setSerie($serie);
        $book->setSerieIndex($index);
        $book->setExtension('epub');
        $book->setBookPath('');
        $book->setBookFilename(self::PREFIX.'-'.$i.'.epub');
        $book->setChecksum(md5(self::PREFIX.uniqid('', true)));
        $this->em()->persist($book);
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
