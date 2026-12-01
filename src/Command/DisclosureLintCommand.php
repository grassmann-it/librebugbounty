<?php

declare(strict_types=1);

namespace App\Command;

use App\Doctrine\SqliteConnection;
use App\Service\{CaseEmailQueue, DisclosureStageQueue, EmailPreparationException, EmailPreparationService, EmailWritingBlocks, EmailWritingProfileService, LegacyEmailTemplateSentences, ReportRoundAdapter, ReportRoundService};
use App\Service\EmailLint\{EmailBlockLint, EmailLintContext};
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

#[AsCommand(name: 'app:disclosure:lint', description: 'Audit ready and drafted disclosure emails without changing them.')]
final class DisclosureLintCommand extends Command
{
    public function __construct(
        #[AutowireServiceClosure(Connection::class)] private readonly \Closure $connection,
        private readonly EmailBlockLint $lint,
        private readonly ?LegacyEmailTemplateSentences $legacyTemplate = null,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Exact affected host.')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'ready, drafted or all.', 'all')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'text or json.', 'text')
            ->addOption('from-jsonl', null, InputOption::VALUE_REQUIRED, 'Audit an exported JSONL file without opening the database.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = $input->getOption('status');
        $format = $input->getOption('format');
        if (!in_array($status, ['ready', 'drafted', 'all'], true) || !in_array($format, ['text', 'json'], true)) {
            $output->writeln('<error>Use --status=ready|drafted|all and --format=text|json.</error>');
            return self::INVALID;
        }
        $host = strtolower(rtrim((string) $input->getOption('host'), '.'));
        try {
            $rows = $input->getOption('from-jsonl') !== null
                ? $this->exportRows($input->getOption('from-jsonl')) : $this->storedRows($host, $status);
            $byStatus = array_fill_keys(['ready', 'drafted'], ['rows' => 0, 'readable' => 0, 'blocking' => 0, 'warnings' => 0]);
            $counts = array_fill_keys(EmailBlockLint::RULES, ['ready' => 0, 'drafted' => 0, 'all' => 0]);
            $issues = [];
            foreach ($rows as [$row, $draft, $context]) {
                if (($host !== '' && strtolower(rtrim($row['host'], '.')) !== $host) || ($status !== 'all' && $row['status'] !== $status)) continue;
                $state = $row['status'];
                ++$byStatus[$state]['rows'];
                $hits = $this->lint->inspect($draft, $context);
                if (($hits[0]['rule'] ?? null) !== 'X00') ++$byStatus[$state]['readable'];
                $seen = array_column($hits, 'severity', 'rule');
                if (in_array('error', $seen, true)) ++$byStatus[$state]['blocking'];
                if (in_array('warning', $seen, true)) ++$byStatus[$state]['warnings'];
                foreach ($seen as $rule => $severity) {
                    ++$counts[$rule][$state];
                    ++$counts[$rule]['all'];
                }
                if ($hits) $issues[] = $row + ['hits' => $hits];
            }
        } catch (\DomainException | \JsonException | \Doctrine\DBAL\Exception $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
        if ($format === 'json') {
            $output->writeln(json_encode(['rulesetVersion' => EmailBlockLint::VERSION, 'statuses' => $byStatus, 'rules' => $counts, 'issues' => $issues],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            foreach ($byStatus as $state => $totals) {
                $output->writeln(sprintf('%s  %d rows, %d readable, %d with blockers, %d with warnings',
                    $state, $totals['rows'], $totals['readable'], $totals['blocking'], $totals['warnings']));
            }
            foreach ($counts as $rule => $total) {
                $output->writeln(sprintf('%s%s  %d (ready %d, drafted %d)', $rule, $rule === 'K01' ? ' [warning]' : '',
                    $total['all'], $total['ready'], $total['drafted']));
            }
            if ($output->isVerbose()) {
                foreach ($issues as $row) {
                    foreach ($row['hits'] as $hit) {
                        $output->writeln(sprintf('%s %s %s %s — %s %s', $row['host'], $row['runId'], $hit['rule'], $hit['block'],
                            $hit['summary'], $hit['quote']), OutputInterface::OUTPUT_RAW);
                    }
                }
            }
        }
        return self::SUCCESS;
    }

    private function exportRows(string $path): \Generator
    {
        $file = @fopen($path, 'rb');
        if ($file === false) throw new \DomainException('Cannot open the JSONL file.');
        try {
            for ($line = 1; ($text = fgets($file)) !== false; ++$line) {
                if (trim($text) === '') continue;
                $entry = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
                $status = match ($entry['status'] ?? null) {
                    'gmail_ready', 'gmail_ready_inconsistent', 'ready' => 'ready',
                    'gmail_draft', 'drafted' => 'drafted',
                    default => throw new \DomainException("Unrecognized disclosure status on JSONL line $line."),
                };
                if (!is_string($entry['host'] ?? null) || $entry['host'] === '') throw new \DomainException("Missing host on JSONL line $line.");
                $source = $entry['contact_source'] ?? null;
                $slotCheck = $entry['slot_check'] ?? [];
                if (!is_array($slotCheck)) throw new \DomainException("Invalid technical slot audit data on JSONL line $line.");
                yield [
                    ['host' => $entry['host'], 'runId' => $entry['run_id'] ?? null, 'status' => $status, 'line' => $line],
                    ['subject' => $entry['subject'] ?? null, 'body' => $entry['body'] ?? null,
                        'language' => $entry['language'] ?? (str_starts_with((string) ($entry['subject'] ?? ''), 'Sicherheitsmeldung:') ? 'de' : 'en'),
                        'slot_check' => $slotCheck],
                    ['host' => $entry['host'], 'contactSource' => is_array($source) ? ($source['url'] ?? null) : $source],
                ];
            }
        } finally {
            fclose($file);
        }
    }

    private function storedRows(string $host, string $status): \Generator
    {
        $db = SqliteConnection::openReadOnly(($this->connection)());
        try {
            $db->beginTransaction();
            $profiles = new EmailWritingProfileService($db, legacyTemplate: $this->legacyTemplate);
            $editorial = ReportRoundService::supportsEditorialContext($db) ? 'b.editorial_context' : 'NULL';
            $rows = $db->iterateAssociative("SELECT r.*, d.hostname, b.basis, b.basis_hash, $editorial AS editorial_context, j.config, j.result, j.state AS writer_state,
                g.account, g.content_sha256, g.recipient AS draft_recipient, g.subject AS draft_subject,
                v.state AS review_state, v.config AS review_config, v.result AS review_result
                FROM disclosure_stage_run r
                JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
                LEFT JOIN ai_text_round b ON b.id=json_extract(r.details,'$.round') AND b.finding_id=f.id
                LEFT JOIN ai_text_job j ON j.id=json_extract(r.details,'$.writer') AND j.round_id=b.id AND j.kind IN ('writer','revision','edit')
                LEFT JOIN ai_text_job v ON v.id=json_extract(r.details,'$.review') AND v.round_id=b.id AND v.parent_id=j.id AND v.kind='review'
                LEFT JOIN gmail_draft_attempt g ON g.attempt_id=COALESCE(json_extract(r.details,'$.gmailAttemptId'),r.id) AND g.finding_id=f.id
                WHERE r.stage=5 AND ((r.state='done' AND :status<>'ready') OR (r.state='waiting' AND r.reason='gmail_ready' AND :status<>'drafted'))
                  AND (:host='' OR lower(rtrim(d.hostname,'.'))=:host)
                ORDER BY d.hostname,r.rowid", ['host' => $host, 'status' => $status]);
            foreach ($rows as $row) {
                $state = $row['state'] === 'done' ? 'drafted' : 'ready';
                try {
                    [$draft, $context] = self::storedDraft($db, $profiles, $row, $state);
                } catch (\DomainException | \JsonException | EmailPreparationException) {
                    $draft = $context = [];
                }
                yield [['host' => $row['hostname'], 'runId' => $row['id'], 'status' => $state], $draft, $context];
            }
        } finally {
            $db->close();
        }
    }

    private static function storedDraft(Connection $db, EmailWritingProfileService $profiles, array $row, string $status): array
    {
        if ($row['writer_state'] !== 'done' || !hash_equals($row['basis_hash'], hash('sha256', $row['basis']))) return [[], []];
        $details = json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR);
        $basis = ReportRoundService::withEditorialTechnical(json_decode($row['basis'], true, flags: JSON_THROW_ON_ERROR), $row);
        $config = json_decode($row['config'], true, flags: JSON_THROW_ON_ERROR);
        $config['usesDefaultWritingProfile'] = true;
        $writer = ReportRoundAdapter::validate('writer', json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR));
        $render = EmailWritingBlocks::renderRevision($basis, $writer, $config, $profiles);
        $context = EmailLintContext::fromRevision($db, $row['finding_id'], $basis, $config, $render);
        $recipient = $basis['emailContact']['destination'] ?? null;
        if ($recipient === null) return [[], []];
        $subject = EmailPreparationService::roundSubject($basis, $context['host'], $config);
        $draft = ['subject' => $status === 'drafted' ? $row['draft_subject'] : $subject,
            'body' => $render['body'], 'channel' => 'email', 'recipient' => $recipient, 'language' => $basis['language'],
            'roundId' => $details['round'], 'jobId' => $details['writer'], 'contactBasis' => $row['basis_hash']]
            + array_intersect_key($render, ['slot_check'=>true, 'profile_revision'=>true]);
        if ($status === 'drafted') {
            // Keep using the stored revision only if the receipt authenticates the complete submitted text.
            $digest = hash('sha256', $row['account']."\0".$row['draft_recipient']."\0".$draft['subject']."\0".$draft['body']);
            if (!is_string($row['content_sha256']) || !hash_equals($row['content_sha256'], $digest)) return [[], []];
        } else {
            if ($row['review_state'] !== 'done' || !is_string($details['reviewHash'] ?? null)) return [[], []];
            $draft['members'] = CaseEmailQueue::reviewMembers($db, $row['finding_id'], $basis, $config);
            $review = ReportRoundAdapter::validate('review', json_decode($row['review_result'], true, flags: JSON_THROW_ON_ERROR),
                $writer, count($draft['members']), ReportRoundAdapter::usesOriginalDisclosureChecks($row['review_config']));
            if ($review['verdict'] !== 'approved' || !hash_equals($details['reviewHash'], DisclosureStageQueue::reviewHash($draft))) return [[], []];
        }
        return [$draft, $context];
    }
}
