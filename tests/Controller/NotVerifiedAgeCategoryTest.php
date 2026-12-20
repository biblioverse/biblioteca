<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\User;
use App\Repository\BookRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

class NotVerifiedAgeCategoryTest extends WebTestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function userProvider(): iterable
    {
        yield 'adult' => [UserFixture::USER_USERNAME, true];
        yield 'child' => [UserFixture::CHILD_USERNAME, false];
    }

    #[DataProvider('userProvider')]
    public function testOnlyListsTheBooksTheUserMaySee(string $username, bool $seesMobyDick): void
    {
        $client = static::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $mobyDick = self::getContainer()->get(BookRepository::class)->findOneBy(['title' => 'Moby Dick']);
        self::assertInstanceOf(Book::class, $mobyDick);
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        $mobyDick->setVerified(false);
        $entityManager->flush();
        try {
            $client->loginUser($user);
            $crawler = $client->request(Request::METHOD_GET, '/not-verified');

            self::assertResponseIsSuccessful();
            self::assertSame($seesMobyDick, str_contains($crawler->filter('body')->text(), 'Moby Dick'));
        } finally {
            $mobyDick = $entityManager->find(Book::class, $mobyDick->getId());
            self::assertInstanceOf(Book::class, $mobyDick);
            $mobyDick->setVerified(true);
            $entityManager->flush();
        }
    }
}
