<?php

declare(strict_types=1);

namespace App\Tests\Library;

use App\Library\Storage\LocalStorage;
use App\Library\Storage\StorageException;
use App\Library\Storage\StoredFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

class LocalStorageTest extends TestCase
{
    private string $dir;
    private LocalStorage $storage;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/biblioteca-local-test-'.uniqid();
        (new Filesystem())->dumpFile($this->dir.'/source.epub', 'the book');
        (new Filesystem())->mkdir($this->dir.'/library');
        $this->storage = new LocalStorage($this->dir.'/library');
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testWritesMovesAndDeletes(): void
    {
        $this->storage->check(true);
        $this->storage->write($this->dir.'/source.epub', 'a/b/book.epub');
        self::assertFileExists($this->dir.'/source.epub', 'The caller deletes the source');
        self::assertSame(8, $this->storage->size('a/b/book.epub'));
        self::assertEquals([new StoredFile('a/b/book.epub', 8)], iterator_to_array($this->storage->files(), false));

        $this->storage->move('a/b/book.epub', 'c/book.epub');
        self::assertNull($this->storage->size('a/b/book.epub'));
        self::assertSame($this->dir.'/library/c/book.epub', $this->storage->localPath('c/book.epub'));

        $this->storage->removeEmptyFolders('a/b/');
        self::assertDirectoryDoesNotExist($this->dir.'/library/a');
        $this->storage->removeEmptyFolders('c/');
        self::assertFileExists($this->dir.'/library/c/book.epub');

        $this->storage->delete('c/book.epub');
        $this->storage->removeEmptyFolders('c/');
        self::assertDirectoryExists($this->dir.'/library', 'The root stays, even empty');
        $this->storage->removeEmptyFolders('');
        self::assertDirectoryExists($this->dir.'/library');
    }

    public function testNeverReplacesAFile(): void
    {
        $this->storage->write($this->dir.'/source.epub', 'a.epub');
        file_put_contents($this->dir.'/other.epub', 'another');
        $this->storage->write($this->dir.'/other.epub', 'b.epub');
        foreach ([fn () => $this->storage->write($this->dir.'/other.epub', 'a.epub'), fn () => $this->storage->move('b.epub', 'a.epub')] as $action) {
            try {
                $action();
                self::fail('The file exists');
            } catch (StorageException) {
            }
        }
        self::assertSame(8, $this->storage->size('a.epub'));
        self::assertSame(7, $this->storage->size('b.epub'));
    }

    public function testAMissingFolderIsAnError(): void
    {
        $storage = new LocalStorage($this->dir.'/not-mounted');
        $this->expectException(StorageException::class);
        iterator_to_array($storage->files());
    }
}
