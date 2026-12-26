<?php

declare(strict_types=1);

namespace App\Tests\Component;

use App\DataFixtures\ShelfFixture;
use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\Shelf;
use App\Entity\User;
use App\Repository\BookRepository;
use App\Repository\ShelfRepository;
use App\Repository\UserRepository;
use App\Twig\Components\BookEdit;
use App\Twig\Components\FieldGuesser;
use App\Twig\Components\InlineEditGroup;
use App\Twig\Components\InlineEditInteraction;
use App\Twig\Components\InlineEditMultiple;
use App\Twig\Components\InlineEditVerified;
use App\Twig\Components\UploadBookPicture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The live actions of the book page check who calls them: the browser sends the shelf ids and can call any action.
 */
class BookActionsSecurityTest extends KernelTestCase
{
    use InteractsWithLiveComponents;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testShelfActionsOnlyAcceptTheUserStaticShelves(): void
    {
        $owner = $this->user(UserFixture::USER_USERNAME);
        $book = $this->bookNotIn($this->shelf(ShelfFixture::SHELF_NAME));

        // Another user cannot add a book to someone else's shelf, nor remove one from it
        $other = $this->user(UserFixture::CHILD_USERNAME);
        foreach (['addToShelf', 'removeFromShelf'] as $action) {
            $shelfId = $this->shelf(ShelfFixture::SHELF_NAME)->getId();
            $this->assertRejected(NotFoundHttpException::class, fn () => $this->interaction($other, $book)->call($action, ['shelf' => $shelfId]));
        }
        self::assertFalse($this->isInShelf($book, ShelfFixture::SHELF_NAME));

        // Dynamic shelves are filled by their query
        $owner = $this->user(UserFixture::USER_USERNAME);
        $dynamic = new Shelf();
        $dynamic->setName('security-test-dynamic');
        $dynamic->setUser($owner);
        $dynamic->setQueryString('*');
        $this->em()->persist($dynamic);
        $this->em()->flush();
        $dynamicId = $dynamic->getId();
        try {
            $this->assertRejected(NotFoundHttpException::class, fn () => $this->interaction($owner, $book)->call('addToShelf', ['shelf' => $dynamicId]));
        } finally {
            $this->em()->clear();
            $this->em()->remove($this->em()->find(Shelf::class, $dynamicId) ?? throw new \LogicException());
            $this->em()->flush();
        }
        $owner = $this->user(UserFixture::USER_USERNAME);

        // The owner can
        $component = $this->interaction($owner, $book)->call('addToShelf', ['shelf' => $this->shelf(ShelfFixture::SHELF_NAME)->getId()]);
        self::assertSame(Response::HTTP_OK, $component->response()->getStatusCode());
        self::assertTrue($this->isInShelf($book, ShelfFixture::SHELF_NAME));

        $component = $this->interaction($owner, $book)->call('removeFromShelf', ['shelf' => $this->shelf(ShelfFixture::SHELF_NAME)->getId()]);
        self::assertSame(Response::HTTP_OK, $component->response()->getStatusCode());
        self::assertFalse($this->isInShelf($book, ShelfFixture::SHELF_NAME));
    }

    public function testCoverUploadNeedsTheEditPermission(): void
    {
        $user = $this->user(UserFixture::CHILD_USERNAME);
        $book = $this->firstBook();

        $this->assertRejected(AccessDeniedException::class, fn () => $this->live(UploadBookPicture::class, $user, $book)->call('uploadFiles'));
    }

    public function testVerifiedToggleNeedsTheEditPermission(): void
    {
        $book = $this->firstBook();
        $verified = $book->isVerified();

        $child = $this->user(UserFixture::CHILD_USERNAME);
        $this->assertRejected(AccessDeniedException::class, fn () => $this->live(InlineEditVerified::class, $child, $book)->call('toggle'));
        self::assertSame($verified, $this->reloadBook($book)->isVerified());

        $admin = $this->user(UserFixture::USER_USERNAME);
        $component = $this->live(InlineEditVerified::class, $admin, $book)->call('toggle');
        self::assertSame(Response::HTTP_OK, $component->response()->getStatusCode());
        self::assertSame(!$verified, $this->reloadBook($book)->isVerified());

        // Back to the fixture state
        $this->live(InlineEditVerified::class, $admin, $this->reloadBook($book))->call('toggle');
        self::assertSame($verified, $this->reloadBook($book)->isVerified());
    }

    /**
     * Editing books is for administrators only, whatever the component.
     */
    public function testReadersCannotEditBooks(): void
    {
        $child = $this->user(UserFixture::CHILD_USERNAME);
        $book = $this->firstBook();
        $before = [$book->getTitle(), $book->getAuthors(), $book->getSerie(), $book->getSerieIndex(), $book->getTags()];
        $multiple = ['books' => [$book], 'field' => 'authors', 'fieldValue' => ['Changed']];
        // The form of the component needs a session for its CSRF token
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        static::getContainer()->get(RequestStack::class)->push($request);
        $group = ['field' => 'authors', 'existingValue' => $book->getAuthors()[0], 'fieldValue' => 'Changed'];

        $calls = [
            fn () => $this->live(BookEdit::class, $child, $book)->call('save'),
            fn () => $this->mount(InlineEditMultiple::class, $child, $multiple)->call('save'),
            fn () => $this->mount(InlineEditGroup::class, $child, $group)->call('save'),
            fn () => $this->mount(InlineEditGroup::class, $child, $group)->call('remove'),
            fn () => $this->live(FieldGuesser::class, $child, $book)->call('accept'),
            fn () => $this->live(FieldGuesser::class, $child, $book)->call('acceptIndex'),
            fn () => $this->live(FieldGuesser::class, $child, $book)->call('acceptIndexAndRename'),
        ];
        foreach ($calls as $call) {
            $this->assertRejected(AccessDeniedException::class, $call);
        }

        $book = $this->reloadBook($book);
        self::assertSame($before, [$book->getTitle(), $book->getAuthors(), $book->getSerie(), $book->getSerieIndex(), $book->getTags()]);
    }

    public function testAdministratorsEditManyBooks(): void
    {
        $admin = $this->user(UserFixture::USER_USERNAME);
        $book = $this->firstBook();
        $serie = $book->getSerie();

        $component = $this->mount(InlineEditMultiple::class, $admin, ['books' => [$book], 'field' => 'serie', 'fieldValue' => ['Changed serie']])->call('save');
        self::assertSame(Response::HTTP_OK, $component->response()->getStatusCode());
        $book = $this->reloadBook($book);
        self::assertSame('Changed serie', $book->getSerie());

        // Back to the fixture state
        $book->setSerie($serie);
        $this->em()->flush();
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    private function assertRejected(string $exception, callable $call): void
    {
        try {
            $call();
        } catch (\Throwable $throwable) {
            self::assertInstanceOf($exception, $throwable);

            return;
        }
        self::fail('The action should have been rejected with '.$exception);
    }

    private function interaction(User $user, Book $book): TestLiveComponent
    {
        return $this->live(InlineEditInteraction::class, $user, $book);
    }

    /**
     * @param class-string $component
     */
    private function live(string $component, User $user, Book $book): TestLiveComponent
    {
        return $this->mount($component, $user, ['book' => $book]);
    }

    /**
     * @param class-string $component
     * @param array<string, mixed> $data
     */
    private function mount(string $component, User $user, array $data): TestLiveComponent
    {
        // The component is mounted outside a request: it needs the user too
        $tokenStorage = static::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        return $this->createLiveComponent(name: $component, data: $data)->actingAs($user);
    }

    private function user(string $username): User
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function shelf(string $name): Shelf
    {
        $shelf = static::getContainer()->get(ShelfRepository::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Shelf::class, $shelf);

        return $shelf;
    }

    private function firstBook(): Book
    {
        $book = static::getContainer()->get(BookRepository::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(Book::class, $book);

        return $book;
    }

    private function bookNotIn(Shelf $shelf): Book
    {
        foreach (static::getContainer()->get(BookRepository::class)->findBy([], ['id' => 'ASC']) as $book) {
            if (!$book->getShelves()->contains($shelf)) {
                return $book;
            }
        }
        self::fail('Every book is in the shelf');
    }

    private function isInShelf(Book $book, string $shelfName): bool
    {
        foreach ($this->reloadBook($book)->getShelves() as $shelf) {
            if ($shelf->getName() === $shelfName) {
                return true;
            }
        }

        return false;
    }

    private function reloadBook(Book $book): Book
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Book::class, $book->getId());
        self::assertInstanceOf(Book::class, $reloaded);

        return $reloaded;
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
