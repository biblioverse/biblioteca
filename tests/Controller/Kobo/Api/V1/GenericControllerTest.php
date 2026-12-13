<?php

namespace App\Tests\Controller\Kobo\Api\V1;

use App\DataFixtures\KoboFixture;
use App\Tests\Contraints\JSONContainKeys;
use App\Tests\Controller\Kobo\KoboControllerTestCase;

class GenericControllerTest extends KoboControllerTestCase
{
    public function testRedirect(): void
    {
        $client = self::getClient();
        $client?->request('GET', '/kobo/'.KoboFixture::ACCESS_KEY.'/v1/products/deals');

        self::assertResponseStatusCodeSame(307);
        self::assertResponseHeaderSame('Location', 'http://storeapi.kobo.com/v1/products/deals');
    }

    public function testBenefits(): void
    {
        $client = self::getClient();
        $client?->request('GET', '/kobo/'.KoboFixture::ACCESS_KEY.'/v1/user/loyalty/benefits');
        self::assertResponseIsSuccessful();
        self::assertThat(self::getJsonResponse(), new JSONContainKeys(['Benefits']), 'Response does not contain all expected keys');
    }

    public function testBenefitsWithProxy(): void
    {
        // Answered through the proxy: firmware 6 stops its sync when redirected to the store
        $this->enableRemoteSync();
        $this->getKoboStoreProxy()->setClient($this->getMockClient('{"Benefits":{"FromStore":true}}'));

        $client = self::getClient();
        $client?->request('GET', '/kobo/'.KoboFixture::ACCESS_KEY.'/v1/user/loyalty/benefits');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('FromStore', self::getClient()?->getInternalResponse()->getContent() ?? '');
    }
}
