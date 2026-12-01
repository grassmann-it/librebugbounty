<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\CcusageDaily;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name:'app:ai:import-ccusage', description:'Import the daily JSON report for one CLI source from standard input.')]
final class ImportCcusageCommand extends Command
{
    public function __construct(private readonly CcusageDaily $usage) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addArgument('source', InputArgument::REQUIRED, implode(', ', array_keys(CcusageDaily::SOURCES)));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = stream_get_contents(STDIN, CcusageDaily::MAX_BYTES+1);
        try { $count = $this->usage->import((string)$input->getArgument('source'), $json === false ? '' : $json); }
        catch (\DomainException) {
            $output->writeln('Expected a single-source ccusage daily JSON report (up to 2 MiB).');
            return Command::INVALID;
        }
        $output->writeln(sprintf('%d daily observations imported.', $count));
        return Command::SUCCESS;
    }
}
