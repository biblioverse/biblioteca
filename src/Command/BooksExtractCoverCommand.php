<?php

namespace App\Command;

use App\Entity\Book;
use App\Repository\BookRepository;
use App\Service\BookFileSystemManagerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;

#[AsCommand(
    name: 'books:extract-cover',
    description: 'Extract the cover of books from their file, for the books that have none unless --force is given',
)]
class BooksExtractCoverCommand extends Command
{
    private const int FLUSH_EVERY = 50;

    public function __construct(private readonly BookFileSystemManagerInterface $fileSystemManager, private readonly BookRepository $bookRepository, private readonly EntityManagerInterface $entityManager)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('book-id', InputArgument::REQUIRED, 'Which book to extract the cover from, use "all" for all books')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Extract the cover again for books that already have one')
            ->addOption('extension', null, InputOption::VALUE_REQUIRED, 'Only the books with this file extension (epub, pdf, cbz, cbr)')
        ;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $bookId = $input->getArgument('book-id');
        $force = $input->getOption('force') === true;
        $extension = $input->getOption('extension');

        $criteria = [];
        if (is_string($bookId) && $bookId !== 'all') {
            $criteria['id'] = $bookId;
        }
        if (is_string($extension) && $extension !== '') {
            $criteria['extension'] = strtolower(ltrim($extension, '.'));
        }

        $books = $this->bookRepository->findBy($criteria);
        if ($books === []) {
            $io->error('No books found');

            return Command::FAILURE;
        }

        $io->note(sprintf('Processing: %s book(s)', count($books)));

        $processed = 0;
        $skipped = 0;
        $noCover = [];
        $errors = [];

        foreach ($io->progressIterate($books) as $book) {
            if (!$force && $this->hasCover($book)) {
                ++$skipped;
                continue;
            }

            try {
                $this->fileSystemManager->extractCover($book);
            } catch (\Exception $e) {
                $errors[] = [$book->getId(), $book->getBookPath().$book->getBookFilename(), $e->getMessage()];
                continue;
            }

            // extractCover() leaves the book untouched when its file has no cover
            if (!$this->hasCover($book)) {
                $noCover[] = [$book->getId(), $book->getBookPath().$book->getBookFilename()];
                continue;
            }

            if (++$processed % self::FLUSH_EVERY === 0) {
                $this->entityManager->flush();
            }
        }
        $this->entityManager->flush();

        $io->success(sprintf('%d book(s) processed, %d skipped because they already have a cover.', $processed, $skipped));

        if ($noCover !== []) {
            $io->warning(sprintf('%d book(s) still have no cover: none was found in their file', count($noCover)));
            $io->table(['Book', 'File'], $noCover);
        }

        if ($errors !== []) {
            $io->error(sprintf('%d book(s) failed', count($errors)));
            $io->table(['Book', 'File', 'Error'], $errors);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function hasCover(Book $book): bool
    {
        return $book->getImageFilename() !== null
            && (new Filesystem())->exists($this->fileSystemManager->getCoverDirectory().$book->getImagePath().$book->getImageFilename());
    }
}
