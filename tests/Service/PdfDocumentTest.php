<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\BookFiles\PdfDocument;
use App\Service\BookManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * PDF files read through Ghostscript, with small generated documents.
 */
class PdfDocumentTest extends KernelTestCase
{
    private string $dir;

    #[\Override]
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/biblioteca-pdf-test-'.uniqid();
        (new Filesystem())->mkdir($this->dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        parent::tearDown();
    }

    public function testColorsAreThoseOfThePage(): void
    {
        // A CMYK orange came out blue, and RGB colors washed out
        [$red, $green, $blue] = $this->render($this->pdf('0 0.6 0.9 0 k'));
        self::assertGreaterThan(200, $red);
        self::assertLessThan(180, $green);
        self::assertLessThan(100, $blue);

        foreach ($this->render($this->pdf('0.5 0.25 0.125 rg')) as $i => $value) {
            self::assertEqualsWithDelta([128, 64, 32][$i], $value, 3);
        }
    }

    public function testPagesFitInTheSize(): void
    {
        foreach ([
            [[1067, 1600], '/MediaBox [0 0 480 720]'],
            [[1600, 1067], '/MediaBox [0 0 480 720] /Rotate 90'],
            [[1600, 800], '/MediaBox [0 0 480 720] /CropBox [100 100 300 200]'],
            // Scans often have a point per pixel: larger than what Imagick accepts
            [[1067, 1600], '/MediaBox [0 0 12000 18000]'],
        ] as [$size, $page]) {
            $this->render($this->pdf('0 g', $page), $width, $height);
            self::assertEqualsWithDelta($size[0], $width, 1, $page);
            self::assertEqualsWithDelta($size[1], $height, 1, $page);
        }
    }

    public function testMetadata(): void
    {
        $file = $this->pdf('0 g', info: '/Title <FEFF00C90074006F0069006C0065> /Author (Jean \(X\) Dupont, Ren\351e Sand and Bob) /Keywords (one,two; three) /Subject (Two\nlines) /Producer () /Trapped /False');
        $info = PdfDocument::open($file)->info();

        self::assertSame(1, PdfDocument::open($file)->pageCount());
        self::assertSame('Étoile', $info['Title']);
        self::assertSame("Two\nlines", $info['Subject']);
        self::assertArrayNotHasKey('Producer', $info);
        self::assertSame(['Jean (X) Dupont', 'Renée Sand', 'Bob'], PdfDocument::authors($info));
        self::assertSame(['one', 'two', 'three'], PdfDocument::keywords($info));

        self::bootKernel();
        $bookManager = static::getContainer()->get(BookManager::class);
        self::assertInstanceOf(BookManager::class, $bookManager);
        $metadata = $bookManager->extractEbookMetadata($file);
        self::assertSame('Étoile', $metadata['title']);
        self::assertSame('Jean (X) Dupont', $metadata['main_author']?->getName());
        self::assertSame(['one', 'two', 'three'], $metadata['tags']);
        self::assertSame('book', $bookManager->extractEbookMetadata($this->pdf('0 g'))['title']);
    }

    public function testFileNamesWithSpecialCharacters(): void
    {
        $path = $this->dir."/-a:b [1] %d * 'é'.pdf";
        rename($this->pdf('0 g')->getPathname(), $path);

        self::assertSame(1, PdfDocument::open(new \SplFileInfo($path))->pageCount());
        $this->render(new \SplFileInfo($path), $width);
        self::assertSame(1067, $width);
    }

    public function testMissingPageAndBrokenFiles(): void
    {
        $broken = $this->dir.'/broken.pdf';
        file_put_contents($broken, 'not a PDF');

        foreach ([
            fn () => PdfDocument::open($this->pdf('0 g'))->renderPage(1, 100, 100, $this->dir.'/page.jpg'),
            fn () => PdfDocument::open(new \SplFileInfo($broken))->pageCount(),
            fn () => PdfDocument::open(new \SplFileInfo($this->dir.'/missing.pdf')),
        ] as $read) {
            try {
                $read();
                self::fail('This can not be read');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('PDF', $e->getMessage());
            }
        }
    }

    /**
     * @return array{int, int, int} the color in the middle of the page
     *
     * @param-out int $width
     * @param-out int $height
     */
    private function render(\SplFileInfo $file, ?int &$width = null, ?int &$height = null): array
    {
        $target = $this->dir.'/page.jpg';
        PdfDocument::open($file)->renderPage(0, 1600, 1600, $target);
        $image = new \Imagick($target);
        $width = $image->getImageWidth();
        $height = $image->getImageHeight();
        $color = $image->getImagePixelColor(intdiv($width, 2), intdiv($height, 2))->getColor();

        return [$color['r'], $color['g'], $color['b']];
    }

    /**
     * A page filled with a color.
     */
    private function pdf(string $color, string $page = '/MediaBox [0 0 480 720]', string $info = ''): \SplFileInfo
    {
        $content = $color.' 0 0 20000 20000 re f';
        $pdf = "%PDF-1.4\n";
        $offsets = '';
        foreach ([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
            '<< /Type /Page /Parent 2 0 R '.$page.' /Contents 4 0 R /Resources << >> >>',
            '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream",
            '<< '.$info.' >>',
        ] as $i => $object) {
            $offsets .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= sprintf("%d 0 obj\n%s\nendobj\n", $i + 1, $object);
        }
        $start = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n".$offsets."trailer\n<< /Size 6 /Root 1 0 R /Info 5 0 R >>\nstartxref\n".$start."\n%%EOF\n";
        $path = $this->dir.'/book.pdf';
        file_put_contents($path, $pdf);

        return new \SplFileInfo($path);
    }
}
