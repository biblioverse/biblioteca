<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\ShelfFixture;
use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\OpdsAccess;
use App\Entity\Shelf;
use App\Entity\User;
use App\Enum\ReadingList;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A reader limited to some tags finds neither the books hidden from them (Moby Dick, for adults) nor the names only
 * these books have: author, tag.
 */
class LimitedReaderTest extends WebTestCase
{
    private const string TOKEN = 'limited-reader-token';
    private const string SHELF = 'limited reader shelf';

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->em();
        $child = $this->user(UserFixture::CHILD_USERNAME);

        $access = new OpdsAccess($child);
        $access->setToken(self::TOKEN);
        $em->persist($access);

        // Books put aside before the reader was limited
        $shelf = new Shelf();
        $shelf->setName(self::SHELF);
        $shelf->setUser($child);
        $em->persist($shelf);
        foreach (['Moby Dick', 'Great Expectations'] as $title) {
            $book = $this->book($title);
            $book->addShelf($shelf);
            $interaction = $em->getRepository(BookInteraction::class)->findOneBy(['user' => $child, 'book' => $book]);
            self::assertNull($interaction, 'The fixtures have no interaction on '.$title);
            $interaction = new BookInteraction();
            $interaction->setUser($child);
            $interaction->setBook($book);
            $interaction->setReadingList(ReadingList::ToRead);
            $em->persist($interaction);
        }
        $em->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        $child = $this->user(UserFixture::CHILD_USERNAME);
        $shelf = $this->shelf(self::SHELF);
        foreach (['Moby Dick', 'Great Expectations'] as $title) {
            $book = $this->book($title);
            $book->removeShelf($shelf);
            foreach ($em->getRepository(BookInteraction::class)->findBy(['user' => $child, 'book' => $book]) as $interaction) {
                $em->remove($interaction);
            }
        }
        foreach ($em->getRepository(OpdsAccess::class)->findBy(['token' => self::TOKEN]) as $access) {
            $em->remove($access);
        }
        $em->flush();
        $em->remove($shelf);
        $em->flush();
        parent::tearDown();
    }

    public function testOpdsListsLeaveOutHiddenBooks(): void
    {
        $authors = $this->opds('/group/authors');
        self::assertStringContainsString('Charles Dickens', $authors);
        self::assertStringNotContainsString('Herman Melville', $authors);
        self::assertStringNotContainsString('Adults', $this->opds('/group/tags'));

        foreach (['/group/series/test', '/group/tags/Book', '/reading-list', '/shelves/'.$this->shelf(self::SHELF)->getId()] as $path) {
            $books = $this->opds($path);
            self::assertStringContainsString('Great Expectations', $books, $path);
            self::assertStringNotContainsString('Moby Dick', $books, $path);
        }
    }

    public function testOpdsShelvesBelongToTheirOwner(): void
    {
        $this->client->request(Request::METHOD_GET, '/opds/'.self::TOKEN.'/shelves/'.$this->shelf(ShelfFixture::SHELF_NAME)->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testWebListsLeaveOutHiddenBooks(): void
    {
        $this->client->loginUser($this->user(UserFixture::CHILD_USERNAME));

        foreach (['/reading-list', '/shelf/'.$this->shelf(self::SHELF)->getSlug()] as $path) {
            $content = $this->page($path);
            self::assertStringContainsString('Great Expectations', $content, $path);
            self::assertStringNotContainsString('Moby Dick', $content, $path);
        }
        self::assertStringNotContainsString('Herman Melville', $this->page('/autocomplete/group/authors?query=melville&create=0'));
        self::assertStringNotContainsString('Adults', $this->page('/autocomplete/group/tags?query=adults&create=0'));

        // Administrators see them all
        $this->client->loginUser($this->user(UserFixture::USER_USERNAME));
        self::assertStringContainsString('Herman Melville', $this->page('/autocomplete/group/authors?query=melville&create=0'));
        self::assertStringContainsString('Adults', $this->page('/autocomplete/group/tags?query=adults&create=0'));
    }

    public function testOnlyAdministratorsRenamePublishers(): void
    {
        $this->client->loginUser($this->user(UserFixture::CHILD_USERNAME));
        $content = $this->page('/groups/publisher/p');
        self::assertStringContainsString('Public domain', $content);
        self::assertStringNotContainsString('InlineEditGroup', $content);

        $this->client->loginUser($this->user(UserFixture::USER_USERNAME));
        self::assertStringContainsString('InlineEditGroup', $this->page('/groups/publisher/p'));
    }

    private function opds(string $path): string
    {
        return $this->page('/opds/'.self::TOKEN.$path);
    }

    private function page(string $url): string
    {
        $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful($url);

        return (string) $this->client->getResponse()->getContent();
    }

    private function user(string $username): User
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function book(string $title): Book
    {
        $book = $this->em()->getRepository(Book::class)->findOneBy(['title' => $title]);
        self::assertInstanceOf(Book::class, $book);

        return $book;
    }

    private function shelf(string $name): Shelf
    {
        $shelf = $this->em()->getRepository(Shelf::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Shelf::class, $shelf);

        return $shelf;
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
