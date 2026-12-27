<?php

declare(strict_types=1);

namespace App\Tests\Library;

use App\Entity\Library;
use App\Library\RemoteFileCache;
use App\Library\Storage\LocalStorage;
use App\Library\Storage\StorageException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * With a local storage in place of the remote one: the cache only downloads from it.
 */
class RemoteFileCacheTest extends TestCase
{
    private string $dir;
    private LocalStorage $storage;
    private Library $library;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/biblioteca-cache-test-'.uniqid();
        $this->storage = new LocalStorage($this->dir.'/remote');
        $this->library = (new Library())->setBucket('bucket');
        foreach (['a', 'b', 'c'] as $name) {
            (new Filesystem())->dumpFile($this->dir.'/remote/'.$name.'.epub', str_repeat($name, 600 * 1024));
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testDownloadsOnce(): void
    {
        $cache = new RemoteFileCache($this->dir.'/cache');
        self::assertFalse($cache->has($this->library, 'a.epub', 614400));
        $file = $cache->get($this->library, $this->storage, 'a.epub', 614400);
        self::assertSame('a.epub', $file->getFilename());
        self::assertFileEquals($this->dir.'/remote/a.epub', $file->getPathname());
        self::assertTrue($cache->has($this->library, 'a.epub', 614400));

        unlink($this->dir.'/remote/a.epub');
        self::assertSame($file->getPathname(), $cache->get($this->library, $this->storage, 'a.epub', 614400)->getPathname());
    }

    public function testRemovesTheFilesUsedLeastRecently(): void
    {
        $cache = new RemoteFileCache($this->dir.'/cache', 1);
        $old = $cache->get($this->library, $this->storage, 'a.epub', 614400);
        touch($old->getPath(), time() - 3600);
        $cache->get($this->library, $this->storage, 'b.epub', 614400);
        self::assertFalse($cache->has($this->library, 'a.epub', 614400));

        // Just used: may be being read, even if the cache is over its limit
        $cache->get($this->library, $this->storage, 'c.epub', 614400);
        self::assertTrue($cache->has($this->library, 'b.epub', 614400));
    }

    public function testAFailedDownloadLeavesNothing(): void
    {
        $cache = new RemoteFileCache($this->dir.'/cache');
        try {
            $cache->get($this->library, $this->storage, 'missing.epub', 1);
            self::fail('There is no such file');
        } catch (StorageException) {
        }
        self::assertFalse($cache->has($this->library, 'missing.epub', 1));
        self::assertCount(0, (new Finder())->files()->ignoreDotFiles(false)->in($this->dir.'/cache'));
    }
}
