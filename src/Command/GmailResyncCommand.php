<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\GmailDraftTracking;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:gmail:resync', description: 'Check missing Gmail drafts immediately and record any verified sends.')]
final class GmailResyncCommand extends Command
{
    public function __construct(private readonly GmailDraftTracking $tracking)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('status', null, InputOption::VALUE_REQUIRED, 'Current tracking status, unresolved or missing.', 'unresolved')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List matching attempts without checking Gmail.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = $input->getOption('status');
        if (!in_array($status, GmailDraftTracking::UNSETTLED, true)) {
            $output->writeln('<error>--status must be unresolved or missing.</error>');
            return self::INVALID;
        }
        $dryRun = $input->getOption('dry-run');
        $rows = $this->tracking->resyncCandidates($status);
        if (!$rows) $output->writeln('No matching Gmail attempts.');
        $failed = false;
        foreach ($rows as $row) {
            $state = $dryRun ? 'would check '.$status : $this->tracking->resync($row['attempt_id'], $status);
            $output->writeln(OutputFormatter::escape($row['hostname'].'  '.$row['attempt_id'].'  '.$state));
            if ($state === 'unavailable' || $state === 'busy') $failed = true;
            if ($state === 'busy') break;
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
