<?php

declare(strict_types=1);

namespace App\Tests;

use App\Kobo\DeviceConfig\KoboConfigPatcher;
use PHPUnit\Framework\TestCase;

class KoboConfigPatcherTest extends TestCase
{
    private const string API = 'https://books.example.com/kobo/KEY';
    private const string HOST = 'https://books.example.com/';

    // Trimmed from a 6.0 firmware: no api_endpoint, binary Qt values that must survive
    private const string CONFIG = <<<'CONF'
        [ApplicationPreferences]
        CurrentLocale=fr
        LastSyncTime=@DateTime(\0\0\0\x10\0\0\0\0\0\0%\x8e\xcc\x4\x88z\x99\x1)

        [OneStoreServices]
        book=https://storeapi.kobo.com/v1/products/books/{ProductId}
        image_host=//cdn.kobo.com/book-images/
        image_url_quality_template=https://cdn.kobo.com/book-images/{ImageId}/{Width}/{Height}/{Quality}/{IsGreyscale}/image.jpg
        reading_services_host=https://readingservices.kobo.com
        store_host=www.kobo.com

        [PowerOptions]
        BedTime=@Variant(\0\0\0\xf\x4\x81\x90\x80)

        CONF;

    public function testConnectAndRestore(): void
    {
        $patcher = new KoboConfigPatcher();
        $patched = $patcher->connectToBiblioteca(self::CONFIG, self::API, self::HOST);

        self::assertStringContainsString("\nbook=https://books.example.com/kobo/KEY/v1/products/books/{ProductId}\n", $patched);
        self::assertStringContainsString("\nimage_host=https://books.example.com\n", $patched);
        self::assertStringContainsString("\nreading_services_host=https://books.example.com\n", $patched);
        self::assertStringContainsString("\nstore_host=www.kobo.com\n", $patched);
        // Missing keys are added at the end of the section, before the blank line
        self::assertStringContainsString("store_host=www.kobo.com\napi_endpoint=https://books.example.com/kobo/KEY\nimage_url_template=https://books.example.com/kobo/KEY/image/", $patched);
        self::assertStringEndsWith("\n\n[PowerOptions]\nBedTime=@Variant(\\0\\0\\0\\xf\\x4\\x81\\x90\\x80)\n", $patched);
        self::assertStringContainsString('LastSyncTime=@DateTime(\0\0\0\x10\0\0\0\0\0\0%\x8e\xcc\x4\x88z\x99\x1)', $patched);

        $restored = $patcher->restoreKoboStore($patched, self::API);
        self::assertStringContainsString("\nbook=https://storeapi.kobo.com/v1/products/books/{ProductId}\n", $restored);
        self::assertStringContainsString("\napi_endpoint=https://storeapi.kobo.com\n", $restored);
        self::assertStringContainsString("\nimage_host=//cdn.kobo.com/book-images/\n", $restored);
        self::assertStringNotContainsString('books.example.com', $restored);
    }

    public function testAddsTheSectionAndKeepsWindowsLineEndings(): void
    {
        $patched = new KoboConfigPatcher()->connectToBiblioteca("[Reading]\r\nDarkMode=true\r\n", self::API, self::HOST);

        self::assertStringStartsWith("[Reading]\r\nDarkMode=true\r\n\r\n[OneStoreServices]\r\napi_endpoint=https://books.example.com/kobo/KEY\r\n", $patched);
        self::assertTrue(KoboConfigPatcher::looksLikeKoboConfig($patched));
        self::assertFalse(KoboConfigPatcher::looksLikeKoboConfig('<html>'));
    }
}
