<?php

declare(strict_types=1);

namespace App\Library;

use App\Library\Storage\StorageException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Encrypts the secret keys of the libraries saved in the database, with a key derived from APP_SECRET: a copy of the
 * database (a backup…) alone does not give access to the buckets.
 */
final readonly class SecretCipher
{
    /** sha1 of the APP_SECRET published in the .env file of the repository */
    private const string PUBLISHED_SECRET = 'fed8fb3ef8da4886a2a27d39182dcad7616a174f';

    public function __construct(#[Autowire('%kernel.secret%')] #[\SensitiveParameter] private string $appSecret)
    {
    }

    /**
     * Whether APP_SECRET is still the published one: anybody can then decrypt the secrets of a copy of the database.
     */
    public function isWeak(): bool
    {
        return $this->appSecret === '' || sha1($this->appSecret) === self::PUBLISHED_SECRET;
    }

    public function encrypt(#[\SensitiveParameter] string $secret): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($secret, $nonce, $this->key()));
    }

    /**
     * @throws StorageException
     */
    public function decrypt(string $encrypted): string
    {
        $data = base64_decode($encrypted, true);
        $secret = $data === false || strlen($data) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ? false : sodium_crypto_secretbox_open(
            substr($data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key(),
        );
        if ($secret === false) {
            throw new StorageException('The secret key of this library cannot be decrypted, APP_SECRET probably changed: enter the secret key again');
        }

        return $secret;
    }

    private function key(): string
    {
        return sodium_crypto_generichash('biblioteca-library-secret'.$this->appSecret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
