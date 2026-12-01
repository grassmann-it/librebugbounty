<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\{DisclosureRecipientAuditCommand, GmailMxCheckCommand, StageMailboxDraftsCommand, StageAuditDecisionCommand, StageGmailApproveExactCommand, StageGmailAuditSnapshotCommand, StageGmailCommand, StageGmailReplaceCommand};
use App\Entity\{Finding, RetestRun};
use App\Service\{AiConnectionStore, CaseEmailQueue, ContactDiscoveryService, ContactResearchQueue, ContactRouteService, ContactWorkflowRules, DisclosureStageQueue,
    ContactSelection, EmailPreparationException, EmailPreparationService, FindingFormException, FindingService, GmailDraftGatewayInterface, GmailDraftService, PublishedContactPage,
    MailboxOpenDrafts, OpenAiWebContactProvider, RecipientDomainCheck, ReportProjectionService, ReportRoundAdapter, ReportRoundCatalog, ReportRoundWorker, SecurityTxtProvider,
    SettingsService, UiTranslator, WorkerProofResolver};
use App\Tests\Support\RecipientDnsFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Cache\{CacheItemInterface, CacheItemPoolInterface};
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;

final class RecipientMxGateTest extends DatabaseTestCase
{
    private const HOST = 'case.example.org';
    private const ACCOUNT = 'reports@example.com';
    private Connection $db;
    private DisclosureStageQueue $stages;
    private RecipientDnsFixture $dns;
    private ArrayAdapter $cache;
    private RecipientDomainCheck $mx;
    private array $pages = [];
    private int $expectedSubmits = 0;
    private int $expectedReplacements = 0;
    private bool $pendingReplacement = false;
    private bool $verifyReplacement = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->dropClaims();
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261022000000','20261124000000','20261124030000','20261124040000','20261124060000',
            '20261124070000','20261124080000','20261126020000','20261126030000','20261126160000','20261126160200','20261127120000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        }

        $container = self::getContainer();
        $this->dns = new RecipientDnsFixture();
        $this->cache = new ArrayAdapter();
        $this->mx = new RecipientDomainCheck($this->dns, $this->cache);
        $container->set(RecipientDomainCheck::class, $this->mx);
        $http = new MockHttpClient(function (string $method, string $url): MockResponse {
            $path = parse_url($url, PHP_URL_PATH);
            if (!isset($this->pages[$path])) return new MockResponse('', ['http_code'=>404]);
            $type = str_ends_with($path, '.txt') ? 'text/plain' : 'text/html';
            return new MockResponse($this->pages[$path], ['response_headers'=>['Content-Type: '.$type]]);
        });
        $container->set(SecurityTxtProvider::class, new SecurityTxtProvider($http, new PublishedContactPage($http)));
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        $gateway->method('submit')->willReturnCallback(function (array $request): array {
            self::assertGreaterThan(0, $this->expectedSubmits--);
            return self::bridgeDnsRejection() + array_intersect_key($request, array_flip(['attempt_id', 'account', 'content_sha256']));
        });
        $gateway->method('replace')->willReturnCallback(function (array $request): array {
            self::assertGreaterThan(0, $this->expectedReplacements--);
            if ($this->verifyReplacement) {
                return ['ok'=>true, 'state'=>'verified', 'draft_id'=>'new-draft', 'message_id'=>'new-message',
                    'attempt_id'=>$this->db->fetchOne('SELECT attempt_id FROM gmail_draft_attempt WHERE draft_id=?', [$request['draft_id']]),
                    'account'=>$request['account'], 'content_sha256'=>GmailDraftService::contentHash(
                        $request['account'], $request['recipient'], $request['subject'], $request['body'],
                    )];
            }
            return self::bridgeDnsRejection() + ['replacement_pending'=>$this->pendingReplacement];
        });
        $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class),
            $gateway, self::ACCOUNT, $container->get(CaseEmailQueue::class)));
        $this->stages = $container->get(DisclosureStageQueue::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->dropClaims();
        parent::tearDown();
    }

    private function dropClaims(): void
    {
        $this->db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
        $this->db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
        foreach (['pipeline_claim','pipeline_member','pipeline_bundle','operator_host','disclosure_operator_revision','disclosure_operator',
            'disclosure_evidence','disclosure_protection','legacy_import_membership','legacy_import_entry','legacy_import_head','legacy_import_batch'] as $table) {
            $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
    }

    #[TestWith([[DNS_MX=>[['target'=>'mx.example.net']]], 'ok', null])]
    #[TestWith([[DNS_MX=>[['target'=>'_dc-mx.0123abcd.example.net']]], 'ok', null])]
    #[TestWith([[DNS_MX=>[], (DNS_A | DNS_AAAA)=>[['ip'=>'192.0.2.10']]], 'a_fallback', 'recipient_mx_missing'])]
    #[TestWith([[DNS_MX=>[], (DNS_A | DNS_AAAA)=>[['ipv6'=>'2001:db8::10']]], 'a_fallback', 'recipient_mx_missing'])]
    #[TestWith([[DNS_MX=>[]], 'mx_missing', 'recipient_mx_missing'])]
    #[TestWith([[DNS_MX=>[['target'=>'.']]], 'mx_null', 'recipient_mx_null'])]
    #[TestWith([[DNS_MX=>[['target'=>'']]], 'mx_null', 'recipient_mx_null'])]
    #[TestWith([[DNS_MX=>null], 'unknown', 'recipient_dns_unknown'])]
    #[TestWith([[DNS_MX=>[], (DNS_A | DNS_AAAA)=>null], 'unknown', 'recipient_dns_unknown'])]
    public function testRecipientMxClassifiesAndCachesByDomain(array $answer, string $status, ?string $code): void
    {
        $this->dns->answers[self::HOST] = $answer;
        $expected = ['domain'=>self::HOST, 'status'=>$status, 'code'=>$code];
        self::assertSame($expected, $this->mx->check('info@'.strtoupper(self::HOST)));
        $queries = $this->dns->queries;
        self::assertSame($expected, $this->mx->check('other@'.self::HOST));
        self::assertSame($queries, $this->dns->queries);
    }

    public function testEmptyMxAnswerIsRepeatedBeforeReportingMissing(): void
    {
        $this->dns->mxSequence[self::HOST] = [[], [['target'=>'mx.example.net']]];
        $this->dns->answers[self::HOST] = [(DNS_A | DNS_AAAA)=>[['ip'=>'192.0.2.10']]];
        self::assertSame('ok', $this->mx->check('security@'.self::HOST, cache: false)['status']);

        $this->dns->mxSequence[self::HOST] = [[], null];
        self::assertSame('recipient_dns_unknown', $this->mx->check('security@'.self::HOST, cache: false)['code']);

        $this->dns->mxSequence[self::HOST] = [[], [], []];
        self::assertSame('a_fallback', $this->mx->check('security@'.self::HOST, cache: false)['status']);
    }

    #[TestWith([[30, 120], 30])]
    #[TestWith([[86400], 21600])]
    #[TestWith([[], 21600])]
    public function testRecipientMxCapsPositiveCachingByDnsTtl(array $ttls, int $expected): void
    {
        $this->dns->answers[self::HOST] = [DNS_MX=>array_map(
            static fn (int $ttl): array => ['target'=>'mx.example.net', 'ttl'=>$ttl], $ttls ?: [21600])];
        if (!$ttls) unset($this->dns->answers[self::HOST][DNS_MX][0]['ttl']);
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(false);
        $item->expects(self::once())->method('set')->with('ok')->willReturnSelf();
        $item->expects(self::once())->method('expiresAfter')->with($expected)->willReturnSelf();
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->expects(self::once())->method('save')->with($item)->willReturn(true);

        self::assertSame('ok', (new RecipientDomainCheck($this->dns, $pool))->check('security@'.self::HOST)['status']);
    }

    public function testRecipientMxDoesNotCacheZeroDnsTtl(): void
    {
        $this->dns->answers[self::HOST] = [DNS_MX=>[['target'=>'mx.example.net', 'ttl'=>0]]];
        self::assertSame('ok', $this->mx->check('security@'.self::HOST)['status']);
        $this->dns->answers[self::HOST] = [DNS_MX=>[]];
        self::assertSame('mx_missing', $this->mx->check('security@'.self::HOST)['status']);
    }

    #[TestWith(['advance'])]
    #[TestWith(['enqueue'])]
    #[TestWith(['writer'])]
    public function testRecipientMxIsRecheckedBeforeWriter(string $entry): void
    {
        $finding = $this->finding();
        $id = $finding->getId();
        $recipient = 'security@'.self::HOST;
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run']);
        $this->pages['/.well-known/security.txt'] = "Contact: mailto:".$recipient."\nExpires: 2099-01-01T00:00:00Z";
        $this->stages->enqueue($finding, $entry === 'writer' ? 3 : 2);
        $this->research();
        $this->stages->once();
        $run = $this->stages->current($id);
        self::assertSame('ok', $run['details']['recipientMx']['status']);
        self::assertSame('ok', $this->mx->check($recipient)['status']);

        $this->dns->answers[self::HOST] = [DNS_MX=>[]];
        $this->dns->queries = [];
        $this->dns->beforeLookup = function (): void {
            self::assertFalse($this->db->isTransactionActive());
        };
        if ($entry === 'writer') {
            self::assertSame([3, 'running'], [$run['stage'], $run['state']]);
        } else {
            self::assertSame([2, 'done'], [$run['stage'], $run['state']]);
            $resumed = $entry === 'advance'
                ? $this->stages->change($id, 'advance', 3, revision: DisclosureStageQueue::revision($run))
                : $this->stages->enqueue($finding, 3);
            self::assertSame([2, 'running', 3], [$resumed['stage'], $resumed['state'], $resumed['target']]);
        }
        $this->stages->once();
        $held = $this->assertContactHold($finding, 'recipient_mx_missing');
        self::assertSame('mx_missing', $held['details']['recipientMx']['status']);
        self::assertContains([self::HOST, DNS_MX], $this->dns->queries);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    #[TestWith([[DNS_MX=>[], (DNS_A | DNS_AAAA)=>[['ip'=>'192.0.2.10']]], 'recipient_mx_missing'])]
    #[TestWith([[DNS_MX=>[['target'=>'.']]], 'recipient_mx_null'])]
    #[TestWith([[DNS_MX=>null], 'recipient_dns_unknown'])]
    public function testRecipientMxStopsBeforeGmailReady(array $answer, string $code): void
    {
        $finding = $this->reviewedRun();
        $this->dns->answers[self::HOST] = $answer;
        $this->stages->once();
        $held = $this->assertContactHold($finding, $code);
        if ($code !== 'recipient_dns_unknown') return;

        self::assertGreaterThan(time(), $held['details']['contactChoice']['dnsRetryAt']);
        self::assertFalse($this->stages->pending());
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.contactChoice.dnsRetryAt',0) WHERE id=?", [$held['id']]);
        $this->cache->clear();
        unset($this->dns->answers[self::HOST]);
        self::assertTrue($this->stages->pending());
        $this->stages->once();
        $retried = $this->stages->current($finding->getId());
        self::assertSame('running', $retried['state']);
        self::assertSame(2, $retried['stage']);
        self::assertSame('ok', $retried['details']['recipientMx']['status']);
        $this->finishReview($finding);
        $this->stages->once();
        self::assertSame('gmail_ready', $this->stages->current($finding->getId())['reason']);
    }

    public function testRecipientMxRejectsExactApprovalAfterDnsChanges(): void
    {
        $finding = $this->reviewedRun();
        $this->stages->once();
        $scope = $this->exactApprovalInput($finding);
        $this->cache->clear();
        $this->dns->answers[self::HOST] = [DNS_MX=>[['target'=>'.']]];

        $tester = new CommandTester(new StageGmailApproveExactCommand($this->stages));
        self::assertSame(Command::FAILURE, $tester->execute($scope));
        self::assertSame(['status'=>'rejected', 'code'=>'recipient_mx_null'], json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertContactHold($finding, 'recipient_mx_null');
    }

    public function testRecipientMxRejectsBulkApproval(): void
    {
        $finding = $this->reviewedRun();
        $this->stages->once();
        $this->cache->clear();
        $this->dns->answers[self::HOST] = [DNS_MX=>[]];

        $container = self::getContainer();
        $tester = new CommandTester(new StageGmailCommand($this->stages, $container->get(ContactWorkflowRules::class), $container->get(UiTranslator::class)));
        self::assertSame(Command::FAILURE, $tester->execute(['--host'=>[self::HOST], '--yes'=>true]));
        self::assertStringContainsString('recipient_mx_missing', $tester->getDisplay());
        $this->assertContactHold($finding, 'recipient_mx_missing');
    }

    public function testRecipientMxBlocksWorkerDispatchAfterApproval(): void
    {
        $finding = $this->reviewedRun();
        $this->stages->once();
        $tester = new CommandTester(new StageGmailApproveExactCommand($this->stages));
        self::assertSame(Command::SUCCESS, $tester->execute($this->exactApprovalInput($finding)));
        $this->cache->clear();
        $this->dns->answers[self::HOST] = [DNS_MX=>null];
        $this->stages->once();
        $this->assertContactHold($finding, 'recipient_dns_unknown');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRecipientMxRequiresExactApprovalForAnExternalFixAfterDnsRecovery(bool $approved): void
    {
        $finding = $this->reviewedRun();
        $run = $this->stages->current($finding->getId());
        $fix = ['id'=>(string) Uuid::v7(), 'hint'=>'Die bestätigte Fundstelle verwenden.', 'auditVersion'=>1,
            'contentSha256'=>str_repeat('0', 64), 'at'=>time()];
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.externalFix',json(?)) WHERE id=?",
            [ReportRoundCatalog::json($fix), $run['id']]);
        $this->stages->once();
        $scope = ['--audit-version'=>'2'] + $this->exactApprovalInput($finding, 'external_fix_open');
        $tester = new CommandTester(new StageGmailApproveExactCommand($this->stages));
        if ($approved) self::assertSame(Command::SUCCESS, $tester->execute($scope));

        $this->cache->clear();
        $this->dns->answers[self::HOST] = [DNS_MX=>null];
        if ($approved) {
            $this->stages->once();
        } else {
            self::assertSame(Command::FAILURE, $tester->execute($scope));
            self::assertSame('recipient_dns_unknown', json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['code']);
        }
        $held = $this->assertContactHold($finding, 'recipient_dns_unknown');
        self::assertSame($fix, $held['details']['externalFix']);

        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.contactChoice.dnsRetryAt',0) WHERE id=?", [$held['id']]);
        $this->cache->clear();
        unset($this->dns->answers[self::HOST]);
        $this->stages->once();
        $this->finishReview($finding);
        $this->stages->once();
        $ready = $this->stages->current($finding->getId());
        self::assertSame('external_fix_open', $ready['reason']);
        self::assertSame([null, 'external_fix_open'], DisclosureStageQueue::bulkAction($ready, 'gmail'));
    }

    public function testRecipientMxBridgeRejectionHoldsCreateAndRetiresItsAttempt(): void
    {
        $finding = $this->reviewedRun();
        $this->stages->once();
        $tester = new CommandTester(new StageGmailApproveExactCommand($this->stages));
        self::assertSame(Command::SUCCESS, $tester->execute($this->exactApprovalInput($finding)));
        $this->expectedSubmits = 1;
        $this->stages->once();

        $run = $this->assertContactHold($finding, 'recipient_dns_unknown', attempts: 1);
        self::assertGreaterThan(time(), $run['details']['contactChoice']['dnsRetryAt']);
        self::assertNotSame($run['id'], $run['details']['gmailAttemptId']);
        self::assertSame(['rejected', 1, null, 'recipient_dns_unknown'], array_values($this->db->fetchAssociative(
            'SELECT state,safe_to_retry,draft_id,error_code FROM gmail_draft_attempt WHERE attempt_id=?', [$run['id']])));
        self::assertSame(0, $this->expectedSubmits);
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testRecipientMxReturnsReplacementToContactDecision(bool $bridgeRejects, bool $pending): void
    {
        $finding = $this->reviewedRun();
        $ready = $this->stages->current($finding->getId());
        $draft = $this->stages->reviewedEmail($ready, $finding);
        $details = $ready['details'] + ['replaceOf'=>$this->seedReplacementSource($finding, $ready['id'], $draft)];
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'target'=>4, 'state'=>'waiting', 'reason'=>'replace_ready',
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$ready['id']]);
        if ($bridgeRejects) {
            $this->expectedReplacements = 1;
            $this->pendingReplacement = $pending;
        } else {
            $this->dns->answers[self::HOST] = [DNS_MX=>null];
        }
        $tester = new CommandTester(new StageGmailReplaceCommand($this->stages));
        self::assertSame(Command::FAILURE, $tester->execute(['--host'=>[self::HOST], '--yes'=>true]));
        self::assertStringContainsString('recipient_dns_unknown', $tester->getDisplay());
        $held = $this->assertContactHold($finding, 'recipient_dns_unknown', attempts: 1);
        self::assertSame(4, $held['target']);
        self::assertSame($details['replaceOf'], $held['details']['replaceOf']);
        self::assertSame('old-draft', $this->db->fetchOne('SELECT draft_id FROM gmail_draft_attempt WHERE attempt_id=?', [$ready['id']]));
        self::assertSame(0, $this->expectedReplacements);
        if (!$pending) {
            self::assertArrayNotHasKey('replaceRequest', $held['details']);
            self::assertArrayNotHasKey('reviewHash', $held['details']);
            return;
        }

        self::assertSame($details['reviewHash'], $held['details']['replaceRequest']['reviewHash']);
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.contactChoice.dnsRetryAt',0) WHERE id=?", [$held['id']]);
        $this->stages->once();
        $resumed = $this->stages->current($finding->getId());
        self::assertSame([4, 'waiting', 'replace_ready'], [$resumed['stage'], $resumed['state'], $resumed['reason']]);
        self::assertSame($held['details']['replaceRequest'], $resumed['details']['replaceRequest']);
        self::assertSame($draft, $this->stages->reviewedEmail($resumed, $finding));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAuditedPendingReplacementCanFinishAfterDnsRecovers(bool $legacyReopened): void
    {
        $finding = $this->reviewedRun();
        $run = $this->stages->current($finding->getId());
        $draft = $this->stages->reviewedEmail($run, $finding);
        $fix = ['id'=>(string) Uuid::v7(), 'hint'=>'Revise the old draft.', 'auditVersion'=>1, 'at'=>time(),
            'contentSha256'=>str_repeat('a', 64), 'writer'=>(string) Uuid::v7()];
        $details = $run['details'] + ['replaceOf'=>$this->seedReplacementSource($finding, $run['id'], $draft), 'externalFix'=>$fix];
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'target'=>4, 'state'=>'waiting', 'reason'=>'review_decision',
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        $audit = new CommandTester(new StageAuditDecisionCommand($this->stages));
        $options = ['--audit-version'=>'2', '--verdict'=>'ok'] + $this->exactApprovalInput($finding, 'review_decision');
        self::assertSame(Command::SUCCESS, $audit->execute($options), $audit->getDisplay());

        $this->expectedReplacements = 1;
        $this->pendingReplacement = true;
        $replace = new CommandTester(new StageGmailReplaceCommand($this->stages));
        $args = ['--host'=>[self::HOST], '--yes'=>true];
        self::assertSame(Command::FAILURE, $replace->execute($args));
        self::assertStringContainsString('recipient_dns_unknown', $replace->getDisplay());
        $held = $this->assertContactHold($finding, 'recipient_dns_unknown', attempts: 1);
        $intent = $held['details']['replaceRequest'];
        if ($legacyReopened) {
            $held['details']['externalFix'] = $fix;
        } else {
            self::assertArrayNotHasKey('externalFix', $held['details']);
        }
        $held['details']['contactChoice']['dnsRetryAt'] = 0;
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($held['details'])], ['id'=>$run['id']]);
        $this->stages->once();
        $resumed = $this->stages->current($finding->getId());
        self::assertSame([4, 'waiting', 'replace_ready'], [$resumed['stage'], $resumed['state'], $resumed['reason']]);
        self::assertSame($intent, $resumed['details']['replaceRequest']);
        self::assertSame($options['--content-sha256'], $resumed['details']['reviewDecision']['contentSha256']);

        if ($legacyReopened) {
            self::assertFalse($this->stages->gmailReplacementPreview([self::HOST])[0]['approved']);
            $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.replaceRequest.contentSha256',?) WHERE id=?",
                [str_repeat('f', 64), $run['id']]);
            $changedIntent = ['--audit-version'=>'3', '--verdict'=>'ok'] + $this->exactApprovalInput($finding, 'review_decision');
            self::assertSame(Command::FAILURE, $audit->execute($changedIntent));
            self::assertStringContainsString('replacement_pending', $audit->getDisplay());
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($resumed['details'])], ['id'=>$run['id']]);
            $newAudit = ['--audit-version'=>'3', '--verdict'=>'ok'] + $this->exactApprovalInput($finding, 'review_decision');
            self::assertSame($options['--content-sha256'], $newAudit['--content-sha256']);
            $wrongHash = ['--content-sha256'=>$fix['contentSha256']] + $newAudit;
            self::assertSame(Command::FAILURE, $audit->execute($wrongHash));
            self::assertStringContainsString('gmail_content_changed', $audit->getDisplay());
            self::assertSame(Command::SUCCESS, $audit->execute($newAudit), $audit->getDisplay());
            $resumed = $this->stages->current($finding->getId());
            self::assertSame($intent, $resumed['details']['replaceRequest']);
            self::assertSame(3, $resumed['details']['reviewDecision']['auditVersion']);
        }

        $this->expectedReplacements = 1;
        $this->verifyReplacement = true;
        self::assertSame(Command::SUCCESS, $replace->execute($args), $replace->getDisplay());
        self::assertStringContainsString('1 Gmail drafts replaced.', $replace->getDisplay());
        $done = $this->stages->current($finding->getId());
        self::assertSame([5, 'done'], [$done['stage'], $done['state']]);
        self::assertArrayNotHasKey('replaceRequest', $done['details']);
        self::assertSame('new-draft', $this->db->fetchOne('SELECT draft_id FROM gmail_draft_attempt WHERE attempt_id=?', [$run['id']]));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUpgradedReplacementWithHistoryOnlyCanBeAudited(bool $pending): void
    {
        $finding = $this->reviewedRun();
        $run = $this->stages->current($finding->getId());
        $draft = $this->stages->reviewedEmail($run, $finding);
        $details = $run['details'] + ['replaceOf'=>$this->seedReplacementSource($finding, $run['id'], $draft)];
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'target'=>4, 'state'=>'waiting', 'reason'=>'replace_ready',
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        if ($pending) {
            $this->expectedReplacements = 1;
            $this->pendingReplacement = true;
            $replace = new CommandTester(new StageGmailReplaceCommand($this->stages));
            self::assertSame(Command::FAILURE, $replace->execute(['--host'=>[self::HOST], '--yes'=>true]));
            $held = $this->assertContactHold($finding, 'recipient_dns_unknown', attempts: 1);
            self::assertArrayHasKey('replaceRequest', $held['details']);
            $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.contactChoice.dnsRetryAt',0) WHERE id=?",
                [$run['id']]);
        }
        // 741f10c reached both checkpoints with the rejection recorded only in stage history.
        $this->db->executeStatement("UPDATE disclosure_stage_run SET history=json_insert(history,'$[#]',json(?)) WHERE id=?",
            [ReportRoundCatalog::json(['reviewDecision'=>['source'=>'external_audit', 'verdict'=>'fix',
                'contentSha256'=>str_repeat('c', 64), 'auditVersion'=>6]]), $run['id']]);

        $this->assertUpgradedReplacementHistoryCanBeAudited($finding, $pending);
    }

    private function assertUpgradedReplacementHistoryCanBeAudited(Finding $finding, bool $pending): void
    {
        $id = $finding->getId();
        $before = $this->stages->current($id);
        if ($pending) $this->stages->once();
        $ready = $this->stages->current($id);
        self::assertSame([4, 'waiting', 'replace_ready'], [$ready['stage'], $ready['state'], $ready['reason']]);
        $intent = $ready['details']['replaceRequest'] ?? null;
        self::assertSame($pending, $intent !== null);
        self::assertSame($before['details']['replaceRequest'] ?? null, $intent);
        self::assertArrayNotHasKey('externalFix', $ready['details']);
        self::assertArrayNotHasKey('externalFixHistory', $ready['details']);

        $replace = new CommandTester(new StageGmailReplaceCommand($this->stages));
        $args = ['--host'=>[self::HOST], '--yes'=>true];
        self::assertSame(Command::SUCCESS, $replace->execute($args));
        self::assertStringContainsString('audit_required', $replace->getDisplay());
        self::assertSame($ready, $this->stages->current($id));

        $audit = new CommandTester(new StageAuditDecisionCommand($this->stages));
        $options = ['--audit-version'=>'7', '--verdict'=>'ok'] + $this->exactApprovalInput($finding, 'review_decision');
        self::assertSame(Command::FAILURE, $audit->execute(['--content-sha256'=>str_repeat('c', 64)] + $options));
        self::assertStringContainsString('gmail_content_changed', $audit->getDisplay());
        self::assertSame(Command::SUCCESS, $audit->execute($options), $audit->getDisplay());
        $approved = $this->stages->current($id);
        self::assertSame($intent, $approved['details']['replaceRequest'] ?? null);
        self::assertSame($options['--content-sha256'], $approved['details']['reviewDecision']['contentSha256']);

        $this->expectedReplacements = 1;
        $this->verifyReplacement = true;
        self::assertSame(Command::SUCCESS, $replace->execute($args), $replace->getDisplay());
        self::assertStringContainsString('1 Gmail drafts replaced.', $replace->getDisplay());
        self::assertSame(0, $this->expectedReplacements);
        self::assertSame('done', $this->stages->current($id)['state']);
        self::assertSame('new-draft', $this->db->fetchOne('SELECT draft_id FROM gmail_draft_attempt WHERE attempt_id=?', [$ready['id']]));
    }

    private function seedReplacementSource(Finding $finding, string $runId, array $draft): array
    {
        $submission = self::getContainer()->get(EmailPreparationService::class)->gmailSubmission(
            $finding, $draft['language'], $draft['fingerprint'], $draft['subject'], $draft['body'], roundId: $draft['roundId']);
        $this->db->insert('gmail_draft_attempt', ['attempt_id'=>$runId, 'case_key'=>$submission['caseKey'], 'finding_id'=>$finding->getId(),
            'account'=>self::ACCOUNT, 'fingerprint'=>'fixture', 'language'=>$draft['language'], 'content_sha256'=>str_repeat('1', 64),
            'recipient'=>$draft['recipient'], 'subject'=>'Older fixture', 'state'=>'verified', 'draft_id'=>'old-draft',
            'message_id'=>'old-message', 'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM)]);
        return ['attemptId'=>$runId, 'draftId'=>'old-draft', 'messageId'=>'old-message', 'contentSha256'=>str_repeat('1', 64)];
    }

    public function testRecipientMxRetriesOneDueCaseAfterRegularStageWork(): void
    {
        $regular = $this->reviewedRun();
        $this->dns->queries = [];
        $retries = [];
        foreach (['one.example.net', 'two.example.net'] as $index => $host) {
            $finding = $this->finding($host);
            self::getContainer()->get(ContactRouteService::class)->save($finding, [
                'mode'=>'manual', 'revision'=>'none', 'channel'=>'email', 'destination'=>'security@'.$host,
            ]);
            $run = $this->stages->enqueue($finding, 5);
            $details = $run['details'] + [
                'recipientMx'=>['domain'=>$host, 'status'=>'unknown', 'code'=>'recipient_dns_unknown'],
                'contactChoice'=>['issue'=>'recipient_dns_unknown', 'dnsRetryAt'=>$index],
            ];
            $this->db->update('disclosure_stage_run', ['stage'=>2, 'state'=>'waiting', 'reason'=>'contact_decision',
                'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
            $this->dns->answers[$host] = [DNS_MX=>null];
            $retries[$host] = $finding;
        }
        $this->dns->beforeLookup = function (string $domain) use ($regular, $retries): void {
            if (isset($retries[$domain])) {
                self::assertSame('gmail_ready', $this->stages->current($regular->getId())['reason']);
            }
        };
        $this->stages->once();
        self::assertSame([[self::HOST, DNS_MX], ['one.example.net', DNS_MX]], $this->dns->queries);
        self::assertGreaterThan(time(), $this->stages->current($retries['one.example.net']->getId())['details']['contactChoice']['dnsRetryAt']);
        self::assertSame(1, $this->stages->current($retries['two.example.net']->getId())['details']['contactChoice']['dnsRetryAt']);
    }

    public function testRecipientMxBlocksDirectDraftCreationBeforeReservation(): void
    {
        $finding = $this->reviewedRun();
        $run = $this->stages->current($finding->getId());
        $draft = $this->stages->reviewedEmail($run, $finding);
        $this->dns->answers[self::HOST] = [DNS_MX=>[]];
        try {
            self::getContainer()->get(GmailDraftService::class)->create($finding, $draft + [
                'attemptId'=>$run['id'], 'expectedAccount'=>self::ACCOUNT, 'reviewed'=>true,
            ]);
            self::fail('The Gmail draft should have been rejected.');
        } catch (EmailPreparationException $error) {
            self::assertSame('recipient_mx_missing', $error->errorCode);
        }
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
    }

    public function testContactSelectionRequiresAFreshFetchForAMaskedWebMailbox(): void
    {
        $finding = $this->finding();
        $address = 'support@'.self::HOST;
        $source = 'https://'.self::HOST.'/impressum';
        $quote = 'E-Mail: support∂'.self::HOST;
        $this->addResearch($finding, 'ai_web', [[
            'channel'=>'email', 'value'=>$address, 'ai_web'=>[
                'source'=>$source, 'source_type'=>'imprint', 'quote'=>$quote, 'page_read'=>true,
            ],
        ]]);
        $selection = self::getContainer()->get(ContactSelection::class);
        $stored = array_values($selection->candidates($finding, []))[0];
        self::assertSame($address, $stored['address']);
        self::assertFalse($stored['usable']);
        self::assertSame('mailbox_evidence_missing', $stored['reason']);

        $response = ['status'=>'completed', 'output'=>[
            ['type'=>'web_search_call', 'status'=>'completed', 'action'=>['sources'=>[['url'=>$source]]]],
            ['type'=>'message', 'role'=>'assistant', 'content'=>[
                ['type'=>'output_text', 'text'=>json_encode(['pages'=>[['source'=>$source, 'email'=>$address]]], JSON_THROW_ON_ERROR)],
            ]],
        ]];
        $ai = new MockHttpClient(new MockResponse(json_encode($response, JSON_THROW_ON_ERROR)));
        $http = new MockHttpClient(new MockResponse('<p>'.$quote.'</p>', ['response_headers'=>['Content-Type: text/html']]));
        $provider = new OpenAiWebContactProvider($ai, new PublishedContactPage($http),
            new AiConnectionStore(APP_TEST_ROOT.'/ai-setup'), 'fixture-web-key');
        $fresh = $provider->discoverWithRevision(self::HOST, $provider->publicSettings()['revision']);
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame('found', $fresh->status);
        self::assertSame($quote, $fresh->contacts[0]['ai_web']['quote']);
        $this->addResearch($finding, 'ai_web', $fresh->contacts);
        $candidate = array_values($selection->candidates($finding, []))[0];
        self::assertSame($address, $candidate['address']);
        self::assertTrue($candidate['usable']);
        self::assertSame([$stored], array_values($selection->candidates($finding, ['ai_web'=>$stored['attempt']])));
    }

    #[TestWith(['/contact'])]
    #[TestWith(['/impressum'])]
    public function testRecipientMxContactSelectionPresentsOwnPageForeignDomain(string $page): void
    {
        $finding = $this->finding();
        $this->pages = [
            '/'=>'<a href="/privacy">Privacy</a><a href="'.$page.'">Contact</a>',
            '/privacy'=>'<p>E-mail: terms@'.self::HOST.'</p>',
            $page=>'<address>Fixture operator<br>1000 Example City<br>E-mail: <a href="mailto:info@rtc.example.net">info@rtc.example.net</a></address>',
        ];
        $this->addResearch($finding, 'ai_web', [['channel'=>'email', 'value'=>'terms@'.self::HOST, 'ai_web'=>[
            'source'=>'https://'.self::HOST.'/privacy', 'source_type'=>'operator_page', 'quote'=>'E-mail: terms@'.self::HOST,
        ]]]);
        $this->stages->enqueue($finding, 2);
        $this->research();
        $this->stages->once();
        $run = $this->stages->current($finding->getId());
        self::assertSame([2, 'waiting', 'contact_decision'], [$run['stage'], $run['state'], $run['reason']]);
        $choice = $run['details']['contactChoice'];
        self::assertSame('contact_choice_foreign_own_page', $choice['issue']);
        $candidate = $choice['reviewCandidates'][0];
        self::assertSame('info@rtc.example.net', $candidate['address']);
        self::assertSame('foreign_domain_own_contact_page', $candidate['reason']);
        self::assertSame(['https://'.self::HOST.$page], $candidate['sources']);
        self::assertFalse($candidate['usable']);
        self::assertSame('terms@'.self::HOST, $choice['reviewCandidates'][1]['address']);

        $routes = self::getContainer()->get(ContactRouteService::class);
        self::assertNull($routes->state($finding)['selected']);
        try {
            $routes->save($finding, ['mode'=>'suggestion', 'revision'=>'none', 'attempt_id'=>$candidate['attempt'],
                'contact_index'=>(string) $candidate['index']], automatic: true);
            self::fail('The foreign address requires a manual selection.');
        } catch (FindingFormException $error) {
            self::assertStringContainsString('Bestätige die Adresse', $error->getMessage());
        }
        $this->stages->chooseContact($finding->getId(), DisclosureStageQueue::revision($run), [
            'case'=>$finding->getId(), 'revision'=>'none', 'attempt_id'=>$candidate['attempt'], 'contact_index'=>(string) $candidate['index'],
        ]);
        $route = $routes->state($finding)['selected'];
        self::assertSame($candidate['address'], $route['destination']);
        self::assertTrue($route['provenance']['foreign_own_contact_confirmed']);
        $this->stages->change($finding->getId(), 'advance');
        $this->stages->once();
        self::assertSame('done', $this->stages->current($finding->getId())['state']);
    }

    public function testRecipientMxKeepsAProvenCarrierFromAnAddressBlockEligible(): void
    {
        $host = 'wolkenlicht.example';
        $carrier = 'info.wolkenlicht@maan.example';
        $unverified = 'info@outside.example.net';
        $finding = $this->finding($host);
        $this->pages = [
            '/'=>'<a href="/contact">Contact</a>',
            '/contact'=>'<p>Wolkenlicht is onderdeel van Stichting MAAN.</p>'
                .'<address>E-mail: <a href="mailto:'.$carrier.'">'.$carrier.'</a></address>'
                .'<address>E-mail: <a href="mailto:'.$unverified.'">'.$unverified.'</a></address>',
        ];
        $this->stages->enqueue($finding, 2);
        $this->research();
        $run = $this->stages->current($finding->getId());
        $contacts = self::getContainer()->get(ContactSelection::class);
        $candidates = array_column($contacts->candidates($finding, $run['details']['research']), null, 'address');
        self::assertTrue($candidates[$carrier]['usable']);
        self::assertSame('parent', $candidates[$carrier]['role']);
        self::assertFalse($candidates[$unverified]['usable']);
        $routes = self::getContainer()->get(ContactRouteService::class);
        $routes->save($finding, ['mode'=>'suggestion', 'revision'=>'none', 'attempt_id'=>$candidates[$carrier]['attempt'],
            'contact_index'=>(string) $candidates[$carrier]['index']], automatic: true);
        self::assertSame($carrier, $routes->state($finding)['selected']['destination']);
    }

    public function testRecipientMxAuditAndAttemptListing(): void
    {
        $finding = $this->reviewedRun();
        $this->addResearch($finding, 'hunter', [['channel'=>'email', 'value'=>'info@external.example.net', 'hunter'=>[
            'sources'=>[['url'=>'https://external.example.net/contact']],
        ]]]);
        $this->stages->once();
        $tester = new CommandTester(self::getContainer()->get(DisclosureRecipientAuditCommand::class));
        self::assertSame(Command::SUCCESS, $tester->execute(['--host'=>self::HOST]));
        $result = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['recipient_audit'], array_keys($result));
        $audit = $result['recipient_audit'];
        self::assertSame('ok', $audit['mx']['status']);
        self::assertSame([
            ['address'=>'alternate@'.self::HOST, 'source_url'=>'https://'.self::HOST.'/.well-known/security.txt', 'reason'=>'not_selected'],
            ['address'=>'info@external.example.net', 'source_url'=>'https://external.example.net/contact', 'reason'=>'foreign_domain_unverified'],
        ], $audit['other_candidates']);

        foreach (['verified'=>'first', 'rejected'=>'second'] as $state => $id) {
            $this->db->insert('gmail_draft_attempt', ['attempt_id'=>$id, 'case_key'=>$id, 'finding_id'=>$finding->getId(),
                'account'=>self::ACCOUNT, 'fingerprint'=>'fixture', 'language'=>'en', 'content_sha256'=>'fixture',
                'recipient'=>'info@'.self::HOST, 'subject'=>'Fixture', 'state'=>$state, 'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM)]);
        }
        $before = $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt ORDER BY rowid');
        $this->dns->answers[self::HOST] = [DNS_MX=>[], (DNS_A | DNS_AAAA)=>[['ip'=>'192.0.2.10']]];
        $tester = new CommandTester(new GmailMxCheckCommand($this->db, $this->mx));
        self::assertSame(Command::SUCCESS, $tester->execute(['--status'=>'verified', '--format'=>'json']));
        self::assertSame([['attempt_id'=>'first', 'state'=>'verified', 'domain'=>self::HOST, 'mx'=>'a_fallback',
            'code'=>'recipient_mx_missing']], json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt ORDER BY rowid'));
        self::assertSame('ok', $this->mx->check('info@'.self::HOST)['status']);
    }

    public function testSecondCaseToTheSameMailboxWaitsInsteadOfCreatingADraft(): void
    {
        $other = $this->finding('agency.example.net');
        $this->openDraft($other, 'first', 'Security@Case.Example.org ');
        $finding = $this->reviewedRun();
        $this->stages->once();

        $run = $this->stages->current($finding->getId());
        self::assertSame([5, 'waiting', MailboxOpenDrafts::REASON], [$run['stage'], $run['state'], $run['reason']]);
        self::assertSame(['first', $other->getId(), 'agency.example.net', 'security@case.example.org'], [
            $run['details']['mailboxOpenDraft']['attemptId'], $run['details']['mailboxOpenDraft']['findingId'],
            $run['details']['mailboxOpenDraft']['host'], $run['details']['mailboxOpenDraft']['recipient'],
        ]);
        self::assertArrayNotHasKey('gmailDispatch', $run['details']);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));

        $tester = new CommandTester(new StageMailboxDraftsCommand($this->db));
        self::assertSame(Command::SUCCESS, $tester->execute(['--format'=>'json']));
        $listing = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $listing['mailboxes']);
        self::assertSame([['run'=>$run['id'], 'finding'=>$finding->getId(), 'host'=>self::HOST, 'recipient'=>'security@case.example.org',
            'openHost'=>'agency.example.net', 'openFinding'=>$other->getId(), 'openAttempt'=>'first']], $listing['held']);

        // Once the first draft is proven sent, the held case may continue to its own checkpoint.
        $this->markSent('first');
        $this->stages->change($run['finding_id'], 'advance', revision: self::revisionOf($run));
        $this->stages->once();
        $run = $this->stages->current($finding->getId());
        self::assertSame([5, 'waiting', 'gmail_ready'], [$run['stage'], $run['state'], $run['reason']]);
        self::assertArrayNotHasKey('mailboxOpenDraft', $run['details']);
    }

    #[TestWith(['follow_up'])]
    #[TestWith(['error_code'])]
    #[TestWith(['sync_receipt'])]
    #[TestWith(['reported'])]
    #[TestWith(['deleted_receipt'])]
    public function testSentFirstDraftDoesNotHoldTheMailbox(string $evidence): void
    {
        $other = $this->finding('agency.example.net');
        $this->openDraft($other, 'first', 'security@'.self::HOST);
        match ($evidence) {
            'follow_up' => $this->markSent('first'),
            'error_code' => $this->db->update('gmail_draft_attempt', ['error_code'=>'draft_sent'], ['attempt_id'=>'first']),
            'sync_receipt' => $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('a', 64), 'account'=>self::ACCOUNT,
                'finding_id'=>$other->getId(), 'hostname'=>'agency.example.net', 'draft_id'=>'draft-first', 'message_id'=>'sent-first',
                'recipient_domain'=>self::HOST, 'sent_at'=>time(), 'status'=>'sent']),
            'reported' => $this->db->executeStatement('UPDATE finding SET reported_at=CURRENT_TIMESTAMP WHERE id=?', [$other->getId()]),
            'deleted_receipt' => $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('b', 64), 'account'=>self::ACCOUNT,
                'finding_id'=>$other->getId(), 'hostname'=>'agency.example.net', 'draft_id'=>'draft-first', 'message_id'=>'message-first',
                'recipient_domain'=>self::HOST, 'status'=>'deleted']),
        };
        $finding = $this->reviewedRun();
        $this->stages->once();
        self::assertSame('gmail_ready', $this->stages->current($finding->getId())['reason']);
        $tester = new CommandTester(new StageMailboxDraftsCommand($this->db));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('No mailbox has open drafts of more than one case.', $tester->getDisplay());
    }

    #[TestWith(['verification_failed', 'draft-first'])]
    #[TestWith(['uncertain', null])]
    public function testUnverifiedFirstDraftStillHoldsTheMailbox(string $state, ?string $draftId): void
    {
        $other = $this->finding('agency.example.net');
        $this->openDraft($other, 'first', 'security@'.self::HOST);
        $this->db->update('gmail_draft_attempt', ['state'=>$state, 'draft_id'=>$draftId, 'safe_to_retry'=>0,
            'error_code'=>'gmail_readback_unavailable'], ['attempt_id'=>'first']);
        $finding = $this->reviewedRun();
        $this->stages->once();

        $run = $this->stages->current($finding->getId());
        self::assertSame([5, 'waiting', MailboxOpenDrafts::REASON], [$run['stage'], $run['state'], $run['reason']]);
        self::assertSame(['first', $state], [$run['details']['mailboxOpenDraft']['attemptId'], $run['details']['mailboxOpenDraft']['state']]);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));

        // A failed readback without any stored draft proves nothing was created and does not hold the mailbox.
        $this->db->update('gmail_draft_attempt', ['state'=>'verification_failed', 'draft_id'=>null, 'message_id'=>null, 'safe_to_retry'=>1],
            ['attempt_id'=>'first']);
        self::assertNull(MailboxOpenDrafts::conflict($this->db, 'security@'.self::HOST, [$finding->getId()]));
    }

    public function testSameCaseOrBundleDraftIsNoMailboxConflictButOtherCasesPairUp(): void
    {
        $lead = $this->finding('lead.example.net');
        $member = $this->finding('member.example.net');
        $other = $this->finding('other.example.net');
        $this->openDraft($lead, 'lead', 'Security@Case.Example.org');
        $this->openDraft($member, 'member', 'security@case.example.org');
        $this->openDraft($other, 'other', 'security@other.example.net');
        $this->db->insert('gmail_draft_attempt', ['attempt_id'=>'gone', 'case_key'=>'gone', 'finding_id'=>$other->getId(),
            'account'=>self::ACCOUNT, 'fingerprint'=>'fixture', 'language'=>'en', 'content_sha256'=>'fixture',
            'recipient'=>'security@case.example.org', 'subject'=>'Fixture', 'state'=>'deleted_internal', 'safe_to_retry'=>1,
            'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM)]);

        // Replacing the lead's own draft, or a draft of its bundle member, stays an ordinary replacement.
        self::assertNull(MailboxOpenDrafts::conflict($this->db, 'SECURITY@case.example.org', [$lead->getId(), $member->getId()]));
        self::assertSame('member', MailboxOpenDrafts::conflict($this->db, 'security@case.example.org', [$lead->getId()])['attemptId']);
        self::assertSame('lead', MailboxOpenDrafts::conflict($this->db, 'security@CASE.example.org', [$other->getId()])['attemptId']);

        $pairs = MailboxOpenDrafts::pairs($this->db);
        self::assertSame(['security@case.example.org'], array_column($pairs, 'recipient'));
        self::assertSame(['lead', 'member'], array_column($pairs[0]['drafts'], 'attemptId'));
        self::assertSame(['lead.example.net', 'member.example.net'], array_column($pairs[0]['drafts'], 'host'));
    }

    private function openDraft(Finding $finding, string $id, string $recipient): void
    {
        $this->db->insert('gmail_draft_attempt', ['attempt_id'=>$id, 'case_key'=>$id, 'finding_id'=>$finding->getId(),
            'account'=>self::ACCOUNT, 'fingerprint'=>'fixture', 'language'=>'en', 'content_sha256'=>'fixture',
            'recipient'=>$recipient, 'subject'=>'Fixture', 'state'=>'verified', 'draft_id'=>'draft-'.$id,
            'message_id'=>'message-'.$id, 'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM)]);
    }

    private function markSent(string $attempt): void
    {
        $finding = $this->db->fetchOne('SELECT finding_id FROM gmail_draft_attempt WHERE attempt_id=?', [$attempt]);
        $this->db->insert('gmail_draft_follow_up', ['attempt_id'=>$attempt, 'finding_id'=>$finding, 'status'=>'sent',
            'sent_at'=>time(), 'sent_message_id'=>'sent-'.$attempt]);
    }

    private static function revisionOf(array $run): string
    {
        return DisclosureStageQueue::revision($run);
    }

    private function finding(string $host = self::HOST): Finding
    {
        $container = self::getContainer();
        $service = $container->get(FindingService::class);
        $finding = $service->createFinding('https://'.$host.'/', type:'unclassified', expectedEvidence:'Fixture');
        $retest = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'Fixture']]]);
        $this->entityManager->persist($retest);
        $this->entityManager->flush();
        $service->assess($finding, 'confirmed');
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        return $finding;
    }

    private function reviewedRun(): Finding
    {
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run']);
        $finding = $this->finding();
        $this->pages['/.well-known/security.txt'] = "Contact: mailto:security@".self::HOST.
            "\nContact: mailto:alternate@".self::HOST."\nExpires: 2099-01-01T00:00:00Z";
        $this->stages->enqueue($finding, 5, ['gmail_mode'=>'batch']);
        $this->research();
        $this->finishReview($finding);
        return $finding;
    }

    private function finishReview(Finding $finding): void
    {
        $this->stages->once(); // Contact choice.
        $this->stages->once(); // Writer enqueue.
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        self::assertSame('done', $worker->once()['state'] ?? null);
        $this->stages->once(); // Writer result.
        $this->stages->once(); // Review enqueue.
        $review = $worker->claim();
        self::assertSame('review', $review['kind'] ?? null);
        $worker->finish($review, ['state'=>'done','result'=>['verdict'=>'approved','feedback'=>'Fixture passed.',
            'checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),'coverage'=>[true],'openPoints'=>[]],
            'usage'=>['input'=>100,'output'=>20,'cached'=>null]]);
        $this->stages->once(); // Approved review.
        $current = $this->stages->current($finding->getId());
        self::assertSame([5, 'running'], [$current['stage'], $current['state']]);
    }

    private function addResearch(Finding $finding, string $provider, array $contacts): void
    {
        $binding = ContactDiscoveryService::bindingFor($this->db, $finding);
        $this->db->insert('contact_discovery', ['id'=>(string)Uuid::v7(), 'finding_id'=>$finding->getId(),
            'provider'=>$provider, 'fetched_at'=>date('Y-m-d H:i:s'), 'result'=>ReportRoundCatalog::json([
                'status'=>'found', 'contacts'=>$contacts, 'queried_domain'=>$binding['domain'], 'case_binding'=>$binding['fingerprint'],
            ])]);
    }

    private function research(): void
    {
        self::assertNotNull($this->stages->once());
        self::assertNotNull(self::getContainer()->get(ContactResearchQueue::class)->once());
        self::assertNotNull($this->stages->once());
    }

    private function exactApprovalInput(Finding $finding, string $status = 'gmail_ready'): array
    {
        $scope = ['--host'=>self::HOST, '--run-id'=>$this->stages->current($finding->getId())['id']];
        $snapshot = new CommandTester(new StageGmailAuditSnapshotCommand($this->stages));
        self::assertSame(Command::SUCCESS, $snapshot->execute($scope));
        $data = json_decode($snapshot->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($status, $data['status']);
        return $scope + ['--content-sha256'=>$data['content_sha256'], '--audit-version'=>'1', '--revision'=>$data['revision'],
            '--route-evidence-sha256'=>$data['route_evidence_sha256'], '--yes'=>true];
    }

    private static function bridgeDnsRejection(): array
    {
        return ['ok'=>false, 'state'=>'rejected', 'error_code'=>'recipient_mx_missing',
            'safe_to_retry'=>true, 'recipient_dns_retryable'=>true];
    }

    private function assertContactHold(Finding $finding, string $code, int $attempts = 0): array
    {
        $run = $this->stages->current($finding->getId());
        self::assertSame([2, 'waiting', 'contact_decision'], [$run['stage'], $run['state'], $run['reason']]);
        self::assertSame($code, $run['details']['contactChoice']['issue']);
        self::assertArrayNotHasKey('gmailApproved', $run['details']);
        self::assertArrayNotHasKey('gmailDispatch', $run['details']);
        self::assertSame($attempts, (int)$this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
        return $run;
    }
}
