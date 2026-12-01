<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\FindingClaim;
use App\Service\DisclosurePilotSql;
use App\Service\EmailPreparationService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:disclosure:claims-audit', description: 'Audit report claims and subject types using only stored disclosure data.')]
final class DisclosureClaimsAuditCommand extends Command
{
    // Kept as a single SELECT so it can also run against sqlite3 -readonly.
    public const QUERY = <<<'SQL'
        WITH runs AS (
            SELECT * FROM disclosure_stage_run
            WHERE (stage=5 AND (state IN ('done','running') OR reason IN ('gmail_ready','deferred')))
                OR (stage BETWEEN 2 AND 5 AND state IN ('queued','running','waiting','blocked')
                    AND json_type(details,'$.redraftOf')='text')
        ), members AS (
            SELECT id AS run_id, finding_id FROM runs
            UNION
            SELECT r.id, m.key FROM runs r, json_each(r.details,'$.members') m WHERE m.type='text' AND typeof(m.key)='text'
        )
        SELECT r.id AS run_id, r.stage, r.state, r.reason, d.hostname AS host, f.id AS finding_id,
            f.id=r.finding_id AS lead, p.is_current AS projection_current,
            COALESCE(g.language, json_extract(a.basis,'$.language'), json_extract(r.details,'$.language'), 'en') AS language,
            g.subject, json_extract(a.basis,'$.selected_findings') AS frozen_types,
            (SELECT json_group_array(component.value->>'code') FROM json_each(p.snapshot_json,'$.components') component) AS components,
            (SELECT s.value->>'claim' FROM json_each(r.details,'$.sqlChecks') s
                WHERE s.key=f.id AND json_extract(r.details,'$.pilotSql')=1) AS pilot_claim,
            (SELECT json_group_array(json_object('claim',c.claim,'state',c.state,'selected',c.report_selected))
                FROM finding_claim c WHERE c.finding_id=f.id AND c.source='manual'
                    AND (c.report_selected=1 OR (c.claim='xss' AND c.state IN ('rejected','resolved')))) AS claims
        FROM runs r JOIN members m ON m.run_id=r.id JOIN finding f ON f.id=m.finding_id JOIN domain d ON d.id=f.domain_id
        LEFT JOIN finding_report_current p ON p.finding_id=f.id
        LEFT JOIN gmail_draft_attempt g ON g.attempt_id=r.id
        LEFT JOIN ai_text_round a ON a.id=json_extract(r.details,'$.round')
        ORDER BY r.id, lead DESC, d.hostname, f.id
        SQL;

    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (table or json)', 'table');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if (!in_array($format, ['table', 'json'], true)) {
            (new SymfonyStyle($input, $output))->error('Choose --format=table or --format=json.');
            return Command::INVALID;
        }
        $report = self::inspect($this->db->fetchAllAssociative(self::QUERY));
        if ($format === 'json') {
            $output->writeln(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
        } else {
            $io = new SymfonyStyle($input, $output);
            $io->text(sprintf('%d runs, %d findings, %d mismatches.', $report['runs'], $report['members'], count($report['mismatches'])));
            $io->table(['Host', 'Run ID', 'Status', 'Selected', 'Components', 'Subject type', 'Expected subject type'],
                array_map(static fn (array $row): array => [$row['host'], $row['run_id'], $row['status'], implode(', ', $row['selected']),
                    implode(', ', $row['components']), $row['subject_type'] ?? '—', implode(', ', $row['expected_subject_types'])], $report['mismatches']));
        }
        return Command::SUCCESS;
    }

    public static function inspect(array $rows): array
    {
        $runs = [];
        foreach ($rows as $row) $runs[$row['run_id']][] = $row;
        $mismatches = [];
        foreach ($runs as $id => $members) {
            $lead = $members[0];
            $language = $lead['language'];
            $subjectTypes = self::storedSubjectTypes($lead);
            $expectations = [];
            $runTypes = [];
            foreach ($members as $member) {
                $codes = self::decode($member['components']);
                $selected = [];
                $expected = $codes;
                foreach (self::decode($member['claims']) as $claim) {
                    $code = FindingClaim::REPORT_COMPONENTS[$claim['claim']] ?? null;
                    if ($code === 'xss_confirmed' && in_array($claim['state'], ['rejected', 'resolved'], true)) {
                        $expected = array_diff($expected, [$code]);
                    } elseif ($code !== null && $claim['selected'] && in_array($claim['state'], ['observed', 'suspected', 'confirmed'], true)) {
                        $selected[] = $claim['claim'];
                        $expected[] = $code;
                    }
                }
                $expected = array_values(array_unique($expected));
                if ($member['pilot_claim'] !== null) {
                    $expected = array_column(DisclosurePilotSql::components(
                        array_map(static fn (string $code): array => ['code' => $code], $expected), $member['pilot_claim']), 'code');
                }
                $types = EmailPreparationService::subjectTypes(EmailPreparationService::selectedFindings($expected), $language);
                $runTypes = array_unique([...$runTypes, ...$types]);
                $missing = array_diff(array_intersect_key(FindingClaim::REPORT_COMPONENTS, array_flip($selected)), $codes);
                $expectations[] = [$member, $selected, $codes, $missing, $types];
            }
            foreach ($expectations as [$member, $selected, $codes, $missing, $types]) {
                $subjectMismatch = $subjectTypes !== null && (array_diff($types, $subjectTypes)
                    || ($member['lead'] && array_diff($subjectTypes, $runTypes)));
                if (!$missing && !$subjectMismatch) continue;
                $mismatches[] = [
                    'host' => $member['host'], 'run_id' => $id, 'finding_id' => $member['finding_id'],
                    'status' => $member['stage'].' '.$member['state'].($member['reason'] ? ' '.$member['reason'] : ''),
                    'selected' => $selected, 'components' => $codes, 'projection_current' => (bool) $member['projection_current'],
                    'missing_components' => array_values(array_unique($missing)),
                    'subject_type' => $subjectTypes === null ? null : implode($language === 'de' ? ' und ' : ' and ', $subjectTypes),
                    'expected_subject_types' => array_values($runTypes),
                ];
            }
        }
        usort($mismatches, static fn (array $a, array $b): int => [$a['host'], $a['run_id'], $a['finding_id']] <=> [$b['host'], $b['run_id'], $b['finding_id']]);
        return ['runs' => count($runs), 'members' => count($rows), 'mismatches' => $mismatches];
    }

    private static function storedSubjectTypes(array $run): ?array
    {
        if ($run['subject'] === null) {
            return $run['frozen_types'] === null ? null : EmailPreparationService::subjectTypes(self::decode($run['frozen_types']), $run['language']);
        }
        if (!preg_match('~^(?:Sicherheitsmeldung|Security report): (.+) (?:auf|on) [^\s]+$~Du', $run['subject'], $match)) {
            return [$run['language'] === 'de' ? 'unbekannt' : 'unknown'];
        }
        return array_values(array_unique(array_map(static fn (string $type): string => match ($type) {
            'SQL-Fehlermeldung' => 'SQL-Fehler',
            'SQL error message' => 'SQL errors',
            'Offenlegung interner Informationen' => 'Offenlegung technischer Informationen',
            'information disclosure' => 'disclosure of technical information',
            default => $type,
        }, explode($run['language'] === 'de' ? ' und ' : ' and ', $match[1]))));
    }

    private static function decode(?string $json): array
    {
        return $json === null ? [] : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }
}
