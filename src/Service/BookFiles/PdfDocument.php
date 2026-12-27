<?php

namespace App\Service\BookFiles;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * A PDF read through Ghostscript, which only reads the parts of the file it needs: the PHP parsers load it whole in
 * memory (a fatal error on large files), and Imagick renders every page to count them and mixes up the colors of CMYK
 * pages.
 *
 * @phpstan-type PdfPage array{width: float, height: float}
 */
final readonly class PdfDocument
{
    private const int INFO_TIMEOUT = 60;
    private const int RENDER_TIMEOUT = 180;

    /**
     * Writes "name <hexadecimal string>" or "name number" lines (a string can have any byte, and line breaks), then the
     * boxes of the page.
     */
    private const string INFO_PROGRAM = <<<'PS'
        /out (%stdout) (w) file def
        F (r) file runpdfbegin
        PDFInfo type /dicttype eq {
          PDFInfo {
            exch (\ninfo ) print =only ( ) print
            dup type /stringtype eq { flush out exch writehexstring out flushfile }
            { dup type /integertype eq { =only } { pop } ifelse } ifelse
          } forall
          PDFInfo /NumPages known { PDFInfo /NumPages get P ge {
            PDFFile P 1 sub .PDFPageInfo {
              exch (\npage ) print =only ( ) print
              dup type dup /arraytype eq exch /packedarraytype eq or { { =only ( ) print } forall } { ==only } ifelse
            } forall
          } if } if
        } if
        (\n) print flush quit
        PS;

    private function __construct(private string $path)
    {
    }

    public static function supports(\SplFileInfo $file): bool
    {
        return strtolower($file->getExtension()) === 'pdf';
    }

    /**
     * @throws \RuntimeException when there is no such file, or it is empty
     */
    public static function open(\SplFileInfo $file): self
    {
        $path = $file->getRealPath();
        if ($path === false || !is_file($path) || filesize($path) === 0) {
            throw new \RuntimeException('Could not read the PDF: '.$file->getPathname());
        }

        return new self($path);
    }

    /**
     * @throws \RuntimeException when the file is not a readable PDF
     */
    public function pageCount(): int
    {
        return $this->read()['pages'];
    }

    /**
     * What the PDF says about itself (Title, Author, Subject, Keywords, Creator…), without the empty values.
     *
     * @return array<string, string>
     *
     * @throws \RuntimeException when the file is not a readable PDF
     */
    public function info(): array
    {
        return $this->read()['info'];
    }

    /**
     * @param array<string, string> $info
     *
     * @return list<string>
     */
    public static function authors(array $info): array
    {
        return self::split('~[;/]|,\s|\s&\s|\sand\s~', $info['Author'] ?? '');
    }

    /**
     * @param array<string, string> $info
     *
     * @return list<string>
     */
    public static function keywords(array $info): array
    {
        return self::split('~[,;]~', $info['Keywords'] ?? '');
    }

    /**
     * Renders a page (from 0) as a JPEG image fitting in this size.
     *
     * @throws \RuntimeException when the page can't be rendered
     */
    public function renderPage(int $page, int $maxWidth, int $maxHeight, string $target): void
    {
        $size = $this->read($page + 1)['page'] ?? throw new \RuntimeException(sprintf('No page %d in the PDF: %s', $page + 1, $this->path));
        $resolution = 72 * min($maxWidth / $size['width'], $maxHeight / $size['height']);

        $this->ghostscript(static fn (string $link): array => [
            '-sDEVICE=jpeg', '-dJPEGQ=90', '-dTextAlphaBits=4', '-dGraphicsAlphaBits=4', '-dInterpolateControl=-1',
            '-dUseCropBox', '-dNoUserUnit', '-dFirstPage='.($page + 1), '-dLastPage='.($page + 1),
            sprintf('-r%.4F', $resolution),
            // "%" is a page number in the name of an output file
            '-sOutputFile='.str_replace('%', '%%', $target), '-f', $link,
        ], self::RENDER_TIMEOUT);
        clearstatcache(true, $target);
        if (!is_file($target) || filesize($target) === 0) {
            throw new \RuntimeException(sprintf('Could not render the page %d of the PDF: %s', $page + 1, $this->path));
        }
    }

    /**
     * @return array{pages: int, info: array<string, string>, page: PdfPage|null}
     */
    private function read(int $page = 1): array
    {
        $output = $this->ghostscript(static fn (string $link): array => [
            '-dNODISPLAY', '--permit-file-read='.$link, '-sF='.$link, '-dP='.$page, '-c', self::INFO_PROGRAM,
        ], self::INFO_TIMEOUT);

        $info = [];
        preg_match_all('/^info (\w+) (\S+)$/m', $output, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $name, $value]) {
            $info[$name] = $value;
        }
        $pages = (int) ($info['NumPages'] ?? 0);
        if ($pages < 1) {
            throw new \RuntimeException('Not a readable PDF: '.$this->path);
        }
        unset($info['NumPages']);

        return ['pages' => $pages, 'info' => array_filter(array_map(self::text(...), $info), static fn (string $text): bool => $text !== ''), 'page' => $this->pageSize($output)];
    }

    /**
     * The size of the visible part of the page, in points.
     *
     * @return PdfPage|null
     */
    private function pageSize(string $output): ?array
    {
        $boxes = [];
        foreach (['MediaBox', 'CropBox'] as $name) {
            if (preg_match('/^page '.$name.' (\S+) (\S+) (\S+) (\S+)\s*$/m', $output, $box) === 1) {
                [$x1, $y1, $x2, $y2] = array_map(floatval(...), array_slice($box, 1));
                $boxes[] = [min($x1, $x2), min($y1, $y2), max($x1, $x2), max($y1, $y2)];
            }
        }
        if ($boxes === []) {
            return null;
        }
        $width = min(array_column($boxes, 2)) - max(array_column($boxes, 0));
        $height = min(array_column($boxes, 3)) - max(array_column($boxes, 1));
        if ($width <= 0 || $height <= 0) {
            return null;
        }
        $rotated = preg_match('/^page Rotate (-?\d+)/m', $output, $rotate) === 1 && (int) $rotate[1] % 180 !== 0;

        return $rotated ? ['width' => $height, 'height' => $width] : ['width' => $width, 'height' => $height];
    }

    /**
     * @param non-empty-string $separators
     *
     * @return list<string>
     */
    private static function split(string $separators, string $list): array
    {
        $values = preg_split($separators, $list);

        return array_values(array_unique(array_filter(array_map(trim(...), $values === false ? [] : $values), static fn (string $value): bool => $value !== '')));
    }

    /**
     * Text strings are in UTF-16 or UTF-8 when they start with its mark, in an encoding close to Latin-1 otherwise.
     */
    private static function text(string $hexadecimal): string
    {
        $bytes = ctype_xdigit($hexadecimal) && strlen($hexadecimal) % 2 === 0 ? (string) hex2bin($hexadecimal) : '';
        $text = match (true) {
            str_starts_with($bytes, "\xFE\xFF") => mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE'),
            str_starts_with($bytes, "\xFF\xFE") => mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($bytes, "\xEF\xBB\xBF") => mb_scrub(substr($bytes, 3), 'UTF-8'),
            // Not in the standard, but some tools write it without the mark
            mb_check_encoding($bytes, 'UTF-8') => $bytes,
            default => mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252'),
        };

        return trim(str_replace("\0", '', $text));
    }

    /**
     * @param \Closure(string): list<string> $arguments given the path of the PDF
     */
    private function ghostscript(\Closure $arguments, int $timeout): string
    {
        $filesystem = new Filesystem();
        // Some characters of a file name have a meaning for Ghostscript (":" and "*" in the allowed paths…)
        $link = sys_get_temp_dir().'/biblioteca-pdf-'.bin2hex(random_bytes(8)).'.pdf';
        $filesystem->symlink($this->path, $link);
        try {
            $process = new Process(['gs', '-q', '-dSAFER', '-dBATCH', '-dNOPAUSE', '-dNOPROMPT', ...$arguments($link)], timeout: $timeout);
            $process->run();
            if (!$process->isSuccessful()) {
                throw new \RuntimeException(sprintf('Could not read the PDF %s: %s', $this->path, mb_scrub(substr(trim($process->getErrorOutput().$process->getOutput()), 0, 500))));
            }

            return $process->getOutput();
        } finally {
            $filesystem->remove($link);
        }
    }
}
