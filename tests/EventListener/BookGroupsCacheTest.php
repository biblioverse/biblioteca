<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\DataFixtures\TagFixture;
use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\ReadStatus;
use App\Metadata\Tags\TagCatalog;
use App\Repository\BookRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The cached authors, series, tags and publishers follow the changes of the books and of the reader's interactions.
 */
class BookGroupsCacheTest extends KernelTestCase
{
    private const string TAG = 'Zz Cached Group';

    public function testTheGroupsFollowTheChanges(): void
    {
        self::bootKernel();
        $user = $this->service(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $em = $this->service(EntityManagerInterface::class);
        $repository = $this->service(BookRepository::class);
        $book = $em->find(Book::class, 1);
        self::assertInstanceOf(Book::class, $book);
        $tags = $book->getTags();
        $serie = $book->getSerie();

        self::assertNull($this->group($repository->getAllTags(), self::TAG));
        $book->setTags([self::TAG]);
        $book->setSerie(self::TAG);
        $em->flush();
        $interaction = null;
        try {
            self::assertSame(['bookCount' => 1, 'booksFinished' => 0], $this->group($repository->getAllTags(), self::TAG));
            self::assertSame(1, $this->group($repository->getAllSeries(), self::TAG)['bookCount'] ?? null);

            // The reader's interactions change their counts
            $interaction = new BookInteraction();
            $interaction->setUser($user);
            $interaction->setBook($book);
            $interaction->setReadStatus(ReadStatus::Finished);
            $em->persist($interaction);
            $em->flush();
            self::assertSame(['bookCount' => 1, 'booksFinished' => 1], $this->group($repository->getAllTags(), self::TAG));
        } finally {
            if ($interaction instanceof BookInteraction) {
                $em->remove($interaction);
            }
            $book->setTags($tags);
            $book->setSerie($serie);
            $em->flush();
        }
        self::assertNull($this->group($repository->getAllTags(), self::TAG));
    }

    /**
     * The books a limited reader may see depend on their allowed tags and on the tree of the tags.
     */
    public function testTheGroupsFollowTheAccessOfTheReader(): void
    {
        self::bootKernel();
        $child = $this->service(UserRepository::class)->findOneBy(['username' => UserFixture::CHILD_USERNAME]);
        self::assertInstanceOf(User::class, $child);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($child, 'main', $child->getRoles()));
        $em = $this->service(EntityManagerInterface::class);
        $repository = $this->service(BookRepository::class);
        $adults = $em->getRepository(Tag::class)->findOneBy(['nameKey' => 'adults']);
        $allAges = $em->getRepository(Tag::class)->findOneBy(['nameKey' => Tag::key(TagFixture::ALL_AGES)]);
        self::assertInstanceOf(Tag::class, $adults);
        self::assertInstanceOf(Tag::class, $allAges);
        $melville = fn (): bool => $this->group($repository->getAllAuthors(), 'Herman Melville') !== null;

        self::assertFalse($melville(), 'Moby Dick is for adults');
        self::assertSame(2, $this->group($repository->getAllSeries(), 'test')['bookCount'] ?? null);
        $publisher = $this->group($repository->getAllPublishers(), 'Public domain')['bookCount'] ?? 0;
        self::assertGreaterThan(0, $publisher);
        try {
            $child->setAllowedTags([TagFixture::ALL_AGES, 'Adults']);
            $em->flush();
            self::assertTrue($melville(), 'The allowed tags changed');
            self::assertSame($publisher + 1, $this->group($repository->getAllPublishers(), 'Public domain')['bookCount'] ?? null);

            $child->setAllowedTags([TagFixture::ALL_AGES]);
            $em->flush();
            self::assertFalse($melville());

            $adults->setParent($allAges);
            $em->flush();
            $this->service(TagCatalog::class)->reset();
            self::assertTrue($melville(), 'The tag is now a sub-tag of an allowed one');
        } finally {
            $child->setAllowedTags([TagFixture::ALL_AGES]);
            $adults->setParent(null);
            $em->flush();
            $this->service(TagCatalog::class)->reset();
        }
        self::assertFalse($melville());
    }

    /**
     * @param array<array{item: ?string, bookCount: int, booksFinished: int}> $groups
     *
     * @return array{bookCount: int, booksFinished: int}|null
     */
    private function group(array $groups, string $name): ?array
    {
        foreach ($groups as $group) {
            if ($group['item'] === $name) {
                return ['bookCount' => $group['bookCount'], 'booksFinished' => $group['booksFinished']];
            }
        }

        return null;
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
