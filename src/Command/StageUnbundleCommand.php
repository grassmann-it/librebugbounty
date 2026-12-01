<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

#[AsCommand(name: 'app:stages:unbundle', description: 'Restore a bundle member as a deferred standalone run.')]
final class StageUnbundleCommand extends StageAdminCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('lead-run', null, InputOption::VALUE_REQUIRED, 'UUID of the bundle lead run.')
            ->addOption('member-host', null, InputOption::VALUE_REQUIRED, 'Exact host of the member to restore.')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Reason to record in the local history.', 'member_removed');
    }

    protected function runAdmin(InputInterface $input, bool $apply): array
    {
        $reason = trim((string)$input->getOption('reason'));
        if ($reason === '' || !mb_check_encoding($reason, 'UTF-8')) throw new \InvalidArgumentException('A reason is required.');
        return $this->admin->unbundle(self::runId($input->getOption('lead-run')),
            ExactHost::normalize((string)$input->getOption('member-host')), $reason, $apply);
    }
}
