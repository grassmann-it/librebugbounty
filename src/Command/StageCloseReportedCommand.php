<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

#[AsCommand(name: 'app:stages:close-reported', description: 'Close the current disclosure run as already reported.')]
final class StageCloseReportedCommand extends StageAdminCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Exact lead host.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'UUID of the run to close.')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Revision returned by the preview.');
    }

    protected function runAdmin(InputInterface $input, bool $apply): array
    {
        $revision = $input->getOption('revision');
        if ($apply && (!is_string($revision) || preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1)) {
            throw new \InvalidArgumentException('Apply with --yes and the preview revision.');
        }
        return $this->admin->closeReported(ExactHost::normalize((string)$input->getOption('host')),
            self::runId($input->getOption('run-id')), $apply, $revision);
    }
}
