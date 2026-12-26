<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\UserFixture;
use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Kobo logs page reads the end of the day's log only: a day of synchronisation can log a lot.
 */
class KoboLogsTest extends WebTestCase
{
    public function testShowsTheLatestRecordsOfALargeLog(): void
    {
        $client = static::createClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $client->loginUser($user);

        // 5 MB of records, more than the page reads
        $logsDir = static::getContainer()->getParameter('kernel.logs_dir');
        self::assertIsString($logsDir);
        $file = $logsDir.'/kobo.test-'.date('Y-m-d').'.log';
        $context = json_encode(['payload' => str_repeat('x', 5000)], JSON_THROW_ON_ERROR);
        $lines = '';
        for ($i = 0; $i < 1000; ++$i) {
            $lines .= sprintf("[%s] kobo_sync.INFO: Record %d %s {\"kobo\":\"test\"}\n", date('Y-m-d\TH:i:s.uP'), $i, $context);
        }
        file_put_contents($file, $lines, FILE_APPEND);

        $crawler = $client->request(Request::METHOD_GET, '/user/kobo/logs');

        self::assertResponseIsSuccessful();
        self::assertCount(200, $crawler->filter('tbody tr'));
        self::assertSelectorExists('#kobo-logs-limit');
        // Newest first
        self::assertSelectorTextContains('tbody tr:first-child summary', 'Record 999');
    }
}
