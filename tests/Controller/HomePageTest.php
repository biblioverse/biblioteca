<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\BookInteraction;
use App\Entity\User;
use App\Enum\ReadStatus;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

class HomePageTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        static::getContainer()->get(EntityManagerInterface::class)->createQueryBuilder()->delete(BookInteraction::class, 'i')->getQuery()->execute();
        parent::tearDown();
    }

    public function testTheBookBeingReadIsShownFirst(): void
    {
        $user = $this->login(UserFixture::USER_USERNAME);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $book = $entityManager->find(Book::class, 2);
        self::assertInstanceOf(Book::class, $book);
        $interaction = new BookInteraction();
        $interaction->setUser($user)->setBook($book)->setReadStatus(ReadStatus::Started);
        $interaction->setReadPages(15);
        $entityManager->persist($interaction);
        $entityManager->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-home-hero="reading"]');
        self::assertSelectorTextContains('[data-home-hero-title]', 'Pride and Prejudice');
        self::assertSelectorTextContains('[data-home-hero-progress]', '25% · 45 pages left');
        self::assertStringContainsString('/read?page=15', (string) $crawler->filter('[data-home-hero-read]')->attr('href'));
    }

    public function testWithoutABookBeingReadTheNextOneIsOffered(): void
    {
        $user = $this->login(UserFixture::USER_USERNAME);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $book = $entityManager->find(Book::class, 3);
        self::assertInstanceOf(Book::class, $book);
        $interaction = new BookInteraction();
        $interaction->setUser($user)->setBook($book)->setReadStatus(ReadStatus::Finished);
        $entityManager->persist($interaction);
        $entityManager->flush();

        $this->client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-home-hero="next"]');
        self::assertSelectorTextContains('[data-home-hero-title]', 'Great Expectations');
    }

    public function testOnlyLibrariansSeeTheLibraryHealth(): void
    {
        $this->login(UserFixture::USER_USERNAME);
        $this->client->request(Request::METHOD_GET, '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-home-health]');

        $this->login(UserFixture::CHILD_USERNAME);
        $this->client->request(Request::METHOD_GET, '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-home-health]');
    }

    private function login(string $username): User
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user);

        return $user;
    }
}
