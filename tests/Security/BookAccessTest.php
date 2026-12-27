<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\DataFixtures\TagFixture;
use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\Library;
use App\Entity\Tag;
use App\Entity\TagKind;
use App\Entity\User;
use App\Metadata\Tags\TagCatalog;
use App\Metadata\Tags\TagEditor;
use App\Repository\BookRepository;
use App\Repository\UserRepository;
use App\Security\BookAccess;
use App\Service\Search\SearchHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Readers limited to some tags (made-up tags): books 1 (picture book), 2 (adults) and 3 (no audience).
 */
class BookAccessTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var array<int, ?array<string>> the fixtures' tags, put back after the test */
    private array $original = [];

    /** @var array{list<string>, ?int} the child's rule in the fixtures */
    private array $childRule = [[], null];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->childRule = [$this->child()->getAllowedTags(), $this->child()->getAllowedWithoutKind()];
        $this->child()->setAllowedTags([])->setAllowedWithoutKind(null);
        foreach ([1, 2, 3] as $id) {
            $this->original[$id] = $this->book($id)->getTags();
        }
        $this->book(1)->setTags(['Zz Picture Books']);
        $this->book(2)->setTags(['Zz Adults']);
        $this->book(3)->setTags(['Zz Unsorted']);
        $this->em()->flush();
        $editor = $this->service(TagEditor::class);
        $editor->assign('Zz Kids', $this->audience(), null);
        $editor->assign('Zz Picture Books', null, 'Zz Kids');
        $editor->assign('Zz Adults', $this->audience(), null);
        // Books are not indexed on save in tests
        $editor->reindexAll(0, 1000);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ([1, 2, 3] as $id) {
            $this->book($id)->setTags($this->original[$id]);
        }
        $this->child()->setAllowedLibraries([])->setAllowedTags($this->childRule[0])->setAllowedWithoutKind($this->childRule[1]);
        $em->flush();
        $em->createQueryBuilder()->update(Tag::class, 't')->set('t.parent', 'NULL')->where('t.nameKey NOT IN (:fixtures)')->setParameter('fixtures', TagFixture::NAME_KEYS)->getQuery()->execute();
        // The fixtures' tags stay
        $em->createQueryBuilder()->delete(Tag::class, 't')->where('t.nameKey NOT IN (:fixtures)')->setParameter('fixtures', TagFixture::NAME_KEYS)->getQuery()->execute();
        $this->service(TagCatalog::class)->reset();
        $this->service(TagEditor::class)->reindexAll(0, 1000);
        parent::tearDown();
    }

    public function testAllowedTagsAndTheirSubTags(): void
    {
        $child = $this->child()->setAllowedTags(['zz kids']);
        $this->em()->flush();
        $access = $this->service(BookAccess::class);

        self::assertSame(['Zz Kids'], $child->getAllowedTags());
        self::assertTrue($access->allows($child, $this->book(1)));
        self::assertFalse($access->allows($child, $this->book(2)));
        self::assertFalse($access->allows($child, $this->book(3)));
        self::assertSame([1], $this->visibleInDatabase($child));
        self::assertSame([1], $this->visibleInSearch($child));

        // Opening a book they may not see
        $this->client->loginUser($child);
        $this->client->request(Request::METHOD_GET, '/books/2/'.$this->book(2)->getSlug());
        self::assertResponseRedirects();
        $this->client->request(Request::METHOD_GET, '/books/1/'.$this->book(1)->getSlug());
        self::assertResponseIsSuccessful();
    }

    public function testBooksWithoutATagOfTheKind(): void
    {
        $child = $this->child()->setAllowedTags(['Zz Kids'])->setAllowedWithoutKind($this->audience()->getId());
        $this->em()->flush();

        self::assertTrue($this->service(BookAccess::class)->allows($child, $this->book(3)));
        self::assertFalse($this->service(BookAccess::class)->allows($child, $this->book(2)));
        $database = $this->visibleInDatabase($child);
        self::assertContains(3, $database);
        self::assertNotContains(2, $database);
        self::assertContains(1, $database);
        $search = $this->visibleInSearch($child);
        self::assertSame($database, $search);
    }

    public function testEveryBookWithoutRule(): void
    {
        $child = $this->child();
        self::assertNull($this->service(BookAccess::class)->filterBy($child));
        self::assertCount($this->service(BookRepository::class)->count(), $this->visibleInDatabase($child));
    }

    /**
     * The books of the fixtures are all in the library of the app.
     */
    public function testAllowedLibraries(): void
    {
        $library = $this->book(1)->getLibrary();
        self::assertInstanceOf(Library::class, $library);
        $everyBook = $this->visibleInDatabase($this->child());
        $access = $this->service(BookAccess::class);

        $child = $this->child()->setAllowedLibraries([(int) $library->getId()]);
        self::assertTrue($access->allows($child, $this->book(1)));
        self::assertSame($everyBook, $this->visibleInDatabase($child));
        self::assertSame($everyBook, $this->visibleInSearch($child));

        // Limited to some tags too: both apply
        $child->setAllowedTags(['Zz Kids'])->setAllowedWithoutKind($this->audience()->getId());
        self::assertFalse($access->allows($child, $this->book(2)));
        self::assertNotContains(2, $this->visibleInDatabase($child));
        self::assertSame($this->visibleInDatabase($child), $this->visibleInSearch($child));

        $child->setAllowedLibraries([999999]);
        self::assertFalse($access->allows($child, $this->book(1)));
        self::assertSame([], $this->visibleInDatabase($child));
        self::assertSame([], $this->visibleInSearch($child));
        $child->setAllowedTags([])->setAllowedWithoutKind(null);
        self::assertSame([], $this->visibleInDatabase($child));
        self::assertSame([], $this->visibleInSearch($child));

        // A book saved without library is only for the readers of every library
        $child->setAllowedLibraries([(int) $library->getId()]);
        self::assertFalse($access->allows($child, new Book()));
    }

    /**
     * @return list<int>
     */
    private function visibleInDatabase(User $user): array
    {
        $this->login($user);
        /** @var list<Book> $books */
        $books = $this->service(BookRepository::class)->getAllBooksQueryBuilder()->getQuery()->getResult();
        $ids = array_map(static fn (Book $book): int => (int) $book->getId(), $books);
        sort($ids);

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function visibleInSearch(User $user): array
    {
        $this->login($user);
        $ids = array_map(static fn (Book $book): int => (int) $book->getId(), $this->service(SearchHelper::class)->prepareQuery('*', perPage: 100)->execute()->getBooks());
        sort($ids);

        return $ids;
    }

    private function login(User $user): void
    {
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function audience(): TagKind
    {
        $kind = $this->em()->getRepository(TagKind::class)->findOneBy(['name' => 'Audience']);
        self::assertInstanceOf(TagKind::class, $kind);

        return $kind;
    }

    private function child(): User
    {
        $user = $this->service(UserRepository::class)->findOneBy(['username' => UserFixture::CHILD_USERNAME]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function book(int $id): Book
    {
        $book = $this->em()->find(Book::class, $id);
        self::assertInstanceOf(Book::class, $book);

        return $book;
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
