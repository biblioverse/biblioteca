<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Book;
use App\Entity\Library;
use App\Exception\BookFileNotFound;
use App\Library\Storage\StorageException;
use App\Library\Storage\StoredFile;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The files of the books, in their libraries (App\Library), and their covers, always on this server.
 */
interface BookFileSystemManagerInterface
{
    /**
     * The books folder of the app: the built-in library, with the consume folder.
     */
    public function getBooksDirectory(): string;

    public function getConsumeDirectory(): string;

    public function getCoverDirectory(): string;

    public function getCoverFilename(Book $book): ?string;

    public function getBookSize(Book $book): ?int;

    public function getCoverSize(Book $book): ?int;

    /**
     * @throws StorageException when the library cannot be reached: the book may still exist
     */
    public function fileExist(Book $book): bool;

    public function coverExist(Book $book): bool;

    /**
     * The file of a book on this server: a local copy when its library is remote (downloaded when it is not there yet).
     *
     * @throws BookFileNotFound
     * @throws StorageException
     */
    public function getBookFile(Book $book): \SplFileInfo;

    /**
     * Whether getBookFile() answers without downloading anything.
     */
    public function isOnThisServer(Book $book): bool;

    /**
     * A file of a library that is not a book yet, on this server.
     *
     * @throws StorageException
     */
    public function getLibraryFile(Library $library, StoredFile $file): \SplFileInfo;

    public function getFileChecksum(\SplFileInfo $file): string;

    /**
     * The folder the naming format gives the book, in its library or in another one.
     */
    public function getCalculatedFilePath(Book $book, ?Library $library = null): string;

    public function getCalculatedFileName(Book $book, ?Library $library = null): string;

    /**
     * Whether the file is not where the naming format puts it.
     */
    public function needsRelocation(Book $book): bool;

    public function extractCover(Book $book): Book;

    public function uploadBookCover(UploadedFile $file, Book $book): Book;

    public function deleteBookFiles(Book $book): void;

    /**
     * @param array<int, UploadedFile> $files
     */
    public function uploadFilesToConsumeDirectory(array $files): void;

    /**
     * @return array<string, \SplFileInfo> by path
     */
    public function getConsumeFiles(): array;

    /**
     * The book files of a library, without the ones of the libraries inside it.
     *
     * @return iterable<StoredFile>
     *
     * @throws StorageException
     */
    public function getLibraryFiles(Library $library): iterable;

    /**
     * Copies a file of this server to its place in a library, and sets it as the file of the book. The caller removes
     * the source once the book is saved.
     *
     * @throws StorageException
     */
    public function addToLibrary(Book $book, \SplFileInfo $source, Library $library): void;

    /**
     * Moves the file of the book, and its cover, where the naming format of its library puts them.
     */
    public function renameFiles(Book $book): Book;

    /**
     * Moves the cover where the naming format puts it.
     */
    public function relocateCover(Book $book): void;

    /**
     * Reads the list of files of the remote libraries once: fileExist() then answers without a request per book.
     *
     * @return array<string, string> the libraries that cannot be read: name => error
     */
    public function preloadLibraries(): array;

    /**
     * Removes the empty folders of the libraries whose files Biblioteca may move, and of the covers.
     */
    public function removeEmptyFolders(): void;
}
