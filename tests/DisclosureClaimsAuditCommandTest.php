<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\DisclosureClaimsAuditCommand;
use App\Service\EmailPreparationService;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class DisclosureClaimsAuditCommandTest extends TestCase
{
    public function testAuditsReceiptsFrozenSubjectsBundleMembersAndRedraftsReadOnly(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE disclosure_stage_run (id TEXT, finding_id TEXT, stage INT, state TEXT, reason TEXT, details TEXT)',
            'CREATE TABLE finding (id TEXT, domain_id TEXT)',
            'CREATE TABLE domain (id TEXT, hostname TEXT)',
            'CREATE TABLE finding_report_current (finding_id TEXT, is_current INT, snapshot_json TEXT)',
            'CREATE TABLE finding_claim (finding_id TEXT, claim TEXT, state TEXT, source TEXT, report_selected INT)',
            'CREATE TABLE gmail_draft_attempt (attempt_id TEXT, subject TEXT, language TEXT)',
            'CREATE TABLE ai_text_round (id TEXT, basis TEXT)',
        ] as $ddl) $db->executeStatement($ddl);
        foreach ([
            'lead' => ['xss_confirmed'],
            'bundle-member' => ['xss_confirmed', 'error_disclosure'],
            'redraft' => ['xss_confirmed'],
            'deferred' => ['xss_confirmed', 'sqli_suspected'],
            'outside' => ['xss_confirmed'],
        ] as $id => $codes) {
            $db->insert('finding', ['id' => $id, 'domain_id' => $id]);
            $db->insert('domain', ['id' => $id, 'hostname' => $id.'.example.invalid']);
            $db->insert('finding_report_current', ['finding_id' => $id, 'is_current' => 1,
                'snapshot_json' => json_encode(['components' => array_map(static fn (string $code): array => ['code' => $code], $codes)], JSON_THROW_ON_ERROR)]);
            $db->insert('finding_claim', ['finding_id' => $id, 'claim' => 'xss', 'state' => 'observed', 'source' => 'classifier', 'report_selected' => 0]);
        }
        foreach ([
            ['lead', 'information_disclosure', 'observed'],
            ['bundle-member', 'error_disclosure', 'observed'],
            ['redraft', 'error_disclosure', 'observed'],
            ['deferred', 'sql_injection', 'suspected'],
            ['outside', 'information_disclosure', 'observed'],
        ] as [$id, $claim, $state]) {
            $db->insert('finding_claim', ['finding_id' => $id, 'claim' => $claim, 'state' => $state, 'source' => 'manual', 'report_selected' => 1]);
        }
        foreach ([
            ['run-done', 'lead', 5, 'done', null, []],
            ['run-ready', 'lead', 5, 'waiting', 'gmail_ready', ['round' => 'ready', 'members' => ['bundle-member' => 'basis']]],
            ['run-redraft', 'redraft', 3, 'running', null, ['redraftOf' => 'older-writer']],
            ['run-deferred', 'deferred', 5, 'waiting', 'deferred', ['round' => 'deferred']],
            ['run-outside', 'outside', 4, 'waiting', 'review_decision', []],
        ] as [$id, $finding, $stage, $state, $reason, $details]) {
            $db->insert('disclosure_stage_run', ['id' => $id, 'finding_id' => $finding, 'stage' => $stage, 'state' => $state,
                'reason' => $reason, 'details' => json_encode($details, JSON_THROW_ON_ERROR)]);
        }
        foreach (['ready', 'deferred'] as $id) {
            $db->insert('ai_text_round', ['id' => $id, 'basis' => json_encode(['language' => 'en',
                'selected_findings' => EmailPreparationService::selectedFindings(['xss_confirmed'])], JSON_THROW_ON_ERROR)]);
        }
        $db->insert('gmail_draft_attempt', ['attempt_id' => 'run-done', 'language' => 'de',
            'subject' => 'Sicherheitsmeldung: XSS auf lead.example.invalid']);
        $db->executeStatement('PRAGMA query_only=ON');

        $tester = new CommandTester(new DisclosureClaimsAuditCommand($db));
        self::assertSame(0, $tester->execute(['--format' => 'json']));
        $audit = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(4, $audit['runs']);
        self::assertSame(5, $audit['members']);
        self::assertCount(5, $audit['mismatches']);
        $runs = array_column($audit['mismatches'], null, 'run_id');
        self::assertSame(['information_disclosure'], $runs['run-done']['selected']);
        self::assertSame(['xss_confirmed'], $runs['run-done']['components']);
        self::assertSame('XSS', $runs['run-done']['subject_type']);
        self::assertSame(['XSS', 'Offenlegung technischer Informationen'], $runs['run-done']['expected_subject_types']);
        self::assertSame([], $runs['run-deferred']['missing_components']);
        self::assertSame(['XSS', 'suspected SQL injection'], $runs['run-deferred']['expected_subject_types']);
        self::assertNull($runs['run-redraft']['subject_type']);
        self::assertSame('3 running', $runs['run-redraft']['status']);
        self::assertSame(['error_disclosure'], $audit['mismatches'][0]['selected']);
        self::assertSame([], $audit['mismatches'][0]['missing_components']);
        self::assertSame('bundle-member.example.invalid', $audit['mismatches'][0]['host']);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('4 runs, 5 findings, 5 mismatches.', $tester->getDisplay());
        self::assertSame(2, $tester->execute(['--format' => 'yaml']));
    }
}
