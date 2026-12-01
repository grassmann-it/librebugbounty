<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{MailboxOpenDrafts, ReportRoundCatalog};
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:stages:mailbox-drafts', description: 'List mailboxes with open LBB drafts of several cases and runs held for them (read-only).')]
final class StageMailboxDraftsCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'table or json.', 'table');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if (!in_array($format, ['table', 'json'], true)) {
            $output->writeln('<error>--format must be table or json.</error>');
            return self::INVALID;
        }
        $pairs = MailboxOpenDrafts::pairs($this->db);
        $held = $this->held();
        if ($format === 'json') {
            $output->writeln(ReportRoundCatalog::json(['mailboxes'=>$pairs, 'held'=>$held]), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        }
        if ($pairs === [] && $held === []) {
            $output->writeln('No mailbox has open drafts of more than one case.');
            return self::SUCCESS;
        }
        if ($pairs !== []) {
            $table = (new Table($output))->setHeaders(['Mailbox', 'Host', 'Case', 'Attempt', 'State', 'Created']);
            foreach ($pairs as $pair) {
                foreach ($pair['drafts'] as $draft) {
                    $table->addRow([OutputFormatter::escape($pair['recipient']), OutputFormatter::escape($draft['host']),
                        $draft['findingId'], $draft['attemptId'], $draft['state'], $draft['createdAt']]);
                }
            }
            $table->render();
        }
        if ($held !== []) {
            $output->writeln(sprintf('Runs waiting on %s:', MailboxOpenDrafts::REASON));
            $table = (new Table($output))->setHeaders(['Run', 'Host', 'Mailbox', 'Open draft host', 'Open draft case', 'Attempt']);
            foreach ($held as $run) {
                $table->addRow([$run['run'], OutputFormatter::escape($run['host']), OutputFormatter::escape((string)$run['recipient']),
                    OutputFormatter::escape((string)$run['openHost']), (string)$run['openFinding'], (string)$run['openAttempt']]);
            }
            $table->render();
        }
        return self::SUCCESS;
    }

    private function held(): array
    {
        if (!$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='disclosure_stage_run'")) return [];
        $rows = $this->db->fetchAllAssociative("SELECT r.id, r.finding_id, r.details, d.hostname FROM disclosure_stage_run r
            JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE r.state='waiting' AND r.reason=? ORDER BY d.hostname, r.id", [MailboxOpenDrafts::REASON]);
        return array_map(static function (array $row): array {
            $open = json_decode((string)$row['details'], true)['mailboxOpenDraft'] ?? [];
            return ['run'=>$row['id'], 'finding'=>$row['finding_id'], 'host'=>strtolower(rtrim($row['hostname'], '.')),
                'recipient'=>$open['recipient'] ?? null, 'openHost'=>$open['host'] ?? null,
                'openFinding'=>$open['findingId'] ?? null, 'openAttempt'=>$open['attemptId'] ?? null];
        }, $rows);
    }
}
