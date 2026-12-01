<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\CarrierMailbox;
use App\Service\PublishedContactPage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'app:disclosure:carrier-preview', description: 'Preview carrier mailboxes for stored contact decisions using read-only SQLite.')]
final class DisclosureCarrierPreviewCommand extends Command
{
    private const QUERY = <<<'SQL'
        WITH runs AS (
            SELECT r.id, r.finding_id, d.hostname AS host, r.details,
                r.details->>'$.contactChoice.issue' AS issue
            FROM disclosure_stage_run r
            JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE r.reason='contact_decision'
                AND r.details->>'$.contactChoice.issue' IN ('contact_choice_confidence','contact_choice_foreign')
        ), attempts AS (
            SELECT r.id AS run_id, c.provider, c.result,
                row_number() OVER (PARTITION BY r.id,c.provider ORDER BY c.fetched_at DESC,c.rowid DESC) AS rank
            FROM runs r JOIN contact_discovery c ON c.finding_id=r.finding_id
                AND c.provider IN ('security_txt','ai_web','hunter')
                AND (r.details->>('$.research.'||c.provider) IS NULL OR r.details->>('$.research.'||c.provider)=c.id)
            WHERE c.result->>'$.status' IS NOT 'pending'
        )
        SELECT r.id, r.host, r.issue, a.provider, a.result->>'$.source' AS source, a.result->>'$.metadata.local_page' AS type,
            c.value->>'$.value' AS address, c.value->>'$.quote' AS quote,
            c.value->>'$.ai_web.source' AS web_source, c.value->>'$.ai_web.source_type' AS web_type,
            c.value->>'$.ai_web.quote' AS web_quote, c.value->>'$.carrier' AS carrier
        FROM runs r LEFT JOIN attempts a ON a.run_id=r.id AND a.rank=1 AND a.result->>'$.status'='found'
        LEFT JOIN json_each(a.result,'$.contacts') c ON c.value->>'$.channel'='email'
        ORDER BY r.host,r.id,a.provider,c.key
        SQL;

    public function __construct(private readonly PublishedContactPage $pages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('database', null, InputOption::VALUE_REQUIRED, 'Path to the SQLite database', 'storage/database/app.sqlite')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (table or json)', 'table');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $format = $input->getOption('format');
        $database = realpath($input->getOption('database'));
        if ($database === false || !is_file($database) || !in_array($format, ['table', 'json'], true)) {
            $io->error('Specify an existing SQLite file with --database and use --format=table or --format=json.');
            return Command::INVALID;
        }
        $query = new Process(['sqlite3', '-readonly', '-cmd', '.timeout 20000', '-json', $database, self::QUERY]);
        $query->mustRun();
        $report = $this->inspect(json_decode($query->getOutput() ?: '[]', true, flags: JSON_THROW_ON_ERROR));
        if ($format === 'json') {
            $output->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            $io->text(sprintf('%d runs, %d result rows, %d usable carrier mailboxes across %d runs.',
                $report['runs'], count($report['mailboxes']), $report['usable'], $report['usable_runs']));
            $io->table(['Host', 'Address', 'Carrier', 'Evidence', 'Exclusion'], array_map(
                static fn (array $row): array => array_map(static fn (?string $value): string => OutputFormatter::escape($value ?? '—'),
                    [$row['host'], $row['address'], $row['carrier'], $row['evidence'], $row['exclusion']]), $report['mailboxes']));
        }
        return Command::SUCCESS;
    }

    private function inspect(array $rows): array
    {
        $runs = $mailboxRuns = $usableRuns = $mailboxes = $pages = [];
        foreach ($rows as $row) {
            $runs[$row['id']] = ['host'=>$row['host'], 'run_id'=>$row['id'], 'issue'=>$row['issue']];
            if ($row['address'] === null) continue;
            $address = preg_replace('/^mailto:/i', '', $row['address']);
            $contact = ['ai_web'=>['source'=>$row['web_source'], 'source_type'=>$row['web_type'], 'quote'=>$row['web_quote']], 'quote'=>$row['quote']];
            $result = ['source'=>$row['source'], 'metadata'=>['local_page'=>$row['type']]];
            [$source, $type] = CarrierMailbox::source($contact, $result, $row['provider']);
            if ($row['carrier'] !== null) $contact['carrier'] = json_decode($row['carrier'], true, flags: JSON_THROW_ON_ERROR);
            $assessment = CarrierMailbox::stored($row['host'], $address, $contact, $result, $row['provider']);
            if (!isset($contact['carrier']) && in_array($assessment['exclusion'] ?? null, ['no_carrier_evidence', null], true)) {
                $url = PublishedContactPage::sitePage($source, $row['host']);
                if (!array_key_exists($url, $pages)) $pages[$url] = $this->pages->read($url);
                $assessment = $pages[$url] === null ? ['exclusion'=>'page_unavailable']
                    : CarrierMailbox::assess($row['host'], $address, $url, $type, CarrierMailbox::quote($contact), $pages[$url]);
            }
            $origin = $assessment['origin'] ?? [];
            $key = $row['id'].' '.strtolower($address);
            $mailbox = $runs[$row['id']] + ['address'=>$address,
                'source'=>$source, 'carrier'=>$origin['mailboxOrgName'] ?? null, 'role'=>$origin['mailboxRole'] ?? null,
                'relationship'=>$origin['mailboxRelationship'] ?? null, 'evidence'=>$origin['mailboxEvidence'] ?? $assessment['evidence'] ?? null,
                'exclusion'=>$assessment['exclusion'] ?? null, 'usable'=>(bool) $origin];
            if ($origin) $usableRuns[$row['id']] = true;
            if ($origin || !isset($mailboxes[$key])) $mailboxes[$key] = $mailbox;
            $mailboxRuns[$row['id']] = true;
        }
        foreach (array_diff_key($runs, $mailboxRuns) as $run) {
            $mailboxes[] = $run + ['address'=>null, 'source'=>null, 'carrier'=>null, 'role'=>null,
                'relationship'=>null, 'evidence'=>null, 'exclusion'=>'no_stored_email', 'usable'=>false];
        }
        return ['runs'=>count($runs), 'usable'=>count(array_filter($mailboxes, static fn (array $row): bool => $row['usable'])),
            'usable_runs'=>count($usableRuns), 'mailboxes'=>array_values($mailboxes)];
    }
}
