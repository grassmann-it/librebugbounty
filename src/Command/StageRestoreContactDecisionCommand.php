<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\DisclosureStageQueue;
use App\Service\EmailPreparationException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:stages:restore-contact-decision', description: 'Return a blocked run with a current contact route to the contact decision.')]
final class StageRestoreContactDecisionCommand extends Command
{
    public function __construct(private readonly DisclosureStageQueue $stages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('run', null, InputOption::VALUE_REQUIRED, 'Exact disclosure stage run ID.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Check eligibility without changing the run.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $runId = $input->getOption('run');
        if ($runId === null || trim($runId) === '') {
            $output->writeln('Provide the disclosure stage run ID with --run=ID.');
            return self::INVALID;
        }

        $dryRun = $input->getOption('dry-run');
        try {
            $this->stages->restoreContactDecision($runId, $dryRun);
        } catch (\DomainException|EmailPreparationException $error) {
            $output->writeln('Refused to restore run '.$runId.'. '.$error->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }

        $action = $dryRun ? 'would move' : 'moved';
        $output->writeln('Run '.$runId.' '.$action.' to 2/waiting/contact_decision.', OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }
}
