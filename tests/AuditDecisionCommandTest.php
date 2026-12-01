<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\{Finding, RetestRun};
use App\Service\{
    CaseEmailQueue, ContactRouteService, DisclosureBudget, DisclosureStageQueue, EmailPreparationService, EmailWritingProfileService, FindingService, GmailDraftGatewayInterface, GmailDraftService, RecipientDomainCheck,
    ReportProjectionService, ReportRoundAdapter, ReportRoundCatalog, ReportRoundService, ReportRoundWorker, SettingsService, WorkerProofResolver
};
use App\Tests\Support\RecipientDnsFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\{Request, Response, Session\Session, Session\Storage\MockArraySessionStorage};
use Symfony\Component\Uid\Uuid;

final class AuditDecisionCommandTest extends DatabaseTestCase
{
    private const HOST = 'audit-decision.example.test';
    private const GMAIL_ACCOUNT = 'reports@example.invalid';
    private const TEXT = ['subject'=>'Notice', 'opening'=>'Please review the reported issue.', 'closing'=>'Thank you.'];
    private Connection $db;
    private DisclosureStageQueue $stages;
    private ReportRoundWorker $worker;
    private RecipientDnsFixture $dns;
    private ArrayAdapter $dnsCache;
    private Application $console;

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
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }

        $this->dns = new RecipientDnsFixture();
        $this->dnsCache = new ArrayAdapter();
        $this->configureGmail(self::GMAIL_ACCOUNT);
        self::getContainer()->get(SettingsService::class)->save([
            'ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run', 'stages.review_revisions'=>'1',
        ]);
    }

    private function configureGmail(string $account, bool $configured = false): void
    {
        $container = self::getContainer();
        $container->set(RecipientDomainCheck::class, new RecipientDomainCheck($this->dns, $this->dnsCache));
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn($configured);
        foreach (['submit', 'replace', 'delete', 'reconcile', 'track', 'sync'] as $method) {
            $gateway->expects(self::never())->method($method);
        }
        $container->set(GmailDraftGatewayInterface::class, $gateway);
        $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class),
            $gateway, $account, $container->get(CaseEmailQueue::class)));
        $this->stages = $container->get(DisclosureStageQueue::class);
        $this->worker = $container->get(ReportRoundWorker::class);
        $this->console = new Application(self::$kernel);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->dropClaims();
        parent::tearDown();
    }

    #[TestWith(['B3', 'running', null])]
    #[TestWith(['B3', 'running', null, true])]
    #[TestWith(['B1', 'waiting', 'external_fix_open', true])]
    #[TestWith(['B2', 'waiting', 'external_fix_open', true])]
    #[TestWith(['B7', 'waiting', 'external_fix_open', true])]
    public function testStageCliAuditFixQueuesOnlyWritableBlockers(string $blocker, string $state, ?string $reason,
        bool $previouslyParked = false): void
    {
        $finding = $this->atReviewDecision('missing_context');
        $before = $this->stages->current($finding->getId());
        $file = tempnam(APP_TEST_ROOT, 'audit-fix-');
        file_put_contents($file, $blocker.': Review the flagged passage. The previous audit mentioned "B1".');
        $options = ['--verdict'=>'fix', '--fix-hint-file'=>$file, '--blocker'=>[$blocker]] + $this->auditOptions($before);
        $preview = $this->decide($options, Command::SUCCESS);
        self::assertSame(['preview', $state, $reason], [$preview['status'], $preview['state'], $preview['reason']]);
        self::assertSame($before, $this->stages->current($finding->getId()));
        $this->decide($options + ['--yes'=>true], Command::SUCCESS);
        $run = $this->stages->current($finding->getId());
        self::assertSame([3, $state, $reason], [$run['stage'], $run['state'], $run['reason']]);
        $decision = end($run['history'])['reviewDecision'];
        self::assertSame([$blocker], $decision['blockers']);
        if ($state === 'running') {
            $this->stages->once();
            $writer = $this->claim('writer');
            $this->worker->finish($writer, ['state'=>'done', 'result'=>self::TEXT]);
            if ($previouslyParked) {
                $this->db->executeStatement("UPDATE disclosure_stage_run SET state='waiting', reason='external_fix_open',
                    details=json_set(details,'$.externalFix.operatorRequired',json('true')) WHERE id=?", [$run['id']]);
                $budget = self::getContainer()->get(DisclosureBudget::class);
                $budgetId = $budget->create(0);
                $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.budgetId',?) WHERE id=?", [$budgetId, $run['id']]);
                $this->assertParkedFixStaysIdle();
                $budget->reset($budgetId, 1000000);
                self::assertFalse($this->stages->pending());
                $next = new \ReflectionProperty($this->stages, 'nextParkedWriterFixCheck');
                self::assertGreaterThan(time(), $next->getValue($this->stages));
                $next->setValue($this->stages, time() - 1);
                self::assertTrue($this->stages->pending());
            }
            $this->stages->once();
            $retry = $this->stages->current($finding->getId());
            self::assertSame([3, 'running', null], [$retry['stage'], $retry['state'], $retry['reason']]);
            self::assertTrue($retry['details']['externalFix']['redraftRetried']);
            self::assertArrayNotHasKey('operatorRequired', $retry['details']['externalFix']);
            self::assertSame($writer['id'], $retry['details']['redraftOf']);
        } else {
            self::assertSame($before['details']['writer'], $run['details']['writer']);
            self::assertFalse($this->stages->pending());
            // Legacy parked runs could have the blocker only in the hint.
            $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_remove(details,
                '$.externalFix.operatorRequired','$.externalFix.blockers','$.reviewDecision.blockers') WHERE id=?", [$run['id']]);
            $this->assertParkedFixStaysIdle();
        }
    }

    private function assertParkedFixStaysIdle(): void
    {
        $this->db->executeStatement('PRAGMA busy_timeout=1');
        $writer = \Doctrine\DBAL\DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite']);
        $writer->executeStatement('BEGIN IMMEDIATE');
        try {
            self::assertFalse($this->stages->pending());
            self::assertNull($this->stages->once());
        } finally {
            $writer->executeStatement('ROLLBACK');
            $writer->close();
        }
    }

    #[TestWith(['revision_unchanged', false, 'gmail_ready'])]
    #[TestWith(['missing_context', false, 'gmail_ready'])]
    #[TestWith(['changes_requested', false, 'gmail_ready'])]
    #[TestWith(['missing_context', true, 'replace_ready'])]
    public function testOkAppliesAnExactReviewDecision(string $stop, bool $replacing, string $ready): void
    {
        $finding = $this->atReviewDecision($stop);
        $before = $this->stages->current($finding->getId());
        if ($replacing) {
            $this->db->update('disclosure_stage_run', [
                'target'=>4,
                'details'=>ReportRoundCatalog::json($before['details'] + ['replaceOf'=>['attemptId'=>$before['id']]]),
            ], ['id'=>$before['id']]);
            $before = $this->stages->current($finding->getId());
        }

        $options = $this->auditOptions($before);
        $preview = $this->decide($options, Command::SUCCESS);
        self::assertSame(['preview', $ready], [$preview['status'], $preview['reason']]);
        self::assertSame($before, $this->stages->current($finding->getId()));
        self::assertSame('applied', $this->decide($options + ['--yes'=>true], Command::SUCCESS)['status']);

        $after = $this->stages->current($finding->getId());
        $stage = $replacing ? 4 : 5;
        self::assertSame([$stage, $stage, 'waiting', $ready], [$after['stage'], $after['target'], $after['state'], $after['reason']]);
        $decision = ['source'=>'external_audit', 'verdict'=>'ok', 'auditVersion'=>8];
        self::assertSame($decision, array_intersect_key($after['details']['reviewDecision'], $decision));
        self::assertSame($decision, end($after['history'])['reviewDecision']);
        self::assertArrayNotHasKey('gmailApproved', $after['details']);
        self::assertSame($options['--content-sha256'], DisclosureStageQueue::gmailContentHash($this->stages->reviewedEmail($after, $finding)));
        if (!$replacing) {
            $gmailOptions = $this->auditOptions($after, 'gmail_ready');
            self::assertSame($options['--content-sha256'], $gmailOptions['--content-sha256']);
            unset($gmailOptions['--verdict']);
            $approve = new CommandTester($this->console->find('app:stages:gmail-approve-exact'));
            self::assertSame(Command::SUCCESS, $approve->execute($gmailOptions + ['--yes'=>true]), $approve->getDisplay());
            $this->auditOptions($this->stages->current($finding->getId()), 'pending');
        }
    }

    public function testFixQueuesARedraftWithTheAuditObjection(): void
    {
        $finding = $this->atReviewDecision('revision_unchanged');
        $before = $this->stages->current($finding->getId());
        $hint = 'Die bestätigte Fundstelle im Einstieg klarer benennen.';
        $file = tempnam(sys_get_temp_dir(), 'audit-decision-hint-');
        self::assertNotFalse($file);
        try {
            file_put_contents($file, $hint);
            $options = ['--verdict'=>'fix', '--fix-hint-file'=>$file] + $this->auditOptions($before);
            self::assertSame('preview', $this->decide($options, Command::SUCCESS)['status']);
            self::assertSame($before, $this->stages->current($finding->getId()));
            self::assertSame('applied', $this->decide($options + ['--yes'=>true], Command::SUCCESS)['status']);
        } finally {
            unlink($file);
        }
        $run = $this->stages->current($finding->getId());
        self::assertSame([3, 'running', null], [$run['stage'], $run['state'], $run['reason']]);
        $fix = $run['details']['externalFix'];
        self::assertSame([$hint, 8, $options['--content-sha256'], $before['details']['writer']],
            [$fix['hint'], $fix['auditVersion'], $fix['contentSha256'], $fix['writer']]);
        self::assertSame($fix['contentSha256'], end($run['history'])['reviewDecision']['contentSha256']);
        self::assertArrayNotHasKey('gmailApproved', $run['details']);
        $this->stages->once();
        self::assertSame(['verdict'=>'changes_requested', 'feedback'=>$hint], $this->claim('writer')['input']['review']);
    }

    public function testRejectsChangedBindingsWrongStateAndMissingMx(): void
    {
        $finding = $this->atReviewDecision('missing_context');
        $run = $this->stages->current($finding->getId());
        $options = $this->auditOptions($run) + ['--yes'=>true];
        foreach ([
            '--content-sha256'=>'gmail_content_changed', '--route-evidence-sha256'=>'contact_evidence_changed',
            '--revision'=>'run_changed',
        ] as $option => $code) {
            self::assertSame($code, $this->decide([$option=>str_repeat('0', 64)] + $options, Command::FAILURE)['code']);
        }
        $this->dns->answers[self::HOST][DNS_MX] = [];
        self::assertSame('recipient_mx_missing', $this->decide($options, Command::FAILURE)['code']);
        self::assertSame($run, $this->stages->current($finding->getId()));

        $this->db->update('disclosure_stage_run', ['reason'=>'deferred'], ['id'=>$run['id']]);
        $deferred = $this->stages->current($finding->getId());
        $options['--revision'] = DisclosureStageQueue::revision($deferred);
        self::assertSame('review_not_waiting', $this->decide($options, Command::FAILURE)['code']);
        self::assertSame($deferred, $this->stages->current($finding->getId()));
    }

    public function testOpenObjectionRequiresChangedContentEvenAtTheSameWriterRevision(): void
    {
        $finding = $this->atReviewDecision('missing_context');
        $run = $this->stages->current($finding->getId());
        $options = $this->auditOptions($run) + ['--yes'=>true];
        $fix = ['id'=>(string) Uuid::v7(), 'hint'=>'Die bestätigte Fundstelle benennen.', 'auditVersion'=>8, 'at'=>time(),
            'contentSha256'=>$options['--content-sha256'], 'writer'=>$run['details']['writer']];
        foreach ([$fix, ['contentSha256'=>str_repeat('0', 64)] + $fix] as $index => $objection) {
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'] + ['externalFix'=>$objection])],
                ['id'=>$run['id']]);
            $current = $this->stages->current($finding->getId());
            $options = $this->auditOptions($current) + ['--yes'=>true];
            if ($index === 0) {
                self::assertSame('rejected_content', $this->decide($options, Command::FAILURE)['code']);
            } else {
                self::assertSame('preview', $this->decide($this->auditOptions($current), Command::SUCCESS)['status']);
            }
            self::assertSame($current, $this->stages->current($finding->getId()));
        }
        $this->decide($options, Command::SUCCESS);
        $details = $this->stages->current($finding->getId())['details'];
        self::assertArrayNotHasKey('externalFix', $details);
        self::assertSame(8, end($details['externalFixHistory'])['approvalAuditVersion']);
    }

    #[TestWith([false, 'superseded', true])]
    #[TestWith([true, 'superseded', true])]
    #[TestWith([false, 'superseded', false])]
    #[TestWith([true, 'superseded', false])]
    #[TestWith([false, 'resolved', true])]
    #[TestWith([true, 'resolved', true])]
    #[TestWith([false, 'reviewDecision', true])]
    #[TestWith([true, 'reviewDecision', true])]
    #[TestWith([true, 'active', true])]
    public function testApprovalChecksPreviouslyRejectedContent(bool $exact, string $record, bool $rejected): void
    {
        if ($exact) {
            $finding = $this->atFirstReview();
            $this->finishReview('approved');
            $this->stages->once();
        } else {
            $finding = $this->atReviewDecision('missing_context');
        }
        $run = $this->stages->current($finding->getId());
        $status = $exact ? 'gmail_ready' : 'review_decision';
        $options = $this->auditOptions($run, $status);
        $hash = $options['--content-sha256'];
        $fix = ['id'=>(string) Uuid::v7(), 'hint'=>'Clarify the opening.', 'auditVersion'=>6, 'at'=>time(),
            'contentSha256'=>$rejected ? $hash : str_repeat('1', 64), 'writer'=>$run['details']['writer']];
        $details = $run['details'];
        $history = $run['history'];
        $history[] = ['reviewDecision'=>['source'=>'external_audit', 'verdict'=>'ok', 'auditVersion'=>5, 'contentSha256'=>$hash]];
        if ($record === 'reviewDecision') {
            $history[] = ['reviewDecision'=>['source'=>'external_audit', 'verdict'=>'fix', 'auditVersion'=>6, 'contentSha256'=>$hash]];
        } elseif ($record !== 'active') {
            $details['externalFixHistory'] = [$record === 'resolved' ? $fix + [
                'resolvedAt'=>time(), 'approvalAuditVersion'=>7, 'approvalContentSha256'=>str_repeat('3', 64),
            ] : $fix + ['supersededAt'=>time()]];
        }
        if ($record !== 'resolved') {
            $details['externalFix'] = ['id'=>(string) Uuid::v7(), 'auditVersion'=>7,
                'contentSha256'=>$record === 'active' ? $hash : str_repeat('2', 64)] + $fix;
        }
        if ($exact) $status = 'external_fix_open';
        $this->db->update('disclosure_stage_run', [
            'details'=>ReportRoundCatalog::json($details), 'history'=>ReportRoundCatalog::json($history),
        ], ['id'=>$run['id']]);
        $waiting = $this->stages->current($finding->getId());
        $options = $this->auditOptions($waiting, $status) + ['--yes'=>true];
        $exit = $rejected ? Command::FAILURE : Command::SUCCESS;
        if ($exact) {
            unset($options['--verdict']);
            $approve = new CommandTester($this->console->find('app:stages:gmail-approve-exact'));
            self::assertSame($exit, $approve->execute($options), $approve->getDisplay());
            $result = json_decode($approve->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        } else {
            $result = $this->decide($options, $exit);
        }
        $current = $this->stages->current($finding->getId());
        if ($rejected) {
            self::assertSame('rejected_content', $result['code']);
            self::assertSame($waiting, $current);
        } else {
            self::assertSame($exact ? 'approved' : 'applied', $result['status']);
            $this->auditOptions($current, $exact ? 'pending' : 'gmail_ready');
        }
    }

    public function testRevisionCannotReintroducePreviouslyRejectedContent(): void
    {
        $finding = $this->atFirstReview();
        $draftRun = $this->stages->current($finding->getId());
        $draft = self::getContainer()->get(CaseEmailQueue::class)->draft($finding, $draftRun['details']['round'], $draftRun['details']['writer']);
        $this->finishReview('changes_requested');
        $revision = $this->claim('revision');
        $run = $this->stages->current($finding->getId());
        $result = ['opening'=>'This is a formerly rejected introduction.'] + self::TEXT;
        $oldBody = str_replace(self::TEXT['opening'], $result['opening'], $draft['body']);
        self::assertNotSame($draft['body'], $oldBody);
        $fix = ['id'=>(string) Uuid::v7(), 'hint'=>'Clarify the opening.', 'auditVersion'=>6, 'at'=>time(),
            'contentSha256'=>DisclosureStageQueue::gmailContentHash(['body'=>$oldBody] + $draft), 'writer'=>$draft['jobId']];
        $details = $run['details'] + [
            'externalFixHistory'=>[$fix + ['supersededAt'=>time()]],
            'externalFix'=>['id'=>(string) Uuid::v7(), 'auditVersion'=>7, 'contentSha256'=>str_repeat('2', 64)] + $fix,
        ];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        $this->worker->finish($revision, ['state'=>'done', 'result'=>$result]);
        $this->stages->once();
        $blocked = $this->stages->current($finding->getId());
        self::assertSame([4, 'blocked', 'rejected_content'], [$blocked['stage'], $blocked['state'], $blocked['reason']]);
        self::assertNull($this->worker->claim());
    }

    public function testRevisionReopensAResolvedObjectionUntilTheNewTextIsExternallyAudited(): void
    {
        $finding = $this->atFirstReview();
        $run = $this->stages->current($finding->getId());
        $draft = self::getContainer()->get(CaseEmailQueue::class)->draft($finding, $run['details']['round'], $run['details']['writer']);
        $this->finishReview('changes_requested');
        $revision = $this->claim('revision');
        $run = $this->stages->current($finding->getId());
        $rejected = ['opening'=>'This opening was rejected in the external audit.'] + self::TEXT;
        $body = str_replace(self::TEXT['opening'], $rejected['opening'], $draft['body']);
        $fix = ['id'=>(string) Uuid::v7(), 'hint'=>'Clarify the opening.', 'auditVersion'=>6, 'at'=>time(),
            'contentSha256'=>DisclosureStageQueue::gmailContentHash(['body'=>$body] + $draft), 'writer'=>$draft['jobId']];
        $resolved = $fix + ['resolvedAt'=>time(), 'resolvedBy'=>$draft['jobId'], 'approvalAuditVersion'=>7,
            'approvalContentSha256'=>DisclosureStageQueue::gmailContentHash($draft)];
        $this->db->update('disclosure_stage_run', [
            'details'=>ReportRoundCatalog::json($run['details'] + ['externalFixHistory'=>[$resolved]]),
        ], ['id'=>$run['id']]);
        $this->worker->finish($revision, ['state'=>'done', 'result'=>$rejected]);
        $this->stages->once();
        $blocked = $this->stages->current($finding->getId());
        self::assertSame([4, 'blocked', 'rejected_content'], [$blocked['stage'], $blocked['state'], $blocked['reason']]);
        self::assertSame($fix, $blocked['details']['externalFix'] ?? null);
        self::assertSame([$resolved], $blocked['details']['externalFixHistory']);

        self::getContainer()->get(ReportRoundService::class)->act($finding, $blocked['details']['round'], 'edit', '',
            $blocked['details']['writer'], null, ['opening'=>'Please see the updated report.'] + self::TEXT, false, '');
        $this->stages->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($blocked));
        $this->stages->once();
        $this->finishReview('approved');
        $this->stages->once();

        $held = $this->stages->current($finding->getId());
        self::assertSame([5, 'waiting', 'external_fix_open'], [$held['stage'], $held['state'], $held['reason']]);
        self::assertArrayNotHasKey('gmailApproved', $held['details']);
        try {
            $this->stages->change($finding->getId(), 'gmail');
            self::fail('The reopened objection requires a new external audit.');
        } catch (\DomainException $error) {
            self::assertSame('external_fix_open', $error->getMessage());
        }
        self::assertSame($held, $this->stages->current($finding->getId()));
        $options = $this->auditOptions($held, 'external_fix_open') + ['--yes'=>true];
        self::assertNotSame($fix['contentSha256'], $options['--content-sha256']);
        unset($options['--verdict']);
        $approve = new CommandTester($this->console->find('app:stages:gmail-approve-exact'));
        self::assertSame(Command::SUCCESS, $approve->execute($options), $approve->getDisplay());
        $this->auditOptions($this->stages->current($finding->getId()), 'pending');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAdvanceToGmailReadyChecksPreviouslyRejectedContent(bool $rejected): void
    {
        $finding = $this->atFirstReview();
        $this->finishReview('approved');
        $run = $this->stages->current($finding->getId());
        self::assertSame([5, 'running'], [$run['stage'], $run['state']]);
        $draft = $this->stages->reviewedEmail($run, $finding);
        $history = [...$run['history'], ['reviewDecision'=>['source'=>'external_audit', 'verdict'=>'fix', 'auditVersion'=>6,
            'contentSha256'=>$rejected ? DisclosureStageQueue::gmailContentHash($draft) : str_repeat('1', 64)]]];
        $this->db->update('disclosure_stage_run', ['history'=>ReportRoundCatalog::json($history)], ['id'=>$run['id']]);
        $this->stages->once();
        $current = $this->stages->current($finding->getId());
        self::assertSame($rejected ? [5, 'blocked', 'rejected_content'] : [5, 'waiting', 'external_fix_open'],
            [$current['stage'], $current['state'], $current['reason']]);
        self::assertArrayNotHasKey('gmailDispatch', $current['details']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAdvanceFromRejectedContentInStageFiveReviewsTheNewEdit(bool $alreadyBlocked): void
    {
        $finding = $this->atFirstReview();
        $this->finishReview('approved');
        $run = $this->stages->current($finding->getId());
        $draft = $this->stages->reviewedEmail($run, $finding);
        $hash = DisclosureStageQueue::gmailContentHash($draft);
        $history = [...$run['history'], ['reviewDecision'=>['source'=>'external_audit', 'verdict'=>'fix', 'auditVersion'=>6,
            'contentSha256'=>$hash]]];
        $this->db->update('disclosure_stage_run', ['history'=>ReportRoundCatalog::json($history)] + ($alreadyBlocked
            ? ['state'=>'blocked', 'reason'=>'rejected_content'] : []), ['id'=>$run['id']]);
        if (!$alreadyBlocked) $this->stages->once();
        $blocked = $this->stages->current($finding->getId());
        self::assertSame([5, 'blocked', 'rejected_content'], [$blocked['stage'], $blocked['state'], $blocked['reason']]);
        if (!$alreadyBlocked) self::assertSame($hash, $blocked['details']['externalFix']['contentSha256'] ?? null);

        self::getContainer()->get(ReportRoundService::class)->act($finding, $blocked['details']['round'], 'edit', '',
            $blocked['details']['writer'], null, ['opening'=>'Please see the updated report.'] + self::TEXT, false, '');
        $advanced = $this->stages->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($blocked));
        self::assertSame([4, 5, 'running', null], [$advanced['stage'], $advanced['target'], $advanced['state'], $advanced['reason']]);
        self::assertNotSame($blocked['details']['writer'], $advanced['details']['writer']);
        self::assertArrayNotHasKey('review', $advanced['details']);
        self::assertSame($hash, $advanced['details']['externalFix']['contentSha256']);
        $this->stages->once();
        $this->finishReview('approved');
        $this->stages->once();

        $held = $this->stages->current($finding->getId());
        self::assertSame([5, 'waiting', 'external_fix_open'], [$held['stage'], $held['state'], $held['reason']]);
        self::assertArrayNotHasKey('gmailApproved', $held['details']);
        self::assertNotSame($hash, $this->auditOptions($held, 'external_fix_open')['--content-sha256']);
    }

    public function testGmailApprovalWithoutRevisionChecksPreviouslyRejectedContent(): void
    {
        $finding = $this->atFirstReview();
        $this->finishReview('approved');
        $this->stages->once();
        $run = $this->stages->current($finding->getId());
        $options = $this->auditOptions($run, 'gmail_ready');
        $history = [...$run['history'], ['reviewDecision'=>['source'=>'external_audit', 'verdict'=>'fix', 'auditVersion'=>6,
            'contentSha256'=>$options['--content-sha256']]]];
        $this->db->update('disclosure_stage_run', ['history'=>ReportRoundCatalog::json($history)], ['id'=>$run['id']]);
        $waiting = $this->stages->current($finding->getId());

        try {
            $this->stages->change($finding->getId(), 'gmail');
            self::fail('An earlier rejection must block Gmail approval.');
        } catch (\DomainException $error) {
            self::assertSame('rejected_content', $error->getMessage());
        }
        self::assertSame($waiting, $this->stages->current($finding->getId()));
    }

    #[TestWith(['review_decision'])]
    #[TestWith(['gmail_ready'])]
    public function testStaleWaitingRetryRedraftsAnUnavailableRevision(string $checkpoint): void
    {
        [$finding, $run] = $this->atStaleRetryCheckpoint($checkpoint);
        $this->db->update('ai_text_round', ['state'=>'superseded'], ['id'=>$run['details']['round']]);

        $display = $this->staleRetry(['--reason'=>'stale', '--host'=>[self::HOST], '--yes'=>true]);
        self::assertStringContainsString($checkpoint.' revision_unavailable', $display);
        $retried = $this->stages->current($finding->getId());
        self::assertSame([$run['id'], 3, 'running', null, $run['target']],
            [$retried['id'], $retried['stage'], $retried['state'], $retried['reason'], $retried['target']]);
        self::assertSame($run['details']['writer'], $retried['details']['redraftOf']);
        self::assertArrayNotHasKey('round', $retried['details']);
        self::assertArrayNotHasKey('gmailApproved', $retried['details']);
        $this->stages->once();
        self::assertSame('writer', $this->claim('writer')['kind']);
    }

    public function testStaleWaitingRetryRebasesAnOutdatedCaseBasis(): void
    {
        [$finding, $run] = $this->atStaleRetryCheckpoint('review_decision');
        $oldBasis = str_repeat('a', 64);
        $this->db->update('disclosure_stage_run', ['basis'=>$oldBasis], ['id'=>$run['id']]);

        $display = $this->staleRetry(['--reason'=>'stale', '--host'=>[self::HOST], '--yes'=>true]);
        self::assertStringContainsString('review_decision basis_changed', $display);
        $retried = $this->stages->current($finding->getId());
        self::assertSame([3, 'running', $run['basis']], [$retried['stage'], $retried['state'], $retried['basis']]);
        self::assertSame($oldBasis, $retried['details']['pilotRetries']['stale']['from']);
        self::assertSame('superseded', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$run['details']['round']]));
    }

    #[TestWith(['review_decision', false])]
    #[TestWith(['review_decision', true])]
    #[TestWith(['gmail_ready', false])]
    public function testStaleWaitingRetryRefusesACurrentBasis(string $checkpoint, bool $olderFix): void
    {
        [$finding, $run] = $this->atStaleRetryCheckpoint($checkpoint);
        if ($olderFix) {
            $created = (int)$this->db->fetchOne('SELECT created_at FROM ai_text_job WHERE id=?', [$run['details']['writer']]);
            $run['details']['externalFix'] = ['auditVersion'=>9, 'at'=>$created - 1,
                'contentSha256'=>str_repeat('a', 64), 'writer'=>(string)Uuid::v7()];
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'])], ['id'=>$run['id']]);
        }

        $display = $this->staleRetry(['--reason'=>'stale', '--host'=>[self::HOST], '--yes'=>true], Command::FAILURE);
        self::assertStringContainsString('basis_current', $display);
        self::assertSame($run, $this->stages->current($finding->getId()));
        self::assertStringNotContainsString($run['id'], $this->staleRetry(['--list-stale'=>true]));
    }

    #[TestWith(['review_decision', false])]
    #[TestWith(['review_decision', true])]
    #[TestWith(['gmail_ready', true])]
    public function testStaleWaitingRetryRetainsTheLaterExternalFix(string $checkpoint, bool $storedOk): void
    {
        [$finding, $run] = $this->atStaleRetryCheckpoint($checkpoint);
        $snapshot = $this->stages->gmailAuditSnapshot(self::HOST, $run['id']);
        $details = $run['details'];
        $created = (int)$this->db->fetchOne('SELECT created_at FROM ai_text_job WHERE id=?', [$details['writer']]);
        // For an old approval, rely on the audit version even when the timestamps have the same precision.
        $fix = ['id'=>(string)Uuid::v7(), 'hint'=>'Clarify the scope.', 'auditVersion'=>9, 'at'=>$created + (int)!$storedOk,
            'contentSha256'=>str_repeat('a', 64), 'writer'=>(string)Uuid::v7()];
        $details['externalFix'] = $fix;
        if ($storedOk && $checkpoint === 'review_decision') {
            $details['reviewDecision'] = ['source'=>'external_audit', 'verdict'=>'ok', 'auditVersion'=>8,
                'runId'=>$run['id'], 'writer'=>$details['writer'], 'contentSha256'=>$snapshot['content_sha256']];
        }
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        if ($checkpoint === 'review_decision') {
            $options = $this->auditOptions($this->stages->current($finding->getId()));
            self::assertSame('external_fix_open', $this->decide($options + ['--yes'=>true], Command::FAILURE)['code']);
        }

        $display = $this->staleRetry(['--reason'=>'stale', '--host'=>[self::HOST], '--yes'=>true]);
        self::assertStringContainsString($checkpoint.' external_fix_open', $display);
        $retried = $this->stages->current($finding->getId());
        self::assertSame([3, 'running', $fix], [$retried['stage'], $retried['state'], $retried['details']['externalFix']]);
        $this->stages->once();
        self::assertSame($fix['hint'], $this->claim('writer')['input']['review']['feedback']);
    }

    #[TestWith(['review_decision', 'pending', 'gmail_attempt_in_flight'])]
    #[TestWith(['gmail_ready', 'pending', 'gmail_attempt_in_flight'])]
    #[TestWith(['gmail_ready', 'verified', 'gmail_draft_created'])]
    public function testStaleWaitingRetryRefusesABoundGmailAttempt(string $checkpoint, string $state, string $refusal): void
    {
        [$finding, $run] = $this->atStaleRetryCheckpoint($checkpoint);
        $this->db->update('ai_text_round', ['state'=>'superseded'], ['id'=>$run['details']['round']]);
        $this->recordStaleRetryGmailAttempt($run, $state);

        $display = $this->staleRetry(['--reason'=>'stale', '--host'=>[self::HOST], '--yes'=>true], Command::FAILURE);
        self::assertStringContainsString($refusal, $display);
        self::assertStringNotContainsString($run['id'], $this->staleRetry(['--list-stale'=>true]));
        self::assertSame($run, $this->stages->current($finding->getId()));
    }

    public function testStaleWaitingRetryKeepsASafelyRejectedAttemptAsHistory(): void
    {
        [$finding, $run] = $this->atStaleRetryCheckpoint('gmail_ready');
        $this->db->update('ai_text_round', ['state'=>'superseded'], ['id'=>$run['details']['round']]);
        $this->recordStaleRetryGmailAttempt($run, 'rejected');

        $this->staleRetry(['--reason'=>'stale', '--host'=>[self::HOST], '--yes'=>true]);
        $retried = $this->stages->current($finding->getId());
        self::assertSame([3, 'running'], [$retried['stage'], $retried['state']]);
        self::assertTrue(Uuid::isValid($retried['details']['gmailAttemptId']));
        self::assertNotSame($run['id'], $retried['details']['gmailAttemptId']);
        self::assertSame('rejected', $this->db->fetchOne('SELECT state FROM gmail_draft_attempt WHERE attempt_id=?', [$run['id']]));
    }

    public function testStaleWaitingListOnlyReadsEvenWithYes(): void
    {
        [$finding, $run] = $this->atStaleRetryCheckpoint('review_decision');
        $this->db->update('ai_text_job', ['state'=>'superseded'], ['id'=>$run['details']['writer']]);

        $this->db->executeStatement('PRAGMA query_only=ON');
        try {
            $display = $this->staleRetry(['--list-stale'=>true, '--yes'=>true]);
        } finally {
            $this->db->executeStatement('PRAGMA query_only=OFF');
        }
        self::assertStringContainsString(self::HOST.' '.$run['id'].' review_decision revision_unavailable', $display);
        self::assertSame($run, $this->stages->current($finding->getId()));
        self::assertSame('open', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$run['details']['round']]));
    }

    #[TestWith(['B3', 'pending', 'gmail_attempt_in_flight'])]
    #[TestWith(['B1', 'verified', 'gmail_draft_created'])]
    public function testAuditFixRefusesGmailAttemptsRecordedAfterPreview(string $blocker, string $state, string $refusal): void
    {
        [$finding, $run] = $this->atStaleRetryCheckpoint('review_decision');
        $hint = tempnam(APP_TEST_ROOT, 'fix-');
        file_put_contents($hint, 'Clarify the opening.');
        $options = ['--verdict'=>'fix', '--fix-hint-file'=>$hint, '--blocker'=>[$blocker]] + $this->auditOptions($run);
        self::assertSame('preview', $this->decide($options, Command::SUCCESS)['status']);
        self::assertArrayNotHasKey('gmailDispatch', $run['details']);
        $this->recordStaleRetryGmailAttempt(['id'=>(string)Uuid::v7()] + $run, $state);

        self::assertSame($refusal, $this->decide($options + ['--yes'=>true], Command::FAILURE)['code']);
        self::assertSame($run, $this->stages->current($finding->getId()));
        self::assertSame('open', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$run['details']['round']]));
    }

    public function testAuditFixRefusesADraftReceiptSyncedForADuplicateAfterPreview(): void
    {
        [$finding, $run] = $this->atStaleRetryCheckpoint('review_decision');
        $duplicate = self::getContainer()->get(FindingService::class)->createFinding('https://'.self::HOST.'/duplicate')->getId();
        $details = $run['details'] + ['duplicates'=>[$duplicate=>['findingId'=>$duplicate]], 'replaceOf'=>['attemptId'=>$run['id']]];
        $this->db->update('disclosure_stage_run', ['target'=>4, 'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        $run = $this->stages->current($finding->getId());
        $hint = tempnam(APP_TEST_ROOT, 'fix-');
        file_put_contents($hint, 'Clarify the opening.');
        $options = ['--verdict'=>'fix', '--fix-hint-file'=>$hint] + $this->auditOptions($run);
        self::assertSame('preview', $this->decide($options, Command::SUCCESS)['status']);

        $receipt = str_repeat('a', 64);
        $this->db->insert('gmail_sync_receipt', ['id'=>$receipt, 'account'=>'fixture@example.test', 'finding_id'=>$duplicate,
            'draft_id'=>'fixture-draft', 'status'=>'draft']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
        self::assertSame('gmail_draft_created', $this->decide($options + ['--yes'=>true], Command::FAILURE)['code']);
        self::assertSame($run, $this->stages->current($finding->getId()));
        self::assertSame('open', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$run['details']['round']]));

        $this->db->update('gmail_sync_receipt', ['status'=>'sent'], ['id'=>$receipt]);
        self::assertSame('applied', $this->decide($options + ['--yes'=>true], Command::SUCCESS)['status']);
        $retry = $this->stages->current($finding->getId());
        self::assertSame([3, 4, 'running', $details['replaceOf']], [$retry['stage'], $retry['target'], $retry['state'], $retry['details']['replaceOf']]);
    }

    public function testAuditDecisionOrdersFixesByWriterRevision(): void
    {
        [$finding, $original] = $this->atStaleRetryCheckpoint('review_decision');
        $firstAudit = $this->auditOptions($original);
        $hint = tempnam(APP_TEST_ROOT, 'fix-');
        file_put_contents($hint, 'Clarify the opening.');
        $this->decide(['--audit-version'=>'902', '--verdict'=>'fix', '--fix-hint-file'=>$hint] + $firstAudit + ['--yes'=>true], Command::SUCCESS);
        $this->stages->once();
        $this->worker->finish($this->claim('writer'), ['state'=>'done', 'result'=>['opening'=>'Please review this updated report.'] + self::TEXT]);
        $this->stages->once();
        $this->stages->once();
        $this->finishReview('missing_context');
        $current = $this->stages->current($finding->getId());
        $options = $this->auditOptions($current);

        self::assertSame('run_changed', $this->decide($firstAudit + ['--yes'=>true], Command::FAILURE)['code']);
        self::assertSame('preview', $this->decide($options, Command::SUCCESS)['status']);
        self::assertSame($current, $this->stages->current($finding->getId()));
        $details = $current['details'];
        $details['externalFix']['writer'] = $current['details']['writer'];
        $details['writer'] = $original['details']['writer'];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$current['id']]);
        $older = $this->stages->current($finding->getId());
        self::assertSame('external_fix_open', $this->decide(['--audit-version'=>'903', '--revision'=>DisclosureStageQueue::revision($older)] + $options, Command::FAILURE)['code']);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($current['details'])], ['id'=>$current['id']]);

        self::assertSame('gmail_ready', $this->decide($options + ['--yes'=>true], Command::SUCCESS)['reason']);
        $ready = $this->stages->current($finding->getId());
        self::assertArrayNotHasKey('externalFix', $ready['details']);
        self::assertSame($options['--content-sha256'], DisclosureStageQueue::gmailContentHash($this->stages->reviewedEmail($ready, $finding)));
        $gmail = new CommandTester($this->console->find('app:stages:gmail-approve-exact'));
        $approval = $this->auditOptions($ready, 'gmail_ready');
        unset($approval['--verdict']);
        self::assertSame(Command::SUCCESS, $gmail->execute($approval + ['--yes'=>true]), $gmail->getDisplay());
    }

    public function testStageFiveExternalFixAuditResolvesTheObjection(): void
    {
        [$run, $options] = $this->atStageFiveExternalFix();
        $preview = $this->decide($options, Command::SUCCESS);
        self::assertSame(['preview', 5, 'waiting', 'gmail_ready'],
            [$preview['status'], $preview['stage'], $preview['state'], $preview['reason']]);
        self::assertSame($run, $this->stages->current($run['finding_id']));

        $this->decide($options + ['--yes'=>true], Command::SUCCESS);
        $ready = $this->stages->current($run['finding_id']);
        self::assertSame([5, 'waiting', 'gmail_ready'], [$ready['stage'], $ready['state'], $ready['reason']]);
        self::assertArrayNotHasKey('externalFix', $ready['details']);
        self::assertArrayNotHasKey('gmailApproved', $ready['details']);
        $resolved = end($ready['details']['externalFixHistory']);
        self::assertSame($run['details']['externalFix'], array_intersect_key($resolved, $run['details']['externalFix']));
        self::assertArrayHasKey('resolvedAt', $resolved);
        self::assertSame([$run['details']['writer'], (int)$options['--audit-version'], $options['--content-sha256']],
            [$resolved['resolvedBy'], $resolved['approvalAuditVersion'], $resolved['approvalContentSha256']]);
        self::assertSame($options['--content-sha256'], $this->auditOptions($ready, 'gmail_ready')['--content-sha256']);
    }

    #[TestWith(['revision', 'run_changed'])]
    #[TestWith(['same_writer', 'external_fix_open'])]
    #[TestWith(['content-sha256', 'gmail_content_changed'])]
    public function testStageFiveExternalFixAuditRefusesStaleBindings(string $binding, string $refusal): void
    {
        [$run, $options, $previous] = $this->atStageFiveExternalFix();
        if ($binding === 'same_writer') {
            $details = $run['details'];
            $details['externalFix']['writer'] = $details['writer'];
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
            $run = $this->stages->current($run['finding_id']);
            $options = $this->auditOptions($run, 'external_fix_open');
        } else {
            $options['--'.$binding] = $previous['--'.$binding];
        }
        // A higher audit version cannot make an old, unchanged or mismatched revision current.
        $decision = $this->decide(['--audit-version'=>'903', '--yes'=>true] + $options, Command::FAILURE);
        self::assertSame($refusal, $decision['code']);
        self::assertSame($run, $this->stages->current($run['finding_id']));
    }

    public function testStageFiveExternalFixAuditQueuesAnotherRedraft(): void
    {
        [$run, $options] = $this->atStageFiveExternalFix();
        $hint = tempnam(APP_TEST_ROOT, 'fix-');
        $feedback = 'Clarify the closing. The previous audit mentioned "B1".';
        file_put_contents($hint, $feedback);
        $decision = $this->decide(['--verdict'=>'fix', '--fix-hint-file'=>$hint, '--blocker'=>['B3', 'B8'], '--yes'=>true] + $options, Command::SUCCESS);
        self::assertSame([3, 'running', null], [$decision['stage'], $decision['state'], $decision['reason']]);
        $retry = $this->stages->current($run['finding_id']);
        self::assertSame($run['details']['writer'], $retry['details']['redraftOf']);
        self::assertSame($options['--content-sha256'], $retry['details']['externalFix']['contentSha256']);
        $superseded = end($retry['details']['externalFixHistory']);
        self::assertSame($run['details']['externalFix'], array_intersect_key($superseded, $run['details']['externalFix']));
        self::assertArrayHasKey('supersededAt', $superseded);
        $this->stages->once();
        self::assertSame($feedback, $this->claim('writer')['input']['review']['feedback']);
    }

    #[TestWith(['pending', 'gmail_attempt_in_flight'])]
    #[TestWith(['verified', 'gmail_draft_created'])]
    #[TestWith(['receipt', 'gmail_draft_created'])]
    public function testStageFiveExternalFixAuditRefusesGmailStateAddedAfterPreview(string $state, string $refusal): void
    {
        [$run, $options] = $this->atStageFiveExternalFix();
        self::assertSame('preview', $this->decide($options, Command::SUCCESS)['status']);
        if ($state === 'receipt') {
            $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('a', 64), 'account'=>'fixture@example.test',
                'finding_id'=>$run['finding_id'], 'draft_id'=>'fixture-draft', 'status'=>'draft']);
        } else {
            $this->recordStaleRetryGmailAttempt($run, $state);
        }

        self::assertSame($refusal, $this->decide($options + ['--yes'=>true], Command::FAILURE)['code']);
        self::assertSame($run, $this->stages->current($run['finding_id']));
    }

    private function atStageFiveExternalFix(): array
    {
        [$finding, $original] = $this->atStaleRetryCheckpoint('review_decision');
        $budgetId = self::getContainer()->get(DisclosureBudget::class)->create(1000000);
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.budgetId',?) WHERE id=?",
            [$budgetId, $original['id']]);
        $previous = $this->auditOptions($this->stages->current($finding->getId()));
        $hint = tempnam(APP_TEST_ROOT, 'fix-');
        file_put_contents($hint, 'Clarify the opening.');
        $retry = new CommandTester($this->console->find('app:disclosure:retry'));
        self::assertSame(Command::SUCCESS, $retry->execute(['--reason'=>'redraft', '--host'=>[self::HOST],
            '--audit-version'=>'902', '--fix-hint-file'=>$hint, '--yes'=>true], ['interactive'=>false]), $retry->getDisplay());
        $this->stages->once();
        $writer = $this->claim('writer');
        self::assertSame('Clarify the opening.', $writer['input']['review']['feedback']);
        $this->worker->finish($writer, ['state'=>'done', 'result'=>['opening'=>'Please review this updated report.'] + self::TEXT]);
        $this->stages->once();
        $this->stages->once();
        $this->finishReview('approved');
        $this->stages->once();

        $held = $this->stages->current($finding->getId());
        self::assertSame([5, 'waiting', 'external_fix_open'], [$held['stage'], $held['state'], $held['reason']]);
        self::assertSame($original['details']['writer'], $held['details']['externalFix']['writer']);
        $options = $this->auditOptions($held, 'external_fix_open');
        self::assertNotSame($previous['--content-sha256'], $options['--content-sha256']);
        return [$held, $options, $previous];
    }

    public function testWaitingReviewRetryUsesTheCurrentApprovedStyle(): void
    {
        foreach (['20261124010000', '20261124090000', '20261124110000', '20261125120808'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }
        $styles = self::getContainer()->get(EmailWritingProfileService::class);
        $profile = $styles->save(['action'=>'create', 'name'=>'Fixture Style', 'instructions'=>'Keep sentences short.']);
        $styles->setDefault($profile['id'], $profile['revision'], $styles->defaultSelection()['revision']);
        [$finding, $before] = $this->atStaleRetryCheckpoint('review_decision');
        $scope = ['--reason'=>'review_decision', '--host'=>[self::HOST], '--run-id'=>$before['id']];
        self::assertStringContainsString('review_retry_not_eligible', $this->staleRetry($scope, Command::FAILURE));
        $edit = ['action'=>'update', 'profileId'=>$profile['id'], 'name'=>$profile['name']];
        $second = $styles->save($edit + ['revision'=>1, 'instructions'=>'Prefer simple words.']);
        $this->db->executeStatement('PRAGMA query_only=ON');
        try {
            $preview = json_decode($this->staleRetry($scope), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            $this->db->executeStatement('PRAGMA query_only=OFF');
        }
        self::assertSame(['preview', 'redraft', 'config_changed'], [$preview['status'], $preview['action'], $preview['cause']]);
        self::assertSame($before, $this->stages->current($finding->getId()));
        $this->staleRetry($scope + ['--yes'=>true], Command::INVALID);
        $approved = $styles->save($edit + ['revision'=>$second['revision'], 'instructions'=>'Write short paragraphs.']);
        self::assertStringContainsString('run_changed', $this->staleRetry($scope + ['--yes'=>true, '--revision'=>$preview['revision']], Command::FAILURE));
        $preview = json_decode($this->staleRetry($scope), true, flags: JSON_THROW_ON_ERROR);
        $this->staleRetry($scope + ['--yes'=>true, '--revision'=>$preview['revision']]);
        self::assertSame('superseded', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$before['details']['round']]));
        $this->stages->once();
        $writer = $this->claim('writer');
        self::assertSame($approved['revision'], $writer['config']['writingStyle']['revision']);
        self::assertSame($before['details']['writer'], $writer['config']['retryOf']);
    }

    public function testWaitingReviewRetryReevaluatesBelegWithoutAWriterDraft(): void
    {
        $finding = $this->enqueueFixture();
        $this->stages->once();
        $this->stages->once();
        $current = $this->stages->current($finding->getId());
        self::assertSame(3, $current['stage']);
        self::assertArrayNotHasKey('writer', $current['details']);
        $details = $current['details'] + ['lint'=>[['rule'=>'BELEG']], 'pilotRetries'=>['redraft'=>['at'=>time()]]];
        $this->db->update('disclosure_stage_run', ['stage'=>4, 'state'=>'waiting', 'reason'=>'review_decision',
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$current['id']]);
        $before = $this->stages->current($finding->getId());
        $scope = ['--reason'=>'review_decision', '--host'=>[self::HOST]];
        $preview = json_decode($this->staleRetry($scope), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['preview', 'BELEG', 3], [$preview['status'], $preview['cause'], $preview['stage']]);
        self::assertSame($before, $this->stages->current($finding->getId()));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        $this->staleRetry($scope + ['--yes'=>true, '--revision'=>$preview['revision']]);
        $this->stages->once();
        $this->claim('writer');
        self::assertArrayNotHasKey('lint', $this->stages->current($finding->getId())['details']);
    }

    public function testWaitingReviewRetryKeepsAWriterWhenBelegClears(): void
    {
        [$finding, $run] = $this->atStaleRetryCheckpoint('review_decision');
        $details = $run['details'] + ['lint'=>[['rule'=>'BELEG']]];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        $scope = ['--reason'=>'review_decision', '--host'=>[self::HOST]];
        $preview = json_decode($this->staleRetry($scope), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['review', 'clear'], [$preview['action'], $preview['lint_status']]);
        $this->staleRetry($scope + ['--yes'=>true, '--revision'=>$preview['revision']]);
        $retry = $this->stages->current($finding->getId());
        self::assertSame([4, 'running', $details['writer']], [$retry['stage'], $retry['state'], $retry['details']['writer']]);
        self::assertArrayNotHasKey('lint', $retry['details']);
    }

    #[TestWith(['pending', 'gmail_attempt_in_flight'])]
    #[TestWith(['verified', 'gmail_draft_created'])]
    public function testWaitingReviewRetryRefusesGmailStateAfterPreview(string $state, string $refusal): void
    {
        [$finding, $run] = $this->atStaleRetryCheckpoint('review_decision');
        $details = $run['details'] + ['lint'=>[['rule'=>'BELEG']]];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        $before = $this->stages->current($finding->getId());
        $scope = ['--reason'=>'review_decision', '--host'=>[self::HOST]];
        $preview = json_decode($this->staleRetry($scope), true, flags: JSON_THROW_ON_ERROR);
        $this->recordStaleRetryGmailAttempt($run, $state);
        self::assertStringContainsString($refusal, $this->staleRetry($scope, Command::FAILURE));
        self::assertStringContainsString($refusal, $this->staleRetry($scope + ['--yes'=>true, '--revision'=>$preview['revision']], Command::FAILURE));
        self::assertSame($before, $this->stages->current($finding->getId()));
    }

    private function atStaleRetryCheckpoint(string $checkpoint): array
    {
        $finding = $this->atReviewDecision('missing_context');
        $run = $this->stages->current($finding->getId());
        if ($checkpoint === 'gmail_ready') {
            $this->decide($this->auditOptions($run) + ['--yes'=>true], Command::SUCCESS);
            $run = $this->stages->current($finding->getId());
        }
        self::assertSame(['waiting', $checkpoint], [$run['state'], $run['reason']]);
        return [$finding, $run];
    }

    private function recordStaleRetryGmailAttempt(array $run, string $state): void
    {
        $this->db->insert('gmail_draft_attempt', [
            'attempt_id'=>$run['id'], 'case_key'=>'fixture', 'finding_id'=>$run['finding_id'], 'account'=>'fixture@example.test',
            'fingerprint'=>'fixture', 'language'=>'en', 'content_sha256'=>str_repeat('a', 64), 'recipient'=>'security@'.self::HOST,
            'subject'=>'Fixture', 'state'=>$state, 'safe_to_retry'=>(int)($state === 'rejected'),
            'draft_id'=>$state === 'verified' ? 'fixture-draft' : null, 'message_id'=>$state === 'verified' ? 'fixture-message' : null,
            'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM),
        ]);
    }

    private function staleRetry(array $options, int $exitCode = Command::SUCCESS): string
    {
        $retry = new CommandTester($this->console->find('app:disclosure:retry'));
        self::assertSame($exitCode, $retry->execute($options, ['interactive'=>false]), $retry->getDisplay());
        return $retry->getDisplay();
    }

    #[TestWith(['redraft', 'gmail_ready'])]
    #[TestWith(['redraft', 'rejected_content'])]
    #[TestWith(['stale', 'stale'])]
    #[TestWith(['research_again', 'gmail_ready'])]
    public function testRetryReopensAnInvalidResolutionFromBeforeTheUpgrade(string $reason, string $stop): void
    {
        $finding = $this->atReviewDecision('missing_context');
        $id = $finding->getId();
        [$run, $rejectedHash] = $this->seedInvalidAuditResolution($finding, $stop);
        if ($stop === 'gmail_ready') {
            try {
                $this->stages->change($id, 'gmail', revision: DisclosureStageQueue::revision($run));
                self::fail('Audit 8 approved a previously rejected hash.');
            } catch (\DomainException $error) {
                self::assertSame('rejected_content', $error->getMessage());
            }
        }

        $preview = $this->stages->pilotRetryPreview($reason, self::HOST);
        self::assertSame([$run['id']], array_keys($preview));
        self::assertSame(1, $this->stages->retryPilot($reason, $preview, self::HOST));
        $retry = $this->stages->current($id);
        self::assertSame($rejectedHash, $retry['details']['externalFix']['contentSha256'] ?? null);
        self::assertArrayNotHasKey('gmailApproved', $retry['details']);
        if ($reason === 'research_again') {
            self::assertSame(1, $retry['stage']);
            $this->stages->once();
            $this->stages->once();
        }
        $this->stages->once();
        $writer = $this->claim('writer');
        self::assertSame($retry['details']['externalFix']['hint'], $writer['input']['review']['feedback']);
        $this->worker->finish($writer, ['state'=>'done', 'result'=>['opening'=>'Please review report Z.'] + self::TEXT]);
        $this->stages->once();
        $this->stages->once();
        $this->finishReview('approved');
        $this->stages->once();

        $held = $this->stages->current($id);
        self::assertSame([5, 'waiting', 'external_fix_open'], [$held['stage'], $held['state'], $held['reason']]);
        try {
            $this->stages->change($id, 'gmail');
            self::fail('A local review cannot resolve the external objection.');
        } catch (\DomainException $error) {
            self::assertSame('external_fix_open', $error->getMessage());
        }
        self::assertArrayNotHasKey('gmailApproved', $this->stages->current($id)['details']);
        $options = ['--audit-version'=>'9'] + $this->auditOptions($held, 'external_fix_open') + ['--yes'=>true];
        self::assertNotSame($rejectedHash, $options['--content-sha256']);
        unset($options['--verdict']);
        $approve = new CommandTester($this->console->find('app:stages:gmail-approve-exact'));
        self::assertSame(Command::SUCCESS, $approve->execute($options), $approve->getDisplay());
        $this->auditOptions($this->stages->current($id), 'pending');
        if ($reason === 'redraft' && $stop === 'gmail_ready') {
            // A valid exact approval from an older release may have no matching resolution in history.
            $pending = $this->stages->current($id);
            $details = $pending['details'];
            $details['externalFixHistory'] = $run['details']['externalFixHistory'];
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
            $this->auditOptions($this->stages->current($id), 'pending');
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAuditDecisionForTheNewWriterAllowsNormalGmailApproval(bool $legacyHistory): void
    {
        $finding = $this->atReviewDecision('missing_context');
        $id = $finding->getId();
        [$original] = $this->seedInvalidAuditResolution($finding, 'gmail_ready');
        $preview = $this->stages->pilotRetryPreview('redraft', self::HOST);
        self::assertSame(1, $this->stages->retryPilot('redraft', $preview, self::HOST));
        $this->stages->once();
        $this->worker->finish($this->claim('writer'), ['state'=>'done', 'result'=>['opening'=>'Please review report Z.'] + self::TEXT]);
        $this->stages->once();
        $this->stages->once();
        $this->finishReview('missing_context');

        $options = $this->auditOptions($this->stages->current($id));
        $this->decide(['--audit-version'=>'9', '--yes'=>true] + $options, Command::SUCCESS);
        $ready = $this->stages->current($id);
        if ($legacyHistory) {
            $details = $ready['details'];
            $details['externalFixHistory'] = $original['details']['externalFixHistory'];
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$ready['id']]);
            $ready = $this->stages->current($id);
        }
        $this->auditOptions($ready, 'gmail_ready');
        $pending = $this->stages->change($id, 'gmail', revision: DisclosureStageQueue::revision($ready));
        self::assertSame(self::GMAIL_ACCOUNT, $pending['details']['gmailApproved']);
        self::assertArrayNotHasKey('externalFix', $pending['details']);
    }

    public function testGmailBatchBindsTheDisplayedAccountBeforeApprovalAndExecution(): void
    {
        $account = self::GMAIL_ACCOUNT;
        $container = self::getContainer();
        $container->get(SettingsService::class)->save(['gmail.auto_mutations'=>'0']);
        $finding = $this->atReviewDecision('missing_context');
        $id = $finding->getId();
        $this->decide(['--yes'=>true] + $this->auditOptions($this->stages->current($id)), Command::SUCCESS);
        $ready = $this->stages->current($id);
        $session = new Session(new MockArraySessionStorage());
        $request = static function (string $path, array $values = []) use ($session): Response {
            $request = Request::create($path, $values ? 'POST' : 'GET', $values);
            $request->setSession($session);
            return self::$kernel->handle($request);
        };
        $page = $request('/ai/workflow?stage=gmail');
        self::assertSame(200, $page->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent(), LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        $form = '//*[@id="workflow-batch"]';
        self::assertSame($account, $xpath->evaluate('string('.$form.'/input[@name="expectedAccount"]/@value)'));
        self::assertStringContainsString($account, $xpath->evaluate('normalize-space('.$form.')'));
        $input = ['_token'=>$xpath->evaluate('string('.$form.'/input[@name="_token"]/@value)'),
            '_board'=>'1', 'selection'=>[$id.':'.DisclosureStageQueue::revision($ready)]];

        self::assertSame(303, $request('/gmail/batch', $input + ['expectedAccount'=>'other@example.invalid'])->getStatusCode());
        self::assertSame($ready, $this->stages->current($id));
        self::assertSame('gmail_account_changed', $session->getFlashBag()->get('disclosure_workflow')[0]['reason']);

        self::assertSame(303, $request('/gmail/batch', $input + ['expectedAccount'=>$account])->getStatusCode());
        $approved = $this->stages->current($id);
        self::assertSame($account, $approved['details']['gmailApproved']);
        // Model a queued approval from a previous account while keeping the worker config fixed.
        $details = array_replace($approved['details'], ['gmailApproved'=>'other@example.invalid']);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$approved['id']]);
        $this->stages->once();
        $refused = $this->stages->current($id);
        self::assertSame(['waiting', 'gmail_ready'], [$refused['state'], $refused['reason']]);
        self::assertArrayNotHasKey('gmailApproved', $refused['details']);
        self::assertArrayNotHasKey('gmailDispatch', $refused['details']);
        self::assertSame('gmail_account_changed', end($refused['history'])['operation']);
        self::assertFalse($container->get(SettingsService::class)->gmailAutoMutationsEnabled());
    }

    #[TestWith(['account_changed'])]
    #[TestWith(['legacy_exact'])]
    #[TestWith(['legacy_batch'])]
    public function testExactGmailApprovalRequiresFreshApprovalForADifferentOrUnprovenAccount(string $scenario): void
    {
        $id = $this->atReviewDecision('missing_context')->getId();
        $this->decide(['--yes'=>true] + $this->auditOptions($this->stages->current($id)), Command::SUCCESS);
        $options = $this->auditOptions($this->stages->current($id), 'gmail_ready') + ['--yes'=>true];
        unset($options['--verdict']);
        $approve = new CommandTester($this->console->find('app:stages:gmail-approve-exact'));
        self::assertSame(Command::SUCCESS, $approve->execute($options), $approve->getDisplay());
        $approved = $this->stages->current($id);
        self::assertSame('batch', $approved['details']['gmail']);
        self::assertSame(self::GMAIL_ACCOUNT, $approved['details']['gmailApproved']['account']);

        if ($scenario !== 'account_changed') {
            $details = $approved['details'];
            if ($scenario === 'legacy_exact') unset($details['gmailApproved']['account']);
            else $details['gmailApproved'] = true;
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$approved['id']]);
        }

        // Start a worker with a fresh container and the same isolated database.
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
        $this->db = $this->entityManager->getConnection();
        $account = $scenario === 'account_changed' ? 'other@example.invalid' : self::GMAIL_ACCOUNT;
        $this->configureGmail($account, configured: true);

        self::assertSame('gmail_account_changed', $this->stages->once()['reason'] ?? null);
        $waiting = $this->stages->current($id);
        self::assertSame([5, 'waiting', 'gmail_ready'], [$waiting['stage'], $waiting['state'], $waiting['reason']]);
        self::assertArrayNotHasKey('gmailApproved', $waiting['details']);
        self::assertArrayNotHasKey('gmailDispatch', $waiting['details']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));

        $approve = new CommandTester($this->console->find('app:stages:gmail-approve-exact'));
        self::assertSame(Command::SUCCESS, $approve->execute(['--revision'=>DisclosureStageQueue::revision($waiting)] + $options), $approve->getDisplay());
        self::assertSame($account, $this->stages->current($id)['details']['gmailApproved']['account']);
    }

    public function testAuditDecisionPreservesARejectionKeptOnlyInThePreviousDecision(): void
    {
        $finding = $this->atReviewDecision('missing_context');
        $run = $this->stages->current($finding->getId());
        $rejection = ['source'=>'external_audit', 'verdict'=>'fix', 'auditVersion'=>6, 'contentSha256'=>str_repeat('a', 64)];
        $details = $run['details'];
        $details['reviewDecision'] = $rejection;
        $details['externalFix'] = ['id'=>(string) Uuid::v7(), 'hint'=>'Revise draft Y.', 'auditVersion'=>7, 'at'=>time(),
            'contentSha256'=>str_repeat('b', 64), 'writer'=>$details['writer']];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);

        $options = $this->auditOptions($this->stages->current($finding->getId()));
        $this->decide($options + ['--yes'=>true], Command::SUCCESS);
        $ready = $this->stages->current($finding->getId());
        self::assertContains($rejection, array_column($ready['history'], 'reviewDecision'));
        $this->auditOptions($ready, 'gmail_ready');
    }

    #[TestWith(['contact_decision', 2, 'waiting', 'contact_decision', 5])]
    #[TestWith(['review_failed', 4, 'blocked', 'review_failed', 5])]
    #[TestWith(['gmail_checkpoint', 4, 'done', null, 4])]
    public function testRetryReopensTheObjectionEvenWhenItKeepsTheWriter(
        string $retry, int $stage, string $state, ?string $reason, int $target,
    ): void {
        $review = null;
        if ($retry === 'review_failed') {
            $finding = $this->atFirstReview();
            $review = $this->claim('review');
            $run = $this->stages->current($finding->getId());
            $this->db->update('disclosure_stage_run', ['state'=>'waiting', 'reason'=>'review_decision'], ['id'=>$run['id']]);
        } else {
            $finding = $this->atReviewDecision('missing_context');
        }
        [$run, $hash] = $this->seedInvalidAuditResolution($finding, 'gmail_ready');
        $this->db->update('disclosure_stage_run', compact('stage', 'state', 'reason', 'target'), ['id'=>$run['id']]);
        if ($review !== null) self::assertSame('refused', $this->worker->finish($review, ['state'=>'refused'])['state']);

        $preview = $this->stages->pilotRetryPreview($retry, self::HOST);
        self::assertSame([$run['id']], array_keys($preview));
        self::assertSame(1, $this->stages->retryPilot($retry, $preview, self::HOST));
        $retried = $this->stages->current($finding->getId());
        self::assertSame($run['details']['writer'], $retried['details']['writer']);
        self::assertSame($hash, $retried['details']['externalFix']['contentSha256'] ?? null);
        self::assertArrayNotHasKey('gmailApproved', $retried['details']);
    }

    private function seedInvalidAuditResolution(Finding $finding, string $stop): array
    {
        $run = $this->stages->current($finding->getId());
        $options = $this->auditOptions($run);
        $snapshot = $this->stages->gmailAuditSnapshot(self::HOST, $run['id']);
        $writer = $run['details']['writer'];
        $hashX = $options['--content-sha256'];
        $fixX = ['id'=>(string) Uuid::v7(), 'hint'=>'Revise draft X.', 'auditVersion'=>6, 'at'=>time(),
            'contentSha256'=>$hashX, 'writer'=>$writer];
        $fixY = ['id'=>(string) Uuid::v7(), 'hint'=>'Revise draft Y.', 'auditVersion'=>7,
            'contentSha256'=>str_repeat('a', 64)] + $fixX;
        // Persist the outcome of audit 8 on 741f10c. It accepted X while only checking the active rejection of Y.
        $details = $run['details'];
        $details['externalFixHistory'] = [$fixX + ['supersededAt'=>time()], $fixY + [
            'resolvedAt'=>time(), 'resolvedBy'=>$writer, 'approvalAuditVersion'=>8, 'approvalContentSha256'=>$hashX,
        ]];
        $details['reviewHash'] = $snapshot['review_hash'];
        $details['reviewDecision'] = ['source'=>'external_audit', 'verdict'=>'ok', 'auditVersion'=>8,
            'host'=>self::HOST, 'runId'=>$run['id'], 'revision'=>$snapshot['revision'], 'writer'=>$writer, 'at'=>time(),
            'contentSha256'=>$hashX, 'routeEvidenceSha256'=>$snapshot['route_evidence_sha256'], 'reviewHash'=>$snapshot['review_hash']];
        $details['budgetId'] ??= self::getContainer()->get(DisclosureBudget::class)->create(25000000);
        $details['pilotGroup'] = 'audit-retry';
        $details['research']['security_txt'] ??= 'fixture-security-txt';
        $this->db->update('disclosure_stage_run', [
            'stage'=>5, 'state'=>$stop === 'gmail_ready' ? 'waiting' : 'blocked', 'reason'=>$stop,
            'details'=>ReportRoundCatalog::json($details),
            'history'=>ReportRoundCatalog::json([...$run['history'], ['stage'=>5, 'state'=>'waiting', 'target'=>5, 'reason'=>'gmail_ready',
                'at'=>time(), 'reviewDecision'=>['source'=>'external_audit', 'verdict'=>'ok', 'auditVersion'=>8]]]),
        ], ['id'=>$run['id']]);
        return [$this->stages->current($finding->getId()), $hashX];
    }

    public function testResumeBlocksAGmailReadyDraftWithAPreviouslyRejectedHash(): void
    {
        $finding = $this->atReviewDecision('missing_context');
        [$ready, $hash] = $this->seedInvalidAuditResolution($finding, 'gmail_ready');
        $deferred = $this->stages->change($finding->getId(), 'defer', revision: DisclosureStageQueue::revision($ready));
        self::assertSame('gmail_ready', $deferred['details']['deferred']['reason']);

        $resumed = $this->stages->change($finding->getId(), 'resume', revision: DisclosureStageQueue::revision($deferred));

        self::assertSame([5, 'blocked', 'rejected_content'], [$resumed['stage'], $resumed['state'], $resumed['reason']]);
        self::assertSame($hash, $resumed['details']['externalFix']['contentSha256']);
        self::assertArrayNotHasKey('gmailApproved', $resumed['details']);
        self::assertArrayNotHasKey('deferred', $resumed['details']);
    }

    public function testOkCannotOverrideTheExactSecondReviewObjection(): void
    {
        $finding = $this->atSecondReviewObjection();
        $run = $this->stages->current($finding->getId());
        $options = $this->auditOptions($run);
        foreach ([[], ['--yes'=>true]] as $confirm) {
            self::assertSame('second_review_open', $this->decide($options + $confirm, Command::FAILURE)['code']);
            self::assertSame($run, $this->stages->current($finding->getId()));
        }

        self::getContainer()->get(ReportRoundService::class)->act($finding, $run['details']['round'], 'edit', '',
            $run['details']['writer'], null, self::TEXT, false, '');
        $this->stages->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($run));
        $this->stages->once();
        $this->finishReview('missing_context');
        $newOptions = $this->auditOptions($this->stages->current($finding->getId()));
        self::assertNotSame($options['--content-sha256'], $newOptions['--content-sha256']);
        self::assertSame('gmail_ready', $this->decide($newOptions + ['--yes'=>true], Command::SUCCESS)['reason']);
    }

    public function testStoredAuditApprovalCannotOverrideTheExactSecondReviewObjection(): void
    {
        $finding = $this->atSecondReviewObjection();
        $run = $this->stages->current($finding->getId());
        $options = $this->auditOptions($run);
        $run['details']['reviewDecision'] = [
            'source'=>'external_audit', 'verdict'=>'ok', 'auditVersion'=>8, 'host'=>self::HOST, 'runId'=>$run['id'],
            'writer'=>$run['details']['writer'], 'reviewHash'=>$run['details']['reviewHash'], 'revision'=>$options['--revision'],
            'contentSha256'=>$options['--content-sha256'], 'routeEvidenceSha256'=>$options['--route-evidence-sha256'],
        ];

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('second_review_open');
        $this->stages->reviewedEmail($run, $finding);
    }

    public function testMxStopReopensTheObjectionResolvedByAnAuditDecision(): void
    {
        $finding = $this->atReviewDecision('missing_context');
        $run = $this->stages->current($finding->getId());
        $fix = ['id'=>(string) Uuid::v7(), 'hint'=>'Die bestätigte Fundstelle benennen.', 'auditVersion'=>7, 'at'=>time(),
            'contentSha256'=>str_repeat('0', 64), 'writer'=>(string) Uuid::v7()];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'] + ['externalFix'=>$fix])],
            ['id'=>$run['id']]);
        $options = $this->auditOptions($this->stages->current($finding->getId()));
        self::assertSame('gmail_ready', $this->decide($options + ['--yes'=>true], Command::SUCCESS)['reason']);
        $ready = $this->stages->current($finding->getId());
        self::assertArrayNotHasKey('externalFix', $ready['details']);
        self::assertArrayNotHasKey('gmailApproved', $ready['details']);

        $this->dnsCache->clear();
        $this->dns->answers[self::HOST][DNS_MX] = [];
        $gmailOptions = $this->auditOptions($ready, 'gmail_ready') + ['--yes'=>true];
        unset($gmailOptions['--verdict']);
        $approve = new CommandTester($this->console->find('app:stages:gmail-approve-exact'));
        self::assertSame(Command::FAILURE, $approve->execute($gmailOptions), $approve->getDisplay());
        self::assertSame('recipient_mx_missing', json_decode($approve->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['code']);
        $held = $this->stages->current($finding->getId());
        self::assertSame([2, 'waiting', 'contact_decision'], [$held['stage'], $held['state'], $held['reason']]);
        self::assertSame($fix, $held['details']['externalFix']);

        $this->dnsCache->clear();
        unset($this->dns->answers[self::HOST]);
        $contact = self::getContainer()->get(ContactRouteService::class)->state($finding);
        $this->stages->saveContactRoute($finding, [
            'mode'=>'manual', 'revision'=>$contact['revision'], 'channel'=>'email', 'destination'=>'disclosure@'.self::HOST,
        ]);
        $this->stages->once();
        $this->stages->once();
        $writer = $this->claim('writer');
        self::assertSame($fix['hint'], $writer['input']['review']['feedback']);
        $this->worker->finish($writer, ['state'=>'done', 'result'=>self::TEXT]);
        $this->stages->once();
        $this->stages->once();
        $this->finishReview('approved');
        $this->stages->once();

        $redrafted = $this->stages->current($finding->getId());
        self::assertSame([5, 'waiting', 'external_fix_open'], [$redrafted['stage'], $redrafted['state'], $redrafted['reason']]);
        $newOptions = $this->auditOptions($redrafted, 'external_fix_open') + ['--yes'=>true];
        unset($newOptions['--verdict']);
        self::assertNotSame($gmailOptions['--content-sha256'], $newOptions['--content-sha256']);
        foreach ([
            'external_fix_open'=>['--audit-version'=>'7'],
            'gmail_content_changed'=>['--content-sha256'=>$gmailOptions['--content-sha256']],
        ] as $code => $oldAudit) {
            self::assertSame(Command::FAILURE, $approve->execute($oldAudit + $newOptions), $approve->getDisplay());
            self::assertSame($code, json_decode($approve->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['code']);
        }
        self::assertSame(Command::SUCCESS, $approve->execute(['--audit-version'=>'9'] + $newOptions), $approve->getDisplay());
        $this->auditOptions($this->stages->current($finding->getId()), 'pending');
    }

    private function enqueueFixture(): Finding
    {
        $container = self::getContainer();
        $findings = $container->get(FindingService::class);
        $finding = $findings->createFinding('https://'.self::HOST.'/fixture', type:'unclassified', expectedEvidence:'FIXTURE');
        $proof = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'FIXTURE']]]);
        $this->entityManager->persist($proof);
        $this->entityManager->flush();
        $findings->assess($finding, 'confirmed');
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual', 'revision'=>'none', 'channel'=>'email', 'destination'=>'security@'.self::HOST,
        ]);
        $this->stages->enqueue($finding, 5, ['gmail_mode'=>'batch']);
        return $finding;
    }

    private function atFirstReview(array $text = self::TEXT): Finding
    {
        $finding = $this->enqueueFixture();
        for ($step = 0; $step < 3; ++$step) $this->stages->once();
        $this->worker->finish($this->claim('writer'), ['state'=>'done', 'result'=>$text]);
        $this->stages->once();
        $this->stages->once();
        $run = $this->stages->current($finding->getId());
        self::assertArrayHasKey('review', $run['details'], 'Review fixture stopped at '.($run['reason'] ?? $run['state']));
        return $finding;
    }

    private function atReviewDecision(string $stop): Finding
    {
        $finding = $this->atFirstReview();
        $this->finishReview($stop === 'missing_context' ? 'missing_context' : 'changes_requested');
        if ($stop !== 'missing_context') {
            $text = $stop === 'revision_unchanged' ? self::TEXT : ['opening'=>'Please review the revised report.'] + self::TEXT;
            $this->worker->finish($this->claim('revision'), ['state'=>'done', 'result'=>$text]);
            $this->stages->once();
            if ($stop === 'changes_requested') $this->finishReview('changes_requested');
        }
        $run = $this->stages->current($finding->getId());
        self::assertSame([4, 'waiting', $stop === 'changes_requested' ? 'review_unresolved' : 'review_decision'],
            [$run['stage'], $run['state'], $run['reason']]);
        if ($stop === 'revision_unchanged') self::assertSame($stop, $run['details']['reviewNote']);
        return $finding;
    }

    private function atSecondReviewObjection(): Finding
    {
        self::getContainer()->get(SettingsService::class)->save([
            DisclosureStageQueue::SECOND_REVIEW_SETTING=>'dry-run-alternative', 'stages.review_revisions'=>'0',
        ]);
        $finding = $this->atFirstReview(['opening'=>'The issue affects this section.'] + self::TEXT);
        $this->finishReview('approved');
        $second = $this->claim('review');
        self::assertSame('dry-run-alternative', $second['config']['profile']['id']);
        $this->finishReview('changes_requested', $second);
        $run = $this->stages->current($finding->getId());
        self::assertSame([4, 'waiting', 'review_unresolved'], [$run['stage'], $run['state'], $run['reason']]);
        self::assertSame($second['id'], $run['details']['secondReview']['job']);
        return $finding;
    }

    private function finishReview(string $verdict, ?array $claim = null): void
    {
        $approved = $verdict === 'approved';
        $feedback = $approved ? 'Fixture passed.' : 'Clarify the opening.';
        $this->worker->finish($claim ?? $this->claim('review'), [
            'state'=>$verdict === 'missing_context' ? 'missing_context' : 'done',
            'result'=>['verdict'=>$verdict, 'feedback'=>$feedback,
                'checks'=>['claims_supported'=>$approved] + array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),
                'coverage'=>[$approved], 'openPoints'=>$approved ? [] : [$feedback]],
        ]);
        $this->stages->once();
    }

    private function claim(string $kind): array
    {
        $claim = $this->worker->claim();
        self::assertNotNull($claim);
        self::assertSame($kind, $claim['kind']);
        return $claim;
    }

    private function auditOptions(array $run, string $status = 'review_decision'): array
    {
        $scope = ['--host'=>self::HOST, '--run-id'=>$run['id']];
        $snapshot = new CommandTester($this->console->find('app:stages:gmail-audit-snapshot'));
        self::assertSame(Command::SUCCESS, $snapshot->execute($scope), $snapshot->getDisplay());
        $audit = json_decode($snapshot->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($status, $audit['status']);
        return $scope + ['--content-sha256'=>$audit['content_sha256'], '--route-evidence-sha256'=>$audit['route_evidence_sha256'],
            '--revision'=>$audit['revision'], '--audit-version'=>'8', '--verdict'=>'ok'];
    }

    private function decide(array $options, int $exitCode): array
    {
        $decision = new CommandTester($this->console->find('app:stages:audit-decision'));
        self::assertSame($exitCode, $decision->execute($options, ['interactive'=>false]), $decision->getDisplay());
        return json_decode($decision->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function dropClaims(): void
    {
        $this->db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
        $this->db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
        foreach (['pipeline_claim','pipeline_member','pipeline_bundle','operator_host','disclosure_operator_revision','disclosure_operator','disclosure_evidence',
            'disclosure_protection','legacy_import_membership','legacy_import_entry','legacy_import_head','legacy_import_batch'] as $table) {
            $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
    }
}
