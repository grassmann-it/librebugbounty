<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

#[AsCommand(name: 'app:stages:add-contact-candidate', description: 'Verify and record a published email candidate for a current contact decision.')]
final class StageAddContactCandidateCommand extends StageAdminCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Exact lead host.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'UUID of the current run.')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Email address with the local part exactly as published.')
            ->addOption('source-url', null, InputOption::VALUE_REQUIRED, 'HTTPS URL of the published page.')
            ->addOption('quote', null, InputOption::VALUE_REQUIRED, 'Visible text from the page containing the email address.')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Revision returned by the preview.');
    }

    protected function runAdmin(InputInterface $input, bool $apply): array
    {
        return $this->admin->addContactCandidate(
            ExactHost::normalize((string)$input->getOption('host')),
            self::runId($input->getOption('run-id')),
            (string)$input->getOption('email'),
            (string)$input->getOption('source-url'),
            (string)$input->getOption('quote'),
            self::previewRevision($input, $apply),
        );
    }
}
