<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

#[AsCommand(name: 'app:stages:close-no-contact', description: 'Close a disclosure run after refreshed research found no reporting route.')]
final class StageCloseNoContactCommand extends StageAdminCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Exact lead host.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'UUID of the run when the host has several runs.')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Revision returned by the preview.')
            ->addOption('reject-candidates', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Reject LOOKUP-UUID:INDEX=REASON. Repeat for each candidate; indexes are zero-based.');
    }

    protected function runAdmin(InputInterface $input, bool $apply): array
    {
        $runId = $input->getOption('run-id');
        $rejections = [];
        foreach ($input->getOption('reject-candidates') as $entry) {
            if (!is_string($entry) || !preg_match('/^([^:]+):(0|[1-9][0-9]*)=(.*)$/uD', $entry, $parts)
                || trim($parts[3]) === '' || mb_strlen($parts[3]) > 500 || preg_match('/\p{Cc}/u', $parts[3])) {
                throw new \InvalidArgumentException('Each rejected candidate requires a lookup UUID, an index and a reason.');
            }
            $key = self::runId($parts[1]).':'.$parts[2];
            if (isset($rejections[$key])) throw new \InvalidArgumentException('Reject each candidate once.');
            $rejections[$key] = trim($parts[3]);
        }
        return $this->admin->closeNoContact(ExactHost::normalize((string)$input->getOption('host')),
            $runId === null ? null : self::runId($runId), $apply, self::previewRevision($input, $apply), $rejections);
    }
}
