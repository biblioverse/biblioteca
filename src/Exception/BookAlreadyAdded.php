<?php

declare(strict_types=1);

namespace App\Exception;

use App\Entity\Book;

/**
 * The same file is already in a library.
 */
class BookAlreadyAdded extends \RuntimeException
{
    public function __construct(public readonly Book $book)
    {
        parent::__construct(sprintf('This file is already in the library, as "%s" (%s)', $book->getDisplayTitle(), $book->getFilePath()));
    }
}
