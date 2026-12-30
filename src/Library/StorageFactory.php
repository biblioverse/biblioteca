<?php

declare(strict_types=1);

namespace App\Library;

use App\Entity\Library;
use App\Library\Storage\LibraryStorage;
use App\Library\Storage\LocalStorage;
use App\Library\Storage\S3Storage;
use App\Library\Storage\StorageException;
use App\Library\Storage\StorageType;
use AsyncAws\Core\Credentials\Credentials;
use AsyncAws\Core\HttpClient\AwsRetryStrategy;
use AsyncAws\S3\S3Client;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Opens the storage of a library from its settings.
 */
class StorageFactory
{
    /** Seconds without any data before giving up: pages wait for the bucket */
    private const float TIMEOUT = 20;

    public function __construct(
        private readonly SecretCipher $cipher,
        #[Autowire(param: 'app.books_directory')]
        private readonly string $booksDirectory,
        private readonly ?HttpClientInterface $httpClient = null,
    ) {
    }

    /**
     * @throws StorageException
     */
    public function create(Library $library): LibraryStorage
    {
        if ($library->getType() === StorageType::Local) {
            return new LocalStorage($this->localFolder($library));
        }
        if ($library->getBucket() === null || $library->getAccessKey() === null || $library->getSecretKey() === null) {
            throw new StorageException(sprintf('The bucket, the access key or the secret key of the library "%s" is missing', $library->getName()));
        }
        $options = ['region' => $library->getRegion() ?? 'us-east-1', 'pathStyleEndpoint' => $library->isPathStyle() ? 'true' : 'false'];
        if ($library->getEndpoint() !== null) {
            $options['endpoint'] = $library->getEndpoint();
        }
        // Given credentials only, never the ones of the environment of the server
        $credentials = new Credentials($library->getAccessKey(), $this->cipher->decrypt($library->getSecretKey()));
        $httpClient = $this->httpClient ?? new RetryableHttpClient(HttpClient::create(['timeout' => self::TIMEOUT]), new AwsRetryStrategy(), 2);

        return new S3Storage(new S3Client($options, $credentials, $httpClient), $library->getBucket(), $library->getPath());
    }

    /**
     * Where the library is, ending with a slash: two libraries with the same location have the same files, and one whose
     * location starts with another's is inside it.
     */
    public function location(Library $library): string
    {
        if ($library->getType() === StorageType::Local) {
            return 'file://'.self::realPath($this->localFolder($library)).'/';
        }
        $prefix = trim($library->getPath(), '/');

        return sprintf('s3://%s/%s/', strtolower($library->getEndpoint() ?? 'aws'), $library->getBucket()).($prefix === '' ? '' : $prefix.'/');
    }

    /**
     * Without its links and trailing slash; as given when it does not exist.
     */
    public static function realPath(string $path): string
    {
        $real = (new \SplFileInfo($path))->getRealPath();

        return rtrim($real === false ? $path : $real, '/');
    }

    private function localFolder(Library $library): string
    {
        return $library->isBuiltIn() ? $this->booksDirectory : $library->getPath();
    }
}
