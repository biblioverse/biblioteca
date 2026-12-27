<?php

namespace App\Service;

use App\Entity\Book;
use App\Entity\Library;
use App\Exception\BookFileNotFound;
use App\Library\Libraries;
use App\Library\RemoteFileCache;
use App\Library\Storage\LocalStorage;
use App\Library\Storage\StorageException;
use App\Library\Storage\StoredFile;
use App\Security\Voter\RelocationVoter;
use App\Service\BookFiles\BookImageExtractor;
use App\Service\BookFiles\ComicArchive;
use App\Service\BookFiles\ExtractedImage;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Exception\IOException;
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

    /** @var \WeakMap<Library, array<string, true>> paths of the files of the remote libraries, once preloaded */
    private \WeakMap $listings;

    public function __construct(
        private readonly Security $security,
        private readonly string $publicDir,
        private readonly string $bookFolderNamingFormat,
        private readonly string $bookFileNamingFormat,
        private readonly SluggerInterface $slugger,
        private readonly LoggerInterface $logger,
        private readonly BookImageExtractor $imageExtractor,
        private readonly Libraries $libraries,
        private readonly RemoteFileCache $remoteFiles,
    ) {
        $this->listings = new \WeakMap();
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

    #[\Override]
    public function getConsumeDirectory(): string
    {
        return $this->getBooksDirectory().'consume/';
    }

    #[\Override]
    public function getConsumeFiles(): array
    {
        if (!is_dir($this->getConsumeDirectory())) {
            return [];
        }
        $files = [];
        foreach ((new Finder())->files()->name(self::ALLOWED_FILE_EXTENSIONS)->in($this->getConsumeDirectory())->sortByName() as $file) {
            $files[$file->getPathname()] = $file;
        }

        return $files;
    }

    #[\Override]
    public function getLibraryFiles(Library $library): iterable
    {
        $nested = $this->libraries->nested($library);
        if ($library->isBuiltIn()) {
            $nested[] = 'consume/';
        }
        foreach ($this->libraries->storage($library)->files() as $file) {
            if (!in_array('*.'.pathinfo($file->path, PATHINFO_EXTENSION), self::ALLOWED_FILE_EXTENSIONS, true)
                || str_starts_with($file->path, '.') || str_contains($file->path, '/.')
                || array_any($nested, static fn (string $folder): bool => str_starts_with($file->path, $folder))) {
                continue;
            }
            yield $file;
        }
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
        $library = $this->libraries->of($book);

        return $library->isRemote() && $book->getFileSize() !== null ? $book->getFileSize() : $this->libraries->storage($library)->size($book->getFilePath());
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
        // Without a file name, the path is a folder
        if ($book->getBookFilename() === '') {
            return false;
        }
        $library = $this->libraries->of($book);
        if (isset($this->listings[$library])) {
            return isset($this->listings[$library][$book->getFilePath()]);
        }

        return $this->libraries->storage($library)->size($book->getFilePath()) !== null;
    }

    #[\Override]
    public function preloadLibraries(): array
    {
        $errors = [];
        $this->listings = new \WeakMap();
        foreach ($this->libraries->all() as $library) {
            try {
                $storage = $this->libraries->storage($library);
                // A folder that is not mounted, or a bucket that does not answer: its books are not missing
                $storage->check(false);
                if ($library->isRemote()) {
                    $paths = [];
                    foreach ($storage->files() as $file) {
                        $paths[$file->path] = true;
                    }
                    $this->listings[$library] = $paths;
                }
            } catch (StorageException $e) {
                $errors[$library->getName()] = $e->getMessage();
            }
        }

        return $errors;
    }

    #[\Override]
    public function coverExist(Book $book): bool
    {
        $cover = $this->getCoverFilename($book);

        return $cover !== null && file_exists($cover);
    }

    #[\Override]
    public function getBookFile(Book $book): \SplFileInfo
    {
        $library = $this->libraries->of($book);
        $storage = $this->libraries->storage($library);
        $path = $book->getFilePath();
        if ($library->isRemote()) {
            $size = $book->getFileSize() ?? $storage->size($path);

            return $size === null ? throw new BookFileNotFound($path) : $this->remoteFiles->get($library, $storage, $path, $size);
        }
        $file = $storage->localPath($path);
        if ($file === null || !is_file($file)) {
            throw new BookFileNotFound($path);
        }

        return new \SplFileInfo($file);
    }

    #[\Override]
    public function isOnThisServer(Book $book): bool
    {
        $library = $this->libraries->of($book);

        return !$library->isRemote() || ($book->getFileSize() !== null && $this->remoteFiles->has($library, $book->getFilePath(), $book->getFileSize()));
    }

    #[\Override]
    public function getLibraryFile(Library $library, StoredFile $file): \SplFileInfo
    {
        $storage = $this->libraries->storage($library);
        $local = $storage->localPath($file->path);

        return $local !== null ? new \SplFileInfo($local) : $this->remoteFiles->get($library, $storage, $file->path, $file->size);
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

    private function calculateFilePath(Book $book, Library $library): string
    {
        $format = $library->getFolderFormat() ?? $this->bookFolderNamingFormat;
        if (($book->getSerie() ?? '') !== '') {
            $format = $library->getSerieFolderFormat() ?? $format;
        }
        $path = strtr($format, $this->getPlaceHolders($book));
        // The raw placeholders come from the files: a title like "../../etc" must stay in the library
        $folders = array_filter(explode('/', $path), static fn (string $folder): bool => !in_array(trim($folder), ['', '.', '..'], true));

        return $folders === [] ? '' : implode('/', $folders).'/';
    }

    #[\Override]
    public function getCalculatedFilePath(Book $book, ?Library $library = null): string
    {
        return $this->calculateFilePath($book, $library ?? $this->libraries->of($book));
    }

    /**
     * Covers of all the libraries are in the same folder: each library has its own sub-folder, so that two of them can
     * have the same book. The built-in library has none, its covers are where they were before libraries existed.
     */
    public function getCalculatedImagePath(Book $book, bool $realpath): string
    {
        $library = $this->libraries->of($book);
        $prefix = $library->isBuiltIn() ? '' : 'library-'.$library->getId().'/';

        return ($realpath ? $this->getCoverDirectory() : '').$prefix.$this->calculateFilePath($book, $library);
    }

    private function calculateFileName(Book $book, ?Library $library = null): string
    {
        $library ??= $this->libraries->of($book);
        $format = $library->getFileFormat() ?? $this->bookFileNamingFormat;
        if (($book->getSerie() ?? '') !== '') {
            $format = $library->getSerieFileFormat() ?? $format;
        }
        $filename = strtr($format, $this->getPlaceHolders($book));
        $filename = str_replace('/', '', $filename);

        return $this->slugger->slug($filename);
    }

    #[\Override]
    public function getCalculatedFileName(Book $book, ?Library $library = null): string
    {
        return $this->calculateFileName($book, $library).'.'.$book->getExtension();
    }

    public function getCalculatedImageName(Book $book, string $checksum = ''): string
    {
        return $checksum.$this->calculateFileName($book).'.'.$book->getImageExtension();
    }

    #[\Override]
    public function needsRelocation(Book $book): bool
    {
        return $this->libraries->of($book)->isRelocation() && $book->getFilePath() !== $this->calculatedPath($book);
    }

    private function calculatedPath(Book $book, ?Library $library = null): string
    {
        return $this->getCalculatedFilePath($book, $library).$this->getCalculatedFileName($book, $library);
    }

    #[\Override]
    public function renameFiles(Book $book): Book
    {
        if (!$this->security->isGranted(RelocationVoter::RELOCATE, $book)) {
            throw new \RuntimeException('You are not allowed to relocate this book');
        }
        if ($book->getBookFilename() === '') {
            throw new \InvalidArgumentException('Book path or filename is empty');
        }

        $from = $book->getFilePath();
        $to = $this->calculatedPath($book);
        if ($from !== $to) {
            $storage = $this->libraries->storage($this->libraries->of($book));
            try {
                $storage->move($from, $to);
            } catch (StorageException $e) {
                throw new AccessDeniedException('This book cannot be relocated: '.$e->getMessage(), 0, $e);
            }
            $this->listings = new \WeakMap();
            $this->setLocation($book, new StoredFile($to, 0));
        }
        $this->relocateCover($book);

        return $book;
    }

    #[\Override]
    public function relocateCover(Book $book): void
    {
        $from = $this->getCoverFilename($book);
        if ($from === null || !is_file($from) || trim((string) $book->getImagePath(), '/') === trim($this->getCalculatedImagePath($book, false), '/')) {
            return;
        }
        // The file of the book already moved: a cover that cannot follow stays where it is, and still works
        try {
            $filesystem = new Filesystem();
            $filesystem->mkdir($this->getCalculatedImagePath($book, true));
            $name = $this->getCalculatedImageName($book);
            if (file_exists($this->getCalculatedImagePath($book, true).$name)) {
                $name = $this->getCalculatedImageName($book, (string) md5_file($from));
            }
            $filesystem->rename($from, $this->getCalculatedImagePath($book, true).$name);
        } catch (IOException $e) {
            $this->logger->error('Could not move the cover of a book', ['book' => $book->getId(), 'exception' => $e]);

            return;
        }
        $book->setImagePath($this->getCalculatedImagePath($book, false));
        $book->setImageFilename($name);
    }

    #[\Override]
    public function addToLibrary(Book $book, \SplFileInfo $source, Library $library): void
    {
        $path = $this->calculatedPath($book, $library);
        $this->libraries->storage($library)->write($source->getPathname(), $path);
        $this->listings = new \WeakMap();
        $book->setLibrary($library->getId() === null ? null : $library);
        $this->setLocation($book, new StoredFile($path, 0));
        $book->setFileSize($library->isRemote() ? (int) $source->getSize() : null);
    }

    private function setLocation(Book $book, StoredFile $file): void
    {
        $book->setBookPath($file->folder());
        $book->setBookFilename($file->name());
    }

    #[\Override]
    public function removeEmptyFolders(): void
    {
        $roots = [];
        foreach ($this->libraries->all() as $library) {
            if (!$library->isRemote()) {
                $roots[] = [rtrim($library->isBuiltIn() ? $this->getBooksDirectory() : $library->getPath(), '/'), $library->isRelocation()];
            }
        }
        // The folder of a library inside another one stays, even empty
        $keep = array_column($roots, 0);
        foreach ([...$roots, [rtrim($this->getCoverDirectory(), '/'), true]] as [$root, $allowed]) {
            if ($allowed && is_dir($root)) {
                $this->removeEmptySubFolders($root, [...$keep, $root]);
            }
        }
    }

    /**
     * @param list<string> $keep folders that are not removed, nor looked into (but $path)
     */
    private function removeEmptySubFolders(string $path, array $keep): bool
    {
        $entries = scandir($path);
        if ($entries === false) {
            return false;
        }
        $empty = true;
        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $file = $path.'/'.$entry;
            if (is_link($file) || !is_dir($file) || in_array($file, $keep, true) || !$this->removeEmptySubFolders($file, $keep)) {
                $empty = false;
            }
        }

        return $empty && !in_array($path, $keep, true) && rmdir($path);
    }

    /**
     * Removes a folder and its parents while they are empty, up to (not including) the root.
     */
    private function removeEmptyCoverFolders(string $folder): void
    {
        (new LocalStorage($this->getCoverDirectory()))->removeEmptyFolders($folder);
    }

    #[\Override]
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
        if ($book->getBookFilename() !== '') {
            $storage = $this->libraries->storage($this->libraries->of($book));
            $storage->delete($book->getFilePath());
            $storage->removeEmptyFolders($book->getBookPath());
            $this->listings = new \WeakMap();
        }

        $cover = $this->getCoverFilename($book);
        if ($cover !== null && $book->getImageFilename() !== '') {
            (new Filesystem())->remove($cover);
            $this->removeEmptyCoverFolders((string) $book->getImagePath());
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

    /**
     * @param array<int, UploadedFile> $files
     */
    #[\Override]
    public function uploadFilesToConsumeDirectory(array $files): void
    {
        $destination = $this->getConsumeDirectory();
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
