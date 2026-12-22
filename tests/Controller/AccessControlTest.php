<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\OpdsAccess;
use App\Entity\Shelf;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A non-admin user must not reach the admin pages, nor change what belongs to another user.
 */
class AccessControlTest extends WebTestCase
{
    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adminOnlyUrls(): iterable
    {
        yield 'user list' => ['/user/'];
        yield 'user creation' => ['/user/new'];
        yield 'admin edition' => ['/user/{adminId}/edit'];
        yield 'instance configuration' => ['/configuration'];
    }

    #[DataProvider('adminOnlyUrls')]
    public function testChildCannotReachAdminPages(string $url): void
    {
        $this->client->loginUser($this->getUser(UserFixture::CHILD_USERNAME));

        $this->client->request(Request::METHOD_GET, str_replace('{adminId}', (string) $this->getUser(UserFixture::USER_USERNAME)->getId(), $url));

        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminCanReachAdminPages(): void
    {
        $this->client->loginUser($this->getUser(UserFixture::USER_USERNAME));

        foreach (self::adminOnlyUrls() as [$url]) {
            $this->client->request(Request::METHOD_GET, str_replace('{adminId}', (string) $this->getUser(UserFixture::USER_USERNAME)->getId(), $url));
            self::assertResponseIsSuccessful($url);
        }
    }

    public function testCannotEditOrDeleteShelfOfAnotherUser(): void
    {
        $admin = $this->getUser(UserFixture::USER_USERNAME);
        $shelf = new Shelf();
        $shelf->setName('admin private shelf');
        $shelf->setUser($admin);
        $this->getEntityManager()->persist($shelf);
        $this->getEntityManager()->flush();
        $shelfId = $shelf->getId();

        try {
            $this->client->loginUser($this->getUser(UserFixture::CHILD_USERNAME));

            $this->client->request(Request::METHOD_GET, '/shelves/crud/'.$shelfId.'/edit');
            self::assertResponseStatusCodeSame(403);

            $this->client->request(Request::METHOD_POST, '/shelves/crud/'.$shelfId);
            self::assertResponseStatusCodeSame(403);

            $this->getEntityManager()->clear();
            self::assertNotNull($this->getEntityManager()->find(Shelf::class, $shelfId), 'The shelf must still exist');
        } finally {
            $this->getEntityManager()->clear();
            $shelf = $this->getEntityManager()->find(Shelf::class, $shelfId);
            if ($shelf !== null) {
                $this->getEntityManager()->remove($shelf);
                $this->getEntityManager()->flush();
            }
        }
    }

    public function testCannotDeleteOpdsAccessOfAnotherUser(): void
    {
        $access = new OpdsAccess($this->getUser(UserFixture::USER_USERNAME));
        $access->setToken(bin2hex(random_bytes(16)));
        $this->getEntityManager()->persist($access);
        $this->getEntityManager()->flush();
        $accessId = $access->getId();

        try {
            $this->client->loginUser($this->getUser(UserFixture::CHILD_USERNAME));
            $this->client->request(Request::METHOD_POST, '/opds-access/'.$accessId);
            self::assertResponseStatusCodeSame(403);

            $this->getEntityManager()->clear();
            self::assertNotNull($this->getEntityManager()->find(OpdsAccess::class, $accessId), 'The OPDS access must still exist');
        } finally {
            $this->getEntityManager()->clear();
            $access = $this->getEntityManager()->find(OpdsAccess::class, $accessId);
            if ($access !== null) {
                $this->getEntityManager()->remove($access);
                $this->getEntityManager()->flush();
            }
        }
    }

    public function testBookFileActionsNeedAPostWithAToken(): void
    {
        $this->client->loginUser($this->getUser(UserFixture::USER_USERNAME));

        foreach (['/books/relocate/1/files', '/books/extract-cover/1/fromFile'] as $url) {
            $this->client->request(Request::METHOD_GET, $url);
            self::assertResponseStatusCodeSame(405, $url);
        }

        // A form from another site has no valid token
        $this->client->request(Request::METHOD_POST, '/books/relocate/1/files', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request(Request::METHOD_POST, '/books/extract-cover/1/fromFile', ['_token' => 'forged']);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'You are not allowed to edit this book');
    }

    private function getUser(string $username): User
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function getEntityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
