<?php

declare(strict_types=1);

namespace App\Kobo\Comic;

use App\Entity\Book;
use App\Service\BookFiles\ComicArchive;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Kobo devices only sync EPUB files: a comic is sent as a fixed-layout EPUB 3 with one image per page. The devices show
 * it with their KEPUB reader as is: kepubify is made for text and must not touch it.
 *
 * The images are copied without being compressed again, except in the formats the devices do not know (WebP).
 *
 * @phpstan-type Page array{file: string, name: string, mimeType: string, width: int, height: int}
 */
final readonly class ComicEpubConverter
{
    public const array EXTENSIONS = ['cbz', 'cbr', 'cb7', 'cbt'];

    private const array DEVICE_IMAGES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'];
    private const int JPEG_QUALITY = 90;

    public function __construct(private LoggerInterface $koboKepubifyLogger)
    {
    }

    public static function supports(Book $book): bool
    {
        return in_array(strtolower($book->getExtension()), self::EXTENSIONS, true);
    }

    /**
     * @return string path of a temporary file, that the caller removes
     *
     * @throws ComicConversionFailed
     */
    public function convert(Book $book, \SplFileInfo $file): string
    {
        // Converting the images of a long comic takes more than the default limit
        set_time_limit(0);

        $filesystem = new Filesystem();
        $directory = sys_get_temp_dir().'/'.uniqid('comic_epub_', true);
        $target = $directory.'.epub';
        try {
            $filesystem->mkdir($directory);
            $archive = ComicArchive::open($file) ?? throw new ComicConversionFailed($file->getPathname(), 'this is not a comic archive');

            $pages = [];
            foreach ($archive->extractAll($directory) as $image) {
                $page = $this->page($image, count($pages) + 1);
                if ($page === null) {
                    $this->koboKepubifyLogger->warning('Unreadable page left out of the EPUB of {book}: {page}', ['book' => $book->getUuid(), 'page' => basename($image)]);
                    continue;
                }
                $pages[] = $page;
            }
            if ($pages === []) {
                throw new ComicConversionFailed($file->getPathname(), 'it has no readable page');
            }
            $this->write($target, $book, $pages, $this->isRightToLeft($directory));

            return $target;
        } catch (\Throwable $e) {
            $filesystem->remove($target);

            throw $e instanceof ComicConversionFailed ? $e : new ComicConversionFailed($file->getPathname(), $e->getMessage(), $e);
        } finally {
            $filesystem->remove($directory);
        }
    }

    /**
     * @return Page|null
     */
    private function page(string $file, int $number): ?array
    {
        // The extension of the images is often wrong
        $info = @getimagesize($file);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return null;
        }
        $mimeType = $info['mime'];
        if (!isset(self::DEVICE_IMAGES[$mimeType])) {
            if (!$this->toJpeg($file)) {
                return null;
            }
            $mimeType = 'image/jpeg';
        }

        return ['file' => $file, 'name' => sprintf('%04d.%s', $number, self::DEVICE_IMAGES[$mimeType]), 'mimeType' => $mimeType, 'width' => $info[0], 'height' => $info[1]];
    }

    private function toJpeg(string $file): bool
    {
        $image = @imagecreatefromstring((string) file_get_contents($file));
        if ($image === false) {
            return false;
        }
        // JPEG has no transparency: what is transparent would be black
        $page = imagecreatetruecolor(imagesx($image), imagesy($image));
        if ($page === false) {
            return false;
        }
        imagefill($page, 0, 0, (int) imagecolorallocate($page, 255, 255, 255));
        imagecopy($page, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        return imagejpeg($page, $file, self::JPEG_QUALITY);
    }

    /**
     * Mangas say it in the ComicInfo.xml file of the archive.
     */
    private function isRightToLeft(string $directory): bool
    {
        $info = $directory.'/ComicInfo.xml';
        if (!is_file($info) || is_link($info)) {
            return false;
        }

        return preg_match('~<Manga>\s*YesAndRightToLeft\s*</Manga>~i', (string) file_get_contents($info)) === 1;
    }

    /**
     * @param non-empty-list<Page> $pages
     */
    private function write(string $target, Book $book, array $pages, bool $rightToLeft): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create the EPUB file');
        }
        // The first entry, not compressed: this is how an EPUB is recognized
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/container.xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">
              <rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles>
            </container>
            XML);

        $title = self::escape($book->getDisplayTitle());
        $identifier = self::escape('urn:uuid:'.$book->getUuid());
        $zip->addFromString('OEBPS/content.opf', $this->package($book, $pages, $rightToLeft));
        $zip->addFromString('OEBPS/nav.xhtml', <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE html>
            <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops">
            <head><title>{$title}</title></head>
            <body><nav epub:type="toc" id="toc"><ol><li><a href="page-0001.xhtml">{$title}</a></li></ol></nav></body>
            </html>
            XML);
        $zip->addFromString('OEBPS/toc.ncx', <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1">
            <head><meta name="dtb:uid" content="{$identifier}"/></head>
            <docTitle><text>{$title}</text></docTitle>
            <navMap><navPoint id="start" playOrder="1"><navLabel><text>{$title}</text></navLabel><content src="page-0001.xhtml"/></navPoint></navMap>
            </ncx>
            XML);

        foreach ($pages as $i => $page) {
            // The koboSpan is the anchor of the reading position of the device
            $zip->addFromString(sprintf('OEBPS/page-%04d.xhtml', $i + 1), <<<XML
                <?xml version="1.0" encoding="UTF-8"?>
                <!DOCTYPE html>
                <html xmlns="http://www.w3.org/1999/xhtml">
                <head>
                <title>{$title}</title>
                <meta name="viewport" content="width={$page['width']}, height={$page['height']}"/>
                <style>html, body { margin: 0; padding: 0; } img { display: block; width: {$page['width']}px; height: {$page['height']}px; }</style>
                </head>
                <body><div><span class="koboSpan" id="kobo.1.1"><img src="images/{$page['name']}" alt=""/></span></div></body>
                </html>
                XML);
            $zip->addFile($page['file'], 'OEBPS/images/'.$page['name']);
            // Images are compressed already
            $zip->setCompressionName('OEBPS/images/'.$page['name'], \ZipArchive::CM_STORE);
        }
        if (!$zip->close()) {
            throw new \RuntimeException('Could not write the EPUB file');
        }
    }

    /**
     * @param non-empty-list<Page> $pages
     */
    private function package(Book $book, array $pages, bool $rightToLeft): string
    {
        $metadata = [
            '<dc:identifier id="book-id">'.self::escape('urn:uuid:'.$book->getUuid()).'</dc:identifier>',
            '<dc:title>'.self::escape($book->getDisplayTitle()).'</dc:title>',
            '<dc:language>'.self::escape($book->getLanguage() ?? 'und').'</dc:language>',
        ];
        foreach ($book->getAuthors() as $author) {
            $metadata[] = '<dc:creator>'.self::escape($author).'</dc:creator>';
        }
        $modified = \DateTimeImmutable::createFromInterface($book->getUpdated() ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'));
        array_push(
            $metadata,
            '<meta property="dcterms:modified">'.$modified->format('Y-m-d\TH:i:s\Z').'</meta>',
            '<meta property="rendition:layout">pre-paginated</meta>',
            '<meta property="rendition:orientation">auto</meta>',
            '<meta property="rendition:spread">none</meta>',
            '<meta name="cover" content="image-1"/>',
        );

        $manifest = [
            '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>',
            '<item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>',
        ];
        $spine = [];
        foreach ($pages as $i => $page) {
            $number = $i + 1;
            $manifest[] = sprintf('<item id="page-%d" href="page-%04d.xhtml" media-type="application/xhtml+xml"/>', $number, $number);
            $manifest[] = sprintf('<item id="image-%d" href="images/%s" media-type="%s"%s/>', $number, $page['name'], $page['mimeType'], $number === 1 ? ' properties="cover-image"' : '');
            $spine[] = sprintf('<itemref idref="page-%d"/>', $number);
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="book-id">'."\n"
            .'<metadata xmlns:dc="http://purl.org/dc/elements/1.1/">'."\n".implode("\n", $metadata)."\n</metadata>\n"
            ."<manifest>\n".implode("\n", $manifest)."\n</manifest>\n"
            .'<spine toc="ncx" page-progression-direction="'.($rightToLeft ? 'rtl' : 'ltr').'">'."\n".implode("\n", $spine)."\n</spine>\n"
            .'</package>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
    }
}
