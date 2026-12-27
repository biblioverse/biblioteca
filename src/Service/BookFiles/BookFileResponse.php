<?php

declare(strict_types=1);

namespace App\Service\BookFiles;

use App\Entity\Book;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Sends the file of a book. The book files are never served by the web server itself (public/.htaccess): it does not
 * know who may see which book.
 */
final class BookFileResponse
{
    /**
     * @param HeaderUtils::DISPOSITION_* $disposition
     */
    public static function create(Book $book, \SplFileInfo $file, string $disposition): BinaryFileResponse
    {
        $response = new BinaryFileResponse($file, autoEtag: false, autoLastModified: true);
        $response->setPrivate();
        $response->headers->set('Content-Type', match (strtolower($book->getExtension())) {
            'epub' => 'application/epub+zip',
            'pdf' => 'application/pdf',
            'mobi' => 'application/x-mobipocket-ebook',
            'cbz' => 'application/vnd.comicbook+zip',
            'cbr' => 'application/vnd.comicbook-rar',
            default => 'application/octet-stream',
        });

        $filename = basename($book->getBookFilename());
        $simpleName = rawurlencode(sprintf('book-%s-%s', $book->getId(), preg_replace('/[^a-zA-Z0-9\.\-_]/', '_', $filename)));
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition($disposition, rawurlencode($filename), $simpleName));

        return $response;
    }
}
