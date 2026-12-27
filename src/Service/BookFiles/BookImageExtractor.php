<?php

namespace App\Service\BookFiles;

use Kiwilan\Ebook\EbookCover;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Images out of book files: the cover (EPUB, comic archives, PDF), and the pages of a PDF.
 */
final readonly class BookImageExtractor
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    /**
     * The cover of a book file, null when it has none.
     */
    public function cover(\SplFileInfo $bookFile, string $extension): ?ExtractedImage
    {
        return match ($extension) {
            'epub' => $this->epubCover($bookFile),
            'cbr', 'cbz' => $this->comicCover($bookFile),
            'pdf' => $this->pdfPage($bookFile, 0, 300, 460),
            default => throw new \RuntimeException('Extension not implemented'),
        };
    }

    private function epubCover(\SplFileInfo $bookFile): ?ExtractedImage
    {
        $ebook = SafeEbook::read((string) $bookFile->getRealPath());
        $cover = $ebook?->getCover();
        if (!$cover instanceof EbookCover || $cover->getPath() === null) {
            return null;
        }

        return $this->temporaryImage((string) $cover->getContents(), pathinfo($cover->getPath(), PATHINFO_EXTENSION));
    }

    private function comicCover(\SplFileInfo $bookFile): ?ExtractedImage
    {
        $archive = ComicArchive::open($bookFile);
        $first = $archive?->images()[0] ?? null;
        if (!$archive instanceof ComicArchive || $first === null) {
            $this->logger->error('No image in the comic archive', ['book' => $bookFile->getPathname()]);

            return null;
        }

        $extension = strtolower(pathinfo($first, PATHINFO_EXTENSION));
        $path = $this->temporaryPath($extension);

        return $archive->extractTo($first, $path) ? new ExtractedImage($path, $extension) : null;
    }

    /**
     * A page of a PDF as a JPEG image fitting in this size (page from 0).
     */
    public function pdfPage(\SplFileInfo $bookFile, int $page, int $maxWidth, int $maxHeight): ?ExtractedImage
    {
        $path = $this->temporaryPath('jpg');
        try {
            PdfDocument::open($bookFile)->renderPage($page, $maxWidth, $maxHeight, $path);
        } catch (\RuntimeException $e) {
            (new Filesystem())->remove($path);
            $this->logger->error('Could not read the PDF', ['book' => $bookFile->getPathname(), 'exception' => $e->getMessage()]);

            return null;
        }

        return new ExtractedImage($path, 'jpg');
    }

    private function temporaryImage(string $content, string $extension): ExtractedImage
    {
        $path = $this->temporaryPath($extension);
        (new Filesystem())->dumpFile($path, $content);

        return new ExtractedImage($path, $extension);
    }

    private function temporaryPath(string $extension): string
    {
        return sys_get_temp_dir().'/biblioteca-image-'.bin2hex(random_bytes(8)).'.'.$extension;
    }
}
