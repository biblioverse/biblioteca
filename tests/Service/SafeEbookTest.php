<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\BookFiles\SafeEbook;
use App\Service\BookManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Reading an empty book file must not delete it (php-ebook's archive reader does).
 */
class SafeEbookTest extends KernelTestCase
{
    public function testEmptyFilesSurviveMetadataReads(): void
    {
        $path = sys_get_temp_dir().'/biblioteca-empty-'.uniqid().'.epub';
        touch($path);

        try {
            self::assertNull(SafeEbook::read($path));
            self::assertFalse(SafeEbook::isValid($path));

            self::bootKernel();
            $bookManager = static::getContainer()->get(BookManager::class);
            self::assertInstanceOf(BookManager::class, $bookManager);
            try {
                $bookManager->extractEbookMetadata(new \SplFileInfo($path));
                self::fail('An empty file has no metadata');
            } catch (\Exception) {
            }

            self::assertFileExists($path);
        } finally {
            @unlink($path);
        }
    }
}
