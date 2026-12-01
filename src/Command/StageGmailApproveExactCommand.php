<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{DisclosureStageQueue, ReportRoundCatalog};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:stages:gmail-approve-exact', description: 'Approve one Gmail checkpoint for its externally audited content.')]
final class StageGmailApproveExactCommand extends Command
{
    public function __construct(private readonly DisclosureStageQueue $stages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Host of the audited run.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'UUID of the audited run.')
            ->addOption('content-sha256', null, InputOption::VALUE_REQUIRED,
                'SHA-256 of recipient, subject and body as UTF-8 bytes, each with a four-byte big-endian length prefix.')
            ->addOption('audit-version', null, InputOption::VALUE_REQUIRED, 'Positive integer version of the external audit.')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Exact stage revision observed during the audit.')
            ->addOption('route-evidence-sha256', null, InputOption::VALUE_REQUIRED, 'Route evidence digest observed during the audit.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Explicitly apply the approval.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $host = strtolower(rtrim((string) $input->getOption('host'), '.'));
        $runId = (string) $input->getOption('run-id');
        $digest = (string) $input->getOption('content-sha256');
        $version = filter_var($input->getOption('audit-version'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $revision = (string) $input->getOption('revision');
        $routeEvidence = (string) $input->getOption('route-evidence-sha256');

        if (!$input->getOption('yes') || !preg_match('/^[a-z0-9.-]{1,253}$/D', $host) || !Uuid::isValid($runId)
            || !preg_match('/^[a-f0-9]{64}$/D', $digest) || $version === false
            || !preg_match('/^[a-f0-9]{64}$/D', $revision) || !preg_match('/^[a-f0-9]{64}$/D', $routeEvidence)) {
            $output->writeln('{"status":"rejected","code":"invalid_input"}', OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }

        try {
            $receipt = $this->stages->approveGmailExact($host, $runId, $digest, $version, $revision, $routeEvidence);
        } catch (\DomainException $error) {
            $code = $error->getMessage();
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code)) $code = 'approval_rejected';
            $output->writeln(ReportRoundCatalog::json(['status'=>'rejected', 'code'=>$code]), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }

        $output->writeln(ReportRoundCatalog::json(['status'=>'approved'] + $receipt), OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }
}
