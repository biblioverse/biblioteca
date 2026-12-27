<?php

namespace App\Command;

use App\Service\BookFiles\Relocation;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'books:relocate',
    description: 'Move book files to the path built from the naming formats (dry run unless --force)',
)]
class BooksRelocateCommand extends Command
{
    private const int BATCH = 50;

    public function __construct(
        private readonly Relocation $relocation,
        #[Autowire(param: 'ALLOW_BOOK_RELOCATION')]
        private readonly bool $allowBookRelocation,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Execute the relocation. By default only a dry run is done');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->allowBookRelocation) {
            $io->error('Book relocation is not allowed in .env');

            return Command::FAILURE;
        }

        $start = microtime(true);
        $scan = $this->relocation->scan(refresh: true);
        $io->writeln(sprintf('Scanned %d books in %.1f s: %d to move, %d with a missing file', $scan['books'], microtime(true) - $start, count($scan['misplaced']), count($scan['missing'])));

        foreach ($scan['unreachable'] as $library => $error) {
            $io->error(sprintf('The library "%s" cannot be read: %s', $library, $error));
        }

        $executeChanges = (bool) $input->getOption('force');
        if (!$executeChanges) {
            foreach ($scan['misplaced'] as $book) {
                $io->writeln(sprintf('[%s] Book %s: %s => %s', $book['library'], $book['title'], $book['current'], $book['expected']));
            }
            $io->warning('This is a dry run. Use --force to execute the relocation');

            return Command::SUCCESS;
        }

        $progressBar = new ProgressBar($output, count($scan['misplaced']));
        $progressBar->start();
        $moved = 0;
        foreach (array_chunk(array_column($scan['misplaced'], 'id'), self::BATCH) as $ids) {
            $result = $this->relocation->relocate($ids);
            $moved += $result['moved'];
            foreach ($result['failed'] as $failure) {
                $io->error($failure['title'].': '.$failure['error']);
            }
            $progressBar->advance(count($ids));
        }
        $progressBar->finish();
        $io->newLine();
        $io->writeln('Remove empty folders');
        $this->relocation->removeEmptyFolders();
        $io->success('Relocated '.$moved.' books');

        return Command::SUCCESS;
    }
}
