<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\StageGmailTextEditCommand;
use App\Entity\{Domain, Finding};
use App\Service\{DisclosureRecordService, DisclosureStageQueue, EmailPreparationService, GmailDraftGatewayInterface, GmailDraftService, GmailReceiptSync, RecipientDomainCheck, SettingsService};
use App\Tests\Support\RecipientDnsFixture;
use Doctrine\DBAL\{Connection, DriverManager};
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\{Request, Session\Session, Session\Storage\MockArraySessionStorage};
use Symfony\Component\Uid\Uuid;

final class StageGmailTextEditCommandTest extends DatabaseTestCase
{
    private const ACCOUNT = 'reports@example.invalid';
    private const HOST = 'cleanup.example.org';
    private const SENTENCE = 'Die Schwachstelle ist bestätigt.';
    private const BUNDLE_SENTENCE = 'Die Cross-Site-Scripting-Lücken sind bestätigt.';
    private const OLD = "First line\nKeep. ".self::SENTENCE."  Finish.\n".self::BUNDLE_SENTENCE."\n";
    private const NEW = "First line\nKeep.  Finish.\n\n";
    private Connection $db;
    private GmailDraftGatewayInterface&MockObject $gmail;
    private RecipientDnsFixture $dns;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        require_once dirname(__DIR__).'/migrations/Version20261124000000.php';
        $migration = new \DoctrineMigrations\Version20261124000000($this->db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) {
            $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }
        $container = self::getContainer();
        $this->dns = new RecipientDnsFixture();
        $container->set(RecipientDomainCheck::class, new RecipientDomainCheck($this->dns));
        $this->gmail = $this->createMock(GmailDraftGatewayInterface::class);
        $this->gmail->method('configured')->willReturn(true);
        foreach (['submit', 'delete', 'reconcile', 'track', 'sync'] as $method) {
            $this->gmail->expects(self::never())->method($method);
        }
        $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class),
            $this->gmail, self::ACCOUNT));
        $container->get(SettingsService::class)->save(['gmail.auto_mutations'=>'0']);
    }

    public function testAppliesOnlyExactSentencesAndBindsTheAttemptTrackingReceiptAndRun(): void
    {
        $old = $this->draft(self::OLD);
        $this->expectRead($old, self::OLD);
        $this->gmail->expects(self::once())->method('replace')->willReturnCallback(function (array $request) use ($old): array {
            self::assertSame('manual', $request['origin']);
            self::assertSame([$old['recipient'], $old['subject'], self::NEW], [$request['recipient'], $request['subject'], $request['body']]);
            self::assertSame($old['content_sha256'], $request['expected_content_sha256']);
            self::assertSame(['attempt_id'=>$old['attempt_id'], 'message_id'=>$old['message_id'],
                'raw_sha256'=>hash('sha256', 'raw fixture'), 'remove_exact'=>[self::SENTENCE, self::BUNDLE_SENTENCE]], $request['text_edit']);
            return self::replacementReply($old, self::NEW);
        });

        $tester = $this->runEdit(['--case'=>$old['finding_id'], '--yes'=>true, '--remove-exact'=>[self::SENTENCE, self::BUNDLE_SENTENCE]]);
        self::assertStringContainsString('new_draft_id=new-draft  new_message_id=new-message', $tester->getDisplay());
        $next = $this->attempt($old['attempt_id']);
        self::assertSame(['verified', 'new-draft', 'new-message', $old['fingerprint']],
            [$next['state'], $next['draft_id'], $next['message_id'], $next['fingerprint']]);
        self::assertSame('replaced_internal', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$old['attempt_id']]));
        self::assertSame(['new-draft', 'new-message', 'draft'], array_values($this->db->fetchAssociative(
            'SELECT draft_id,message_id,status FROM gmail_sync_receipt WHERE finding_id=?', [$old['finding_id']])));
        $run = DisclosureStageQueue::currentRun($this->db, $old['finding_id']);
        $audit = end($run['history']);
        self::assertSame('gmail_text_edit', $audit['operation']);
        self::assertSame($run['details']['gmailReceipt'], array_diff_key($audit['after'], ['bodySha256'=>true]));
        foreach (['before'=>[$old, self::OLD], 'after'=>[$next, self::NEW]] as $key => [$row, $body]) {
            self::assertSame([$row['draft_id'], $row['message_id'], $row['content_sha256'], hash('sha256', $body)],
                [$audit[$key]['draftId'], $audit[$key]['messageId'], $audit[$key]['contentSha256'], $audit[$key]['bodySha256']]);
        }
        self::assertFalse(self::getContainer()->get(SettingsService::class)->gmailAutoMutationsEnabled());

        $request = Request::create('/findings/'.$old['finding_id'].'/prepare-email');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $page = self::$kernel->handle($request);
        self::assertSame(200, $page->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent(), LIBXML_NONET);
        $config = json_decode($document->getElementById('email-preparation-config')->textContent, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['recipient'=>$old['recipient'], 'subject'=>$old['subject'], 'body'=>self::NEW],
            $config['initialState']['gmail']['receipt']['textEdit']);

        $request = Request::create('/findings/'.$old['finding_id'].'?tab=disclosure');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $page = self::$kernel->handle($request);
        self::assertSame(200, $page->getStatusCode());
        @$document->loadHTML($page->getContent(), LIBXML_NONET);
        $tracking = new \DOMXPath($document);
        self::assertSame('https://mail.google.com/mail/?authuser=reports%40example.invalid#drafts',
            $tracking->evaluate('string(//*[@id="gmail-tracking"]//a/@href)'));
        self::assertSame('new-draft', $tracking->evaluate('string(//*[@id="gmail-tracking"]//code)'));
    }

    #[TestWith(['Keep this line.', [], 'sentence_missing'])]
    #[TestWith([self::SENTENCE.' '.self::SENTENCE, [], 'sentence_repeated'])]
    #[TestWith([self::OLD, ['status'=>'SENT'], 'already_sent'])]
    #[TestWith([self::OLD, ['message_id'=>'other-message'], 'gmail_message_id_mismatch'])]
    #[TestWith([self::OLD, ['draft_id'=>'other-draft'], 'gmail_draft_id_mismatch'])]
    public function testSkipsIneligibleGmailDrafts(string $body, array $override, string $reason): void
    {
        $old = $this->draft($body);
        $this->expectRead($old, $body, $override);
        $this->gmail->expects(self::never())->method('replace');
        $tester = $this->runEdit(['--host'=>[self::HOST], '--yes'=>true]);
        self::assertStringContainsString($reason, $tester->getDisplay());
        self::assertSame($old, $this->attempt($old['attempt_id']));
    }

    #[TestWith(['host_sent', 'sent_evidence'])]
    #[TestWith(['tracking_sent', 'sent_evidence'])]
    #[TestWith(['running', 'run_or_replacement_active'])]
    #[TestWith(['pending', 'run_or_replacement_active'])]
    public function testLocalEvidencePreventsAnyGmailRead(string $scenario, string $reason): void
    {
        $old = $this->draft(self::OLD);
        match ($scenario) {
            'host_sent' => $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('a', 64), 'account'=>self::ACCOUNT,
                'hostname'=>self::HOST, 'status'=>'sent']),
            'tracking_sent' => $this->db->update('gmail_draft_follow_up', ['sent_message_id'=>'sent-message'], ['attempt_id'=>$old['attempt_id']]),
            'running' => $this->db->update('disclosure_stage_run', ['state'=>'running'], ['id'=>$old['attempt_id']]),
            'pending' => $this->db->update('disclosure_stage_run', ['details'=>'{"replaceRequest":{}}'], ['id'=>$old['attempt_id']]),
        };
        $this->gmail->expects(self::never())->method('readDraft');
        $this->gmail->expects(self::never())->method('replace');
        $tester = $this->runEdit(['--all'=>true, '--yes'=>true]);
        self::assertStringContainsString($reason, $tester->getDisplay());
        self::assertSame($old, $this->attempt($old['attempt_id']));
    }

    #[TestWith(['verification_failed', 'verification_failed', false])]
    #[TestWith(['rejected', 'draft_missing', false])]
    #[TestWith(['uncertain', 'gmail_changed_by_user', false])]
    #[TestWith(['uncertain', 'gmail_changed_by_user', true])]
    public function testReadbackFailureKeepsLocalBindingAndAuditUnchanged(string $state, string $reason, bool $recovering): void
    {
        $old = $this->draft(self::OLD);
        $this->expectRead($old, self::OLD, ['reused'=>$recovering]);
        $this->gmail->expects(self::once())->method('replace')->willReturnCallback(
            static fn (array $request): array => ['ok'=>false, 'state'=>$state, 'error_code'=>$reason, 'safe_to_retry'=>false]
                + self::replacementReply($old, $request['body']));
        $tester = $this->runEdit(['--host'=>[self::HOST], '--yes'=>true], Command::FAILURE);
        self::assertStringContainsString('skipped ('.$reason.')', $tester->getDisplay());
        self::assertStringContainsString('0 replaced.', $tester->getDisplay());
        self::assertSame($old, $this->attempt($old['attempt_id']));
        self::assertSame('[]', $this->db->fetchOne('SELECT history FROM disclosure_stage_run WHERE id=?', [$old['attempt_id']]));
        self::assertSame([$old['draft_id'], $old['message_id'], 'draft'], array_values($this->db->fetchAssociative(
            'SELECT draft_id,message_id,status FROM gmail_sync_receipt WHERE finding_id=?', [$old['finding_id']])));
        self::assertSame('draft', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$old['attempt_id']]));
    }

    public function testRerunBindsTextEditAfterTransientReadbackFailure(): void
    {
        $old = $this->draft(self::OLD);
        $reads = 0;
        $this->gmail->expects(self::exactly(2))->method('readDraft')->willReturnCallback(static function (array $request) use (&$reads): array {
            return self::reply($request, self::OLD) + ['reused'=>++$reads === 2];
        });
        $replacements = 0;
        $this->gmail->expects(self::exactly(2))->method('replace')->willReturnCallback(static function (array $request) use ($old, &$replacements): array {
            if (++$replacements === 1) return ['ok'=>false, 'state'=>'rejected', 'error_code'=>'gmail_http_503'];
            return self::replacementReply($old, $request['body']) + ['reused'=>true];
        });

        $args = ['--case'=>$old['finding_id'], '--yes'=>true];
        $first = $this->runEdit($args, Command::FAILURE);
        self::assertStringContainsString('skipped (gmail_http_503)', $first->getDisplay());
        self::assertSame($old, $this->attempt($old['attempt_id']));

        $this->dns->beforeLookup = static fn () => self::fail('Resuming the journaled text edit does not require a new MX check.');
        $this->runEdit($args);
        self::assertSame('new-draft', $this->attempt($old['attempt_id'])['draft_id']);
        $run = DisclosureStageQueue::currentRun($this->db, $old['finding_id']);
        self::assertSame(['gmail_text_edit'], array_column($run['history'], 'operation'));
    }

    public function testReconcileKeepsOriginalBindingUntilTextEditReplayCanRecordItsAudit(): void
    {
        $old = $this->draft(self::OLD);
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        $gateway->expects(self::once())->method('reconcile')->willReturn([
            'ok'=>false, 'state'=>'rejected', 'error_code'=>'gmail_text_edit_replay', 'text_edit_recovery'=>true,
        ] + array_intersect_key($old, array_flip(['attempt_id', 'account', 'content_sha256', 'draft_id', 'message_id'])));
        $service = new GmailDraftService($this->db, self::getContainer()->get(EmailPreparationService::class), $gateway, self::ACCOUNT);
        $receipt = $service->reconcile($this->entityManager->find(Finding::class, $old['finding_id']), $old['attempt_id']);
        self::assertSame('gmail_text_edit_replay', $receipt['code']);
        self::assertSame($old, $this->attempt($old['attempt_id']));

        $this->expectRead($old, self::OLD, ['reused'=>true]);
        $this->gmail->expects(self::once())->method('replace')->willReturnCallback(
            static fn (array $request): array => self::replacementReply($old, $request['body']) + ['reused'=>true]);
        $this->runEdit(['--case'=>$old['finding_id'], '--yes'=>true]);

        self::assertSame('new-draft', $this->attempt($old['attempt_id'])['draft_id']);
        $run = DisclosureStageQueue::currentRun($this->db, $old['finding_id']);
        self::assertSame(['gmail_text_edit'], array_column($run['history'], 'operation'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testKeepsOperatorEvaluationOnRediscoveredDraft(bool $duringReplacement): void
    {
        $old = $this->draft(self::OLD);
        $where = ['attempt_id'=>$old['attempt_id']];
        $evaluation = ['reason'=>'fixed','feedback'=>'Operator notes','resolved_at'=>100,'retest_requested_at'=>100];
        $this->expectRead($old, self::OLD);
        if (!$duringReplacement) $this->db->update('gmail_draft_follow_up', $evaluation, $where);
        $this->gmail->expects(self::once())->method('replace')->willReturnCallback(function (array $request) use ($old, $duringReplacement, $where, $evaluation): array {
            if ($duringReplacement) $this->db->update('gmail_draft_follow_up', $evaluation, $where);
            return self::replacementReply($old, $request['body']);
        });

        $this->runEdit(['--case'=>$old['finding_id'], '--yes'=>true]);

        $tracking = $this->db->fetchAssociative('SELECT * FROM gmail_draft_follow_up WHERE attempt_id=?', [$old['attempt_id']]);
        foreach ($evaluation as $field => $value) self::assertSame($value, $tracking[$field]);
        self::assertSame('draft', $tracking['status']);
        self::assertSame('new-draft', $this->attempt($old['attempt_id'])['draft_id']);
    }

    public function testReceiptSyncCannotRestoreTheOriginalDraftOfAnEvaluatedAttempt(): void
    {
        $old = $this->draft(self::OLD);
        $this->db->update('gmail_draft_follow_up', ['reason'=>'text_bad', 'feedback'=>'Operator notes', 'resolved_at'=>100],
            ['attempt_id'=>$old['attempt_id']]);
        $this->expectRead($old, self::OLD);
        $this->gmail->expects(self::once())->method('replace')->willReturnCallback(
            static fn (array $request): array => self::replacementReply($old, $request['body']));
        $this->runEdit(['--case'=>$old['finding_id'], '--yes'=>true]);

        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        $gateway->expects(self::once())->method('sync')->willReturn([
            'ok'=>true,'state'=>'synced','account'=>self::ACCOUNT,'checked'=>1,'messages_checked'=>0,'errors'=>0,'next_offset'=>null,
            'receipts'=>[['id'=>hash('sha256', 'lbb'."\0".$old['attempt_id']), 'status'=>'draft', 'recipient_domain'=>self::HOST]
                + array_intersect_key($old, array_flip(['case_key', 'attempt_id', 'draft_id', 'message_id']))],
        ]);
        $container = self::getContainer();
        $sync = new GmailReceiptSync($this->db, $gateway, $container->get(SettingsService::class),
            $container->get(DisclosureRecordService::class), self::ACCOUNT);
        self::assertSame('synced', $sync->once()['state']);
        self::assertSame('new-draft', $this->db->fetchOne('SELECT draft_id FROM gmail_sync_receipt WHERE finding_id=?', [$old['finding_id']]));
    }

    public function testDnsAndGmailCallsAllowAnotherSqliteWriter(): void
    {
        $old = $this->draft(self::OLD);
        $writer = DriverManager::getConnection(['driver'=>'pdo_sqlite','path'=>$this->db->getParams()['path']]);
        $writer->executeStatement('PRAGMA busy_timeout=1');
        $checkLock = function () use ($writer): void {
            self::assertFalse($this->db->isTransactionActive());
            $writer->executeStatement('BEGIN IMMEDIATE');
            $writer->executeStatement('ROLLBACK');
        };
        $this->dns->beforeLookup = $checkLock;
        $this->gmail->expects(self::once())->method('readDraft')->willReturnCallback(static function (array $request) use ($checkLock): array {
            $checkLock();
            return self::reply($request, self::OLD);
        });
        $this->gmail->expects(self::once())->method('replace')->willReturnCallback(static function (array $request) use ($old, $checkLock): array {
            $checkLock();
            return self::replacementReply($old, $request['body']);
        });

        $this->runEdit(['--case'=>$old['finding_id'], '--yes'=>true]);
        self::assertSame([[self::HOST, DNS_MX]], $this->dns->queries);
        self::assertSame('new-draft', $this->attempt($old['attempt_id'])['draft_id']);
    }

    #[TestWith(['attempt', 'gmail_attempt_changed'])]
    #[TestWith(['run', 'run_changed'])]
    public function testRechecksRevisionsAfterRemoteEditAndCanReplayTheReceipt(string $changed, string $reason): void
    {
        $old = $this->draft(self::OLD);
        $reads = 0;
        $this->gmail->expects(self::exactly(2))->method('readDraft')->willReturnCallback(static function (array $request) use (&$reads): array {
            return self::reply($request, self::OLD) + ['reused'=>++$reads === 2];
        });
        $replacements = 0;
        $this->gmail->expects(self::exactly(2))->method('replace')->willReturnCallback(function (array $request) use ($old, $changed, &$replacements): array {
            if (++$replacements === 1) {
                if ($changed === 'attempt') {
                    $this->db->update('gmail_draft_attempt', ['receipt_revision'=>(int)$old['receipt_revision'] + 1],
                        ['attempt_id'=>$old['attempt_id']]);
                } else {
                    $this->db->update('disclosure_stage_run', ['details'=>'{"gmailDispatch":1,"draftCheckAt":123}'],
                        ['id'=>$old['attempt_id']]);
                }
            }
            return self::replacementReply($old, $request['body']);
        });
        $args = ['--case'=>$old['finding_id'], '--yes'=>true];
        $first = $this->runEdit($args, Command::FAILURE);
        self::assertStringContainsString($reason, $first->getDisplay());
        self::assertSame($old['draft_id'], $this->attempt($old['attempt_id'])['draft_id']);
        self::assertSame('[]', $this->db->fetchOne('SELECT history FROM disclosure_stage_run WHERE id=?', [$old['attempt_id']]));

        $this->dns->beforeLookup = static fn () => self::fail('Replaying a verified replacement does not require a new MX check.');
        $this->runEdit($args);
        self::assertSame('new-draft', $this->attempt($old['attempt_id'])['draft_id']);
    }

    public function testSentEvidenceRecordedDuringPreviewBlocksApplication(): void
    {
        $old = $this->draft(self::OLD);
        $this->gmail->expects(self::once())->method('readDraft')->willReturnCallback(function (array $request) use ($old): array {
            $this->db->update('gmail_draft_follow_up', ['status'=>'sent'], ['attempt_id'=>$old['attempt_id']]);
            return self::reply($request, self::OLD);
        });
        $this->gmail->expects(self::never())->method('replace');
        $tester = $this->runEdit(['--host'=>[self::HOST], '--yes'=>true], Command::FAILURE);
        self::assertStringContainsString('sent_evidence', $tester->getDisplay());
        self::assertSame($old, $this->attempt($old['attempt_id']));
    }

    public function testDryRunReportsExactDiffAndWritesNothing(): void
    {
        $old = $this->draft(self::OLD);
        $this->expectRead($old, self::OLD);
        $this->gmail->expects(self::never())->method('replace');
        $before = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$old['attempt_id']]);
        $tester = $this->runEdit(['--host'=>[self::HOST]]);
        self::assertStringContainsString('Dry run', $tester->getDisplay());
        self::assertStringContainsString(sprintf('%s  attempt_id=%s  draft_id=%s  message_id=%s  found=yes', self::HOST,
            $old['attempt_id'], $old['draft_id'], $old['message_id']), $tester->getDisplay());
        self::assertStringContainsString("  @@ line 2 @@\n  - Keep. ".self::SENTENCE."  Finish.\n  + Keep.  Finish.\n", $tester->getDisplay());
        self::assertSame($old, $this->attempt($old['attempt_id']));
        self::assertSame($before, $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$old['attempt_id']]));
        self::assertSame('draft', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$old['attempt_id']]));
    }

    public function testDefaultLimitAndContinuationAndInvalidSelections(): void
    {
        $ids = [];
        for ($i = 0; $i < 32; ++$i) {
            $ids[] = $this->draft(self::OLD, "cleanup-$i.example.org")['attempt_id'];
        }
        sort($ids);
        $this->gmail->expects(self::exactly(31))->method('readDraft')->willReturnCallback(
            static fn (array $request): array => self::reply($request, self::OLD));
        $this->gmail->expects(self::never())->method('replace');
        $first = $this->runEdit(['--all'=>true]);
        self::assertStringContainsString('30 inspected', $first->getDisplay());
        self::assertStringContainsString('--after-attempt='.$ids[29], $first->getDisplay());
        $next = $this->runEdit(['--all'=>true, '--after-attempt'=>$ids[29], '--limit'=>'1']);
        self::assertStringContainsString($ids[30], $next->getDisplay());
        self::assertStringNotContainsString($ids[31], $next->getDisplay());
        $this->runEdit(['--all'=>true, '--limit'=>'51'], Command::INVALID);
        $this->runEdit(['--all'=>true, '--remove-exact'=>['An arbitrary sentence.']], Command::INVALID);
        $this->runEdit(['--all'=>true, '--host'=>[self::HOST]], Command::INVALID);
    }

    public function testExactReplacementKeepsOtherBytesAndBindsVerifiedReceipt(): void
    {
        $body = "Grüße \t\r\nOld sentence.  Keep.\r\nAnd this line.\n";
        $newBody = "Grüße \t\r\nNew sentence.  Keep.\r\nAnd this line.\n";
        $old = $this->draft($body);
        $this->expectRead($old, $body);
        $this->gmail->expects(self::once())->method('replace')->willReturnCallback(function (array $request) use ($old, $body, $newBody): array {
            self::assertTrue($request['in_place_only']);
            self::assertSame($old['message_id'], $request['expected_message_id']);
            self::assertSame($old['content_sha256'], $request['expected_content_sha256']);
            self::assertSame([$old['draft_id'], $old['recipient'], $old['subject'], $newBody],
                [$request['draft_id'], $request['recipient'], $request['subject'], $request['body']]);
            self::assertSame([['Old sentence.', 'New sentence.'], ['Absent.', 'Unused.']], $request['text_edit']['replace_exact']);
            return ['draft_id'=>$old['draft_id'], 'old_body_sha256'=>hash('sha256', $body)] + self::replacementReply($old, $newBody);
        });

        $this->runEdit(['--host'=>[self::HOST], '--yes'=>true, '--replace-exact'=>['Old sentence.=>New sentence.', 'Absent.=>Unused.']]);
        $next = $this->attempt($old['attempt_id']);
        self::assertSame([$old['draft_id'], 'new-message', 'verified', $old['recipient'], $old['subject'], $old['fingerprint']],
            [$next['draft_id'], $next['message_id'], $next['state'], $next['recipient'], $next['subject'], $next['fingerprint']]);
        self::assertSame(GmailDraftService::contentHash(self::ACCOUNT, $old['recipient'], $old['subject'], $newBody), $next['content_sha256']);
        self::assertSame([$old['draft_id'], 'new-message', 'draft'], array_values($this->db->fetchAssociative(
            'SELECT draft_id,message_id,status FROM gmail_sync_receipt WHERE finding_id=?', [$old['finding_id']])));
        $run = DisclosureStageQueue::currentRun($this->db, $old['finding_id']);
        $audit = end($run['history']);
        self::assertSame('gmail_text_edit', $audit['operation']);
        self::assertSame($run['details']['gmailReceipt'], array_diff_key($audit['after'], ['bodySha256'=>true]));
        self::assertSame([$old['content_sha256'], $next['content_sha256']], [$audit['before']['contentSha256'], $audit['after']['contentSha256']]);
        self::assertSame([hash('sha256', $body), hash('sha256', $newBody)], [$audit['before']['bodySha256'], $audit['after']['bodySha256']]);
    }

    public function testExactReplacementDryRunReadsPairedFilesWithoutTrimmingAndContinuesByAttempt(): void
    {
        $old = $this->draft("Keep\nOld line.\r\nEnd.\n");
        $next = $this->draft('Other host.', 'next.example.org');
        $paths = [];
        foreach (["Old line.\r\n", "New line.\n", 'End.', 'Done.'] as $index => $content) {
            $paths[] = $path = APP_TEST_ROOT.'/exact-text-'.$index;
            file_put_contents($path, $content);
        }
        $this->gmail->expects(self::exactly(2))->method('readDraft')->willReturnCallback(static function (array $request) use ($old): array {
            self::assertSame([["Old line.\r\n", "New line.\n"], ['End.', 'Done.']], $request['replace_exact']);
            return self::reply($request, $request['attempt_id'] === $old['attempt_id'] ? "Keep\nOld line.\r\nEnd.\n" : 'Other host.');
        });
        $this->gmail->expects(self::never())->method('replace');
        $options = ['--all'=>true, '--limit'=>'1', '--replace-from-file'=>[$paths[0], $paths[2]], '--replace-to-file'=>[$paths[1], $paths[3]]];
        $first = $this->runEdit($options);
        self::assertStringContainsString('Dry run', $first->getDisplay());
        self::assertStringContainsString(self::HOST, $first->getDisplay());
        self::assertStringContainsString('found=yes  would replace', $first->getDisplay());
        self::assertStringContainsString('--after-attempt='.$old['attempt_id'], $first->getDisplay());
        $second = $this->runEdit($options + ['--after-attempt'=>$old['attempt_id']]);
        self::assertStringContainsString($next['attempt_id'], $second->getDisplay());
        self::assertStringContainsString('found=no  skipped (sentence_missing)', $second->getDisplay());
        self::assertSame($old, $this->attempt($old['attempt_id']));
    }

    public function testExactReplacementRecoversJournalWithTheSameFileSelection(): void
    {
        $body = "Keep\nOld line.\r\nEnd.\n";
        $newBody = "Keep\nNew line.\nEnd.\n";
        $old = $this->draft($body);
        file_put_contents($from = APP_TEST_ROOT.'/recover-from.txt', "Old line.\r\n");
        file_put_contents($to = APP_TEST_ROOT.'/recover-to.txt', "New line.\n");
        $pairs = [["Old line.\r\n", "New line.\n"]];
        $newBodyHash = hash('sha256', $newBody);
        $this->gmail->expects(self::exactly(2))->method('readDraft')->willReturnCallback(
            static function (array $request) use ($old, $body, $pairs, $newBodyHash): array {
                self::assertSame($old['attempt_id'], $request['attempt_id']);
                self::assertSame($old['message_id'], $request['message_id']);
                self::assertSame($pairs, $request['replace_exact']);
                return self::reply($request, $body) + ['reused'=>true, 'target_body_sha256'=>$newBodyHash];
            });
        $dispatches = 0;
        $this->gmail->expects(self::once())->method('replace')->willReturnCallback(
            static function (array $request) use ($old, $body, $newBody, $pairs, &$dispatches): array {
                ++$dispatches;
                self::assertTrue($request['in_place_only']);
                self::assertSame('manual', $request['origin']);
                self::assertSame([$old['draft_id'], $old['message_id'], $old['content_sha256'], $newBody],
                    [$request['draft_id'], $request['expected_message_id'], $request['expected_content_sha256'], $request['body']]);
                self::assertSame(['attempt_id'=>$old['attempt_id'], 'message_id'=>$old['message_id'],
                    'raw_sha256'=>hash('sha256', 'raw fixture'), 'replace_exact'=>$pairs], $request['text_edit']);
                return ['draft_id'=>$old['draft_id'], 'old_body_sha256'=>hash('sha256', $body)] + self::replacementReply($old, $newBody);
            });

        $options = ['--case'=>$old['finding_id'], '--replace-from-file'=>[$from], '--replace-to-file'=>[$to]];
        $dryRun = $this->runEdit($options);
        self::assertStringContainsString('found=yes  recovering', $dryRun->getDisplay());
        self::assertSame(0, $dispatches);
        self::assertSame($old, $this->attempt($old['attempt_id']));
        self::assertSame([], $this->dns->queries);

        $apply = $this->runEdit($options + ['--yes'=>true]);
        self::assertStringContainsString('recovered in place  new_message_id=new-message', $apply->getDisplay());
        $next = $this->attempt($old['attempt_id']);
        self::assertSame([$old['draft_id'], 'new-message'], [$next['draft_id'], $next['message_id']]);
        self::assertSame(GmailDraftService::contentHash(self::ACCOUNT, $old['recipient'], $old['subject'], $newBody), $next['content_sha256']);
        self::assertSame([$old['draft_id'], 'new-message', 'draft'], array_values($this->db->fetchAssociative(
            'SELECT draft_id,message_id,status FROM gmail_sync_receipt WHERE finding_id=?', [$old['finding_id']])));
        $run = DisclosureStageQueue::currentRun($this->db, $old['finding_id']);
        $audit = end($run['history']);
        self::assertSame('gmail_text_edit', $audit['operation']);
        self::assertSame([hash('sha256', $body), $newBodyHash], [$audit['before']['bodySha256'], $audit['after']['bodySha256']]);
        self::assertSame([], $this->dns->queries);
    }

    public function testExactReplacementDoesNotDispatchRecoveryForADifferentTargetHash(): void
    {
        $old = $this->draft('Old.');
        $this->expectRead($old, 'Old.', ['reused'=>true, 'target_body_sha256'=>hash('sha256', 'Another target.')]);
        $this->gmail->expects(self::never())->method('replace');
        $tester = $this->runEdit(['--case'=>$old['finding_id'], '--yes'=>true, '--replace-exact'=>['Old.=>New.']]);
        self::assertStringContainsString('skipped (replacement_pending)', $tester->getDisplay());
        self::assertSame($old, $this->attempt($old['attempt_id']));
    }

    #[TestWith(['x abba.', ['aba=>new'], [], 'sentence_missing'])]
    #[TestWith(['ababa', ['aba=>new'], [], 'sentence_repeated'])]
    #[TestWith(['One two.', ['One=>New', 'One two=>Replacement'], [], 'sentences_overlap'])]
    #[TestWith(['Old.', ['Old.=>New.'], ['status'=>'SENT'], 'already_sent'])]
    public function testExactReplacementSkipsIneligibleDrafts(string $body, array $pairs, array $override, string $reason): void
    {
        $old = $this->draft($body);
        $this->expectRead($old, $body, $override);
        $this->gmail->expects(self::never())->method('replace');
        $tester = $this->runEdit(['--all'=>true, '--yes'=>true, '--replace-exact'=>$pairs]);
        self::assertStringContainsString($reason, $tester->getDisplay());
        self::assertSame($old, $this->attempt($old['attempt_id']));
    }

    public function testExactReplacementContinuesAfterUnsupportedUpdateAndIgnoresUnverifiedAttempts(): void
    {
        $first = $this->draft('Old.');
        $second = $this->draft('Old.', 'second.example.org');
        $unverified = $this->draft('Old.', 'unverified.example.org');
        $this->db->update('gmail_draft_attempt', ['state'=>'pending'], ['attempt_id'=>$unverified['attempt_id']]);
        $this->gmail->expects(self::exactly(2))->method('readDraft')->willReturnCallback(
            static fn (array $request): array => self::reply($request, 'Old.'));
        $this->gmail->expects(self::exactly(2))->method('replace')->willReturnCallback(static function (array $request) use ($first, $second): array {
            if ($request['draft_id'] === $first['draft_id']) return ['ok'=>false, 'state'=>'rejected', 'error_code'=>'update_unsupported'];
            self::assertSame($second['draft_id'], $request['draft_id']);
            return ['draft_id'=>$second['draft_id'], 'old_body_sha256'=>hash('sha256', 'Old.')] + self::replacementReply($second, 'New.');
        });

        $tester = $this->runEdit(['--all'=>true, '--yes'=>true, '--replace-exact'=>['Old.=>New.']], Command::FAILURE);
        self::assertStringContainsString('skipped (update_unsupported)', $tester->getDisplay());
        self::assertStringContainsString('2 inspected, 2 eligible edits, 1 replaced.', $tester->getDisplay());
        self::assertSame($first, $this->attempt($first['attempt_id']));
        self::assertSame('new-message', $this->attempt($second['attempt_id'])['message_id']);
    }

    #[TestWith(['draft_id'])]
    #[TestWith(['body_sha256'])]
    public function testExactReplacementRejectsReceiptForDifferentDraftOrBody(string $key): void
    {
        $old = $this->draft('Old.');
        $this->expectRead($old, 'Old.');
        $receipt = ['draft_id'=>$old['draft_id'], 'old_body_sha256'=>hash('sha256', 'Old.')] + self::replacementReply($old, 'New.');
        $receipt[$key] = $key === 'draft_id' ? 'copy-id' : hash('sha256', 'Wrong body.');
        $this->gmail->expects(self::once())->method('replace')->willReturn($receipt);

        $tester = $this->runEdit(['--all'=>true, '--yes'=>true, '--replace-exact'=>['Old.=>New.']], Command::FAILURE);
        self::assertStringContainsString('gmail_invalid_receipt', $tester->getDisplay());
        self::assertSame($old, $this->attempt($old['attempt_id']));
        self::assertSame('[]', $this->db->fetchOne('SELECT history FROM disclosure_stage_run WHERE id=?', [$old['attempt_id']]));
    }

    public function testExactReplacementRejectsInvalidPairsBeforeAccessingDrafts(): void
    {
        $this->draft('Old.');
        $this->gmail->expects(self::never())->method('readDraft');
        $this->gmail->expects(self::never())->method('replace');
        foreach ([['--replace-exact'=>['Missing delimiter']], ['--replace-exact'=>['=>Empty source']],
            ['--replace-exact'=>['Old.=>New.', 'Old.=>Another.']], ['--replace-to-file'=>['unpaired.txt']],
            ['--replace-exact'=>['Old.=>New.'], '--remove-exact'=>[self::SENTENCE]]] as $options) {
            $this->runEdit($options + ['--all'=>true], Command::INVALID);
        }
    }

    private function runEdit(array $options, int $expected = Command::SUCCESS): CommandTester
    {
        $tester = new CommandTester(new StageGmailTextEditCommand(self::getContainer()->get(DisclosureStageQueue::class)));
        if (!isset($options['--replace-exact']) && !isset($options['--replace-from-file']) && !isset($options['--replace-to-file'])) {
            $options += ['--remove-exact'=>[self::SENTENCE]];
        }
        $result = $tester->execute($options, ['interactive'=>false]);
        self::assertSame($expected, $result, $tester->getDisplay());
        return $tester;
    }

    private function expectRead(array $row, string $body, array $override = []): void
    {
        $this->gmail->expects(self::once())->method('readDraft')->willReturnCallback(function (array $request) use ($row, $body, $override): array {
            self::assertSame($row['message_id'], $request['message_id']);
            self::assertSame($row['draft_id'], $request['draft_id']);
            return array_replace(self::reply($request, $body), $override);
        });
    }

    private static function reply(array $request, string $body): array
    {
        return ['ok'=>true, 'state'=>'verified', 'status'=>'DRAFT', 'body'=>$body, 'raw_sha256'=>hash('sha256', 'raw fixture')] + $request;
    }

    private static function replacementReply(array $row, string $body): array
    {
        return ['ok'=>true,'state'=>'verified','account'=>self::ACCOUNT,'attempt_id'=>$row['attempt_id'],
            'draft_id'=>'new-draft','message_id'=>'new-message',
            'content_sha256'=>GmailDraftService::contentHash(self::ACCOUNT, $row['recipient'], $row['subject'], $body),
            'old_body_sha256'=>hash('sha256', self::OLD),'body_sha256'=>hash('sha256', $body)];
    }

    private function draft(string $body, string $host = self::HOST): array
    {
        $domain = (new Domain())->setHostname($host);
        $finding = (new Finding())->setDomain($domain)->setUrl('https://'.$host)->setTitle('Fixture')->setType('unclassified');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();
        $case = $finding->getId();
        $id = Uuid::v7()->toRfc4122();
        $recipient = 'security@'.$host;
        $subject = 'Sicherheitsmeldung – Fixture';
        $row = ['attempt_id'=>$id, 'case_key'=>hash('sha256', $case), 'finding_id'=>$case, 'account'=>self::ACCOUNT,
            'fingerprint'=>hash('sha256', $host), 'language'=>'en', 'content_sha256'=>GmailDraftService::contentHash(self::ACCOUNT, $recipient, $subject, $body),
            'recipient'=>$recipient, 'subject'=>$subject, 'state'=>'verified', 'draft_id'=>'draft-'.$id, 'message_id'=>'message-'.$id,
            'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM)];
        $this->db->insert('gmail_draft_attempt', $row);
        $this->db->insert('disclosure_stage_run', ['id'=>$id, 'finding_id'=>$case, 'basis'=>hash('sha256', $case),
            'stage'=>5, 'target'=>5, 'state'=>'done', 'history'=>'[]', 'details'=>'{"gmailDispatch":1}', 'updated_at'=>1]);
        $this->db->insert('gmail_draft_follow_up', ['attempt_id'=>$id, 'finding_id'=>$case, 'status'=>'draft']);
        $this->db->insert('gmail_sync_receipt', ['id'=>hash('sha256', self::ACCOUNT."\0".hash('sha256', 'lbb'."\0".$id)),
            'account'=>self::ACCOUNT, 'finding_id'=>$case, 'hostname'=>$host, 'draft_id'=>$row['draft_id'], 'message_id'=>$row['message_id'], 'status'=>'draft']);
        return $this->attempt($id);
    }

    private function attempt(string $id): array
    {
        return $this->db->fetchAssociative('SELECT * FROM gmail_draft_attempt WHERE attempt_id=?', [$id]);
    }
}
