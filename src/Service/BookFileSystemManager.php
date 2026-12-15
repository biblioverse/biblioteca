<?php

namespace App\Service;

use App\Entity\Book;
use App\Security\Voter\RelocationVoter;
use App\Service\BookFiles\BookImageExtractor;
use App\Service\BookFiles\ComicArchive;
use App\Service\BookFiles\ExtractedImage;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Exception\AccessDeniedException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\String\Slugger\SluggerInterface;

class BookFileSystemManager implements BookFileSystemManagerInterface
{
    public const ALLOWED_FILE_EXTENSIONS = [
        '*.epub', '*.cbr', '*.cbz', '*.pdf', '*.mobi',
    ];

    public const VALID_COVER_EXTENSIONS = ComicArchive::IMAGE_EXTENSIONS;

    public function __construct(
        private readonly Security $security,
        private readonly string $publicDir,
        private readonly string $bookFolderNamingFormat,
        private readonly string $bookFileNamingFormat,
        private readonly SluggerInterface $slugger,
        private readonly LoggerInterface $logger,
        private readonly BookImageExtractor $imageExtractor,
    ) {
        if ($this->bookFolderNamingFormat === '') {
            throw new \RuntimeException('Could not get filename format');
        }
    }

    #[\Override]
    public function getBooksDirectory(): string
    {
        return $this->publicDir.'/books/';
    }

    #[\Override]
    public function getCoverDirectory(): string
    {
        return $this->publicDir.'/covers/';
    }

    /**
     * @return \Iterator<\SplFileInfo>
     */
    #[\Override]
    public function getAllBooksFiles(bool $onlyConsumeDirectory = false): \Iterator
    {
        try {
            $finder = new Finder();
            $finder->files()->name(self::ALLOWED_FILE_EXTENSIONS)->sort(fn (\SplFileInfo $a, \SplFileInfo $b): int => strcmp($a->getRealPath(), $b->getRealPath()));
            if ($onlyConsumeDirectory) {
                $finder->in($this->getBooksDirectory().'/consume');
            } else {
                $finder->in($this->getBooksDirectory());
            }
            $iterator = $finder->getIterator();
        } catch (\Exception) {
            $iterator = new \ArrayIterator();
        }

        return $iterator;
    }

    #[\Override]
    public function getBookFilename(Book $book): string
    {
        $paths = [$this->getBooksDirectory(), $book->getBookPath(), $book->getBookFilename()];

        return $this->handlePath($paths);
    }

    #[\Override]
    public function getBookPublicPath(Book $book): string
    {
        $path = $this->getBookFilename($book);

        return str_replace($this->publicDir, '', $path);
    }

    #[\Override]
    public function getCoverFilename(Book $book): ?string
    {
        $paths = [$this->getCoverDirectory(), $book->getImagePath(), $book->getImageFilename()];
        if (in_array(null, $paths, true)) {
            return null;
        }

        return $this->handlePath($paths);
    }

    #[\Override]
    public function getBookSize(Book $book): ?int
    {
        if (!$this->fileExist($book)) {
            return null;
        }

        $size = filesize($this->getBookFilename($book));

        return $size === false ? null : $size;
    }

    #[\Override]
    public function getCoverSize(Book $book): ?int
    {
        if (!$this->coverExist($book)) {
            return null;
        }

        $filename = $this->getCoverFilename($book);
        $size = $filename === null ? false : filesize($filename);

        return $size === false ? null : $size;
    }

    #[\Override]
    public function fileExist(Book $book): bool
    {
        $path = $this->getBookFilename($book);

        return file_exists($path);
    }

    #[\Override]
    public function coverExist(Book $book): bool
    {
        $cover = $this->getCoverFilename($book);

        return $cover !== null && file_exists($cover);
    }

    /**
     * @throws \Exception
     */
    #[\Override]
    public function getBookFile(Book $book): \SplFileInfo
    {
        $finder = new Finder();
        $filename = str_replace(['[', ']'], '*', $book->getBookFilename());

        $finder->files()->name($filename)->in($this->getBooksDirectory().$book->getBookPath());
        $return = iterator_to_array($finder->getIterator());

        if ([] === $return) {
            throw new \RuntimeException('Book file not found '.$book->getBookPath().$book->getBookFilename());
        }

        return current($return);
    }

    /**
     * @throws \Exception
     */
    public function getCoverFile(Book $book): ?\SplFileInfo
    {
        if (null === $book->getImageFilename()) {
            return null;
        }

        $finder = new Finder();
        $finder->files()->name($book->getImageFilename())->in($this->getCoverDirectory().$book->getImagePath());
        $return = iterator_to_array($finder->getIterator());
        if ([] === $return) {
            throw new \RuntimeException('Cover file not found:'.$this->getCoverDirectory().$book->getImagePath().'/'.$book->getImageFilename());
        }

        return current($return);
    }

    /**
     * Calculates the checksum of a given file.
     *
     * @param \SplFileInfo $file the file for which to calculate the checksum
     *
     * @return string the checksum of the file
     *
     * @throws \RuntimeException if the checksum calculation fails
     */
    #[\Override]
    public function getFileChecksum(\SplFileInfo $file): string
    {
        $checkSum = shell_exec('sha1sum -b '.escapeshellarg($file->getRealPath()));
        if (!is_string($checkSum)) {
            throw new \RuntimeException('Could not calculate file Checksum:'.$file->getRealPath());
        }
        $checkSum = explode(' ', $checkSum);

        return $checkSum[0];
    }

    #[\Override]
    public function getFolderName(\SplFileInfo $file, bool $absolute = false): string
    {
        $path = $absolute ? $file->getRealPath() : str_replace($this->getBooksDirectory(), '', $file->getRealPath());

        return str_replace($file->getFilename(), '', $path);
    }

    private function getPlaceHolders(Book $book): array
    {
        $main = current($book->getAuthors());
        if (false === $main) {
            $main = 'unknown';
        }
        $main = $this->slugger->slug($main);
        $author = mb_strtolower($main);
        $title = mb_strtolower($this->slugger->slug($book->getTitle()));
        $serie = null !== $book->getSerie() ? mb_strtolower($this->slugger->slug($book->getSerie())) : null;
        $firstLetter = mb_substr($main, 0, 1);
        $letter = mb_strtolower($firstLetter);

        return [
            '{author}' => $author,
            '{author-uc}' => ucwords($author, " \t\r\n\f\v-"),
            '{author-raw}' => current($book->getAuthors()),
            '{authorFirst}' => $letter,
            '{title}' => $title,
            '{title-uc}' => ucwords($title, " \t\r\n\f\v-"),
            '{title-raw}' => $book->getTitle(),
            '{serie}' => $serie,
            '{serie-uc}' => (null !== $serie) ? ucwords($serie, " \t\r\n\f\v-") : null,
            '{serie-raw}' => $book->getSerie(),
            '{serieIndex}' => $book->getSerieIndex(),
            '{language}' => $book->getLanguage() ?? 'not-set',
            '{extension}' => $book->getExtension(),
        ];
    }

    private function calculateFilePath(Book $book): string
    {
        $placeholders = $this->getPlaceHolders($book);

        $path = str_replace(array_keys($placeholders), array_values($placeholders), $this->bookFolderNamingFormat).DIRECTORY_SEPARATOR;

        return str_replace('//', '/', $path);
    }

    #[\Override]
    public function getCalculatedFilePath(Book $book, bool $realpath): string
    {
        $expectedPath = $this->calculateFilePath($book);

        return ($realpath ? $this->getBooksDirectory() : '').$expectedPath;
    }

    public function getCalculatedImagePath(Book $book, bool $realpath): string
    {
        $expectedFilepath = $this->calculateFilePath($book);

        return ($realpath ? $this->getCoverDirectory() : '').$expectedFilepath;
    }

    private function calculateFileName(Book $book): string
    {
        $placeholders = $this->getPlaceHolders($book);

        $filename = str_replace(array_keys($placeholders), array_values($placeholders), $this->bookFileNamingFormat);
        $filename = str_replace('/', '', $filename);

        return $this->slugger->slug($filename);
    }

    #[\Override]
    public function getCalculatedFileName(Book $book): string
    {
        return $this->calculateFileName($book).'.'.$book->getExtension();
    }

    public function getCalculatedImageName(Book $book, string $checksum = ''): string
    {
        return $checksum.$this->calculateFileName($book).'.'.$book->getImageExtension();
    }

    #[\Override]
    public function renameFiles(Book $book): Book
    {
        if (!$this->security->isGranted(RelocationVoter::RELOCATE, $book)) {
            throw new \RuntimeException('You are not allowed to relocate this book');
        }

        try {
            $filesystem = new Filesystem();

            if ($book->getBookPath().'/' !== $this->getCalculatedFilePath($book, false)) {
                $filesystem->mkdir($this->getCalculatedFilePath($book, true));
                if ($book->getBookPath() === '' || $book->getBookFilename() === '') {
                    throw new \InvalidArgumentException('Book path or filename is empty');
                }
                $filesystem->rename(
                    $this->getBooksDirectory().$book->getBookPath().$book->getBookFilename(),
                    $this->getCalculatedFilePath($book, true).$this->getCalculatedFileName($book),
                );

                $book->setBookPath($this->getCalculatedFilePath($book, false));
                $book->setBookFilename($this->getCalculatedFileName($book));
            }

            if (null !== $book->getImagePath() && $book->getImagePath().'/' !== $this->getCalculatedImagePath($book, false)) {
                $filesystem->mkdir($this->getCalculatedImagePath($book, true));
                $filesystem->rename(
                    $this->getCoverDirectory().$book->getImagePath().'/'.$book->getImageFilename(),
                    $this->getCalculatedImagePath($book, true).$this->getCalculatedImageName($book),
                );

                $book->setImagePath($this->getCalculatedImagePath($book, false));
                $book->setImageFilename($this->getCalculatedImageName($book));
            }
        } catch (\Exception $e) {
            throw new AccessDeniedException('Relocating this book will overwite another book with the same file name.', 0, $e);
        }

        return $book;
    }

    #[\Override]
    public function removeEmptySubFolders(?string $path = null): bool
    {
        if (null === $path) {
            $path = $this->getBooksDirectory();
        }
        $empty = true;

        $files = glob($path.DIRECTORY_SEPARATOR.'{,.}[!.,!..]*', GLOB_MARK | GLOB_BRACE);
        if (false !== $files && $files !== []) {
            foreach ($files as $file) {
                if (is_dir($file)) {
                    if (!$this->removeEmptySubFolders($file)) {
                        $empty = false;
                    }
                } else {
                    $empty = false;
                }
            }
        }
        if ($empty && is_dir($path) && $path !== $this->getBooksDirectory()) {
            rmdir($path);
        }

        return $empty;
    }

    /**
     * Removes a folder and its parents while they are empty, up to (not including) the root.
     */
    private function removeEmptyFolders(string $folder, string $root): void
    {
        $root = rtrim($root, '/');
        $folder = rtrim($folder, '/');
        while ($folder !== $root && str_starts_with($folder, $root.'/') && is_dir($folder) && scandir($folder) === ['.', '..']) {
            rmdir($folder);
            $folder = dirname($folder);
        }
    }

    public function uploadBookCover(UploadedFile $file, Book $book): Book
    {
        $filesystem = new Filesystem();

        $coverFileName = explode('/', $file->getClientOriginalName());
        $this->logger->info('Upload Started', ['filename' => $file->getClientOriginalName(), 'book' => $book->getTitle()]);
        $coverFileName = end($coverFileName);
        $ext = explode('.', $coverFileName);
        $ext = end($ext);

        $book->setImageExtension($ext);

        $checksum = (string) md5_file($file->getRealPath());

        $filesystem->mkdir($this->getCalculatedImagePath($book, true));
        $filesystem->rename(
            $file->getRealPath(),
            $this->getCalculatedImagePath($book, true).$this->getCalculatedImageName($book, $checksum),
            true
        );

        $this->logger->info('Rename file', ['from' => $file->getRealPath(), 'to' => $this->getCalculatedImagePath($book, true).$this->getCalculatedImageName($book, $checksum)]);

        $book->setImagePath($this->getCalculatedImagePath($book, false));
        $book->setImageFilename($this->getCalculatedImageName($book, $checksum));
        $book->setImageExtension($ext);

        return $book;
    }

    #[\Override]
    public function deleteBookFiles(Book $book): void
    {
        $filesystem = new Filesystem();
        $filesystem->remove($this->getBooksDirectory().$book->getBookPath().$book->getBookFilename());
        $this->removeEmptyFolders($this->getBooksDirectory().$book->getBookPath(), $this->getBooksDirectory());

        if ($book->getImageFilename() !== null && $book->getImageFilename() !== '') {
            $filesystem->remove($this->getCoverDirectory().$book->getImagePath().$book->getImageFilename());
            $this->removeEmptyFolders($this->getCoverDirectory().$book->getImagePath(), $this->getCoverDirectory());
        }
    }

    #[\Override]
    public function extractCover(Book $book): Book
    {
        $image = $this->imageExtractor->cover($this->getBookFile($book), $book->getExtension());
        if (!$image instanceof ExtractedImage) {
            return $book;
        }

        $book->setImageExtension($image->extension);
        // EPUB covers keep their plain name; the other ones are prefixed with their checksum
        $checksum = '';
        if ($book->getExtension() !== 'epub') {
            try {
                $checksum = $this->getFileChecksum(new \SplFileInfo($image->path));
            } catch (\RuntimeException $e) {
                $this->logger->error('Could not calculate the cover checksum', ['exception' => $e->getMessage()]);
                $checksum = md5(microtime());
            }
        }

        $filesystem = new Filesystem();
        $filesystem->mkdir($this->getCalculatedImagePath($book, true));
        $filesystem->rename($image->path, $this->getCalculatedImagePath($book, true).$this->getCalculatedImageName($book, $checksum), true);

        $book->setImagePath($this->getCalculatedImagePath($book, false));
        $book->setImageFilename($this->getCalculatedImageName($book, $checksum));

        return $book;
    }

    #[\Override]
    public function extractFilesToRead(Book $book): array
    {
        $bookFile = $this->getBookFile($book);
        if (!in_array($book->getExtension(), ['cbr', 'cbz', 'pdf'], true)) {
            throw new \RuntimeException('Extension not implemented');
        }

        if (!$this->isCurrentBookInReaderFolder($bookFile)) {
            $this->imageExtractor->pages(
                $bookFile,
                $book->getExtension(),
                $this->getReaderFolder(),
                fn (int $index, string $extension): string => $this->getFileExtractedName($book, $index, $extension),
            );
        }

        return $this->listReaderFiles();
    }

    private function getReaderFolder(): string
    {
        $user = $this->security->getUser();

        return $this->publicDir.'/tmp/reader/'.$user?->getUserIdentifier();
    }

    /**
     * Whether the reader folder holds the pages of this book; when not, the folder is emptied for it.
     */
    private function isCurrentBookInReaderFolder(\SplFileInfo $bookFile): bool
    {
        $filesystem = new Filesystem();
        $marker = $this->getReaderFolder().'/book.txt';
        if (is_file($marker) && file_get_contents($marker) === $bookFile->getRealPath()) {
            return true;
        }

        $filesystem->remove($this->getReaderFolder());
        $filesystem->dumpFile($marker, (string) $bookFile->getRealPath());

        return false;
    }

    /**
     * @return list<string> public paths of the pages in the reader folder, sorted
     */
    private function listReaderFiles(): array
    {
        $return = [];
        foreach ((new Finder())->files()->in($this->getReaderFolder())->depth(0) as $file) {
            if (in_array(strtolower($file->getExtension()), self::VALID_COVER_EXTENSIONS, true)) {
                $return[] = str_replace($this->publicDir, '', $file->getPathname());
            }
        }
        sort($return);

        return $return;
    }

    public function getFileExtractedName(Book $book, int $key, \SplFileInfo|string $file): string
    {
        $ext = strtolower(is_string($file) ? $file : $file->getExtension());

        return $book->getSlug().'-'.$book->getId().'-'.str_pad(''.$key, 3, '0', STR_PAD_LEFT).'.'.$ext;
    }

    /**
     * @param array<int, UploadedFile> $files
     */
    #[\Override]
    public function uploadFilesToConsumeDirectory(array $files): void
    {
        $destination = $this->getBooksDirectory().'consume';
        (new Filesystem())->mkdir($destination);

        foreach ($files as $file) {
            $ext = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
            if (!in_array('*.'.$ext, self::ALLOWED_FILE_EXTENSIONS, true)) {
                throw new \InvalidArgumentException('File type not allowed');
            }
            $file->move($destination, $file->getClientOriginalName());
        }
    }

    /**
     * @param array{0: string, 1: string, 2: string} $paths
     */
    private function handlePath(array $paths): string
    {
        $base = array_shift($paths);
        $paths = array_map(fn ($item) => ltrim($item, '/'), $paths);
        $paths = array_map(fn ($item) => rtrim($item, '/'), $paths);

        $result = sprintf('%s/%s/%s', $base, ...$paths);

        do {
            $result = str_replace('//', '/', $result);
        } while (str_contains($result, '//'));

        return $result;
    }
}
