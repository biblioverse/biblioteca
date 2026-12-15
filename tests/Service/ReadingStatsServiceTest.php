<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\User;
use App\Enum\ReadingList;
use App\Enum\ReadStatus;
use App\Repository\UserRepository;
use App\Service\ReadingStatsService;
use App\Tests\TestClock;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ReadingStatsServiceTest extends KernelTestCase
{
    private const string AUTHOR = 'reading-stats-test';

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock()->setTime(new \DateTimeImmutable('2026-06-15 12:00:00'));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->clock()->setTime(null);
        $this->em()->clear();
        foreach ($this->em()->getRepository(Book::class)->findAll() as $book) {
            if (!str_starts_with($book->getTitle(), self::AUTHOR)) {
                continue;
            }
            foreach ($book->getBookInteractions() as $interaction) {
                $this->em()->remove($interaction);
            }
            $this->em()->remove($book);
        }
        $this->em()->flush();
        parent::tearDown();
    }

    public function testCountsBooksPerPeriod(): void
    {
        $user = $this->user();
        $service = self::getContainer()->get(ReadingStatsService::class);
        self::assertInstanceOf(ReadingStatsService::class, $service);
        $before = $service->getStats($user);

        $this->interaction($user, ReadStatus::Finished, '2026-03-10');
        $this->interaction($user, ReadStatus::Finished, '2026-06-01');
        $this->interaction($user, ReadStatus::Finished, '2025-05-01'); // last year, before June 15th
        $this->interaction($user, ReadStatus::Finished, '2025-09-01'); // last year, after June 15th: only in the chart
        $this->interaction($user, ReadStatus::Started);
        $this->interaction($user, ReadStatus::NotStarted, readingList: ReadingList::ToRead);
        $this->interaction($user, ReadStatus::Finished, '2026-04-01', ReadingList::ToRead); // finished: not "to read" any more
        $this->em()->flush();

        $after = $service->getStats($user);

        self::assertSame(7, $after['libraryCount'] - $before['libraryCount']);
        self::assertSame(3, $after['finishedThisYear'] - $before['finishedThisYear']);
        self::assertSame(1, $after['finishedLastYearSamePeriod'] - $before['finishedLastYearSamePeriod']);
        self::assertSame(1, $after['inProgress'] - $before['inProgress']);
        self::assertSame(1, $after['toRead'] - $before['toRead']);

        self::assertCount(12, $after['months']);
        self::assertSame('2025-07', $after['months'][0]['date']->format('Y-m'));
        self::assertSame('2026-06', $after['months'][11]['date']->format('Y-m'));
        $added = [];
        foreach ($after['months'] as $index => $month) {
            $added[$month['date']->format('Y-m')] = $month['count'] - $before['months'][$index]['count'];
        }
        self::assertSame(['2025-09' => 1, '2026-03' => 1, '2026-04' => 1, '2026-06' => 1], array_filter($added, static fn (int $count): bool => $count !== 0));
    }

    private function interaction(User $user, ReadStatus $status, ?string $finished = null, ReadingList $readingList = ReadingList::NotDefined): void
    {
        $book = new Book();
        $book->setTitle(self::AUTHOR.' '.uniqid());
        $book->setAuthors([self::AUTHOR]);
        $book->setExtension('epub');
        $book->setBookFilename(uniqid().'.epub');
        $book->setBookPath('');
        $book->setChecksum(md5(uniqid('', true)));
        $this->em()->persist($book);

        $interaction = new BookInteraction();
        $interaction->setUser($user);
        $interaction->setBook($book);
        $interaction->setReadStatus($status);
        $interaction->setReadingList($readingList);
        $interaction->setFinishedDate($finished === null ? null : new \DateTimeImmutable($finished));
        $this->em()->persist($interaction);
    }

    private function user(): User
    {
        $repository = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $repository);
        $user = $repository->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function clock(): TestClock
    {
        $clock = self::getContainer()->get(TestClock::class);
        self::assertInstanceOf(TestClock::class, $clock);

        return $clock;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
