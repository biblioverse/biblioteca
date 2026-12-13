<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\KoboFixture;
use App\DataFixtures\UserFixture;
use App\Entity\KoboDevice;
use App\Entity\User;
use App\Repository\KoboDeviceRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\HttpFoundation\Request;

class KoboDeviceConfigTest extends WebTestCase
{
    private function login(KernelBrowser $client, string $username): void
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);
        $client->loginUser($user);
    }

    public function testUploadConfig(): void
    {
        // The fixture device belongs to the child user
        $client = static::createClient();
        $this->login($client, UserFixture::CHILD_USERNAME);
        $kobo = static::getContainer()->get(KoboDeviceRepository::class)->findOneBy(['accessKey' => KoboFixture::ACCESS_KEY]);
        self::assertInstanceOf(KoboDevice::class, $kobo);

        $file = tempnam(sys_get_temp_dir(), 'kobo');
        self::assertIsString($file);
        file_put_contents($file, "[ApplicationPreferences]\nCurrentLocale=fr\n\n[OneStoreServices]\nstore_host=www.kobo.com\n");

        $crawler = $client->request(Request::METHOD_GET, '/user/kobo/'.$kobo->getId().'/edit');
        $form = $crawler->selectButton('Download the new file')->form();
        $field = $form['config'];
        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($file);
        $client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Disposition', 'attachment; filename="Kobo eReader.conf"');
        self::assertStringContainsString('api_endpoint=http://localhost/kobo/'.KoboFixture::ACCESS_KEY."\n", (string) $client->getResponse()->getContent());

        // Anything else is refused
        file_put_contents($file, 'not a config');
        $field->upload($file);
        $client->submit($form);
        self::assertResponseRedirects('/user/kobo/'.$kobo->getId().'/edit');
        unlink($file);
    }

    public function testDevicesOfOthersAreHidden(): void
    {
        $client = static::createClient();
        $container = static::getContainer();
        $admin = $container->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $admin);
        $entityManager = $container->get(EntityManagerInterface::class);
        $device = new KoboDevice();
        $device->setName('Admin kobo');
        $device->setAccessKey('admin-secret-key');
        $device->setUser($admin);
        $entityManager->persist($device);
        $entityManager->flush();

        try {
            $this->login($client, UserFixture::CHILD_USERNAME);
            $client->request(Request::METHOD_GET, '/user/kobo/');
            self::assertResponseIsSuccessful();
            $page = (string) $client->getResponse()->getContent();
            self::assertStringContainsString(KoboFixture::ACCESS_KEY, $page);
            self::assertStringNotContainsString('admin-secret-key', $page);
        } finally {
            $device = $entityManager->find(KoboDevice::class, $device->getId());
            if ($device instanceof KoboDevice) {
                $entityManager->remove($device);
                $entityManager->flush();
            }
        }
    }
}
