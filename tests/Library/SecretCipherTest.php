<?php

declare(strict_types=1);

namespace App\Tests\Library;

use App\Library\SecretCipher;
use App\Library\Storage\StorageException;
use PHPUnit\Framework\TestCase;

class SecretCipherTest extends TestCase
{
    public function testEncryptsWithTheSecretOfTheApp(): void
    {
        $cipher = new SecretCipher('app secret');
        $encrypted = $cipher->encrypt('s3 key');

        self::assertStringNotContainsString('s3 key', $encrypted.base64_decode($encrypted, true));
        self::assertNotSame($encrypted, $cipher->encrypt('s3 key'));
        self::assertSame('s3 key', $cipher->decrypt($encrypted));

        $this->expectException(StorageException::class);
        (new SecretCipher('another secret'))->decrypt($encrypted);
    }

    public function testRefusesWhatItDidNotEncrypt(): void
    {
        $this->expectException(StorageException::class);
        (new SecretCipher('app secret'))->decrypt('not encrypted');
    }

    /**
     * The value to replace is the one of the .env file: this fails when it changes there without SecretCipher.
     */
    public function testWarnsAboutThePublishedSecret(): void
    {
        preg_match('/^APP_SECRET=(\S+)$/m', (string) file_get_contents(dirname(__DIR__, 2).'/.env'), $published);
        self::assertTrue((new SecretCipher($published[1] ?? 'not found'))->isWeak());
        self::assertTrue((new SecretCipher(''))->isWeak());
        self::assertFalse((new SecretCipher('my own secret'))->isWeak());
    }
}
