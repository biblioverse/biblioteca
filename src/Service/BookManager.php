<?php

namespace App\Service;

use App\Entity\Book;
use App\Entity\Library;
use App\Exception\BookAlreadyAdded;
use App\Exception\BookExtractionException;
use App\Library\Libraries;
use App\Library\Storage\StorageException;
use App\Library\Storage\StoredFile;
use App\Metadata\Quality\TextCleaner;
use App\Repository\BookRepository;
use App\Service\BookFiles\PdfDocument;
use App\Service\BookFiles\SafeEbook;
use Doctrine\ORM\EntityManagerInterface;
use Kiwilan\Ebook\Ebook;
use Kiwilan\Ebook\EbookCover;
use Kiwilan\Ebook\Models\BookAuthor;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @phpstan-type MetadataType array{ title:string, authors: BookAuthor[], main_author: ?BookAuthor, description: ?string, publisher: ?string, publish_date: ?\DateTime, language: ?string, tags: string[], serie:?string, serie_index: ?float, cover: ?EbookCover }
 */
class BookManager
{
    public function __construct(private readonly BookFileSystemManagerInterface $fileSystemManager, private readonly EntityManagerInterface $entityManager, private readonly BookRepository $bookRepository, #[Autowire(param: 'ALLOW_BOOK_RELOCATION')] private readonly bool $allowBookRelocation, private readonly Libraries $libraries, private readonly LoggerInterface $logger)
    {
    }

    /**
     * @throws \Exception
     */
    private function createBook(\SplFileInfo $file): Book
    {
        $book = new Book();

        $extractedMetadata = $this->extractEbookMetadata($file);
        if ('' === $extractedMetadata['title'] || '.pdf' === $extractedMetadata['title']) {
            $extractedMetadata['title'] = $file->getBasename();
        }
        $book->setTitle($extractedMetadata['title']);
        $book->setChecksum($this->fileSystemManager->getFileChecksum($file));
        if (null !== $extractedMetadata['main_author'] && null !== $extractedMetadata['main_author']->getName()) {
            $book->addAuthor($extractedMetadata['main_author']->getName());
        }

        foreach ($extractedMetadata['authors'] as $author) {
            if ($author->getName() !== null) {
                $book->addAuthor($author->getName());
            }
        }

        if ([] === $book->getAuthors()) {
            $book->addAuthor('unknown');
        }

        // Publisher descriptions often come as HTML
        $description = $extractedMetadata['description'];
        $book->setSummary($description === null ? null : TextCleaner::clean($description));
        if (null !== $extractedMetadata['serie']) {
            $book->setSerie($extractedMetadata['serie']);
            $book->setSerieIndex($extractedMetadata['serie_index']);
        }
        $book->setPublisher($extractedMetadata['publisher']);
        if (2 === strlen($extractedMetadata['language'] ?? '')) {
            $book->setLanguage($extractedMetadata['language']);
        }

        $book->setExtension($file->getExtension());
        $book->setTags($extractedMetadata['tags']);

        $book->setBookPath('');
        $book->setBookFilename('');

        return $book;
    }

    private function createBookWithoutMetadata(\SplFileInfo $file): Book
    {
        $book = new Book();

        $book->setTitle($file->getBasename());
        $book->setChecksum($this->fileSystemManager->getFileChecksum($file));
        $book->addAuthor('unknown');

        $book->setExtension($file->getExtension());

        $book->setBookPath('');
        $book->setBookFilename('');

        return $book;
    }

    /**
     * @return MetadataType
     *
     * @throws \Exception
     */
    public function extractEbookMetadata(\SplFileInfo $file): array
    {
        if (PdfDocument::supports($file)) {
            return $this->extractPdfMetadata($file);
        }

        try {
            if (!SafeEbook::isValid($file->getRealPath())) {
                throw new BookExtractionException('Invalid eBook', $file->getRealPath());
            }

            $ebook = SafeEbook::read($file->getRealPath());
            if (!$ebook instanceof Ebook) {
                throw new BookExtractionException('Could not read eBook', $file->getRealPath());
            }
        } catch (\Throwable $e) {
            throw new BookExtractionException('Ebook Library threw an exception', $file->getRealPath(), $e);
        }

        return [
            'title' => $ebook->getTitle() ?? $file->getBasename('.'.$file->getExtension()), // string
            'authors' => $ebook->getAuthors(), // BookAuthor[] (`name`: string, `role`: string)
            'main_author' => $ebook->getAuthorMain(), // ?BookAuthor => First BookAuthor (`name`: string, `role`: string)
            'description' => $ebook->getDescription(), // ?string
            'publisher' => $ebook->getPublisher(), // ?string
            'publish_date' => $ebook->getPublishDate(), // ?DateTime
            'language' => $ebook->getLanguage(), // ?string
            'tags' => $ebook->getTags(), // string[] => `subject` in EPUB, `keywords` in PDF, `genres` in CBA
            'serie' => $ebook->getSeries(), // ?string => `calibre:series` in EPUB, `series` in CBA
            'serie_index' => $ebook->getVolume(), // ?int => `calibre:series_index` in EPUB, `number` in CBA
            'cover' => $ebook->getCover(), //  ?EbookCover => cover of book
        ];
    }

    /**
     * @return MetadataType
     *
     * @throws BookExtractionException
     */
    private function extractPdfMetadata(\SplFileInfo $file): array
    {
        try {
            $info = PdfDocument::open($file)->info();
        } catch (\RuntimeException $e) {
            throw new BookExtractionException('Could not read the PDF', $file->getPathname(), $e);
        }
        $authors = array_map(static fn (string $name): BookAuthor => new BookAuthor(name: $name), PdfDocument::authors($info));

        return [
            'title' => $info['Title'] ?? $file->getBasename('.'.$file->getExtension()),
            'authors' => $authors,
            'main_author' => $authors[0] ?? null,
            'description' => $info['Subject'] ?? null,
            'publisher' => $info['Creator'] ?? null,
            'publish_date' => null,
            'language' => null,
            'tags' => PdfDocument::keywords($info),
            'serie' => null,
            'serie_index' => null,
            'cover' => null,
        ];
    }

    /**
     * Adds a file of a library, where it is, and saves the book. A file already known only updates its book.
     *
     * @throws BookAlreadyAdded another book has the same file
     * @throws StorageException
     */
    public function add(Library $library, StoredFile $file): Book
    {
        $book = $this->findAt($library, $file->path);
        if ($book instanceof Book) {
            $this->refreshRemote($library, $file, $book);
            $this->save($book);

            return $book;
        }
        // Added when its folder was not a library of its own yet
        foreach ($this->libraries->pathsInParents($library, $file->path) as $known) {
            $book = $this->findAt($known['library'], $known['path']);
            if ($book instanceof Book) {
                return $this->attach($book, $library, $file);
            }
        }

        $local = $this->fileSystemManager->getLibraryFile($library, $file);
        $book = $this->bookRepository->findOneBy(['checksum' => $this->fileSystemManager->getFileChecksum($local)]);
        if ($book instanceof Book
            && $this->libraries->locate($this->libraries->of($book), $book->getFilePath()) !== $this->libraries->locate($library, $file->path)
            && $this->fileSystemManager->fileExist($book)) {
            throw new BookAlreadyAdded($book);
        }

        return $this->attach($book ?? $this->create($local), $library, $file);
    }

    /**
     * Puts a file of the consume folder in a library, and saves the book.
     *
     * @throws BookAlreadyAdded
     * @throws StorageException
     */
    public function import(\SplFileInfo $file, ?Library $library = null): Book
    {
        $library ??= $this->libraries->default();
        $book = $this->bookRepository->findOneBy(['checksum' => $this->fileSystemManager->getFileChecksum($file)]);
        $root = $this->fileSystemManager->getBooksDirectory();
        // Files that Biblioteca may not move become books where they are
        if ($library->isBuiltIn() && (!$this->allowBookRelocation || !$library->isRelocation())) {
            $stored = new StoredFile(ltrim(substr($file->getPathname(), strlen($root)), '/'), (int) $file->getSize());
            if ($book instanceof Book && $book->getFilePath() !== $stored->path && $this->fileSystemManager->fileExist($book)) {
                throw new BookAlreadyAdded($book);
            }

            return $this->attach($book ?? $this->create($file), $library, $stored);
        }
        if ($book instanceof Book && $this->fileSystemManager->fileExist($book) && !$this->isSource($book, $file)) {
            throw new BookAlreadyAdded($book);
        }

        $book ??= $this->create($file);
        $this->fileSystemManager->addToLibrary($book, $file, $library);
        try {
            $this->save($book);
        } catch (\Throwable $e) {
            $this->libraries->storage($library)->delete($book->getFilePath());
            throw $e;
        }
        // The library has its copy, and the book is saved: only then the original goes
        (new Filesystem())->remove($file->getPathname());

        return $book;
    }

    /**
     * Adds every new file of a library.
     *
     * @throws StorageException the library cannot be read
     */
    public function scan(Library $library, SymfonyStyle $io): void
    {
        $files = iterator_to_array($this->fileSystemManager->getLibraryFiles($library), false);
        $this->each($files, static fn (StoredFile $file): string => $file->path, fn (StoredFile $file): Book => $this->add($library, $file), $io);
    }

    /**
     * Puts every file of the consume folder in a library.
     */
    public function importAll(?Library $library, SymfonyStyle $io): void
    {
        $files = array_values($this->fileSystemManager->getConsumeFiles());
        $this->each($files, static fn (\SplFileInfo $file): string => $file->getPathname(), fn (\SplFileInfo $file): Book => $this->import($file, $library), $io);
    }

    /**
     * @template T
     *
     * @param list<T> $files
     * @param callable(T): string $name
     * @param callable(T): Book $action
     */
    private function each(array $files, callable $name, callable $action, SymfonyStyle $io): void
    {
        $progressBar = new ProgressBar($io, count($files));
        $progressBar->setFormat('debug');
        $progressBar->start();
        foreach ($files as $file) {
            $progressBar->advance();
            try {
                $action($file);
            } catch (BookAlreadyAdded|StorageException $e) {
                // The other files can still be added
                $io->newLine();
                $io->warning($name($file).': '.$e->getMessage());
            } catch (\Exception $e) {
                $io->error('died during process of '.$name($file));
                $io->error($e->getMessage());
                throw $e;
            }
            gc_collect_cycles();
        }
        $progressBar->finish();
        $io->newLine();
    }

    private function create(\SplFileInfo $file): Book
    {
        try {
            return $this->createBook($file);
        } catch (BookExtractionException $e) {
            $this->logger->warning('Book added without its metadata: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return $this->createBookWithoutMetadata($file);
        }
    }

    private function findAt(Library $library, string $path): ?Book
    {
        $file = new StoredFile($path, 0);
        $criteria = ['bookPath' => $file->folder(), 'bookFilename' => $file->name()];
        $book = $library->getId() === null ? null : $this->bookRepository->findOneBy($criteria + ['library' => $library]);
        if (!$book instanceof Book && ($library->getId() === null || $library->isDefaultLibrary())) {
            $book = $this->bookRepository->findOneBy($criteria + ['library' => null]);
        }

        return $book;
    }

    private function attach(Book $book, Library $library, StoredFile $file): Book
    {
        $book->setLibrary($library->getId() === null ? null : $library);
        $book->setBookPath($file->folder());
        $book->setBookFilename($file->name());
        $book->setFileSize($library->isRemote() ? $file->size : null);
        $this->save($book);

        return $book;
    }

    /**
     * A file replaced in a remote library: its size tells it, the copy on this server is not the right one anymore.
     */
    private function refreshRemote(Library $library, StoredFile $file, Book $book): void
    {
        if (!$library->isRemote() || $book->getFileSize() === $file->size) {
            return;
        }
        $book->setFileSize($file->size);
        $checksum = $this->fileSystemManager->getFileChecksum($this->fileSystemManager->getLibraryFile($library, $file));
        if ($checksum !== $book->getChecksum() && $this->bookRepository->findOneBy(['checksum' => $checksum]) === null) {
            $book->setChecksum($checksum);
            $book->setPageNumber(null);
        }
    }

    private function isSource(Book $book, \SplFileInfo $file): bool
    {
        $library = $this->libraries->of($book);

        return !$library->isRemote() && realpath((string) $this->libraries->storage($library)->localPath($book->getFilePath())) === realpath($file->getPathname());
    }

    public function save(Book $book): void
    {
        $this->entityManager->persist($book);
        $this->entityManager->flush();
    }
}
