<?php

declare(strict_types=1);

namespace App\Tests\ErrorHandling;

use App\DataFixtures\UserFixture;
use App\Entity\User;
use App\ErrorHandling\ErrorReference;
use App\Repository\UserRepository;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Errors carry a reference, shown to the user and written in the logs.
 */
class ErrorReferenceTest extends WebTestCase
{
    public function testTheReferenceIsInTheLogs(): void
    {
        $reference = new ErrorReference();
        $record = new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'Boom');
        self::assertArrayNotHasKey('error_reference', $reference($record)->extra);

        $kernel = self::createStub(HttpKernelInterface::class);
        $reference->onException(new ExceptionEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('Boom')));
        self::assertMatchesRegularExpression('/^[0-9A-F]{8}$/', (string) $reference->get());
        self::assertSame($reference->get(), $reference($record)->extra['error_reference']);
    }

    public function testRequestsWaitingForJsonGetTheMessage(): void
    {
        $client = static::createClient();
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => UserFixture::USER_USERNAME]);
        self::assertInstanceOf(User::class, $user);
        $client->loginUser($user);
        $client->request(Request::METHOD_GET, '/books/999999/missing', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertNotSame('', $data['error'] ?? '');
        self::assertIsString($data['reference'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9A-F]{8}$/', $data['reference']);
    }
}
