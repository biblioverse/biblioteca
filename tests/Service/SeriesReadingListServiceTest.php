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
use App\Service\BookProgressionService;
use App\Service\SeriesReadingListService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class SeriesReadingListServiceTest extends KernelTestCase
{
    private const string SERIE = 'reading-list-test-serie';

    /** @var array<int, Book> books by serie index */
    private array $books = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        foreach ([1, 2, 3, 4] as $index) {
            $book = new Book();
            $book->setTitle(self::SERIE.' '.$index);
            $book->setAuthors(['Reading List']);
            $book->setExtension('epub');
            $book->setBookFilename('reading-list-'.$index.'.epub');
            $book->setBookPath('');
            $book->setChecksum(md5(self::SERIE.$index));
            $book->setSerie(self::SERIE);
            $book->setSerieIndex($index);
            $this->em()->persist($book);
            $this->books[$index] = $book;
        }
        $this->em()->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->em()->clear();
        $books = $this->em()->getRepository(Book::class)->findBy(['serie' => self::SERIE]);
        foreach ($books as $book) {
            foreach ($book->getBookInteractions() as $interaction) {
                $this->em()->remove($interaction);
            }
            $this->em()->remove($book);
        }
        $this->em()->flush();
        parent::tearDown();
    }

    public function testQueuesNextBook(): void
    {
        $user = $this->user(UserFixture::USER_USERNAME);

        $next = $this->service()->queueNextInSerie($this->books[1], $user);

        self::assertSame($this->books[2], $next);
        self::assertSame(ReadingList::ToRead, $this->books[2]->getLastInteraction($user)?->getReadingList());
        self::assertNull($this->books[3]->getLastInteraction($user), 'Only the next book is queued');
    }

    public function testSkipsFinishedAndIgnoredBooks(): void
    {
        $user = $this->user(UserFixture::USER_USERNAME);
        $this->interaction($this->books[2], $user)->setReadStatus(ReadStatus::Finished);
        $this->interaction($this->books[3], $user)->setReadingList(ReadingList::Ignored);

        $next = $this->service()->queueNextInSerie($this->books[1], $user);

        self::assertSame($this->books[4], $next);
    }

    public function testNothingWhenNextIsAlreadyQueuedOrStarted(): void
    {
        $user = $this->user(UserFixture::USER_USERNAME);
        $this->interaction($this->books[2], $user)->setReadStatus(ReadStatus::Started);

        self::assertNull($this->service()->queueNextInSerie($this->books[1], $user));
        self::assertNull($this->books[3]->getLastInteraction($user));
    }

    public function testNothingAfterTheLastBookOrWithoutSerie(): void
    {
        $user = $this->user(UserFixture::USER_USERNAME);

        self::assertNull($this->service()->queueNextInSerie($this->books[4], $user));

        $this->books[1]->setSerieIndex(null);
        self::assertNull($this->service()->queueNextInSerie($this->books[1], $user));
    }

    public function testSkipsBooksTheUserMayNotSee(): void
    {
        $child = $this->user(UserFixture::CHILD_USERNAME);
        $rule = [$child->getAllowedTags(), $child->getAllowedWithoutKind()];
        $child->setAllowedTags(['Zz Kids'])->setAllowedWithoutKind(null);
        foreach ([1, 3, 4] as $index) {
            $this->books[$index]->setTags(['Zz Kids']);
        }
        $this->em()->flush();

        try {
            $next = $this->service()->queueNextInSerie($this->books[1], $child);
        } finally {
            $child->setAllowedTags($rule[0])->setAllowedWithoutKind($rule[1]);
            $this->em()->flush();
        }

        self::assertSame($this->books[3], $next);
    }

    public function testFinishingThroughProgressionQueuesOnce(): void
    {
        $user = $this->user(UserFixture::USER_USERNAME);
        $this->books[1]->setPageNumber(10);
        $progression = static::getContainer()->get(BookProgressionService::class);

        $progression->setProgression($this->books[1], $user, 1.0)->flush();
        $nextInteraction = $this->books[2]->getLastInteraction($user);
        self::assertInstanceOf(BookInteraction::class, $nextInteraction);
        self::assertSame(ReadingList::ToRead, $nextInteraction->getReadingList());

        // Already finished: syncing the same state again does not queue anything more
        $nextInteraction->setReadingList(ReadingList::NotDefined);
        $progression->setProgression($this->books[1], $user, 1.0)->flush();
        self::assertSame(ReadingList::NotDefined, $nextInteraction->getReadingList());
    }

    private function interaction(Book $book, User $user): BookInteraction
    {
        $interaction = new BookInteraction();
        $interaction->setBook($book);
        $interaction->setUser($user);
        $book->addBookInteraction($interaction);
        $this->em()->persist($interaction);

        return $interaction;
    }

    private function user(string $username): User
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function service(): SeriesReadingListService
    {
        return static::getContainer()->get(SeriesReadingListService::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
