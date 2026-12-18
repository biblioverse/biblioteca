<?php

declare(strict_types=1);

namespace App\Tests\Controller\Opds;

use App\DataFixtures\UserFixture;
use App\Entity\OpdsAccess;
use App\Entity\User;
use App\Repository\OpdsAccessRepository;
use App\Repository\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

class OpdsAgeCategoryTest extends AbstractOpdsTestController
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
    public function testTheSerieOnlyListsTheBooksTheUserMaySee(string $username, bool $seesMobyDick): void
    {
        $token = $this->accessTokenOf($username);

        self::getClient()?->request(Request::METHOD_GET, '/opds/'.$token.'/group/series/test');

        self::assertResponseIsSuccessful();
        $response = self::getXmlResponse();
        self::assertIsArray($response['entry'] ?? null);
        $titles = array_map(static fn (mixed $entry): mixed => is_array($entry) ? ($entry['title'] ?? null) : null, $response['entry']);
        self::assertContains('Dracula', $titles);
        self::assertSame($seesMobyDick, in_array('Moby Dick', $titles, true));
    }

    private function accessTokenOf(string $username): string
    {
        $token = 'test-age-category-'.md5($username);
        if (self::getContainer()->get(OpdsAccessRepository::class)->findOneBy(['token' => $token]) instanceof OpdsAccess) {
            return $token;
        }

        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);
        $opdsAccess = (new OpdsAccess($user))->setToken($token);
        $this->getEntityManager()->persist($opdsAccess);
        $this->getEntityManager()->flush();

        return $token;
    }
}
