<?php

declare(strict_types=1);

namespace App\Tests\Service\Search;

use App\DataFixtures\UserFixture;
use App\Entity\Book;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Search\SearchHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class SearchHelperTypesenseTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function userProvider(): iterable
    {
        yield 'adult' => [UserFixture::USER_USERNAME, ['Moby Dick']];
        yield 'child' => [UserFixture::CHILD_USERNAME, []];
    }

    /**
     * @param list<string> $expectedTitles
     */
    #[DataProvider('userProvider')]
    public function testTheSearchHidesTheBooksAboveTheAgeCategoryOfTheUser(string $username, array $expectedTitles): void
    {
        self::bootKernel();
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $books = self::getContainer()->get(SearchHelper::class)->prepareQuery('Moby Dick', 'serie:=`test`')->execute()->getBooks();

        self::assertSame($expectedTitles, array_values(array_filter(array_map(static fn (Book $book): string => $book->getTitle(), $books), static fn (string $title): bool => $title === 'Moby Dick')));
    }
}
