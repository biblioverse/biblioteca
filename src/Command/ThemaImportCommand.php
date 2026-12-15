<?php

namespace App\Command;

use App\Metadata\Thema\ThemaImporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'thema:import',
    description: 'Import (or update) the Thema subject codes from EDItEUR, in English and French',
)]
class ThemaImportCommand extends Command
{
    public function __construct(private readonly ThemaImporter $importer)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('english', null, InputOption::VALUE_REQUIRED, 'URL or file of the English JSON code list', ThemaImporter::URL_EN)
            ->addOption('french', null, InputOption::VALUE_REQUIRED, 'URL or file of the French JSON code list', ThemaImporter::URL_FR);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->writeln('Thema '.ThemaImporter::VERSION.' © EDItEUR (https://www.editeur.org/151/Thema/)');
        $english = $input->getOption('english');
        $french = $input->getOption('french');
        $result = $this->importer->import(is_string($english) ? $english : ThemaImporter::URL_EN, is_string($french) ? $french : ThemaImporter::URL_FR);
        $io->success(sprintf('%d codes: %d new, %d updated', $result['total'], $result['created'], $result['updated']));

        return Command::SUCCESS;
    }
}
