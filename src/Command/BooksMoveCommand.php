<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Book;
use App\Entity\Library;
use App\Exception\BookFileNotFound;
use App\Library\Libraries;
use App\Library\LibraryMover;
use App\Library\Storage\StorageException;
use App\Repository\BookRepository;
use App\Security\Voter\RelocationVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'books:move',
    description: 'Move the books of a library to another one',
)]
class BooksMoveCommand extends Command
{
    public function __construct(
        private readonly Libraries $libraries,
        private readonly LibraryMover $mover,
        private readonly BookRepository $bookRepository,
        private readonly Security $security,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('from', InputArgument::REQUIRED, 'Name or id of the library')
            ->addArgument('to', InputArgument::REQUIRED, 'Name or id of the library to move the books to')
            ->addOption('extension', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only the books in these formats, e.g. cbz')
            ->addOption('serie', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only the books of these series')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Move the books. By default only a dry run is done')
        ;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $libraries = [];
        foreach (['from', 'to'] as $argument) {
            $name = $input->getArgument($argument);
            $library = is_string($name) ? $this->libraries->find($name) : null;
            if (!$library instanceof Library) {
                $io->error(sprintf('No such library. Libraries: %s', implode(', ', array_map(strval(...), $this->libraries->all()))));

                return Command::FAILURE;
            }
            $libraries[] = $library;
        }
        [$from, $to] = $libraries;
        if ($from === $to || !in_array($to, $this->libraries->targets(), true)) {
            $io->error(sprintf('Books cannot be moved to "%s"', $to->getName()));

            return Command::FAILURE;
        }

        $criteria = ['library' => $from];
        foreach (['extension', 'serie'] as $field) {
            if ($input->getOption($field) !== []) {
                $criteria[$field] = $input->getOption($field);
            }
        }
        $books = $this->bookRepository->findBy($criteria, ['id' => 'ASC']);
        if ($input->getOption('force') !== true) {
            foreach ($books as $book) {
                $io->writeln($book->getFilePath());
            }
            $io->warning(sprintf('%d books to move from "%s" to "%s". This is a dry run, use --force to move them', count($books), $from->getName(), $to->getName()));

            return Command::SUCCESS;
        }

        $moved = 0;
        foreach ($io->progressIterate($books) as $book) {
            /** @var Book $book */
            if (!$this->security->isGranted(RelocationVoter::RELOCATE, $book)) {
                $io->error('Moving the files of this library is not allowed');

                return Command::FAILURE;
            }
            try {
                $this->mover->move($book, $to);
                ++$moved;
            } catch (StorageException|BookFileNotFound $e) {
                $io->error($book->getDisplayTitle().': '.$e->getMessage());
            }
        }
        $io->success(sprintf('Moved %d of %d books', $moved, count($books)));

        return $moved === count($books) ? Command::SUCCESS : Command::FAILURE;
    }
}
