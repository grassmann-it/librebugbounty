<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\{Domain, Finding};
use App\Service\{EmailPreparationService, GmailDraftGatewayInterface, GmailDraftService};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

final class StageGmailReconcileCommandTest extends DatabaseTestCase
{
    private const HOST = 'case.example.org';
    private const ACCOUNT = 'reports@example.org';

    private Connection $db;
    private GmailDraftGatewayInterface&MockObject $gateway;
    private string $runId;
    private string $attemptId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261124000000', '20261124060000', '20261124070000', '20261124080000', '20261126030000', '20261126160200'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        }

        $this->gateway = $this->createMock(GmailDraftGatewayInterface::class);
        foreach (['submit', 'replace', 'delete', 'track', 'sync'] as $method) {
            $this->gateway->expects(self::never())->method($method);
        }
        $container = self::getContainer();
        $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class),
            $this->gateway, self::ACCOUNT));

        $domain = (new Domain())->setHostname(self::HOST);
        $finding = (new Finding())->setDomain($domain)->setUrl('<PoC>')->setTitle('The confirmed finding')->setType('unclassified');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();

        $this->runId = Uuid::v7()->toRfc4122();
        $this->attemptId = Uuid::v7()->toRfc4122();
        $this->db->insert('disclosure_stage_run', ['id'=>$this->runId, 'finding_id'=>$finding->getId(), 'basis'=>str_repeat('a', 64),
            'stage'=>5, 'target'=>5, 'state'=>'blocked', 'reason'=>'gmail_unverified', 'history'=>'[]',
            'details'=>json_encode(['gmailAttemptId'=>$this->attemptId, 'gmailDispatch'=>time()], JSON_THROW_ON_ERROR), 'updated_at'=>time()]);
        $attempt = ['case_key'=>str_repeat('b', 64), 'finding_id'=>$finding->getId(), 'account'=>self::ACCOUNT,
            'fingerprint'=>str_repeat('c', 64), 'language'=>'en', 'content_sha256'=>str_repeat('d', 64),
            'recipient'=>'contact@example.org', 'subject'=>'The confirmed finding', 'state'=>'verification_failed', 'stale'=>1,
            'draft_id'=>'fixture-draft', 'error_code'=>'verification_failed', 'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM)];
        $this->db->insert('gmail_draft_attempt', ['attempt_id'=>$this->attemptId] + $attempt);
        $this->db->insert('gmail_draft_attempt', ['attempt_id'=>$this->runId, 'case_key'=>str_repeat('e', 64), 'draft_id'=>'other-draft'] + $attempt);
        $this->db->insert('pipeline_claim', ['resource_key'=>'host:'.self::HOST, 'item_id'=>$this->runId,
            'holder'=>'disclosure-stages', 'generation'=>1, 'fence'=>1, 'acquired_at'=>date(DATE_ATOM), 'lease_until'=>date(DATE_ATOM, time()+600)]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
            $this->db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
            foreach (['pipeline_claim', 'pipeline_member', 'pipeline_bundle', 'operator_host', 'disclosure_operator_revision',
                'disclosure_operator', 'disclosure_evidence'] as $table) {
                $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
            }
        }
        parent::tearDown();
    }

    public function testVerifiedCompletesTheRunAndReleasesItsClaim(): void
    {
        $this->expectReadback();
        $this->assertCommand(Command::SUCCESS, 'verified', 'verified', 'done');

        $run = $this->runRow();
        self::assertNull($run['reason']);
        self::assertGreaterThan(time(), json_decode($run['details'], true, flags: JSON_THROW_ON_ERROR)['draftCheckAt']);
        self::assertSame('done', json_decode($run['history'], true, flags: JSON_THROW_ON_ERROR)[0]['state']);
        self::assertSame('verified', $this->attemptRow()['state']);
        self::assertSame('verification_failed', $this->attemptRow($this->runId)['state']);
        self::assertSame('draft_verified', $this->db->fetchOne('SELECT reason FROM pipeline_claim WHERE item_id=? AND released_at IS NOT NULL', [$this->runId]));
    }

    #[TestWith(['draft_removed', 'verification_failed'])]
    #[TestWith(['draft_sent', 'verified'])]
    #[TestWith(['gmail_readback_unavailable', 'verification_failed'])]
    public function testUnverifiedReadbackLeavesTheStageUnchanged(string $code, string $attemptState): void
    {
        $before = $this->runRow();
        $this->db->update('gmail_draft_attempt', ['state'=>$attemptState], ['attempt_id'=>$this->attemptId]);
        $this->expectReadback($code);
        $this->assertCommand(Command::FAILURE, $code, $attemptState, 'blocked');

        self::assertSame($before, $this->runRow());
        self::assertSame($code, $this->attemptRow()['error_code']);
        self::assertNull($this->db->fetchOne('SELECT released_at FROM pipeline_claim WHERE item_id=?', [$this->runId]));
    }

    public function testPreviewOnlyShowsTheLocalAttempt(): void
    {
        $before = $this->runRow();
        $attempt = $this->attemptRow();
        $this->gateway->expects(self::never())->method('reconcile');
        $this->assertCommand(Command::SUCCESS, 'preview', 'verification_failed', 'blocked', yes: false);
        self::assertSame($before, $this->runRow());
        self::assertSame($attempt, $this->attemptRow());
    }

    public function testRejectsTheWrongStageState(): void
    {
        $this->db->update('disclosure_stage_run', ['state'=>'running'], ['id'=>$this->runId]);
        $before = $this->runRow();
        $this->gateway->expects(self::never())->method('reconcile');
        $this->assertCommand(Command::FAILURE, 'gmail_not_ready', null, 'running');
        self::assertSame($before, $this->runRow());
    }

    public function testRejectsAnAttemptWithoutADraftId(): void
    {
        $this->db->update('gmail_draft_attempt', ['draft_id'=>null], ['attempt_id'=>$this->attemptId]);
        $this->gateway->expects(self::never())->method('reconcile');
        $this->assertCommand(Command::FAILURE, 'gmail_attempt_missing', null, 'blocked');
    }

    #[TestWith(['sent'])]
    #[TestWith(['missing'])]
    #[TestWith(['unresolved'])]
    #[TestWith(['sync_sent'])]
    #[TestWith(['sync_deleted'])]
    public function testConcurrentTrackingEvidencePreventsCompletion(string $status): void
    {
        $before = $this->attemptRow();
        $this->expectReadback(duringReadback: function () use ($status, $before): void {
            if (str_starts_with($status, 'sync_')) {
                $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('a', 64), 'account'=>self::ACCOUNT,
                    'draft_id'=>$before['draft_id'], 'status'=>substr($status, 5)]);
                return;
            }
            $this->db->insert('gmail_draft_follow_up', ['attempt_id'=>$this->attemptId,
                'finding_id'=>$before['finding_id'], 'status'=>$status]);
        });
        $this->assertCommand(Command::FAILURE, 'gmail_tracking_conflict', null, null);
        self::assertSame($before, $this->attemptRow());
        self::assertSame('blocked', $this->runRow()['state']);
        self::assertNull($this->db->fetchOne('SELECT released_at FROM pipeline_claim WHERE item_id=?', [$this->runId]));
    }

    public function testFailureCodeCannotReportSuccess(): void
    {
        $this->expectReadback('verified');
        $this->assertCommand(Command::FAILURE, 'gmail_unverified', 'verification_failed', 'blocked');
    }

    public function testConflictingReadbackCannotCompleteTheRun(): void
    {
        $this->expectReadback(extra: ['error_code'=>'draft_sent']);
        $this->assertCommand(Command::FAILURE, 'gmail_invalid_receipt', 'verification_failed', 'blocked');
    }

    public function testMissingBoundAttemptCannotFallBackToRunId(): void
    {
        $this->db->delete('gmail_draft_attempt', ['attempt_id'=>$this->attemptId]);
        $this->gateway->expects(self::never())->method('reconcile');
        $this->assertCommand(Command::FAILURE, 'gmail_attempt_missing', null, 'blocked');
    }

    #[TestWith(['disclosure_stage_run', 'details', '{"changed":true}', 'id', 'run_changed'])]
    #[TestWith(['gmail_draft_attempt', 'receipt_revision', 1, 'attempt_id', 'gmail_attempt_changed'])]
    public function testRejectsARevisionThatChangedDuringReadback(string $table, string $column, string|int $newValue, string $key, string $status): void
    {
        $this->expectReadback(duringReadback: function () use ($table, $column, $newValue, $key): void {
            $this->db->update($table, [$column=>$newValue], [$key=>$key === 'id' ? $this->runId : $this->attemptId]);
        });
        $this->assertCommand(Command::FAILURE, $status, null, null);
        self::assertSame('blocked', $this->runRow()['state']);
        self::assertSame('verification_failed', $this->attemptRow()['state']);
        self::assertNull($this->db->fetchOne('SELECT released_at FROM pipeline_claim WHERE item_id=?', [$this->runId]));
    }

    public function testFailedStageUpdateRollsBackTheReceiptAndClaimRelease(): void
    {
        $run = $this->runRow();
        $attempt = $this->attemptRow();
        $this->db->executeStatement("CREATE TEMP TRIGGER reject_stage_completion BEFORE UPDATE ON disclosure_stage_run
            WHEN NEW.state='done' BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        $this->expectReadback();
        $this->assertCommand(Command::FAILURE, 'reconcile_unavailable', null, null);
        self::assertSame($run, $this->runRow());
        self::assertSame($attempt, $this->attemptRow());
        self::assertNull($this->db->fetchOne('SELECT released_at FROM pipeline_claim WHERE item_id=?', [$this->runId]));
    }

    private function expectReadback(?string $code = null, ?\Closure $duringReadback = null, array $extra = []): void
    {
        $this->gateway->method('configured')->willReturn(true);
        $this->gateway->expects(self::once())->method('reconcile')->willReturnCallback(function (array $request) use ($code, $duringReadback, $extra): array {
            self::assertFalse($this->db->isTransactionActive());
            self::assertSame($this->attemptId, $request['attempt_id']);
            self::assertSame('reconcile', $request['operation']);
            if ($duringReadback !== null) $duringReadback();
            return $extra + ($code === null
                ? ['ok'=>true, 'state'=>'verified', 'draft_id'=>'fixture-draft', 'message_id'=>'fixture-message']
                : ['ok'=>false, 'state'=>'verification_failed', 'error_code'=>$code]) + $request;
        });
    }

    private function assertCommand(int $exit, string $status, ?string $attemptState, ?string $stageState, bool $yes = true): void
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:stages:gmail-reconcile'));
        self::assertSame($exit, $tester->execute(['--host'=>self::HOST, '--run-id'=>$this->runId, '--yes'=>$yes], ['interactive'=>false]));
        $output = $tester->getDisplay(true);
        self::assertSame(1, substr_count($output, "\n"));
        self::assertSame(['status'=>$status, 'host'=>self::HOST, 'run_id'=>$this->runId, 'attempt_state'=>$attemptState,
            'stage_state'=>$stageState], json_decode($output, true, flags: JSON_THROW_ON_ERROR));
    }

    private function runRow(): array
    {
        return $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$this->runId]);
    }

    private function attemptRow(?string $id = null): array
    {
        return $this->db->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE attempt_id=?', [$id ?? $this->attemptId]);
    }
}
