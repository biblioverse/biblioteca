<?php

declare(strict_types=1);

namespace App\Library;

use App\Entity\Book;
use App\Entity\Library;
use App\Exception\BookFileNotFound;
use App\Library\Storage\StorageException;
use App\Library\Storage\StoredFile;
use App\Service\BookFileSystemManagerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Moves books from a library to another. The original is deleted last, once the copy is complete and the book saved:
 * a failure on the way never loses a file.
 */
class LibraryMover
{
    public function __construct(
        private readonly Libraries $libraries,
        private readonly BookFileSystemManagerInterface $fileSystemManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws StorageException
     * @throws BookFileNotFound
     */
    public function move(Book $book, Library $target): void
    {
        $source = $this->libraries->of($book);
        if ($source === $target) {
            return;
        }
        $path = $book->getFilePath();
        $location = $this->libraries->locate($source, $path);
        $targetLocation = $this->libraries->locate($target, '');
        // The folder of the target is inside the source's, and has the file already
        if (str_starts_with($location, $targetLocation) && !str_starts_with($this->libraries->locate($source, ''), $targetLocation)) {
            $file = new StoredFile(substr($location, strlen($targetLocation)), 0);
            $book->setLibrary($target);
            $book->setBookPath($file->folder());
            $book->setBookFilename($file->name());
            $this->entityManager->flush();

            return;
        }

        $this->fileSystemManager->addToLibrary($book, $this->fileSystemManager->getBookFile($book), $target);
        try {
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            $this->libraries->storage($target)->delete($book->getFilePath());
            throw $e;
        }

        $this->fileSystemManager->relocateCover($book);
        $this->entityManager->flush();
        try {
            $storage = $this->libraries->storage($source);
            $storage->delete($path);
            $storage->removeEmptyFolders((new StoredFile($path, 0))->folder());
        } catch (StorageException $e) {
            // The book is moved: the original left behind would come back at the next scan, as "already added"
            $this->logger->error('Could not delete the original of a moved book', ['book' => $book->getId(), 'path' => $path, 'exception' => $e]);
        }
    }
}
