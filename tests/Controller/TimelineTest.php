<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\User;
use App\Enum\ReadStatus;
use App\Service\ReadingTimeline;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The reading timeline: one page loading the next books by chunks, grouped by month.
 * A dedicated user finishes 30 books in March 2026, 8 in November 2025 and 2 without a date.
 */
class TimelineTest extends WebTestCase
{
    private const string PREFIX = 'timeline-test';

    private KernelBrowser $client;
    private User $user;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();

        $this->user = new User();
        $this->user->setUsername(self::PREFIX.'-'.uniqid());
        $this->user->setPassword('-');
        $this->user->setRoles(['ROLE_USER']);
        $this->em()->persist($this->user);

        $dates = [
            ...array_fill(0, 30, '2026-03-10'),
            ...array_fill(0, 8, '2025-11-05'),
            null,
            null,
        ];
        foreach ($dates as $index => $date) {
            $book = new Book();
            $book->setTitle(self::PREFIX.' '.$index);
            $book->setAuthors(['Timeline']);
            $book->setExtension('epub');
            $book->setBookFilename(self::PREFIX.'-'.$index.'.epub');
            $book->setBookPath('');
            $book->setChecksum(md5(self::PREFIX.uniqid('', true)));
            $this->em()->persist($book);

            $interaction = new BookInteraction();
            $interaction->setUser($this->user);
            $interaction->setBook($book);
            $interaction->setReadStatus(ReadStatus::Finished);
            $interaction->setFinishedDate($date === null ? null : new \DateTimeImmutable($date));
            // The first book is rated
            $interaction->setRating($index === 0 ? 4 : null);
            $this->em()->persist($interaction);
        }
        $this->em()->flush();
        // Pages load the books from the database, not these instances (their interactions collections are empty)
        $this->em()->clear();
        $user = $this->em()->find(User::class, $this->user->getId());
        self::assertInstanceOf(User::class, $user);
        $this->user = $user;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($em->getRepository(BookInteraction::class)->findBy(['user' => $this->user->getId()]) as $interaction) {
            $em->remove($interaction->getBook());
            $em->remove($interaction);
        }
        $user = $em->find(User::class, $this->user->getId());
        if ($user instanceof User) {
            $em->remove($user);
        }
        $em->flush();
        parent::tearDown();
    }

    public function testChunksAreGroupedByMonth(): void
    {
        $timeline = $this->timeline();

        $first = $timeline->chunk($this->user, 'all', 0);
        self::assertSame(ReadingTimeline::PER_PAGE, $first['nextOffset']);
        self::assertSame(['2026-03', '2025-11'], array_column($first['groups'], 'key'));
        self::assertSame([30, 6], array_map(static fn (array $group): int => count($group['items']), $first['groups']));
        self::assertSame([true, true], array_column($first['groups'], 'yearStart'));
        self::assertSame([false, false], array_column($first['groups'], 'continues'));

        // The next chunk ends November 2025 (no new year or month heading), then the books without a date
        $second = $timeline->chunk($this->user, 'all', ReadingTimeline::PER_PAGE);
        self::assertNull($second['nextOffset']);
        self::assertSame(['2025-11', 'none'], array_column($second['groups'], 'key'));
        self::assertSame([2, 2], array_map(static fn (array $group): int => count($group['items']), $second['groups']));
        self::assertSame([false, true], array_column($second['groups'], 'yearStart'));
        self::assertSame([true, false], array_column($second['groups'], 'continues'));
    }

    public function testCountsAndYearOffsets(): void
    {
        $timeline = $this->timeline();
        $counts = $timeline->countPerYear($this->user, 'all');

        self::assertSame([2026 => 30, 2025 => 8, '' => 2], $counts);
        self::assertSame(30, $timeline->offsetOfYear($counts, 2025));
        self::assertSame(38, $timeline->offsetOfYear($counts, ''));
        self::assertSame([], $timeline->countPerYear($this->user, 'comic'));
    }

    public function testPageAndNextChunks(): void
    {
        $this->client->loginUser($this->user);

        $crawler = $this->client->request(Request::METHOD_GET, '/timeline');
        self::assertResponseIsSuccessful();
        self::assertCount(ReadingTimeline::PER_PAGE, $crawler->filter('[data-timeline-grid] [data-book-card]'));
        self::assertCount(2, $crawler->filter('[data-timeline-year]'));
        self::assertCount(1, $crawler->filter('[data-book-card] [data-book-rating="4"]'));
        $next = $crawler->filter('[data-controller="timeline"]')->attr('data-timeline-next-value');
        self::assertNotEmpty($next);

        $crawler = $this->client->request(Request::METHOD_GET, (string) $next);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Timeline-Next', '');
        self::assertCount(4, $crawler->filter('[data-book-card]'));
        self::assertCount(1, $crawler->filter('[data-timeline-group="2025-11"][data-continues]'));
        self::assertCount(1, $crawler->filter('[data-timeline-year="none"]'));

        // Opening the timeline at a year starts with its first book
        $crawler = $this->client->request(Request::METHOD_GET, '/timeline?year=2025');
        self::assertResponseIsSuccessful();
        self::assertSame('2025', $crawler->filter('[data-timeline-year]')->first()->attr('data-timeline-year'));
    }

    public function testFormerUrlsRedirect(): void
    {
        $this->client->loginUser($this->user);

        $this->client->request(Request::METHOD_GET, '/timeline/book/2023');
        self::assertResponseRedirects('/timeline?type=book&year=2023', 301);

        $this->client->request(Request::METHOD_GET, '/timeline/all/null');
        self::assertResponseRedirects('/timeline?year=none', 301);
    }

    private function timeline(): ReadingTimeline
    {
        $timeline = static::getContainer()->get(ReadingTimeline::class);
        self::assertInstanceOf(ReadingTimeline::class, $timeline);

        return $timeline;
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
