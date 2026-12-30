<?php

declare(strict_types=1);

namespace App\Library\Storage;

use AsyncAws\Core\Exception\Exception as AwsException;
use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\S3\S3Client;

/**
 * A library in an S3 bucket (AWS, MinIO, Garage, Cloudflare R2, Backblaze B2…). No request sends an ACL: buckets with
 * ACLs disabled (the default on AWS) and several S3 compatible servers refuse them.
 */
final readonly class S3Storage implements LibraryStorage
{
    private const string PROBE = '.biblioteca-check';

    private string $prefix;

    public function __construct(private S3Client $client, private string $bucket, string $prefix)
    {
        $prefix = trim($prefix, '/');
        $this->prefix = $prefix === '' ? '' : $prefix.'/';
    }

    #[\Override]
    public function check(bool $writable): void
    {
        $this->run('Could not read the bucket', function (): void {
            $this->client->listObjectsV2(['Bucket' => $this->bucket, 'Prefix' => $this->prefix, 'MaxKeys' => 1])->resolve();
        });
        if ($writable) {
            $this->run('Could not write in the bucket', function (): void {
                $this->client->putObject(['Bucket' => $this->bucket, 'Key' => $this->key(self::PROBE), 'Body' => 'ok'])->resolve();
                $this->client->deleteObject(['Bucket' => $this->bucket, 'Key' => $this->key(self::PROBE)])->resolve();
            });
        }
    }

    #[\Override]
    public function size(string $path): ?int
    {
        return $this->run('Could not read '.$path, function () use ($path): ?int {
            try {
                return $this->client->headObject(['Bucket' => $this->bucket, 'Key' => $this->key($path)])->getContentLength() ?? 0;
            } catch (HttpException $e) {
                if ($e->getCode() === 404) {
                    return null;
                }
                throw $e;
            }
        });
    }

    #[\Override]
    public function files(): iterable
    {
        try {
            foreach ($this->client->listObjectsV2(['Bucket' => $this->bucket, 'Prefix' => $this->prefix])->getContents() as $object) {
                $path = substr((string) $object->getKey(), strlen($this->prefix));
                // Some tools create empty objects for the folders
                if ($path !== '' && !str_ends_with($path, '/')) {
                    yield new StoredFile($path, (int) $object->getSize());
                }
            }
        } catch (AwsException $e) {
            throw self::failure('Could not list the files of the bucket', $e);
        }
    }

    #[\Override]
    public function folders(string $folder): array
    {
        $prefix = $this->key(trim($folder, '/') === '' ? '' : trim($folder, '/').'/');
        try {
            $folders = [];
            foreach ($this->client->listObjectsV2(['Bucket' => $this->bucket, 'Prefix' => $prefix, 'Delimiter' => '/'])->getCommonPrefixes() as $common) {
                $name = rtrim(substr((string) $common->getPrefix(), strlen($prefix)), '/');
                if ($name !== '' && !str_starts_with($name, '.')) {
                    $folders[] = $name;
                }
            }
        } catch (AwsException $e) {
            throw self::failure('Could not list the folders of the bucket', $e);
        }
        natcasesort($folders);

        return array_values($folders);
    }

    #[\Override]
    public function localPath(string $path): null
    {
        return null;
    }

    #[\Override]
    public function download(string $path, string $destination): void
    {
        $this->run('Could not download '.$path, function () use ($path, $destination): void {
            $file = fopen($destination, 'w');
            if ($file === false) {
                throw new StorageException(sprintf('Could not write "%s"', $destination));
            }
            try {
                $written = 0;
                $object = $this->client->getObject(['Bucket' => $this->bucket, 'Key' => $this->key($path)]);
                foreach ($object->getBody()->getChunks() as $chunk) {
                    if (fwrite($file, $chunk) !== strlen($chunk)) {
                        throw new StorageException(sprintf('Could not write "%s", is the disk full?', $destination));
                    }
                    $written += strlen($chunk);
                }
                $expected = $object->getContentLength();
                if ($expected !== null && $expected !== $written) {
                    throw new StorageException(sprintf('Incomplete download of %s: %d bytes of %d', $path, $written, $expected));
                }
            } finally {
                fclose($file);
            }
        });
    }

    #[\Override]
    public function write(string $source, string $path): void
    {
        $this->run('Could not upload '.$path, function () use ($source, $path): void {
            $this->assertFree($path);
            $file = fopen($source, 'r');
            if ($file === false) {
                throw new StorageException(sprintf('Could not read "%s"', $source));
            }
            try {
                $this->client->putObject(['Bucket' => $this->bucket, 'Key' => $this->key($path), 'Body' => $file, 'ContentLength' => (int) filesize($source)])->resolve();
            } finally {
                if (is_resource($file)) {
                    fclose($file);
                }
            }
            // The caller deletes the source next: be sure that the bucket has all of it
            if ($this->size($path) !== filesize($source)) {
                throw new StorageException(sprintf('Incomplete upload of %s', $path));
            }
        });
    }

    #[\Override]
    public function move(string $from, string $to): void
    {
        $this->run('Could not move '.$from, function () use ($from, $to): void {
            $this->assertFree($to);
            $this->client->copyObject([
                'Bucket' => $this->bucket,
                'Key' => $this->key($to),
                'CopySource' => rawurlencode($this->bucket).'/'.implode('/', array_map(rawurlencode(...), explode('/', $this->key($from)))),
            ])->resolve();
            // S3 cannot rename: a copy that failed must not lose the book
            if ($this->size($to) === null || $this->size($to) !== $this->size($from)) {
                throw new StorageException(sprintf('Incomplete copy of %s to %s', $from, $to));
            }
            $this->delete($from);
        });
    }

    #[\Override]
    public function delete(string $path): void
    {
        $this->run('Could not delete '.$path, function () use ($path): void {
            $this->client->deleteObject(['Bucket' => $this->bucket, 'Key' => $this->key($path)])->resolve();
        });
    }

    #[\Override]
    public function removeEmptyFolders(string $folder): void
    {
        // A bucket has no folders
    }

    private function key(string $path): string
    {
        return $this->prefix.ltrim($path, '/');
    }

    private function assertFree(string $path): void
    {
        if ($this->size($path) !== null) {
            throw new StorageException(sprintf('There is already a file at "%s"', $path));
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $action
     *
     * @return T
     */
    private function run(string $message, callable $action): mixed
    {
        try {
            return $action();
        } catch (AwsException $e) {
            throw self::failure($message, $e);
        }
    }

    private static function failure(string $message, AwsException $e): StorageException
    {
        $details = $e instanceof HttpException && $e->getAwsCode() !== null ? trim($e->getAwsCode().' '.$e->getAwsMessage()) : $e->getMessage();

        return new StorageException($message.': '.$details, 0, $e);
    }
}
