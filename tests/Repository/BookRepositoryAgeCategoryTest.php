<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\DataFixtures\UserFixture;
use App\Entity\User;
use App\Repository\BookRepository;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Moby Dick, by Herman Melville in the serie "test", is the only adult book of the fixtures.
 */
class BookRepositoryAgeCategoryTest extends KernelTestCase
{
    public function testTheChildDoesNotSeeTheAuthorOfAnAdultBook(): void
    {
        self::assertArrayHasKey('Herman Melville', $this->loginAs(UserFixture::USER_USERNAME)->getAllAuthors());
        self::assertArrayNotHasKey('Herman Melville', $this->loginAs(UserFixture::CHILD_USERNAME)->getAllAuthors());
    }

    public function testTheGroupsOfTheChildDoNotCountTheAdultBook(): void
    {
        $adult = $this->groupCounts(UserFixture::USER_USERNAME);
        $child = $this->groupCounts(UserFixture::CHILD_USERNAME);

        self::assertSame(array_map(static fn (int $count): int => $count - 1, $adult), $child);
    }

    /**
     * @return array<string, int>
     */
    private function groupCounts(string $username): array
    {
        $repository = $this->loginAs($username);

        return [
            'serie' => $repository->getAllSeries()['test']['bookCount'],
            'publisher' => $repository->getAllPublishers()['Public domain']['bookCount'],
            'tag' => $repository->getAllTags()['Book']['bookCount'],
        ];
    }

    private function loginAs(string $username): BookRepository
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        return self::getContainer()->get(BookRepository::class);
    }
}
