<?php

declare(strict_types=1);

namespace App\Tests\Service\Home;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\User;
use App\Enum\ReadingList;
use App\Enum\ReadStatus;
use App\EventListener\BookGroupsCache;
use App\Service\Home\HomeFeed;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class HomeFeedTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->entityManager->createQueryBuilder()->delete(BookInteraction::class, 'i')->getQuery()->execute();
        $this->entityManager->createQueryBuilder()->update(Book::class, 'b')->set('b.tags', ':none')->where('b.id IN (7, 8)')->setParameter('none', null)->getQuery()->execute();
        self::getContainer()->get(BookGroupsCache::class)->clear();
        parent::tearDown();
    }

    public function testTheBooksBeingReadComeLastReadFirst(): void
    {
        $user = $this->user(UserFixture::USER_USERNAME);
        $this->interaction($user, 1, ReadStatus::Started, updated: '-3 days');
        $this->interaction($user, 2, ReadStatus::Started, updated: '-1 day');
        $this->interaction($user, 6, ReadStatus::Started, ReadingList::Ignored);
        $this->entityManager->flush();

        $reading = $this->feed()->continueReading($user);

        self::assertSame([2, 1], array_map(static fn (BookInteraction $interaction): ?int => $interaction->getBook()->getId(), $reading));
    }

    public function testUpNextGivesTheNextVolumeThenTheReadingList(): void
    {
        $user = $this->user(UserFixture::USER_USERNAME);
        $this->interaction($user, 3, ReadStatus::Finished);
        $this->interaction($user, 6, ReadStatus::NotStarted, ReadingList::ToRead);
        $this->entityManager->flush();

        $upNext = $this->feed()->upNext($user);

        self::assertSame([[4, 'series'], [6, 'list']], array_map(static fn (array $entry): array => [$entry['book']->getId(), $entry['reason']], $upNext));
        self::assertSame('2', $upNext[0]['index'] ?? null);
        self::assertSame('test', $upNext[0]['serie'] ?? null);
    }

    public function testASeriesWaitsWhileItsNextVolumeIsBeingRead(): void
    {
        $user = $this->user(UserFixture::USER_USERNAME);
        $this->interaction($user, 3, ReadStatus::Finished);
        $this->interaction($user, 4, ReadStatus::Started);
        $this->entityManager->flush();

        self::assertSame([], $this->feed()->upNext($user, [4]));
    }

    public function testUpNextOnlyOffersTheBooksTheReaderMaySee(): void
    {
        // Moby Dick (#1 of "test") is for adults: the child continues with #2
        $child = $this->user(UserFixture::CHILD_USERNAME);
        $this->interaction($child, 5, ReadStatus::Finished);
        $this->entityManager->flush();

        $upNext = $this->feed()->upNext($child);

        self::assertSame([4], array_map(static fn (array $entry): ?int => $entry['book']->getId(), $upNext));
    }

    public function testNewBooksInTheGenresTheReaderReadsAreSuggested(): void
    {
        $user = $this->user(UserFixture::USER_USERNAME);
        foreach ([7, 8] as $id) {
            $this->book($id)->setTags(['Monster']);
        }
        $this->interaction($user, 6, ReadStatus::Finished);
        $this->interaction($user, 7, ReadStatus::Finished);
        $this->entityManager->flush();
        self::getContainer()->get(BookGroupsCache::class)->clear();

        $upNext = $this->feed()->upNext($user);

        self::assertSame([[8, 'genre', 'Monster']], array_map(static fn (array $entry): array => [$entry['book']->getId(), $entry['reason'], $entry['tag'] ?? null], $upNext));
    }

    private function feed(): HomeFeed
    {
        return self::getContainer()->get(HomeFeed::class);
    }

    private function user(string $username): User
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function book(int $id): Book
    {
        $book = $this->entityManager->find(Book::class, $id);
        self::assertInstanceOf(Book::class, $book);

        return $book;
    }

    private function interaction(User $user, int $bookId, ReadStatus $status, ReadingList $list = ReadingList::NotDefined, string $updated = 'now'): void
    {
        $interaction = new BookInteraction();
        $interaction->setUser($user)->setBook($this->book($bookId))->setReadStatus($status)->setReadingList($list);
        $interaction->setReadPages($status === ReadStatus::Started ? 10 : null);
        $interaction->setUpdated(new \DateTimeImmutable($updated));
        if ($status === ReadStatus::Finished) {
            $interaction->setFinishedDate(new \DateTimeImmutable());
        }
        $this->entityManager->persist($interaction);
    }
}
