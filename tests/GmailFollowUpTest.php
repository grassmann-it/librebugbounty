<?php

declare(strict_types=1);

namespace App\Tests;

use App\Dto\RetestResultData;
use App\Command\GmailResyncCommand;
use App\Command\ReportRoundWorkCommand;
use App\Entity\Domain;
use App\Entity\Finding;
use App\Pipeline\Legacy\LegacySource;
use App\Service\BrowserRetestClientInterface;
use App\Service\CodeGeneration;
use App\Service\ContactResearchQueue;
use App\Service\ContactRouteService;
use App\Service\ContactWorkflowRules;
use App\Service\DisclosureRecordService;
use App\Service\DisclosureStageGuard;
use App\Service\FindingFormException;
use App\Service\GmailDraftGatewayInterface;
use App\Service\GmailDraftTracking;
use App\Service\GmailFollowUpService;
use App\Service\GmailReceiptSync;
use App\Service\MigrationStatus;
use App\Service\RecheckService;
use App\Service\ReportRoundWorker;
use App\Service\SettingsForm;
use App\Service\SettingsService;
use App\Service\UiTranslator;
use App\Service\WorkerFailure;
use App\Service\WorkerHeartbeatService;
use App\Service\WorkerRuntime;
use App\Value\RetestResult;
use App\Value\RegistrableDomain;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

final class GmailFollowUpTest extends DatabaseTestCase
{
    private const ACCOUNT = 'writer@example.invalid';
    private const CONTACT = 'security@example.invalid';
    private Connection $db;
    private SettingsService $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->settings = self::getContainer()->get(SettingsService::class);
    }

    public function testMigrationMatchesOrm(): void
    {
        $this->db->executeStatement('DROP TABLE gmail_draft_follow_up');
        $this->db->executeStatement('DROP TABLE gmail_sync_receipt');
        $this->migrate('20261126173400');
        $this->migrate('20261127003000');
        $tool = new SchemaTool($this->entityManager);
        self::assertSame([], $tool->getUpdateSchemaSql($this->entityManager->getMetadataFactory()->getAllMetadata()));
    }

    public function testIntervalAndReminderSettings(): void
    {
        self::assertSame(30, $this->settings->gmailTrackingIntervalMinutes());
        self::assertSame(1, $this->settings->gmailDeletedReminderDays());
        self::assertSame(14, $this->settings->gmailFollowUpDays());
        self::assertFalse($this->settings->gmailSentSyncEnabled());
        self::assertSame(200, $this->settings->gmailSyncMaxMessages());
        self::assertSame([], $this->settings->gmailWorkerIds());
        $form = new SettingsForm($this->settings);
        $field = ['gmail_track_interval_minutes' => $form->fields()['gmail_track_interval_minutes']];
        foreach (['4', '5', '1440', '1441', '5.5'] as $value) {
            [, $values, $errors] = $form->validate($field, ['gmail_track_interval_minutes' => $value], new UiTranslator('en'));
            if (in_array($value, ['5', '1440'], true)) {
                self::assertSame([], $errors);
                $this->settings->save($values);
                self::assertSame((int) $value, $this->settings->gmailTrackingIntervalMinutes());
            } else {
                self::assertNotEmpty($errors);
            }
        }
        $field = array_intersect_key($form->fields(), array_flip(['gmail_sync_max_messages', 'gmail_worker_ids']));
        [, $values, $errors] = $form->validate($field, ['gmail_sync_max_messages'=>'2000', 'gmail_worker_ids'=>'alpha, beta, alpha'], new UiTranslator('en'));
        self::assertSame([], $errors);
        $this->settings->save($values);
        self::assertSame(2000, $this->settings->gmailSyncMaxMessages());
        self::assertSame(['alpha', 'beta'], $this->settings->gmailWorkerIds());
        [, , $errors] = $form->validate($field, ['gmail_sync_max_messages'=>'19', 'gmail_worker_ids'=>'alpha,'], new UiTranslator('en'));
        self::assertSame(['gmail_sync_max_messages', 'gmail_worker_ids'], array_keys($errors));
        [, $values, $errors] = $form->validate($field, ['gmail_worker_ids'=>''], new UiTranslator('en'));
        self::assertSame([], $errors);
        $this->settings->save($values);
        self::assertSame([], $this->settings->gmailWorkerIds());
    }

    public function testBundledGmailReportRecordsContactAndHistoryForEveryCoveredCase(): void
    {
        $this->migrate('20261124000000');
        $now = time();
        $lead = $this->finding('lead');
        $member = $this->finding('member');
        $receipt = $this->receipt($lead, $now);
        $this->db->insert('disclosure_stage_run', [
            'id'=>$receipt['attempt_id'], 'finding_id'=>$lead->getId(), 'basis'=>str_repeat('a', 64),
            'stage'=>5, 'target'=>5, 'state'=>'done', 'history'=>'[]', 'updated_at'=>$now,
            'details'=>json_encode(['reviewHash'=>'fixture', 'operator'=>'fixture-operator',
                'members'=>[$member->getId()=>str_repeat('b', 64)]], JSON_THROW_ON_ERROR),
        ]);
        $tracking = $this->tracker(1, static fn (array $request): array => [
            'ok'=>true, 'state'=>'sent', 'draft_id'=>$receipt['draft_id'], 'message_id'=>'sent_fixture',
            'thread_id'=>'thread_fixture', 'sent_match'=>'lbb_marker', 'sent_at'=>$now-10, 'bridge_version'=>'1.1.0',
        ] + $request);
        self::assertSame('sent', $tracking->once($now)['state']);
        foreach ([$lead, $member] as $finding) {
            $row = $this->db->fetchAssociative('SELECT contacted_at,notified_owner_at,status FROM finding WHERE id=?', [$finding->getId()]);
            self::assertSame(['contacted_at'=>date('Y-m-d H:i:s', $now-10), 'notified_owner_at'=>date('Y-m-d H:i:s', $now-10),
                'status'=>'verified'], $row);
            self::assertSame('reported', $this->db->fetchOne('SELECT activity FROM disclosure_activity WHERE finding_id=?', [$finding->getId()]));
        }
        self::assertTrue(DisclosureStageGuard::alreadyContacted([], 'sibling.example.invalid', DisclosureStageGuard::contactedScopes($this->db)));
        self::assertTrue(DisclosureStageGuard::alreadyContacted(['operatorRef'=>'fixture-operator'], 'another.invalid',
            DisclosureStageGuard::contactedScopes($this->db)));
        self::assertSame([
            'finding_id'=>$lead->getId(), 'hostname'=>'lead.example.invalid', 'recipient_domain'=>'example.invalid',
            'message_id'=>'sent_fixture', 'status'=>'sent',
        ], $this->db->fetchAssociative('SELECT finding_id,hostname,recipient_domain,message_id,status FROM gmail_sync_receipt'));
    }

    public function testHistoricReceiptImportIsIdempotentAndOptionalSentSyncUsesOnlyTheScopedBridge(): void
    {
        $now = time();
        $finding = $this->finding('historical');
        $another = $this->finding('unrelated');
        $this->db->update('finding', ['private_notes'=>LegacySource::MARKER.'case=fixture_case version=1 ]'], ['id'=>$finding->getId()]);
        $receipt = [
            'id'=>str_repeat('a', 64), 'draft_id'=>'historic_draft', 'message_id'=>'historic_message',
            'legacy_case'=>'fixture_case', 'legacy_version'=>1, 'recipient_domain'=>'recipient.invalid',
            'marker'=>'fixture@drafts.invalid', 'status'=>'draft',
        ];
        $sent = array_replace($receipt, ['status'=>'sent', 'message_id'=>'historic_sent', 'sent_at'=>$now-600, 'body'=>'DO NOT STORE']);
        $other = array_replace($sent, [
            'id'=>str_repeat('b', 64), 'legacy_case'=>null, 'hostname'=>'unmatched.other.invalid', 'message_id'=>'another_sent',
        ]);
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        $gateway->expects(self::never())->method('track');
        $gateway->expects(self::never())->method('submit');
        $gateway->expects(self::never())->method('reconcile');
        $iteration = 0;
        $gateway->expects(self::exactly(4))->method('sync')->willReturnCallback(function (array $input) use (&$iteration, $receipt, $sent, $other): array {
            self::assertFalse($this->db->isTransactionActive());
            self::assertSame(['version'=>1, 'operation'=>'sync', 'account'=>self::ACCOUNT, 'offset'=>0, 'scan_sent'=>$iteration > 0,
                'limit'=>12, 'message_budget'=>200, 'fresh_run'=>true], $input);
            $receipts = match ($iteration++) {
                0 => [$receipt],
                1, 2 => [$sent, $other],
                default => [$receipt],
            };
            return ['ok'=>true, 'state'=>'synced', 'bridge_version'=>'1.1.0', 'account'=>self::ACCOUNT,
                'receipts'=>$receipts, 'checked'=>count($receipts), 'messages_checked'=>0, 'errors'=>0, 'next_offset'=>null];
        });
        $sync = new GmailReceiptSync($this->db, $gateway, $this->settings, self::getContainer()->get(DisclosureRecordService::class), self::ACCOUNT);
        self::assertSame('synced', $sync->once($now)['state']);
        self::assertSame('draft', $this->db->fetchOne('SELECT status FROM gmail_sync_receipt'));
        self::assertNull($this->db->fetchOne('SELECT contacted_at FROM finding WHERE id=?', [$finding->getId()]));
        self::assertNull($sync->once($now + 1799));
        $this->settings->save(['gmail.sent_sync'=>'1']);
        self::assertSame('synced', $sync->once($now + 1800)['state']);
        self::assertSame(['checked'=>2, 'sent'=>2, 'deleted'=>0, 'errors'=>0], $sync->status()['receipts']['counts']);
        self::assertSame('synced', $sync->once($now + 3600)['state']);
        self::assertSame(['checked'=>2, 'sent'=>0, 'deleted'=>0, 'errors'=>0], $sync->status()['receipts']['counts']);
        self::assertSame('synced', $sync->once($now + 5400)['state']);
        self::assertSame(2, (int)$this->db->fetchOne("SELECT COUNT(*) FROM gmail_sync_receipt WHERE status='sent'"));
        self::assertSame('recipient.invalid', $this->db->fetchOne('SELECT recipient FROM disclosure_activity WHERE finding_id=?', [$finding->getId()]));
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_activity'));
        self::assertNull($this->db->fetchOne('SELECT contacted_at FROM finding WHERE id=?', [$another->getId()]));
        self::assertTrue(DisclosureStageGuard::alreadyContacted([], 'other.invalid', DisclosureStageGuard::contactedScopes($this->db)));
    }

    public function testReceiptSyncPausesAtTheRunLimitAndRetainsItsOffsetThroughRateLimits(): void
    {
        $now = time();
        $this->settings->save(['gmail.sent_sync'=>'1', 'gmail.sync_max_messages'=>'20']);
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        $requests = [];
        $gateway->expects(self::exactly(4))->method('sync')->willReturnCallback(static function (array $request) use (&$requests): array {
            $requests[] = [$request['offset'], $request['limit'], $request['message_budget'], $request['fresh_run']];
            if (count($requests) === 3) return ['ok'=>false, 'state'=>'busy', 'error_code'=>'gmail_rate_limited',
                'retry_after'=>45, 'messages_checked'=>3];
            $receipts = [];
            for ($n = 0; $n < $request['limit']; ++$n) {
                $number = 1 + $request['offset'] + $n;
                $receipts[] = ['id'=>sprintf('%064x', $number), 'draft_id'=>'draft-'.$number, 'status'=>'draft', 'hostname'=>'fixture.invalid'];
            }
            return ['ok'=>true, 'state'=>'synced', 'account'=>self::ACCOUNT, 'receipts'=>$receipts, 'checked'=>count($receipts),
                'messages_checked'=>count($receipts), 'errors'=>0,
                'next_offset'=>count($requests) === 4 ? null : $request['offset'] + $request['limit']];
        });
        $sync = new GmailReceiptSync($this->db, $gateway, $this->settings, self::getContainer()->get(DisclosureRecordService::class), self::ACCOUNT);
        self::assertSame('synced', $sync->once($now)['state']);
        self::assertSame('synced', $sync->once($now)['state']);
        self::assertSame(20, $sync->status()['receipts']['counts']['checked']);
        self::assertNull($sync->once($now + 1799));
        self::assertSame('busy', $sync->once($now + 1800)['state']);
        self::assertSame(20, $sync->status()['receipts']['offset']);
        self::assertSame(0, $sync->status()['receipts']['counts']['errors']);
        self::assertNull($sync->once($now + 1844));
        self::assertSame('synced', $sync->once($now + 1845)['state']);
        self::assertSame([[0,12,20,true], [12,8,8,false], [20,12,20,true], [20,12,17,false]], $requests);
    }

    public function testTrackingRetriesTheSameDraftAfterTheRateLimitWithoutChangingItsStatus(): void
    {
        $this->migrate('20261124000000');
        $now = time();
        $finding = $this->finding('rate-limited');
        $receipt = $this->receipt($finding, $now);
        $calls = 0;
        $tracking = $this->tracker(2, static function (array $request) use (&$calls, $receipt): array {
            self::assertSame($receipt['attempt_id'], $request['attempt_id']);
            return ++$calls === 1
                ? ['ok'=>false, 'state'=>'busy', 'error_code'=>'gmail_rate_limited', 'retry_after'=>30]
                : ['ok'=>true, 'state'=>'exists', 'draft_id'=>$receipt['draft_id']] + $request;
        });
        self::assertSame('busy', $tracking->once($now)['state']);
        self::assertSame(['status'=>'draft', 'checked_at'=>null], $this->db->fetchAssociative(
            'SELECT status,checked_at FROM gmail_draft_follow_up WHERE attempt_id=?', [$receipt['attempt_id']]));
        self::assertNull($tracking->once($now + 29));
        self::assertSame('draft', $tracking->once($now + 30)['state']);
    }

    public function testRegistrableDomainHonorsPublicAndPrivateSuffixes(): void
    {
        self::assertSame('example.org', RegistrableDomain::forHost('ALT.EXAMPLE.ORG.'));
        self::assertSame('owner.co.uk', RegistrableDomain::forHost('service.owner.co.uk'));
        self::assertSame('tenant.github.io', RegistrableDomain::forHost('site.tenant.github.io'));
        self::assertSame('www.ck', RegistrableDomain::forHost('sub.www.ck'));
        self::assertNull(RegistrableDomain::forHost('co.uk'));
        self::assertNull(RegistrableDomain::forHost('127.0.0.1'));
    }

    public function testOnlyKnownVerifiedAttemptsArePolledAndRepeatedMissingRemainsUnsettled(): void
    {
        $this->migrate('20261124000000');
        $this->settings->save(['gmail.track_interval_minutes' => '5', 'gmail.deleted_reminder_days' => '3']);
        $now = time();
        $finding = $this->finding('owned');
        $receipt = $this->receipt($finding, $now);
        $this->receipt($this->finding('foreign'), $now, ['account' => 'foreign@example.invalid']);
        $this->receipt($this->finding('uncertain'), $now, ['state' => 'uncertain']);
        $states = ['exists', 'missing', 'unavailable', 'missing', 'deleted', 'sent'];
        $tracking = $this->tracker(count($states), function (array $request) use (&$states, $receipt, $now): array {
            self::assertFalse($this->db->isTransactionActive());
            self::assertSame([
                'version' => 1, 'operation' => 'track', 'attempt_id' => $receipt['attempt_id'],
                'case_key' => $receipt['case_key'], 'account' => self::ACCOUNT, 'content_sha256' => $receipt['content_sha256'],
            ], $request);
            $state = array_shift($states);
            return ['state' => $state, 'ok' => $state !== 'unavailable', 'draft_id' => $receipt['draft_id'],
                'message_id' => 'sent1', 'thread_id' => 'thread1', 'sent_match' => 'lbb_marker', 'sent_at' => $now - 5, 'reply_checked' => true, 'answered_at' => null] + $request;
        });

        self::assertSame('draft', $tracking->once($now)['state']);
        self::assertNull($tracking->once($now + 299));
        self::assertSame('missing', $tracking->once($now + 300)['state']);
        self::assertSame([], $this->followUps()->queue()['rows']);
        self::assertSame('unavailable', $tracking->once($now + 600)['state']);
        self::assertSame('missing', $this->followUps()->forFinding($finding->getId())[0]['status']);
        self::assertSame('missing', $tracking->once($now + 900)['state']);
        self::assertSame('missing', $tracking->once($now + 1200)['state']);
        self::assertSame([], $this->followUps()->queue()['rows']);
        self::assertFalse($this->db->fetchOne('SELECT notified_owner_at FROM finding WHERE id=? AND notified_owner_at IS NOT NULL', [$finding->getId()]));
        self::assertSame('sent', $tracking->once($now + 1500)['state']);
        self::assertSame([], $this->followUps()->queue()['rows']);
        self::assertSame('sent', $this->followUps()->forFinding($finding->getId())[0]['status']);
    }

    public function testGmailResyncBypassesPollingIntervalAndRecordsRecipientSubjectEvidence(): void
    {
        $this->migrate('20261124000000');
        $now = time();
        $finding = $this->finding('resync');
        $receipt = $this->receipt($finding, $now);
        GmailDraftTracking::register($this->db, $receipt);
        $this->db->update('gmail_draft_follow_up', ['status'=>'unresolved','checked_at'=>$now - 1], ['attempt_id'=>$receipt['attempt_id']]);
        $another = $this->receipt($this->finding('still-missing'), $now);
        GmailDraftTracking::register($this->db, $another);
        $this->db->update('gmail_draft_follow_up', ['status'=>'missing','checked_at'=>$now - 1], ['attempt_id'=>$another['attempt_id']]);
        $tracking = $this->tracker(1, function (array $request) use ($receipt, $now): array {
            self::assertSame($receipt['attempt_id'], $request['attempt_id']);
            self::assertFalse($this->db->isTransactionActive());
            return ['ok'=>true,'state'=>'sent','draft_id'=>$receipt['draft_id'],'sent_at'=>$now - 5,
                'message_id'=>'found-sent','thread_id'=>'found-thread','sent_match'=>'recipient_subject','reply_checked'=>false] + $request;
        });
        self::assertFalse($tracking->pending());
        $command = new CommandTester(new GmailResyncCommand($tracking));
        self::assertSame(0, $command->execute(['--status'=>'unresolved','--dry-run'=>true]));
        self::assertStringContainsString('would check unresolved', $command->getDisplay());
        self::assertSame($now - 1, (int)$this->db->fetchOne('SELECT checked_at FROM gmail_draft_follow_up WHERE attempt_id=?', [$receipt['attempt_id']]));
        self::assertSame(0, $command->execute(['--status'=>'unresolved']));
        self::assertStringContainsString('resync.example.invalid  '.$receipt['attempt_id'].'  sent', $command->getDisplay());
        self::assertStringNotContainsString('still-missing', $command->getDisplay());
        $entry = $this->followUps()->forFinding($finding->getId())[0];
        self::assertSame('sent', $entry['status']);
        self::assertSame('recipient_subject', $entry['sent_match']);
        self::assertSame($now - 5, (int)$entry['sent_at']);
        self::assertSame($now - 5 + 86400 * $this->settings->gmailFollowUpDays(), (int)$entry['due_at']);
        self::assertNotFalse($this->db->fetchOne('SELECT contacted_at FROM finding WHERE id=? AND contacted_at IS NOT NULL', [$finding->getId()]));
        self::assertSame('missing', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$another['attempt_id']]));
        self::assertSame(0, $command->execute(['--status'=>'unresolved']));
        self::assertStringContainsString('No matching Gmail attempts.', $command->getDisplay());
    }

    public function testSentProofIsIdempotentPreservesManualContactAndRemindsOnlyWithoutAReply(): void
    {
        $this->migrate('20261124000000');
        $this->settings->save(['gmail.follow_up_days' => '2']);
        $now = time();
        $finding = $this->finding('sent');
        $existing = date('Y-m-d H:i:s', $now - 10 * 86400);
        $this->db->update('finding', ['contacted_at' => $existing], ['id' => $finding->getId()]);
        $receipt = $this->receipt($finding, $now);
        $checks = [null, false, false, true];
        $tracking = $this->tracker(4, function (array $request) use ($receipt, $now, &$checks): array {
            $reply = array_shift($checks);
            return ['ok' => true, 'state' => 'sent', 'draft_id' => $receipt['draft_id'], 'sent_at' => $now - 30,
                'thread_id' => 'only_known_thread', 'message_id' => 'known_sent_id', 'sent_match' => 'lbb_marker', 'reply_checked' => $reply !== null,
                'answered_at' => $reply ? $now + 1800 : null] + $request;
        });
        self::assertSame('sent', $tracking->once($now)['state']);
        $entry = $this->followUps()->forFinding($finding->getId())[0];
        self::assertSame('only_known_thread', $entry['thread_id']);
        self::assertSame('recipient_after_draft', $entry['contact_evidence']);
        self::assertSame('lbb_marker', $entry['sent_match']);
        self::assertSame(0, $entry['content_verified']);
        self::assertNull($entry['due_at'], 'A failed thread lookup is not a no-reply result.');
        self::assertSame($existing, $this->db->fetchOne('SELECT contacted_at FROM finding WHERE id=?', [$finding->getId()]));
        self::assertSame(date('Y-m-d H:i:s', $now - 30), $this->db->fetchOne('SELECT notified_owner_at FROM finding WHERE id=?', [$finding->getId()]));
        self::assertSame('sent', $tracking->once($now + 1800)['state']);
        $due = $now - 30 + 2 * 86400;
        self::assertSame([], $this->followUps()->queue(now: $due - 1)['rows']);
        self::assertSame([], $this->followUps()->queue(now: $due)['rows'], 'A reminder requires a reply check at or after its deadline.');
        self::assertSame('sent', $tracking->once($due)['state']);
        self::assertCount(1, $this->followUps()->queue(now: $due)['rows']);
        self::assertSame('sent', $tracking->once($due + 1800)['state']);
        self::assertSame([], $this->followUps()->queue(now: $due + 1800)['rows']);
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM disclosure_activity WHERE activity='reported'"));
        self::assertNull($tracking->once($due + 3600));
    }

    public function testManualResponseSuppressesTheReminderForItsThreadDate(): void
    {
        $this->migrate('20261124000000');
        $now = time();
        $finding = $this->finding('parent');
        $receipt = $this->receipt($finding, $now);
        $tracking = $this->tracker(2, static fn (array $request): array => [
            'ok' => true, 'state' => 'sent', 'draft_id' => $receipt['draft_id'], 'message_id' => 'sent1', 'thread_id' => 'thread1',
            'sent_at' => $now - 20, 'sent_match' => 'draft_message_id', 'reply_checked' => true,
        ] + $request);
        $tracking->once($now);
        $due = $now + 14 * 86400;
        $tracking->once($due);
        self::assertCount(1, $this->followUps()->queue(now: $due)['rows']);
        self::getContainer()->get(DisclosureRecordService::class)->addActivity($finding, [
            'entry_id' => (string) Uuid::v7(), 'activity' => 'response', 'channel' => 'email', 'occurred_on' => DisclosureRecordService::today(),
            'recipient' => self::CONTACT,
        ]);
        self::assertSame([], $this->followUps()->queue(now: $due)['rows']);
    }

    public function testMismatchedReceiptCannotCreateAnActivityAndFollowUpCanBeCompletedLocally(): void
    {
        $this->migrate('20261124000000');
        $now = time();
        $finding = $this->finding('complete');
        $receipt = $this->receipt($finding, $now - 15 * 86400);
        $ids = ['foreign_draft', $receipt['draft_id']];
        $tracking = $this->tracker(2, static function (array $request) use (&$ids, $receipt): array {
            return ['ok' => true, 'state' => 'sent', 'draft_id' => array_shift($ids), 'message_id' => 'owned_sent',
                'thread_id' => 'owned_thread', 'sent_match' => 'draft_message_id', 'reply_checked' => true,
                'sent_at' => strtotime($receipt['created_at']) + 1] + $request;
        });
        self::assertSame('unavailable', $tracking->once($now)['state']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM disclosure_activity'));
        self::assertSame('sent', $tracking->once($now + 1800)['state']);
        self::assertCount(1, $this->followUps()->queue(now: $now + 1800)['rows']);
        $this->followUps()->resolve($finding, $receipt['attempt_id'], ['reason' => 'done'], $now + 1800);
        self::assertSame([], $this->followUps()->queue(now: $now + 1800)['rows']);
        self::assertNull($tracking->once($now + 3600));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM disclosure_activity'));
    }

    public function testReportWatchWorkerPollsGmail(): void
    {
        $this->migrate('20261124000000');
        $this->recordMigrationsApplied();
        $finding = $this->finding('watch');
        $receipt = $this->receipt($finding, time());
        $root = APP_TEST_ROOT.'/gmail-watch-code';
        mkdir($root.'/.git', 0700, true);
        file_put_contents($root.'/.git/HEAD', str_repeat('a', 40));
        $seconds = 100;
        $tracking = $this->tracker(1, function (array $request) use ($receipt, $root, &$seconds): array {
            file_put_contents($root.'/.git/HEAD', str_repeat('b', 40));
            $seconds += 11;
            return ['ok' => true, 'state' => 'deleted', 'draft_id' => $receipt['draft_id']] + $request;
        });
        $container = self::getContainer();
        $clock = static function () use (&$seconds): float { return $seconds; };
        $logger = new NullLogger();
        $failures = new WorkerFailure($logger);
        $runtime = new WorkerRuntime(new CodeGeneration($root, monotonicSeconds: $clock),
            $container->get(MigrationStatus::class), $container->get(WorkerHeartbeatService::class), $failures, $logger);
        $command = new CommandTester(new ReportRoundWorkCommand(
            $container->get(ReportRoundWorker::class), $container->get(ContactResearchQueue::class), $this->entityManager,
            $container->get(ContactWorkflowRules::class), $runtime, $failures, $this->settings, gmailTracking: $tracking,
        ));
        self::assertSame(2, $command->execute(['--watch' => true, '--only' => 'gmail,unknown']), 'Unknown queue names are refused.');
        self::assertSame(0, $command->execute(['--watch' => true, '--only' => 'gmail', '--worker-id' => 'ai-gmail-worker']));
        self::assertStringContainsString('gmail '.$receipt['attempt_id'].' deleted', $command->getDisplay());
        self::assertCount(1, $this->followUps()->queue()['rows']);
    }

    public function testReportWatchWorkerAppliesTheLiveAllowlistToBothGmailQueues(): void
    {
        $this->migrate('20261124000000');
        $this->recordMigrationsApplied();
        $this->settings->save(['gmail.worker_ids'=>'other-worker']);
        $receipt = $this->receipt($this->finding('allowed-worker'), time());
        $root = APP_TEST_ROOT.'/gmail-allowlist-code';
        mkdir($root.'/.git', 0700, true);
        file_put_contents($root.'/.git/HEAD', str_repeat('a', 40));
        $reads = $trackingCalls = $syncCalls = 0;
        $tracking = $this->tracker(1, static function (array $request) use ($receipt, &$trackingCalls, &$reads): array {
            self::assertGreaterThanOrEqual(4, $reads);
            ++$trackingCalls;
            return ['ok'=>true, 'state'=>'exists', 'draft_id'=>$receipt['draft_id']] + $request;
        });
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        $gateway->expects(self::once())->method('sync')->willReturnCallback(static function () use ($root, &$syncCalls, &$reads): array {
            self::assertGreaterThanOrEqual(4, $reads);
            ++$syncCalls;
            file_put_contents($root.'/.git/HEAD', str_repeat('b', 40));
            return ['ok'=>true, 'state'=>'synced', 'account'=>self::ACCOUNT, 'receipts'=>[], 'checked'=>0,
                'messages_checked'=>0, 'errors'=>0, 'next_offset'=>null];
        });
        $container = self::getContainer();
        $sync = new GmailReceiptSync($this->db, $gateway, $this->settings, $container->get(DisclosureRecordService::class), self::ACCOUNT);
        $clock = function () use ($root, &$reads, &$trackingCalls, &$syncCalls): float {
            if (++$reads === 4) {
                self::assertSame([0, 0], [$trackingCalls, $syncCalls]);
                $this->settings->save(['gmail.worker_ids'=>'other-worker, current-worker']);
            }
            if ($reads === 10) file_put_contents($root.'/.git/HEAD', str_repeat('c', 40));
            return $reads * 11;
        };
        $logger = new NullLogger();
        $failures = new WorkerFailure($logger);
        $runtime = new WorkerRuntime(new CodeGeneration($root, monotonicSeconds:$clock),
            $container->get(MigrationStatus::class), $container->get(WorkerHeartbeatService::class), $failures, $logger);
        $command = new CommandTester(new ReportRoundWorkCommand(
            $container->get(ReportRoundWorker::class), $container->get(ContactResearchQueue::class), $this->entityManager,
            $container->get(ContactWorkflowRules::class), $runtime, $failures, $this->settings, gmailTracking:$tracking, gmailSync:$sync,
        ));
        self::assertSame(0, $command->execute(['--watch'=>true, '--only'=>'gmail,gmail-receipts', '--worker-id'=>'current-worker']));
        self::assertSame([1, 1], [$trackingCalls, $syncCalls]);
        self::assertStringContainsString('gmail-receipts receipts synced', $command->getDisplay());
    }

    #[DataProvider('reasons')]
    public function testEachDeletionReasonPerformsItsLocalAction(string $reason): void
    {
        $this->migrate('20261124000000');
        $this->migrate('20261124060000');
        $finding = $this->finding('fixture');
        $routes = self::getContainer()->get(ContactRouteService::class);
        $routes->save($finding, ['mode' => 'manual', 'revision' => 'none', 'channel' => 'email', 'destination' => self::CONTACT]);
        $now = time();
        $receipt = $this->receipt($finding, $now, ['created_at' => date(DATE_ATOM, $now)]);
        $tracking = $this->tracker(1, static fn (array $request): array => ['ok' => true, 'state' => 'deleted', 'draft_id' => $receipt['draft_id']] + $request);
        $tracking->once($now);

        $feedback = $reason === 'text_bad' ? "Kürzer schreiben.\nBessere Betreffzeile." : '';
        $this->followUps()->resolve($finding, $receipt['attempt_id'], ['reason' => $reason, 'feedback' => $feedback], $now);
        $stored = $this->followUps()->forFinding($finding->getId())[0];
        self::assertSame($reason, $stored['reason']);
        self::assertSame([], $this->followUps()->queue()['rows']);
        self::assertSame([['reason' => $reason, 'count' => 1]], $this->followUps()->stats()['reasons']);
        $due = $this->db->fetchOne('SELECT next_due_at FROM finding WHERE id=?', [$finding->getId()]);
        if (in_array($reason, ['fixed', 'not_reproducible'], true)) {
            self::assertSame(date('Y-m-d H:i:s', $now), $due);
            self::assertSame($now, $stored['retest_requested_at']);
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM retest_run'));
        } else {
            self::assertNull($due);
        }
        if ($reason === 'wrong_contact') {
            self::assertNull($routes->state($finding)['selected']);
            self::assertSame($finding->getId(), $this->db->fetchOne('SELECT finding_id FROM contact_work_item'));
        } elseif ($reason === 'do_not_report') {
            self::assertSame('do_not_report', $this->db->fetchOne('SELECT reason FROM finding_review_disposition'));
        } elseif ($reason === 'text_bad') {
            $stats = $this->followUps()->stats()['text'];
            self::assertSame('builtin', $stats[0]['style_id']);
            self::assertSame(1, $stats[0]['count']);
            $feedbackRows = $this->followUps()->profileFeedback('builtin');
            self::assertSame($feedback, $feedbackRows[0]['feedback']);
            self::assertSame(1, $feedbackRows[0]['style_revision']);
        }
        $this->expectException(FindingFormException::class);
        $this->followUps()->resolve($finding, $receipt['attempt_id'], ['reason' => $reason, 'feedback' => $feedback]);
    }

    public static function reasons(): iterable
    {
        foreach (array_keys(GmailFollowUpService::REASONS) as $reason) yield $reason => [$reason];
    }

    public function testExplicitRetestUsesE5ForAManuallyConfirmedFinding(): void
    {
        $this->migrate('20261124000000');
        $browser = $this->createMock(BrowserRetestClientInterface::class);
        $browser->expects(self::once())->method('retest')->willReturn(new RetestResultData(RetestResult::INCONCLUSIVE));
        self::getContainer()->set(BrowserRetestClientInterface::class, $browser);
        $now = time();
        $finding = $this->finding('confirmed');
        $finding->setManualAssessment('confirmed', null, new \DateTimeImmutable('@'.($now - 300)));
        $this->entityManager->flush();
        $receipt = $this->receipt($finding, $now);
        $tracking = $this->tracker(1, static fn (array $request): array => ['ok' => true, 'state' => 'deleted', 'draft_id' => $receipt['draft_id']] + $request);
        $tracking->once($now);
        $this->followUps()->resolve($finding, $receipt['attempt_id'], ['reason' => 'fixed'], $now);
        $id = $finding->getId();
        $this->entityManager->clear(); // The recheck worker has its own identity map.
        self::assertSame('inconclusive', self::getContainer()->get(RecheckService::class)->processNext());
        $finding = $this->entityManager->find(Finding::class, $id);
        self::assertSame('fixed', $finding->getStatus());
        self::assertNotNull($finding->getFixedReviewDueAt());
        self::assertNull($this->followUps()->forFinding($finding->getId())[0]['retest_requested_at']);
    }

    public function testQueueAndCaseUseCsrfAndExposeFeedbackInStatisticsAndTheProfile(): void
    {
        $this->migrate('20261124000000');
        $now = time();
        $finding = $this->finding('web');
        $receipt = $this->receipt($finding, $now);
        $tracking = $this->tracker(1, static fn (array $request): array => ['ok' => true, 'state' => 'deleted', 'draft_id' => $receipt['draft_id']] + $request);
        $tracking->once($now);
        $session = new Session(new MockArraySessionStorage());
        $request = static function (string $path, array $data = []) use ($session): Response {
            $req = Request::create($path, $data ? 'POST' : 'GET', $data);
            $req->setSession($session);
            $response = self::$kernel->handle($req);
            self::$kernel->terminate($req, $response);
            return $response;
        };
        $list = $request('/ai/gmail-follow-up');
        self::assertSame(200, $list->getStatusCode());
        self::assertStringContainsString('Gelöschte Entwürfe', $list->getContent());
        $case = $request('/findings/'.$finding->getId().'?tab=disclosure');
        self::assertStringContainsString('Gmail-Entwurf gelöscht', $case->getContent());
        $action = '/findings/'.$finding->getId().'/gmail-follow-up/'.$receipt['attempt_id'];
        $document = new \DOMDocument();
        @$document->loadHTML($list->getContent(), LIBXML_NONET);
        $token = (new \DOMXPath($document))->evaluate("string(//form[@action='$action']/input[@name='_token']/@value)");
        self::assertNotSame('', $token);
        self::assertSame(403, $request($action, ['_token' => 'bad', 'reason' => 'other'])->getStatusCode());
        foreach ([['from_queue' => '1', 'queue_page' => '1'], ['from_queue' => '1', 'queue_page' => '2'], []] as $origin) {
            $invalid = $request($action, $origin + ['_token' => $token, 'reason' => 'text_bad', 'feedback' => " \t ", 'redraft' => '1']);
            self::assertSame(422, $invalid->getStatusCode());
            @$document->loadHTML($invalid->getContent(), LIBXML_NONET);
            $xpath = new \DOMXPath($document);
            $form = "//form[@action='$action']";
            if (($origin['queue_page'] ?? null) === '1') {
                self::assertSame(1, $xpath->query("//details[@open]$form")->length);
                self::assertSame('1', $xpath->evaluate("string($form/input[@name='from_queue']/@value)"));
            } else {
                self::assertSame(1, $xpath->query("//*[@id='gmail-tracking']$form")->length);
                self::assertSame(0, $xpath->query("$form/input[@name='from_queue']")->length);
            }
            self::assertSame('text_bad', $xpath->evaluate("string($form//select/option[@selected]/@value)"));
            self::assertSame(1, $xpath->query("$form//input[@name='redraft' and @checked]")->length);
            $feedback = $form."//textarea[@name='feedback' and @autofocus and not(@required) and @aria-invalid='true']";
            self::assertSame(" \t ", $xpath->evaluate("string($feedback)"));
            $errorId = $xpath->evaluate("string($feedback/@aria-describedby)");
            self::assertSame('Bitte gib Feedback zum Entwurf ein.', $xpath->evaluate("string($form//*[@id='$errorId' and @role='alert'])"));
        }
        self::assertNull($this->followUps()->forFinding($finding->getId())[0]['resolved_at']);
        self::assertSame(303, $request($action, ['_token' => $token, 'reason' => 'text_bad', 'feedback' => 'Zu lang <Test>'])->getStatusCode());
        self::assertStringContainsString('Text schlecht nach Schreibprofil und Modell', $request('/statistics')->getContent());
        self::assertStringContainsString('Zu lang &lt;Test&gt;', $request('/settings/ai?profile=builtin')->getContent());
    }

    private function followUps(): GmailFollowUpService
    {
        return self::getContainer()->get(GmailFollowUpService::class);
    }

    private function tracker(int $calls, callable $reply): GmailDraftTracking
    {
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        $gateway->expects(self::exactly($calls))->method('track')->willReturnCallback($reply);
        $gateway->expects(self::never())->method('submit');
        $gateway->expects(self::never())->method('reconcile');
        return new GmailDraftTracking($this->db, $gateway, $this->settings, self::getContainer()->get(DisclosureRecordService::class), self::ACCOUNT);
    }

    private function finding(string $name): Finding
    {
        $domain = (new Domain())->setHostname($name.'.example.invalid');
        $finding = (new Finding())->setDomain($domain)->setType('stored-case')->setTitle($name)->setUrl('https://'.$domain->getHostname().'/case')->setStatus('verified');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();
        return $finding;
    }

    private function receipt(Finding $finding, int $time, array $overrides = []): array
    {
        $row = $overrides + [
            'attempt_id' => (string) Uuid::v7(), 'finding_id' => $finding->getId(), 'account' => self::ACCOUNT,
            'case_key' => hash('sha256', $finding->getId()), 'fingerprint' => str_repeat('a', 64), 'language' => 'en',
            'content_sha256' => str_repeat('b', 64), 'recipient' => self::CONTACT, 'subject' => 'Fixture',
            'state' => 'verified', 'draft_id' => 'draft1', 'message_id' => 'message1',
            'created_at' => date(DATE_ATOM, $time - 60), 'updated_at' => date(DATE_ATOM, $time),
        ];
        $this->db->insert('gmail_draft_attempt', $row);
        return $row;
    }

    private function migrate(string $version): void
    {
        require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
        $class = 'DoctrineMigrations\\Version'.$version;
        $migration = new $class($this->db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
    }
}
