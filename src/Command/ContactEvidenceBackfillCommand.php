<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use App\Service\{ContactEvidenceBackfill, ReportRoundCatalog};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:contact:evidence-backfill', description: 'Recover missing quotes for selected disclosure email routes.')]
final class ContactEvidenceBackfillCommand extends Command
{
    public function __construct(private readonly ContactEvidenceBackfill $backfill)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Limit to an exact hostname.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check the evidence without saving (the default).')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Save quotes and mark routes where no quote was found.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $host = $input->getOption('host');
            $host = $host === null ? null : ExactHost::normalize($host);
        } catch (\InvalidArgumentException) {
            $output->writeln('<error>Provide an exact DNS hostname with --host.</error>');
            return self::INVALID;
        }
        $apply = $input->getOption('yes') && !$input->getOption('dry-run');
        $results = $this->backfill->run($host, $apply);
        $output->writeln(ReportRoundCatalog::json(['dry_run'=>!$apply, 'results'=>$results]), OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }
}
