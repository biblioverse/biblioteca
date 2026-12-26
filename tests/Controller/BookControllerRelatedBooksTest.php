<?php

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Repository\BookRepository;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;

class BookControllerRelatedBooksTest extends WebTestCase
{
    public function testTheBookPageListsTheOtherBooksOfTheAuthor(): void
    {
        $client = static::createClient();
        $book = static::getContainer()->get(BookRepository::class)->findOneBy(['title' => 'Great Expectations']);
        self::assertInstanceOf(Book::class, $book);
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(UserInterface::class, $user);

        $client->loginUser($user);
        $crawler = $client->request(Request::METHOD_GET, '/books/'.$book->getId().'/'.$book->getSlug());

        self::assertResponseIsSuccessful();
        $card = $crawler->filter('.Card')->reduce(static fn ($card): bool => str_contains($card->filter('.Card__title')->text(''), 'By the same author'));
        self::assertCount(1, $card);
        $titles = $card->filter('.bookGrid__item strong')->each(static fn ($title): string => $title->text());
        sort($titles);
        self::assertSame(['A Christmas Carol', 'A Tale of Two Cities'], $titles);
    }
}
