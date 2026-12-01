<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

#[AsCommand(name: 'app:stages:close-duplicate', description: 'Close an obsolete run and resume its current duplicate.')]
final class StageCloseDuplicateCommand extends StageAdminCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Exact host of both runs.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'UUID of the obsolete run.')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Revision returned by the preview.');
    }

    protected function runAdmin(InputInterface $input, bool $apply): array
    {
        $revision = $input->getOption('revision');
        if (($revision !== null) !== $apply) throw new \InvalidArgumentException('Apply with --yes and the preview revision.');
        return $this->admin->closeDuplicate(ExactHost::normalize((string)$input->getOption('host')),
            self::runId($input->getOption('run-id')), $apply, $revision);
    }
}
