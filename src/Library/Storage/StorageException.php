<?php

declare(strict_types=1);

namespace App\Library\Storage;

/**
 * The storage of a library cannot be used (folder missing, bucket unreachable, access denied…). Never means "no such
 * file": a storage that does not answer must not make its books look like they were deleted.
 */
class StorageException extends \RuntimeException
{
}
