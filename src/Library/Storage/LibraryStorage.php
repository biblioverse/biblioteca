<?php

declare(strict_types=1);

namespace App\Library\Storage;

/**
 * The files of one library. Paths are relative to the root of the library, without leading slash.
 */
interface LibraryStorage
{
    /**
     * Checks that the library can be read and, when asked, written.
     *
     * @throws StorageException
     */
    public function check(bool $writable): void;

    /**
     * The size of a file in bytes, null when it does not exist.
     *
     * @throws StorageException
     */
    public function size(string $path): ?int;

    /**
     * Every file of the library, by path.
     *
     * @return iterable<StoredFile>
     *
     * @throws StorageException
     */
    public function files(): iterable;

    /**
     * The names of the folders in a folder ("" for the root), sorted, without the hidden ones.
     *
     * @return list<string>
     *
     * @throws StorageException
     */
    public function folders(string $folder): array;

    /**
     * Where the file is on this server, null for a remote storage (see download()).
     */
    public function localPath(string $path): ?string;

    /**
     * Copies a file of the library to a local file.
     *
     * @throws StorageException
     */
    public function download(string $path, string $destination): void;

    /**
     * Copies a local file into the library. Fails when there is already a file.
     *
     * @throws StorageException
     */
    public function write(string $source, string $path): void;

    /**
     * Fails when there is already a file at the destination.
     *
     * @throws StorageException
     */
    public function move(string $from, string $to): void;

    /**
     * Does nothing when the file does not exist.
     *
     * @throws StorageException
     */
    public function delete(string $path): void;

    /**
     * Removes the folder and its parents while they are empty.
     */
    public function removeEmptyFolders(string $folder): void;
}
