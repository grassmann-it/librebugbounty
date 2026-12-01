<?php

declare(strict_types=1);

namespace App\Command;

use App\Doctrine\SqliteConnection;
use App\Service\{GmailDraftTracking, RecipientDomainCheck, ReportRoundCatalog};
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:gmail:mx-check', description: 'Read current DNS results for LBB Gmail draft attempts.')]
final class GmailMxCheckCommand extends Command
{
    public function __construct(private readonly Connection $connection, private readonly RecipientDomainCheck $recipientDomains)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('status', null, InputOption::VALUE_REQUIRED, 'Only attempts in this state, such as verified.')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json.', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = $input->getOption('status');
        $format = $input->getOption('format');
        if (!in_array($format, ['text', 'json'], true) || ($status !== null && !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $status))) {
            $output->writeln('<error>Use --format=text|json and a valid attempt state.</error>');
            return self::INVALID;
        }

        try {
            $db = SqliteConnection::openReadOnly($this->connection);
            try {
                if (!GmailDraftTracking::receiptsAvailable($db)) throw new \DomainException('The Gmail draft attempt table is unavailable.');
                $attempts = $db->fetchAllAssociative('SELECT attempt_id, state, recipient FROM gmail_draft_attempt
                    WHERE (:state IS NULL OR state=:state) ORDER BY rowid', ['state'=>$status]);
            } finally {
                $db->close();
            }
        } catch (\Doctrine\DBAL\Exception|\DomainException) {
            $output->writeln('<error>Could not read Gmail draft attempts.</error>');
            return self::FAILURE;
        }

        $rows = $domains = [];
        foreach ($attempts as ['attempt_id'=>$id, 'state'=>$state, 'recipient'=>$recipient]) {
            $domain = RecipientDomainCheck::domain($recipient) ?? '';
            $mx = $domains[$domain] ??= $this->recipientDomains->check($recipient, cache: false);
            $rows[] = ['attempt_id'=>$id, 'state'=>$state, 'domain'=>$mx['domain'], 'mx'=>$mx['status'], 'code'=>$mx['code']];
        }
        if ($format === 'json') {
            $output->writeln(ReportRoundCatalog::json($rows), OutputInterface::OUTPUT_RAW);
        } else {
            (new Table($output))->setHeaders(['Attempt', 'State', 'Recipient domain', 'MX', 'Code'])->setRows($rows)->render();
        }
        return self::SUCCESS;
    }
}
