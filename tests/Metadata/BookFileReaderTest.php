<?php

namespace App\Tests\Metadata;

use App\Entity\Book;
use App\Metadata\BookFileReader;
use App\Repository\BookRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class BookFileReaderTest extends KernelTestCase
{
    public function testReadsTheBookFile(): void
    {
        $reader = static::getContainer()->get(BookFileReader::class);
        self::assertInstanceOf(BookFileReader::class, $reader);
        $book = static::getContainer()->get(BookRepository::class)->findOneBy(['title' => 'The Odyssey']);
        self::assertInstanceOf(Book::class, $book);

        $info = $reader->read($book);

        // This EPUB has no table of contents: the text comes from its HTML files, after the Gutenberg licence
        self::assertNotNull($info['opening_text']);
        self::assertLessThanOrEqual(BookFileReader::OPENING_TEXT_CHARS, mb_strlen($info['opening_text']));
        self::assertStringNotContainsStringIgnoringCase('project gutenberg', mb_substr($info['opening_text'], 0, 300));
        self::assertNotSame([], $info['subjects']);
    }

    public function testMissingFile(): void
    {
        $book = new Book();
        $book->setTitle('Nowhere');
        $book->setBookPath('missing/');
        $book->setBookFilename('missing.epub');
        $reader = static::getContainer()->get(BookFileReader::class);
        self::assertInstanceOf(BookFileReader::class, $reader);

        self::assertSame(['description' => null, 'subjects' => [], 'isbns' => [], 'opening_text' => null], $reader->read($book));
    }

    public function testIsbn(): void
    {
        self::assertSame('9782253004226', BookFileReader::normalizeIsbn('urn:isbn:978-2-253-00422-6'));
        self::assertSame('123456789X', BookFileReader::normalizeIsbn('ISBN 1-23456-789-x'));
        self::assertNull(BookFileReader::normalizeIsbn('uuid:1234'));
    }
}
