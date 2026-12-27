<?php

declare(strict_types=1);

namespace App\Tests;

use App\Library\Libraries;
use App\Library\RemoteFileCache;
use App\Library\SecretCipher;
use App\Library\StorageFactory;
use App\Repository\LibraryRepository;
use App\Service\BookFiles\BookImageExtractor;
use App\Service\BookFileSystemManager;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The file system services on a temporary directory: books/ is the built-in library, covers/ has the covers and cache/
 * the copies of the remote files.
 */
trait TemporaryLibraryTrait
{
    protected function librariesIn(string $dir, ?HttpClientInterface $httpClient = null): Libraries
    {
        $repository = static::getContainer()->get(LibraryRepository::class);
        self::assertInstanceOf(LibraryRepository::class, $repository);

        return new Libraries($repository, new StorageFactory(new SecretCipher('test-secret'), $dir.'/books/', $httpClient));
    }

    protected function fileSystemManagerIn(string $dir, string $folderFormat, string $fileFormat, ?Libraries $libraries = null): BookFileSystemManager
    {
        $security = static::getContainer()->get(Security::class);
        self::assertInstanceOf(Security::class, $security);
        $slugger = static::getContainer()->get(SluggerInterface::class);
        self::assertInstanceOf(SluggerInterface::class, $slugger);

        return new BookFileSystemManager($security, $dir, $folderFormat, $fileFormat, $slugger, new NullLogger(), new BookImageExtractor(new NullLogger()), $libraries ?? $this->librariesIn($dir), new RemoteFileCache($dir.'/cache'));
    }
}
