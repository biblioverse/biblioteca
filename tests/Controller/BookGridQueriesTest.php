<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\User;
use App\Repository\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * Pages showing many book cards must not run one query per card for the reader's interaction with each book.
 */
class BookGridQueriesTest extends WebTestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function pages(): iterable
    {
        yield 'search' => ['/all?perPage=100', 20];
        yield 'shelf' => ['/shelf/test-shelf', 20];
        yield 'timeline' => ['/timeline', 0];
        yield 'dashboard' => ['/', 1];
    }

    #[DataProvider('pages')]
    public function testOneInteractionQueryPerPage(string $url, int $minimumCards): void
    {
        $client = static::createClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $client->loginUser($user);

        $client->enableProfiler();
        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        $cards = $crawler->filter('[data-book-card]')->count();
        self::assertGreaterThanOrEqual($minimumCards, $cards);

        $profile = $client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        $interactionQueries = 0;
        foreach ($collector->getQueries() as $queries) {
            foreach ($queries as $query) {
                if (preg_match('/^SELECT .* FROM book_interaction /s', (string) $query['sql']) === 1) {
                    ++$interactionQueries;
                }
            }
        }
        // The dashboard has its own queries on interactions (stats, reading list…): allow those, not one per card
        self::assertLessThanOrEqual($url === '/' ? 8 : 2, $interactionQueries, sprintf('%s: %d interaction queries for %d books', $url, $interactionQueries, $cards));
    }
}
