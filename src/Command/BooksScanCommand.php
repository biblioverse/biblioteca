<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Library;
use App\Exception\BookAlreadyAdded;
use App\Library\Libraries;
use App\Library\Storage\StorageException;
use App\Library\Storage\StoredFile;
use App\Service\BookFileSystemManagerInterface;
use App\Service\BookManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'books:scan',
    description: 'Scan the libraries and the consume directory, and add/Update books to the database',
)]
class BooksScanCommand extends Command
{
    public function __construct(
        private readonly BookManager $bookManager,
        private readonly BookFileSystemManagerInterface $fileSystemManager,
        private readonly Libraries $libraries,
        #[Autowire(param: 'ALLOW_BOOK_RELOCATION')]
        private readonly bool $allowBookRelocation,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('book-path', 'b', InputOption::VALUE_REQUIRED, 'Which file path to consume')
            ->addOption('consume', 'c', InputOption::VALUE_NONE, 'scan only the consume directory')
            ->addOption('library', 'l', InputOption::VALUE_REQUIRED, 'Name or id of a library: the only one to scan or, with --consume, where to put the books')
        ;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $library = null;
        $name = $input->getOption('library');
        if (is_string($name)) {
            $library = $this->libraries->find($name);
            if (!$library instanceof Library) {
                $io->error(sprintf('No library "%s". Libraries: %s', $name, implode(', ', array_map(strval(...), $this->libraries->all()))));

                return Command::FAILURE;
            }
        }

        $path = $input->getOption('book-path');
        if (is_string($path)) {
            return $this->addFile($path, $library, $io);
        }

        if ($input->getOption('consume') === true) {
            $io->writeln('Scanning the consume directory');
            $this->bookManager->importAll($library, $io);
            $io->success('Done!');

            return Command::SUCCESS;
        }

        $failed = false;
        $libraries = $library instanceof Library ? [$library] : $this->libraries->all();
        // Without any library in the database, the books folder of the app
        foreach ($libraries === [] ? [$this->libraries->default()] : $libraries as $scanned) {
            $io->writeln(sprintf('Scanning the library "%s"', $scanned->getName()));
            try {
                $this->bookManager->scan($scanned, $io);
                if ($scanned->isBuiltIn()) {
                    $this->bookManager->importAll(null, $io);
                }
            } catch (StorageException $e) {
                // The other libraries can still be scanned
                $io->error($e->getMessage());
                $failed = true;
            }
        }
        if ($failed) {
            return Command::FAILURE;
        }
        $io->success('Done!');

        return Command::SUCCESS;
    }

    private function addFile(string $path, ?Library $library, SymfonyStyle $io): int
    {
        $file = new \SplFileInfo($path);
        $realPath = $file->getRealPath();
        if ($realPath === false) {
            $io->error('No such file: '.$path);

            return Command::FAILURE;
        }
        $io->writeln('Consuming '.$path);
        try {
            $consume = (new \SplFileInfo($this->fileSystemManager->getConsumeDirectory()))->getRealPath();
            if ($consume !== false && str_starts_with($realPath, $consume.'/')) {
                $this->bookManager->import(new \SplFileInfo($this->fileSystemManager->getConsumeDirectory().substr($realPath, strlen($consume) + 1)), $library);
            } else {
                $found = $this->libraries->containing($realPath);
                if ($found === null) {
                    $io->error('This file is not in a library nor in the consume directory');

                    return Command::FAILURE;
                }
                $book = $this->bookManager->add($found['library'], new StoredFile($found['path'], (int) $file->getSize()));
                if ($this->allowBookRelocation && $this->fileSystemManager->needsRelocation($book)) {
                    $this->bookManager->save($this->fileSystemManager->renameFiles($book));
                }
            }
        } catch (BookAlreadyAdded|StorageException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->success('Done!');

        return Command::SUCCESS;
    }
}
