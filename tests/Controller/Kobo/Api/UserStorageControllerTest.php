<?php

namespace App\Tests\Controller\Kobo\Api;

use App\Tests\Controller\Kobo\KoboControllerTestCase;

class UserStorageControllerTest extends KoboControllerTestCase
{
    public function testAnsweredWithoutProxy(): void
    {
        // Not redirected to the login page: firmware 6 fails the sync otherwise
        $client = self::getClient();
        $client?->request('GET', '/api/UserStorage/Metadata');
        self::assertResponseIsSuccessful();
        self::assertSame('[]', self::getRawResponse()->getContent());
    }

    public function testProxiedToReadingServices(): void
    {
        $this->enableRemoteSync();
        $this->getKoboStoreProxy()->setClient($this->getMockClient('{"FromReadingServices":true}'));

        $client = self::getClient();
        $client?->request('GET', '/api/UserStorage/Metadata');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('FromReadingServices', self::getClient()?->getInternalResponse()->getContent() ?? '');
    }
}
