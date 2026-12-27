<?php

declare(strict_types=1);

namespace App\Tests\Library;

use App\Entity\Library;
use App\Library\SecretCipher;
use App\Library\Storage\LibraryStorage;
use App\Library\Storage\StorageException;
use App\Library\Storage\StorageType;
use App\Library\Storage\StoredFile;
use App\Library\StorageFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

class S3StorageTest extends TestCase
{
    private string $dir;
    private FakeS3 $s3;
    private LibraryStorage $storage;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/biblioteca-s3-test-'.uniqid();
        (new Filesystem())->dumpFile($this->dir.'/book.epub', 'the book');
        $this->s3 = new FakeS3();
        $cipher = new SecretCipher('secret');
        $library = (new Library())->setName('Remote')->setType(StorageType::S3)->setEndpoint(FakeS3::ENDPOINT)->setBucket(FakeS3::BUCKET)->setPath('/shelf/')
            ->setAccessKey('access')->setSecretKey($cipher->encrypt('secret key'));
        $this->storage = (new StorageFactory($cipher, $this->dir, $this->s3->client()))->create($library);
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testUploadsReadsMovesAndDeletes(): void
    {
        $path = "é/L'Étranger + 100% #2.epub";
        self::assertNull($this->storage->size($path));
        self::assertNull($this->storage->localPath($path));

        $this->storage->write($this->dir.'/book.epub', $path);
        self::assertSame(['shelf/'.$path => 'the book'], $this->s3->objects);
        self::assertSame(8, $this->storage->size($path));

        $this->storage->move($path, 'c/new name.epub');
        self::assertSame(['shelf/c/new name.epub' => 'the book'], $this->s3->objects);

        $this->storage->download('c/new name.epub', $this->dir.'/copy.epub');
        self::assertSame('the book', file_get_contents($this->dir.'/copy.epub'));

        $this->storage->delete('c/new name.epub');
        self::assertSame([], $this->s3->objects);
        self::assertSame([], array_filter($this->s3->headers, static fn (string $header): bool => str_starts_with($header, 'x-amz-acl')), 'Buckets without ACLs refuse them');
    }

    public function testListsEveryPageOfItsFolderOnly(): void
    {
        $this->s3->pageSize = 2;
        $this->s3->objects = ['shelf/' => '', 'shelf/a.epub' => '1', 'shelf/b/' => '', 'shelf/b/c.cbz' => '22', 'shelf/d.pdf' => '333', 'shelf-2/other.epub' => '4'];

        self::assertEquals([new StoredFile('a.epub', 1), new StoredFile('b/c.cbz', 2), new StoredFile('d.pdf', 3)], iterator_to_array($this->storage->files(), false));
    }

    public function testNeverReplacesAFile(): void
    {
        $this->s3->objects = ['shelf/a.epub' => 'a', 'shelf/b.epub' => 'b'];
        foreach ([fn () => $this->storage->write($this->dir.'/book.epub', 'a.epub'), fn () => $this->storage->move('b.epub', 'a.epub')] as $action) {
            try {
                $action();
                self::fail('The file exists');
            } catch (StorageException) {
            }
        }
        self::assertSame(['shelf/a.epub' => 'a', 'shelf/b.epub' => 'b'], $this->s3->objects);
    }

    public function testAnIncompleteCopyKeepsTheOriginal(): void
    {
        $this->s3->objects = ['shelf/a.epub' => 'the book'];
        $this->s3->brokenCopies = true;
        try {
            $this->storage->move('a.epub', 'b.epub');
            self::fail('The copy is not complete');
        } catch (StorageException) {
        }
        self::assertSame('the book', $this->s3->objects['shelf/a.epub']);
    }

    /**
     * "Access denied" is not "no such file": the books would look deleted.
     */
    public function testARefusedRequestIsNotAMissingFile(): void
    {
        $this->s3->failures = ['HEAD' => 403, 'GET' => 403];
        foreach ([fn () => $this->storage->size('a.epub'), fn () => iterator_to_array($this->storage->files(), false), fn () => $this->storage->check(false)] as $action) {
            try {
                $action();
                self::fail('The bucket refused the request');
            } catch (StorageException $e) {
                self::assertStringNotContainsString('secret key', $e->getMessage());
            }
        }
    }

    public function testChecksThatItCanWrite(): void
    {
        $this->storage->check(true);
        self::assertSame([], $this->s3->objects, 'Nothing is left behind');

        $this->s3->failures = ['PUT' => 403];
        $this->storage->check(false);
        $this->expectException(StorageException::class);
        $this->storage->check(true);
    }
}
