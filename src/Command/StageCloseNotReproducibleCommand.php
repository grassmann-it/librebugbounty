<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

#[AsCommand(name: 'app:stages:close-not-reproducible', description: 'Close a run after repeated reproduction failures, or restore its previous checkpoint.')]
final class StageCloseNotReproducibleCommand extends StageAdminCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Exact lead host.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'UUID of the run when the host has several runs.')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Revision returned by the preview.')
            ->addOption('reopen', null, InputOption::VALUE_NONE, 'Restore the checkpoint saved at closure.');
    }

    protected function runAdmin(InputInterface $input, bool $apply): array
    {
        $runId = $input->getOption('run-id');
        return $this->admin->closeNotReproducible(ExactHost::normalize((string)$input->getOption('host')),
            $runId === null ? null : self::runId($runId), $apply, self::previewRevision($input, $apply), $input->getOption('reopen'));
    }
}
