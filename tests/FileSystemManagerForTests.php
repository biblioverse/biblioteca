<?php

declare(strict_types=1);

namespace App\Tests;

use App\Library\Libraries;
use App\Library\RemoteFileCache;
use App\Service\BookFiles\BookImageExtractor;
use App\Service\BookFileSystemManager;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\String\Slugger\SluggerInterface;

class FileSystemManagerForTests extends BookFileSystemManager
{
    public function __construct(
        Security $security,
        SluggerInterface $slugger,
        LoggerInterface $logger,
        BookImageExtractor $imageExtractor,
        protected string $publicDirectory,
        Libraries $libraries,
        RemoteFileCache $remoteFiles,
    ) {
        parent::__construct(
            $security,
            $publicDirectory,
            '{authorFirst}/{author}/{serie}/{title}',
            '{serie}-{serieIndex}-{title}',
            $slugger,
            $logger,
            $imageExtractor,
            $libraries,
            $remoteFiles,
        );
    }
}
