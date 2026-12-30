<?php

declare(strict_types=1);

namespace App\Library\Storage;

/**
 * Where a library keeps its files.
 */
enum StorageType: string
{
    case Local = 'local';
    case S3 = 's3';
}
