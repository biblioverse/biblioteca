<?php

namespace App\Metadata;

use App\Entity\Book;
use App\Metadata\Quality\TextCleaner;
use App\Service\BookFiles\PdfDocument;
use App\Service\BookFiles\SafeEbook;
use App\Service\BookFileSystemManagerInterface;
use Kiwilan\Ebook\Ebook;
use Kiwilan\Ebook\Formats\Epub\EpubModule;

/**
 * What the book file itself says about the book: the publisher's description, subjects, ISBN and the opening text.
 *
 * @phpstan-type BookFileInfo array{description: ?string, subjects: list<string>, isbns: list<string>, opening_text: ?string}
 */
class BookFileReader
{
    /**
     * Enough of the beginning to describe the premise, without spoiling the end.
     */
    public const int OPENING_TEXT_CHARS = 8000;

    /**
     * Front and back matter that says nothing about the story.
     */
    private const string SKIP = '/\b(?:copyright|table (?:des matières|of contents)|sommaire|contents|dédicace|dedication|remerciements|acknowledg(?:e)?ments|du même auteur|also by|titre original|isbn|cover|couverture|title page|page de titre|achevé d\'imprimer|mentions légales|project gutenberg)\b/iu';

    private const int MIN_CHAPTER_CHARS = 800;

    public function __construct(private readonly BookFileSystemManagerInterface $fileSystemManager)
    {
    }

    /**
     * @return BookFileInfo
     */
    public function read(Book $book): array
    {
        $info = ['description' => null, 'subjects' => [], 'isbns' => [], 'opening_text' => null];
        if (!$this->fileSystemManager->fileExist($book)) {
            return $info;
        }
        $file = $this->fileSystemManager->getBookFile($book);
        if (PdfDocument::supports($file)) {
            return $this->readPdf($file, $info);
        }
        $ebook = SafeEbook::read($file->getRealPath());
        if (!$ebook instanceof Ebook) {
            return $info;
        }

        $description = TextCleaner::clean((string) $ebook->getDescription());
        $info['description'] = $description === '' ? null : $description;
        $info['subjects'] = array_values(array_filter(array_map(trim(...), $ebook->getTags()), static fn (string $s) => $s !== ''));
        foreach ($ebook->getIdentifiers() as $identifier) {
            $isbn = self::normalizeIsbn((string) $identifier->getValue());
            if ($isbn !== null && !in_array($isbn, $info['isbns'], true)) {
                $info['isbns'][] = $isbn;
            }
        }

        $epub = $ebook->getParser()?->getEpub();
        if ($epub instanceof EpubModule) {
            $info['opening_text'] = $this->openingText($epub);
        }

        return $info;
    }

    /**
     * @param BookFileInfo $info
     *
     * @return BookFileInfo
     */
    private function readPdf(\SplFileInfo $file, array $info): array
    {
        try {
            $pdf = PdfDocument::open($file)->info();
        } catch (\RuntimeException) {
            return $info;
        }
        $description = TextCleaner::clean($pdf['Subject'] ?? '');
        $info['description'] = $description === '' ? null : $description;
        $info['subjects'] = PdfDocument::keywords($pdf);

        return $info;
    }

    private function openingText(EpubModule $epub): ?string
    {
        // Chapters come from the NCX table of contents, which many EPUB 3 files don't have: use the HTML files then
        $parts = [];
        foreach ($epub->getChapters() as $chapter) {
            $parts[] = [$chapter->getLabel(), $chapter->getContent()];
        }
        if ($parts === []) {
            foreach ($epub->getHtml() as $html) {
                $parts[] = [$html->getFilename(), (string) $html->getBody()];
            }
        }

        $text = '';
        foreach ($parts as [$label, $html]) {
            $content = TextCleaner::clean($html);
            if (mb_strlen($content) < self::MIN_CHAPTER_CHARS || preg_match(self::SKIP, mb_substr($label.' '.$content, 0, 300)) === 1) {
                continue;
            }
            $text .= ($text === '' ? '' : "\n\n").$content;
            if (mb_strlen($text) >= self::OPENING_TEXT_CHARS) {
                break;
            }
        }
        $text = trim(mb_substr($text, 0, self::OPENING_TEXT_CHARS));

        return $text === '' ? null : $text;
    }

    /**
     * @return ?string ISBN-10 or ISBN-13 without separators
     */
    public static function normalizeIsbn(string $value): ?string
    {
        $isbn = strtoupper((string) preg_replace('/[^0-9Xx]/', '', preg_replace('/^(?:urn:)?isbn:?/i', '', trim($value)) ?? ''));

        return preg_match('/^(?:\d{9}[\dX]|97[89]\d{10})$/', $isbn) === 1 ? $isbn : null;
    }
}
