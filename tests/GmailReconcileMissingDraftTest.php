<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\{Domain, Finding};
use App\Service\{ContactWorklist, EmailPreparationService, GmailDraftGatewayInterface, GmailDraftService, UnixSocketGmailDraftGateway};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

final class GmailReconcileMissingDraftTest extends DatabaseTestCase
{
    private const HOST = 'case.example.org';
    private const ACCOUNT = 'reports@example.org';
    private const DRAFT = 'fixture-draft';
    private const MESSAGE = 'fixture-message';

    private Connection $db;
    private GmailDraftGatewayInterface&MockObject $gateway;
    private GmailDraftService $gmail;
    private Finding $finding;
    private string $runId;
    private string $attemptId;
    private string $syncId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261124000000', '20261124060000', '20261124070000', '20261124080000', '20261126030000',
            '20261126160200', '20261127100000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        }

        $this->gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $this->gateway->method('configured')->willReturn(true);
        foreach (['submit', 'replace', 'delete', 'deleteConfirmed'] as $method) {
            $this->gateway->expects(self::never())->method($method);
        }
        $container = self::getContainer();
        $this->gmail = new GmailDraftService($this->db, $container->get(EmailPreparationService::class), $this->gateway, self::ACCOUNT);
        $container->set(GmailDraftService::class, $this->gmail);

        $domain = (new Domain())->setHostname(self::HOST);
        $this->finding = (new Finding())->setDomain($domain)->setUrl('https://case.example.org/report')
            ->setTitle('Synthetic approved report')->setType('unclassified');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($this->finding);
        $this->entityManager->flush();

        $this->runId = Uuid::v7()->toRfc4122();
        $this->attemptId = Uuid::v7()->toRfc4122();
        $binding = ['attemptId'=>$this->attemptId, 'draftId'=>self::DRAFT, 'messageId'=>self::MESSAGE, 'contentSha256'=>str_repeat('d', 64)];
        $details = ['gmailAttemptId'=>$this->attemptId, 'gmailDispatch'=>time()-600, 'gmailReceipt'=>$binding,
            'replaceOf'=>$binding + ['at'=>time()-700], 'draftCheckAt'=>time()+1000, 'gmailApproved'=>self::ACCOUNT,
            'round'=>'fixture-round', 'writer'=>'fixture-writer', 'review'=>'fixture-review', 'reviewHash'=>str_repeat('e', 64)];
        $this->db->insert('disclosure_stage_run', ['id'=>$this->runId, 'finding_id'=>$this->finding->getId(), 'basis'=>str_repeat('a', 64),
            'stage'=>5, 'target'=>5, 'state'=>'done', 'reason'=>null, 'history'=>'[{"operation":"filed"}]',
            'details'=>json_encode($details, JSON_THROW_ON_ERROR), 'updated_at'=>time()-600]);
        $this->db->insert('gmail_draft_attempt', ['attempt_id'=>$this->attemptId, 'case_key'=>str_repeat('b', 64),
            'finding_id'=>$this->finding->getId(), 'account'=>self::ACCOUNT, 'fingerprint'=>str_repeat('c', 64), 'language'=>'en',
            'content_sha256'=>$binding['contentSha256'], 'recipient'=>'contact@example.org', 'subject'=>'Synthetic approved report',
            'state'=>'verified', 'draft_id'=>self::DRAFT, 'message_id'=>self::MESSAGE,
            'created_at'=>date(DATE_ATOM, time()-600), 'updated_at'=>date(DATE_ATOM, time()-600)]);
        $this->db->insert('gmail_draft_follow_up', ['attempt_id'=>$this->attemptId, 'finding_id'=>$this->finding->getId(), 'status'=>'draft']);
        $this->syncId = hash('sha256', self::ACCOUNT."\0".hash('sha256', 'lbb'."\0".$this->attemptId));
        $this->db->insert('gmail_sync_receipt', ['id'=>$this->syncId, 'account'=>self::ACCOUNT, 'draft_id'=>self::DRAFT,
            'message_id'=>self::MESSAGE, 'status'=>'draft']);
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

    #[TestWith(['filed'])]
    #[TestWith(['reconcile_failed'])]
    #[TestWith(['replacement_ready'])]
    public function testPreviewAndApplyUseFreshProofAndReopenTheApprovedRun(string $scenario): void
    {
        if ($scenario === 'reconcile_failed') {
            $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'gmail_unverified'], ['id'=>$this->runId]);
            $this->db->update('gmail_draft_attempt', ['state'=>'verification_failed', 'error_code'=>'draft_missing'], ['attempt_id'=>$this->attemptId]);
        } elseif ($scenario === 'replacement_ready') {
            $details = json_decode($this->snapshot()['run']['details'], true, flags: JSON_THROW_ON_ERROR);
            unset($details['gmailDispatch'], $details['gmailReceipt']);
            $this->db->update('disclosure_stage_run', ['stage'=>4, 'target'=>4, 'state'=>'waiting', 'reason'=>'replace_ready',
                'details'=>json_encode($details, JSON_THROW_ON_ERROR)], ['id'=>$this->runId]);
            $this->db->update('gmail_draft_follow_up', ['status'=>'replacing'], ['attempt_id'=>$this->attemptId]);
        }
        $applyFlags = [];
        $this->gateway->expects(self::exactly(3))->method('reconcile')->willReturnCallback(function (array $request, ?\Closure $commitLocal) use (&$applyFlags): array {
            $applyFlags[] = $request['commit_missing'];
            $preview = $this->readback($request);
            if ($commitLocal === null) return $preview;
            $commitLocal($preview);
            self::assertFalse($this->db->isTransactionActive());
            return ['state'=>'missing_external'] + $preview;
        });
        $before = $this->snapshot();
        self::assertTrue(ContactWorklist::hasBoundDraft($this->db, $this->finding->getId()));
        $plan = $this->runCommand(Command::SUCCESS, 'preview');
        self::assertSame('record_external_removal', $plan['action']);
        self::assertSame('gmail_ready', $plan['target']);
        self::assertSame(0, $plan['readback']['sent_matches']);
        self::assertSame($before, $this->snapshot());
        $this->runCommand(Command::SUCCESS, 'preview', ['--yes'=>true, '--dry-run'=>true]);
        self::assertSame($before, $this->snapshot());

        $applied = $this->runCommand(Command::SUCCESS, 'missing_external', ['--yes'=>true]);
        self::assertSame([false, false, true], $applyFlags);
        self::assertSame('missing_external', $applied['attempt_state']);
        $after = $this->snapshot();
        self::assertSame('waiting', $after['run']['state']);
        self::assertSame('gmail_ready', $after['run']['reason']);
        self::assertEquals(5, $after['run']['stage']);
        self::assertEquals(5, $after['run']['target']);
        self::assertSame('missing_external', $after['attempt']['state']);
        self::assertSame(1, (int)$after['attempt']['safe_to_retry']);
        self::assertSame(self::DRAFT, $after['attempt']['draft_id']);
        self::assertSame(self::MESSAGE, $after['attempt']['message_id']);
        self::assertSame('missing_external', $after['follow_up']['status']);
        self::assertSame('missing_external', $after['sync']['status']);
        self::assertFalse(ContactWorklist::hasBoundDraft($this->db, $this->finding->getId()));
        self::assertTrue($this->gmail->state($this->finding, reviewedDraft: ['channel'=>'email', 'recipient'=>'contact@example.org'])['canCreate']);

        $previous = json_decode($before['run']['details'], true, flags: JSON_THROW_ON_ERROR);
        $details = json_decode($after['run']['details'], true, flags: JSON_THROW_ON_ERROR);
        foreach (['round', 'writer', 'review', 'reviewHash'] as $key) self::assertSame($previous[$key], $details[$key]);
        foreach (['gmailDispatch', 'gmailReceipt', 'replaceOf', 'draftCheckAt', 'gmailApproved'] as $key) self::assertArrayNotHasKey($key, $details);
        self::assertTrue(Uuid::isValid($details['gmailAttemptId']));
        self::assertNotSame($this->attemptId, $details['gmailAttemptId']);
        self::assertSame([$previous['replaceOf']], $details['replaceHistory']);
        $history = json_decode($after['run']['history'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['operation'=>'filed'], $history[0]);
        self::assertSame('gmail_reconcile_missing', $history[1]['operation']);
        self::assertNotEmpty($history[1]['operator']);
        self::assertSame($applied['readback'], $history[1]['readback']);
        self::assertSame(self::DRAFT, $history[1]['binding']['draftId']);
    }

    #[TestWith(['draft_present'])]
    #[TestWith(['gmail_message_present'])]
    #[TestWith(['draft_sent'])]
    #[TestWith(['ambiguous_sent'])]
    #[TestWith(['sent_check_unavailable'])]
    #[TestWith(['not_lbb_draft'])]
    public function testBridgeRefusalLeavesTheRunAndLedgerUntouched(string $code): void
    {
        $this->gateway->expects(self::once())->method('reconcile')->willReturnCallback(function (array $request) use ($code): array {
            self::assertTrue($request['commit_missing']);
            return ['ok'=>false, 'state'=>'rejected', 'error_code'=>$code];
        });
        $before = $this->snapshot();
        $this->runCommand(Command::FAILURE, $code, ['--yes'=>true]);
        self::assertSame($before, $this->snapshot());
    }

    public function testForeignAccountIsRefusedBeforeReadback(): void
    {
        $this->db->update('gmail_draft_attempt', ['account'=>'foreign@example.org'], ['attempt_id'=>$this->attemptId]);
        $this->gateway->expects(self::never())->method('reconcile');
        $before = $this->snapshot();
        $this->runCommand(Command::FAILURE, 'gmail_attempt_missing', ['--yes'=>true]);
        self::assertSame($before, $this->snapshot());
    }

    #[TestWith(['clean', 'preview'])]
    #[TestWith(['recipient_hit', 'gmail_invalid_receipt'])]
    #[TestWith(['no_subject_check', 'gmail_invalid_receipt'])]
    #[TestWith(['marker_present', 'gmail_invalid_receipt'])]
    public function testLegacyUnmarkedEvidenceNeedsStrictRecipientAndSubjectProof(string $scenario, string $status): void
    {
        $this->gateway->expects(self::once())->method('reconcile')->willReturnCallback(function (array $request) use ($scenario): array {
            $result = $this->readback($request);
            $result['readback'] = ['sent_rfc822_message_id'=>null, 'legacy_unmarked'=>true, 'sent_recipient_matches'=>0,
                'sent_subject_matches'=>0] + $result['readback'];
            if ($scenario === 'recipient_hit') $result['readback']['sent_recipient_matches'] = 1;
            if ($scenario === 'no_subject_check') unset($result['readback']['sent_subject_matches']);
            if ($scenario === 'marker_present') $result['readback']['sent_rfc822_message_id'] = 'x@drafts.invalid';
            return $result;
        });
        $before = $this->snapshot();
        $this->runCommand($status === 'preview' ? Command::SUCCESS : Command::FAILURE, $status);
        self::assertSame($before, $this->snapshot());
    }

    public function testMissingSentProofIsRefusedEvenWithAnOtherwiseSuccessfulReceipt(): void
    {
        $this->gateway->expects(self::once())->method('reconcile')->willReturnCallback(function (array $request, \Closure $commitLocal): never {
            $result = $this->readback($request);
            unset($result['readback']['sent_recipient_subject_matches']);
            $commitLocal($result);
            self::fail('The app accepted incomplete Sent evidence.');
        });
        $before = $this->snapshot();
        $this->runCommand(Command::FAILURE, 'gmail_invalid_receipt', ['--yes'=>true]);
        self::assertSame($before, $this->snapshot());
    }

    #[TestWith(['sent', 'draft_sent'])]
    #[TestWith(['new_gmail_id', 'draft_sent'])]
    #[TestWith(['ambiguous_sent', 'ambiguous_sent'])]
    #[TestWith(['commit_failure', 'reconcile_unavailable'])]
    #[TestWith(['clean', 'missing_external'])]
    public function testBridgeLedgerReleasesOnlyAfterSuccessfulLocalCommit(string $scenario, string $status): void
    {
        if ($scenario === 'commit_failure') {
            $this->db->executeStatement('PRAGMA foreign_keys=ON');
            $this->db->executeStatement('CREATE TEMP TABLE fixture_parent (id INTEGER PRIMARY KEY)');
            $this->db->executeStatement('CREATE TEMP TABLE fixture_child (id INTEGER REFERENCES fixture_parent(id) DEFERRABLE INITIALLY DEFERRED)');
            $this->db->executeStatement("CREATE TEMP TRIGGER fail_missing_commit AFTER UPDATE ON disclosure_stage_run
                WHEN NEW.reason='gmail_ready' BEGIN INSERT INTO fixture_child VALUES (1); END");
        }
        $before = $this->snapshot();
        $directory = APP_TEST_ROOT.'/missing-bridge-'.$scenario;
        $sentCount = match ($scenario) {
            'new_gmail_id' => 1,
            'ambiguous_sent' => 2,
            default => 0,
        };
        $process = new Process(['python3', '-B', __DIR__.'/Support/gmail_missing_bridge_fixture.py',
            $directory, json_encode($before['attempt'], JSON_THROW_ON_ERROR), (string)$sentCount], timeout: 10);
        $process->start();
        try {
            self::assertTrue($process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "ready\n")));
            $socket = new UnixSocketGmailDraftGateway($directory.'/bridge.sock');
            $this->gateway->expects(self::once())->method('reconcile')->willReturnCallback(
                function (array $request, \Closure $commitLocal) use ($socket, $scenario): array {
                    return $socket->reconcile($request, function (array $preview) use ($commitLocal, $scenario): void {
                        if ($scenario === 'sent') {
                            $this->db->update('gmail_sync_receipt', ['status'=>'sent', 'sent_at'=>time()], ['id'=>$this->syncId]);
                        }
                        $commitLocal($preview);
                    });
                });
            $this->runCommand($scenario === 'clean' ? Command::SUCCESS : Command::FAILURE, $status, ['--yes'=>true]);
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
        } finally {
            $process->stop();
        }
        $ledger = new \PDO('sqlite:'.$directory.'/receipts/gmail-drafts.sqlite3');
        $bridge = $ledger->query('SELECT state, safe_to_retry, missing_evidence FROM gmail_attempt')->fetch(\PDO::FETCH_ASSOC);
        $after = $this->snapshot();
        if ($scenario === 'clean') {
            self::assertSame('missing_external', $bridge['state']);
            self::assertSame(1, (int)$bridge['safe_to_retry']);
            self::assertNotNull($bridge['missing_evidence']);
            self::assertSame('missing_external', $after['attempt']['state']);
            return;
        }
        self::assertSame(['state'=>'verified_marked', 'safe_to_retry'=>0, 'missing_evidence'=>null], $bridge);
        self::assertSame($before['run'], $after['run']);
        self::assertSame($before['attempt'], $after['attempt']);
        self::assertSame($before['follow_up'], $after['follow_up']);
        self::assertSame($scenario === 'sent' ? 'sent' : 'draft', $after['sync']['status']);
    }

    public function testRetryAfterLostBridgeAcknowledgementKeepsTheSameLocalCommit(): void
    {
        $calls = 0;
        $this->gateway->expects(self::exactly(2))->method('reconcile')->willReturnCallback(
            function (array $request, \Closure $commitLocal) use (&$calls): array {
                $preview = $this->readback($request);
                $commitLocal($preview);
                if (++$calls === 1) return ['ok'=>false, 'state'=>'rejected', 'error_code'=>'gmail_uncertain'];
                return ['state'=>'missing_external'] + $preview;
            });
        $this->runCommand(Command::FAILURE, 'gmail_uncertain', ['--yes'=>true]);
        $committed = $this->snapshot();
        self::assertSame('missing_external', $committed['attempt']['state']);
        $this->runCommand(Command::SUCCESS, 'missing_external', ['--yes'=>true]);
        self::assertSame($committed, $this->snapshot());
    }

    private function readback(array $request): array
    {
        self::assertFalse($this->db->isTransactionActive());
        self::assertSame('reconcile', $request['operation']);
        self::assertSame($this->attemptId, $request['attempt_id']);
        self::assertSame(self::ACCOUNT, $request['account']);
        self::assertSame(self::DRAFT, $request['confirm_missing']);
        self::assertSame(self::MESSAGE, $request['expected_message_id']);
        return ['ok'=>true, 'state'=>'preview', 'draft_id'=>self::DRAFT,
            'message_id'=>self::MESSAGE, 'readback'=>['checked_at'=>time(), 'draft_absent'=>true, 'message_absent'=>true,
                'sent_matches'=>0, 'sent_rfc822_message_id'=>hash('sha256', self::ACCOUNT."\0".$this->attemptId).'@drafts.invalid',
                'sent_recipient_subject_matches'=>0]]
            + $request;
    }

    private function runCommand(int $exit, string $status, array $options = []): array
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:stages:gmail-reconcile'));
        self::assertSame($exit, $tester->execute($options + ['--host'=>self::HOST, '--run-id'=>$this->runId,
            '--confirm-missing'=>self::DRAFT], ['interactive'=>false]), $tester->getDisplay());
        $result = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($status, $result['status']);
        return $result;
    }

    private function snapshot(): array
    {
        return [
            'run'=>$this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$this->runId]),
            'attempt'=>$this->db->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE attempt_id=?', [$this->attemptId]),
            'follow_up'=>$this->db->fetchAssociative('SELECT * FROM gmail_draft_follow_up WHERE attempt_id=?', [$this->attemptId]),
            'sync'=>$this->db->fetchAssociative('SELECT * FROM gmail_sync_receipt WHERE id=?', [$this->syncId]),
        ];
    }
}
