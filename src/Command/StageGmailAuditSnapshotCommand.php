<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{DisclosureStageQueue, ReportRoundCatalog};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:stages:gmail-audit-snapshot', description: 'Read one review or Gmail audit snapshot with hashes and any receipt IDs.')]
final class StageGmailAuditSnapshotCommand extends Command
{
    public function __construct(private readonly DisclosureStageQueue $stages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Host of the audited run.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'UUID of the audited run.')
            ->addOption('with-contact-evidence', null, InputOption::VALUE_NONE, 'Include contact evidence for the selected recipient.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $host = strtolower(rtrim((string) $input->getOption('host'), '.'));
        $runId = (string) $input->getOption('run-id');
        if (!preg_match('/^[a-z0-9.-]{1,253}$/D', $host) || !Uuid::isValid($runId)) {
            $output->writeln('{"status":"rejected","code":"invalid_input"}', OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }

        try {
            $snapshot = $this->stages->gmailAuditSnapshot($host, $runId, withContactEvidence: $input->getOption('with-contact-evidence'));
        } catch (\DomainException $error) {
            $code = $error->getMessage();
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code)) $code = 'snapshot_unavailable';
            $output->writeln(ReportRoundCatalog::json(['status'=>'rejected', 'code'=>$code]), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        } catch (\Doctrine\DBAL\Exception | \JsonException) {
            $output->writeln('{"status":"rejected","code":"snapshot_unavailable"}', OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }

        $output->writeln(ReportRoundCatalog::json($snapshot), OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }
}
