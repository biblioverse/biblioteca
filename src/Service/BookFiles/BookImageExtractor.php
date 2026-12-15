<?php

namespace App\Service\BookFiles;

use Kiwilan\Ebook\Ebook;
use Kiwilan\Ebook\EbookCover;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Images out of book files: the cover (EPUB, comic archives, PDF) and the pages read in the browser (comics, PDF).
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

    /**
     * Writes the pages of a book into a directory, named by $name(page index, image extension).
     *
     * @param callable(int, string): string $name
     */
    public function pages(\SplFileInfo $bookFile, string $extension, string $directory, callable $name): void
    {
        $filesystem = new Filesystem();
        switch ($extension) {
            case 'cbr':
            case 'cbz':
                $archive = ComicArchive::open($bookFile);
                if (!$archive instanceof ComicArchive) {
                    $this->logger->error('Could not open the comic archive', ['book' => $bookFile->getPathname()]);

                    return;
                }
                foreach ($archive->images() as $index => $entry) {
                    $archive->extractTo($entry, $directory.'/'.$name($index, strtolower(pathinfo($entry, PATHINFO_EXTENSION))));
                }
                break;
            case 'pdf':
                $document = new \Imagick($bookFile->getRealPath());
                $pages = $document->getNumberImages();
                $document->clear();
                for ($index = 0; $index < $pages; ++$index) {
                    $page = $this->pdfPage($bookFile, $index, 1000, 1000, true);
                    if ($page instanceof ExtractedImage) {
                        $filesystem->rename($page->path, $directory.'/'.$name($index, $page->extension), true);
                    }
                }
                break;
            default:
                throw new \RuntimeException('Extension not implemented');
        }
    }

    private function epubCover(\SplFileInfo $bookFile): ?ExtractedImage
    {
        $ebook = Ebook::read((string) $bookFile->getRealPath());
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

    private function pdfPage(\SplFileInfo $bookFile, int $page, int $width, int $height, bool $bestFit = false): ?ExtractedImage
    {
        try {
            $image = new \Imagick($bookFile->getRealPath().'['.$page.']');
        } catch (\Exception $e) {
            $this->logger->error('Could not read the PDF', ['book' => $bookFile->getPathname(), 'exception' => $e->getMessage()]);

            return null;
        }
        $image->setImageColorspace(\Imagick::COLORSPACE_RGB); // prevent image colors from inverting
        $image->setImageFormat('jpeg');
        $image->thumbnailImage($width, $height, $bestFit);
        $path = $this->temporaryPath('jpg');
        $image->writeImage($path);
        $image->clear();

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
