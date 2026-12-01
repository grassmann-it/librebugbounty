<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\{Domain, Finding};
use App\Service\{ContactDiscoveryService, DisclosureStageGuard, DisclosureStageQueue, EmailPreparationService, GmailBridgeLedger, GmailDraftGatewayInterface, GmailDraftService, ReportRoundCatalog};
use App\Tests\Support\RecipientDnsFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

final class StagesAdminCommandTest extends DatabaseTestCase
{
    private const ACCOUNT = 'reports@example.invalid';
    private const TEXT = 'The confirmed finding';
    private const LEAD = 'lead.example.org';
    private const MEMBER = 'member.example.net';

    private Connection $db;
    private \PDO $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261124000000', '20261124030000', '20261124040000', '20261124060000', '20261124070000', '20261124080000',
            '20261126030000', '20261126160200'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        }

        $container = self::getContainer();
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        foreach (get_class_methods(GmailDraftGatewayInterface::class) as $method) {
            $gateway->expects(self::never())->method($method);
        }
        $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class),
            $gateway, self::ACCOUNT));
        $ledgerPath = APP_TEST_ROOT.'/ledger-'.Uuid::v7().'.sqlite3';
        $this->ledger = new \PDO('sqlite:'.$ledgerPath);
        $this->ledger->exec('CREATE TABLE gmail_attempt (
            account TEXT, attempt_id TEXT, case_key TEXT, draft_id TEXT, message_id TEXT, content_sha256 TEXT,
            state TEXT, error_code TEXT, safe_to_retry INTEGER
        )');
        $this->ledger->exec('CREATE TABLE gmail_replacement (account TEXT, attempt_id TEXT, phase TEXT)');
        $container->set(GmailBridgeLedger::class, new GmailBridgeLedger($this->db, dirname(__DIR__), $ledgerPath));
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
            $this->db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
            foreach (['pipeline_claim', 'pipeline_member', 'pipeline_bundle', 'operator_host',
                'disclosure_operator_revision', 'disclosure_operator', 'disclosure_evidence', 'manual_sent_contact'] as $table) {
                $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
            }
        }
        parent::tearDown();
    }

    #[TestWith([4, 'waiting', 'review_decision'])]
    #[TestWith([5, 'done', null])]
    public function testCloseReportedUsesThePreviewRevisionAndLeavesGmailUntouched(int $stage, string $state, ?string $reason): void
    {
        $details = $stage === 5 ? ['gmailDispatch'=>time() - 60, 'draftCheckAt'=>time() + 60] : [];
        [$run, $finding] = $this->createRun(self::LEAD, $stage, 5, $state, $reason, $details);
        if ($stage === 5) $this->draftAttempt($finding, ['attempt_id'=>$run]);
        $this->claim($run, 'host:'.self::LEAD, 'finding:'.$finding);
        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        $before = $this->row($run);
        $receipts = $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt');
        $preview = $this->command('close-reported', $options, 'preview');
        self::assertSame('c', $preview['end_state']);
        self::assertSame($before, $this->row($run));
        self::assertNull($this->db->fetchOne('SELECT reported_at FROM finding WHERE id=?', [$finding]));
        $this->command('close-reported', $options + ['--yes'=>true], 'invalid_input', Command::INVALID);
        $apply = $options + ['--yes'=>true, '--revision'=>$preview['revision']];
        $this->command('close-reported', ['--host'=>self::MEMBER] + $apply, 'run_changed', Command::FAILURE);
        $this->command('close-reported', ['--revision'=>str_repeat('0', 64)] + $apply, 'run_changed', Command::FAILURE);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details + ['deleteRequest'=>true])], ['id'=>$run]);
        $this->command('close-reported', $options, 'dispatch_open', Command::FAILURE);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run]);

        $this->command('close-reported', $apply, 'applied');
        $after = $this->row($run);
        self::assertSame([5, 5, 'done', 'operator_contacted'], [$after['stage'], $after['target'], $after['state'], $after['reason']]);
        self::assertArrayNotHasKey('draftCheckAt', $after['details']);
        self::assertSame('close_reported', end($after['history'])['operation']);
        self::assertSame('c', end($after['history'])['endState']);
        self::assertSame($receipts, $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt'));
        self::assertNotNull($this->db->fetchOne('SELECT reported_at FROM finding WHERE id=?', [$finding]));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM pipeline_claim WHERE item_id=? AND released_at IS NULL', [$run]));
    }

    #[TestWith(['contact_decision'])]
    #[TestWith(['deferred'])]
    public function testCloseNoContactClosesOnlyThePreviewedRun(string $reason): void
    {
        [$run, $finding, $lookup] = $this->researchedNoContactRun($reason);
        $this->claim($run, 'host:'.self::LEAD);
        $options = ['--host'=>self::LEAD];
        $preview = $this->command('close-no-contact', $options, 'preview');
        self::assertSame($run, $preview['run_id']);
        $options += ['--run-id'=>$run, '--yes'=>true];
        $this->command('close-no-contact', $options, 'invalid_input', Command::INVALID);
        $this->command('close-no-contact', $options + ['--revision'=>str_repeat('0', 64)], 'run_changed', Command::FAILURE);
        $this->command('close-no-contact', $options + ['--revision'=>$preview['revision']], 'applied');

        $after = $this->row($run);
        self::assertSame([2, 4, 'blocked', 'no_contact'], [$after['stage'], $after['target'], $after['state'], $after['reason']]);
        $event = end($after['history']);
        self::assertSame(['close_no_contact', 'no_contact', $lookup], [$event['operation'], $event['reason'], $event['webLookup']]);
        self::assertContains('no_contact', DisclosureStageGuard::CLOSED_REASONS);
        self::assertSame([], DisclosureStageQueue::actions($after));
        self::assertSame([], $this->activeClaims($run));
        self::assertNull($this->db->fetchOne('SELECT reported_at FROM finding WHERE id=?', [$finding]));
    }

    #[TestWith(['email', 'security@example.invalid'])]
    #[TestWith(['web', 'https://example.invalid/report'])]
    public function testCloseNoContactRefusesASelectedRoute(string $channel, string $destination): void
    {
        [$run, $finding] = $this->researchedNoContactRun();
        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        $preview = $this->command('close-no-contact', $options, 'preview');
        $this->db->insert('finding_contact_route', ['finding_id'=>$finding, 'channel'=>$channel, 'destination'=>$destination,
            'revision'=>(string)Uuid::v7(), 'changed_at'=>date(DATE_ATOM), 'provenance'=>'{}']);
        $this->command('close-no-contact', $options, 'contact_route_present', Command::FAILURE);
        $this->command('close-no-contact', $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'contact_route_present', Command::FAILURE);
        self::assertSame('contact_decision', $this->row($run)['reason']);
    }

    #[TestWith(['verified', 'fixture-draft'])]
    #[TestWith(['failed', null])]
    public function testCloseNoContactRefusesAStoredGmailAttempt(string $state, ?string $draft): void
    {
        [$run, $finding] = $this->researchedNoContactRun();
        $this->draftAttempt($finding, ['attempt_id'=>(string)Uuid::v7(), 'state'=>$state, 'draft_id'=>$draft, 'safe_to_retry'=>(int)($draft === null)]);
        $this->command('close-no-contact', ['--host'=>self::LEAD], 'draft_bound', Command::FAILURE);
        self::assertSame('contact_decision', $this->row($run)['reason']);
    }

    public function testCloseNoContactRequiresACompletedWebRefresh(): void
    {
        [$run] = $this->createRun(self::LEAD, 2, 4, 'waiting', 'contact_decision', url: 'https://'.self::LEAD.'/no-research');
        $this->command('close-no-contact', ['--host'=>self::LEAD], 'web_refresh_required', Command::FAILURE);

        [$refreshed] = $this->researchedNoContactRun();
        $this->db->update('disclosure_stage_run', ['history'=>'[]'], ['id'=>$refreshed]);
        $this->command('close-no-contact', ['--host'=>self::LEAD], 'run_id_required', Command::FAILURE);
        $this->command('close-no-contact', ['--host'=>self::LEAD, '--run-id'=>$refreshed], 'web_refresh_required', Command::FAILURE);
        self::assertSame('contact_decision', $this->row($run)['reason']);
    }

    public function testCloseNoContactPreviewDoesNotChangeTheRunOrClaimsAndRechecksCurrentCandidates(): void
    {
        [$run, $finding] = $this->researchedNoContactRun();
        $this->claim($run, 'host:'.self::LEAD);
        $before = $this->row($run);
        $discoveries = $this->db->fetchAllAssociative('SELECT * FROM contact_discovery');
        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        $preview = $this->command('close-no-contact', $options, 'preview');
        self::assertSame($before, $this->row($run));
        self::assertSame($discoveries, $this->db->fetchAllAssociative('SELECT * FROM contact_discovery'));
        self::assertSame(['host:'.self::LEAD], $this->activeClaims($run));

        $this->db->insert('contact_discovery', ['id'=>(string)Uuid::v7(), 'finding_id'=>$finding, 'provider'=>'hunter', 'fetched_at'=>date('Y-m-d H:i:s'),
            'result'=>ReportRoundCatalog::json(['status'=>'found', 'contacts'=>[['channel'=>'email', 'value'=>'security@'.self::LEAD,
                'hunter'=>['sources'=>[['url'=>'https://'.self::LEAD.'/contact']]]]]] + $this->researchBinding($finding))]);
        $this->command('close-no-contact', $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'contact_candidate_present', Command::FAILURE);
        self::assertSame($before, $this->row($run));
    }

    public function testCloseNoContactRechecksCompletedLookupsAfterThePinnedMiss(): void
    {
        [$run, $finding] = $this->researchedNoContactRun();
        $before = $this->row($run);
        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        $preview = $this->command('close-no-contact', $options, 'preview');

        $lookup = $this->researchMiss($finding, 'security_txt');
        $this->command('close-no-contact', $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'run_changed', Command::FAILURE);
        $preview = $this->command('close-no-contact', $options, 'preview');
        $source = 'https://'.self::LEAD.'/.well-known/security.txt';
        $this->db->executeStatement("UPDATE contact_discovery SET result=json_set(result,'$.source',?) WHERE id=?", [$source, $lookup]);
        $this->command('close-no-contact', $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'run_changed', Command::FAILURE);

        $preview = $this->command('close-no-contact', $options, 'preview');
        $this->db->update('contact_discovery', ['result'=>ReportRoundCatalog::json(['status'=>'found', 'source'=>$source,
            'contacts'=>[['channel'=>'email', 'value'=>'security@'.self::LEAD]]])], ['id'=>$lookup]);
        $apply = $options + ['--yes'=>true, '--revision'=>$preview['revision']];
        $this->command('close-no-contact', $apply, 'contact_candidate_present', Command::FAILURE);
        $this->researchMiss($finding, 'security_txt');
        $this->command('close-no-contact', $apply, 'contact_candidate_present', Command::FAILURE);
        self::assertSame($before, $this->row($run));
    }

    #[TestWith(['web', 'https://'.self::LEAD.'/report'])]
    #[TestWith(['email', 'security@'.self::LEAD])]
    public function testCloseNoContactRefusesPinnedCandidateAfterNewerMiss(string $channel, string $address): void
    {
        [$run, $finding] = $this->researchedNoContactRun();
        $pinned = $this->row($run)['details']['research']['security_txt'];
        $this->db->update('contact_discovery', ['fetched_at'=>date('Y-m-d H:i:s', time()-60), 'result'=>ReportRoundCatalog::json([
            'status'=>'found', 'source'=>'https://'.self::LEAD.'/.well-known/security.txt',
            'contacts'=>[['channel'=>$channel, 'value'=>$address]],
        ])], ['id'=>$pinned]);
        $this->researchMiss($finding, 'security_txt');
        self::getContainer()->get(RecipientDnsFixture::class)->answers[self::LEAD] = [DNS_MX=>[]];
        $chooser = new CommandTester((new Application(self::$kernel))->find('app:stages:choose-contact'));
        self::assertSame(Command::SUCCESS, $chooser->execute(['--host'=>self::LEAD, '--case'=>$finding]), $chooser->getDisplay());
        $candidate = json_decode($chooser->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$pinned, $channel, $address], [$candidate['attempt'], $candidate['channel'], $candidate['address']]);

        $before = $this->row($run);
        $this->command('close-no-contact', ['--host'=>self::LEAD, '--run-id'=>$run], 'contact_candidate_present', Command::FAILURE);
        self::assertSame($before, $this->row($run));
    }

    #[TestWith(['failed', null])]
    #[TestWith(['error', 'error'])]
    #[TestWith(['completed', 'error'])]
    #[TestWith(['completed', null])]
    public function testCloseNoContactRechecksThatResearchCompleted(string $state, ?string $status): void
    {
        [$run] = $this->researchedNoContactRun();
        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        $before = $this->row($run);
        $preview = $this->command('close-no-contact', $options, 'preview');
        $local = $before['details']['research']['security_txt'];
        $this->db->update('contact_research_job', ['state'=>$state], ['id'=>$local]);
        if ($status === null) {
            $this->db->delete('contact_discovery', ['id'=>$local]);
        } else {
            $this->db->update('contact_discovery', ['result'=>ReportRoundCatalog::json(['status'=>$status, 'contacts'=>[]])], ['id'=>$local]);
        }
        $this->command('close-no-contact', $options, 'contact_research_incomplete', Command::FAILURE);
        $this->command('close-no-contact', $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'contact_research_incomplete', Command::FAILURE);
        self::assertSame($before, $this->row($run));
    }

    public function testCloseNoContactRequiresTheCurrentJobToCompleteAfterAnEarlierFailure(): void
    {
        [$run, $finding] = $this->researchedNoContactRun();
        $failed = $this->researchMiss($finding, 'hunter');
        $this->db->update('contact_research_job', ['state'=>'failed'], ['id'=>$failed]);
        $this->db->delete('contact_discovery', ['id'=>$failed]);
        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        $this->command('close-no-contact', $options, 'contact_research_incomplete', Command::FAILURE);

        $this->researchMiss($finding, 'hunter');
        $this->command('close-no-contact', $options, 'preview');
    }

    public function testCloseNoContactRequiresThePinnedWebLookupToBeRefreshed(): void
    {
        [$run, $finding, $web] = $this->researchedNoContactRun();
        $this->db->update('disclosure_stage_run', ['history'=>ReportRoundCatalog::json([
            ['reason'=>'refresh_web', 'lookup'=>$web, 'at'=>time()-1],
        ])], ['id'=>$run]);
        $this->researchMiss($finding, 'ai_web');

        $this->command('close-no-contact', ['--host'=>self::LEAD, '--run-id'=>$run], 'web_refresh_required', Command::FAILURE);
    }

    #[TestWith(['members'])]
    #[TestWith(['duplicates'])]
    public function testCloseNoContactRefusesAnUnresearchedAttachedCase(string $relationship): void
    {
        [$run] = $this->researchedNoContactRun();
        $attached = $this->finding(self::MEMBER);
        $this->claim($run, 'host:'.self::LEAD, 'host:'.self::MEMBER);
        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        $preview = $this->command('close-no-contact', $options, 'preview');
        $details = $this->row($run)['details'];
        $details[$relationship] = [$attached=>$relationship === 'members' ? 'member-basis' : ['basis'=>'duplicate-basis']];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run]);
        $before = $this->row($run);
        self::assertSame($run, self::getContainer()->get(DisclosureStageQueue::class)->current($attached)['id']);

        $this->command('close-no-contact', $options, 'bundle_not_closable', Command::FAILURE);
        $this->command('close-no-contact', $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'bundle_not_closable', Command::FAILURE);
        self::assertSame($before, $this->row($run));
        self::assertSame(['host:'.self::LEAD, 'host:'.self::MEMBER], $this->activeClaims($run));
    }

    public function testCloseNoContactRequiresAndRecordsAReasonForEveryCandidate(): void
    {
        [$run, $finding, $lookup] = $this->researchedNoContactRun('deferred');
        $result = ['status'=>'found', 'source'=>'https://'.self::LEAD.'/contact',
            'contacts'=>[['channel'=>'email', 'value'=>'mail@example.com'], ['channel'=>'web', 'value'=>'https://'.self::LEAD.'/search']]]
            + $this->researchBinding($finding);
        $this->db->update('contact_discovery', ['result'=>ReportRoundCatalog::json($result)], ['id'=>$lookup]);
        $scope = ['--host'=>self::LEAD, '--run-id'=>$run];
        $reasons = [$lookup.':0=placeholder', $lookup.':1=search page only'];
        $options = $scope + ['--reject-candidates'=>$reasons];
        $this->claim($run, 'host:'.self::LEAD);
        $before = $this->row($run);

        $this->command('close-no-contact', $scope + ['--reject-candidates'=>[$lookup.':0= ']], 'invalid_input', Command::INVALID);
        $this->command('close-no-contact', $scope + ['--reject-candidates'=>[$reasons[0]]], 'contact_candidate_present', Command::FAILURE);
        $this->command('close-no-contact', $scope + ['--reject-candidates'=>[...$reasons, $lookup.':2=other']],
            'contact_candidate_changed', Command::FAILURE);
        $this->db->executeStatement('PRAGMA query_only=ON');
        try {
            $preview = $this->command('close-no-contact', $options, 'preview');
        } finally {
            $this->db->executeStatement('PRAGMA query_only=OFF');
        }
        self::assertSame($before, $this->row($run));
        self::assertSame(['host:'.self::LEAD], $this->activeClaims($run));
        self::assertSame(['placeholder', 'search page only'], array_column($preview['candidateRejections'], 'reason'));

        $apply = ['--yes'=>true, '--revision'=>$preview['revision']];
        $this->command('close-no-contact', $scope + $apply + ['--reject-candidates'=>[$reasons[0], $lookup.':1=unrelated']],
            'run_changed', Command::FAILURE);
        $this->db->update('contact_discovery', ['result'=>ReportRoundCatalog::json(['source'=>'https://'.self::LEAD.'/other'] + $result)], ['id'=>$lookup]);
        $this->command('close-no-contact', $options + $apply, 'run_changed', Command::FAILURE);
        $this->db->update('contact_discovery', ['result'=>ReportRoundCatalog::json($result)], ['id'=>$lookup]);
        $this->command('close-no-contact', $scope + $apply + ['--reject-candidates'=>array_reverse($reasons)], 'applied');
        $closed = $this->row($run);
        self::assertSame('no_contact', $closed['reason']);
        self::assertSame($preview['candidateRejections'], end($closed['history'])['candidateRejections']);
        self::assertSame([], $this->activeClaims($run));
    }

    public function testCloseNoContactCanRejectCompletedLocalResearchWithoutAWebLookup(): void
    {
        [$run, $finding] = $this->createRun(self::LEAD, 2, 4, 'waiting', 'contact_decision');
        $lookup = $this->researchMiss($finding, 'security_txt');
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json(['research'=>['security_txt'=>$lookup]])], ['id'=>$run]);
        $this->db->update('contact_discovery', ['result'=>ReportRoundCatalog::json([
            'status'=>'found', 'source'=>'https://'.self::LEAD.'/.well-known/security.txt',
            'contacts'=>[['channel'=>'email', 'value'=>'mail@example.com']],
        ])], ['id'=>$lookup]);
        $options = ['--host'=>self::LEAD, '--run-id'=>$run, '--reject-candidates'=>[$lookup.':0=placeholder']];
        $preview = $this->command('close-no-contact', $options, 'preview');
        $this->command('close-no-contact', $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'applied');
        self::assertSame('no_contact', $this->row($run)['reason']);
    }

    #[TestWith(['selected_route', 'contact_route_present'])]
    #[TestWith(['discovered_form', 'contact_route_present'])]
    #[TestWith(['draft', 'draft_bound'])]
    public function testCloseNoContactCandidateRejectionsDoNotOverrideAReportingRouteOrDraft(string $condition, string $refusal): void
    {
        [$run, $finding, $lookup] = $this->researchedNoContactRun();
        $result = ['status'=>'found', 'source'=>'https://'.self::LEAD.'/contact',
            'contacts'=>[['channel'=>'email', 'value'=>'mail@example.com']]] + $this->researchBinding($finding);
        $this->db->update('contact_discovery', ['result'=>ReportRoundCatalog::json($result)], ['id'=>$lookup]);
        $scope = ['--host'=>self::LEAD, '--run-id'=>$run, '--reject-candidates'=>[$lookup.':0=placeholder']];
        $preview = $this->command('close-no-contact', $scope, 'preview');
        if ($condition === 'selected_route') {
            $this->db->insert('finding_contact_route', ['finding_id'=>$finding, 'channel'=>'email', 'destination'=>'security@example.invalid',
                'revision'=>(string)Uuid::v7(), 'changed_at'=>date(DATE_ATOM), 'provenance'=>'{}']);
        } elseif ($condition === 'discovered_form') {
            $result['contacts'][] = ['channel'=>'web', 'value'=>'https://'.self::LEAD.'/report', 'ai_web'=>['source'=>'https://'.self::LEAD.'/report']];
            $this->db->update('contact_discovery', ['result'=>ReportRoundCatalog::json($result)], ['id'=>$lookup]);
            $scope['--reject-candidates'][] = $lookup.':1=unusable';
        } else {
            $this->draftAttempt($finding, ['attempt_id'=>$run, 'draft_id'=>'fixture-draft']);
        }
        $before = $this->row($run);
        $this->command('close-no-contact', $scope + ['--yes'=>true, '--revision'=>$preview['revision']], $refusal, Command::FAILURE);
        self::assertSame($before, $this->row($run));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCloseNotReproducibleRestoresThePreviousCheckpoint(bool $deferred): void
    {
        [$run, $finding] = $this->reproductionFailureRun($deferred);
        $scope = ['--host'=>self::LEAD, '--run-id'=>$run];
        $this->claim($run, 'host:'.self::LEAD);
        $before = $this->row($run);
        $this->db->executeStatement('PRAGMA query_only=ON');
        try {
            $preview = $this->command('close-not-reproducible', $scope, 'preview');
        } finally {
            $this->db->executeStatement('PRAGMA query_only=OFF');
        }
        self::assertSame([2, 'c'], [$preview['failures'], $preview['end_state']]);
        self::assertSame($before, $this->row($run));
        self::assertSame(['host:'.self::LEAD], $this->activeClaims($run));
        $this->command('close-not-reproducible', $scope + ['--yes'=>true], 'invalid_input', Command::INVALID);
        $this->command('close-not-reproducible', $scope + ['--yes'=>true, '--revision'=>str_repeat('0', 64)], 'run_changed', Command::FAILURE);
        $this->command('close-not-reproducible', $scope + ['--yes'=>true, '--revision'=>$preview['revision']], 'applied');
        $closed = $this->row($run);
        self::assertSame([3, 'blocked', 'not_reproducible'], [$closed['stage'], $closed['state'], $closed['reason']]);
        self::assertContains('not_reproducible', DisclosureStageGuard::CLOSED_REASONS);
        self::assertSame([], DisclosureStageQueue::actions($closed));
        self::assertSame([], $this->activeClaims($run));
        self::assertNull($this->db->fetchOne('SELECT reported_at FROM finding WHERE id=?', [$finding]));
        $reopen = $scope + ['--reopen'=>true];
        $restore = $this->command('close-not-reproducible', $reopen, 'preview');
        self::assertSame($closed, $this->row($run));
        $this->command('close-not-reproducible', $reopen + ['--yes'=>true, '--revision'=>$restore['revision']], 'applied');
        $restored = $this->row($run);
        self::assertSame([$before['stage'], $before['state'], $before['reason'], $before['details']],
            [$restored['stage'], $restored['state'], $restored['reason'], $restored['details']]);
    }

    #[TestWith(['draft', 'draft_bound'])]
    #[TestWith(['pending', 'draft_bound'])]
    #[TestWith(['writer', 'draft_bound'])]
    #[TestWith(['cribrumDispatch', 'dispatch_open'])]
    #[TestWith(['replaceOf', 'draft_bound'])]
    public function testCloseNotReproducibleRefusesDraftAndDispatchStateThatAppearsAfterPreview(string $condition, string $refusal): void
    {
        [$run, $finding] = $this->reproductionFailureRun(true);
        $scope = ['--host'=>self::LEAD, '--run-id'=>$run];
        $preview = $this->command('close-not-reproducible', $scope, 'preview');
        if (in_array($condition, ['draft', 'pending'], true)) {
            $this->draftAttempt($finding, ['attempt_id'=>$run, 'state'=>$condition === 'draft' ? 'verified' : 'pending',
                'draft_id'=>$condition === 'draft' ? 'fixture-draft' : null, 'safe_to_retry'=>0]);
        } else {
            $details = $this->row($run)['details'] + [$condition=>['fixture'=>true]];
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run]);
        }
        $before = $this->row($run);
        $this->command('close-not-reproducible', $scope + ['--yes'=>true, '--revision'=>$preview['revision']], $refusal, Command::FAILURE);
        self::assertSame($before, $this->row($run));
    }

    public function testCloseNotReproducibleRequiresDistinctFailedAttempts(): void
    {
        [$run] = $this->reproductionFailureRun(false);
        $failure = ['stage'=>3, 'state'=>'blocked', 'reason'=>'cribrum_failed'];
        $this->db->update('disclosure_stage_run', ['history'=>ReportRoundCatalog::json([$failure, $failure])], ['id'=>$run]);
        $before = $this->row($run);
        $this->command('close-not-reproducible', ['--host'=>self::LEAD, '--run-id'=>$run], 'reproduction_failures_required', Command::FAILURE);
        self::assertSame($before, $this->row($run));
    }

    #[TestWith(['claim'])]
    #[TestWith(['draft'])]
    public function testStageCliClosesOnlyThePreviewedUnsentDuplicate(string $conflict): void
    {
        [$old, $finding] = $this->createRun(self::LEAD, 4, 4, 'done');
        [$round, $writer] = $this->draftRound($finding, []);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json(['round'=>$round, 'writer'=>$writer])], ['id'=>$old]);
        $next = (string)Uuid::v7();
        $this->db->insert('disclosure_stage_run', [
            'id'=>$next, 'finding_id'=>$finding, 'basis'=>hash('sha256', 'current'),
            'stage'=>1, 'target'=>5, 'state'=>'blocked', 'reason'=>'duplicate', 'details'=>'{}', 'history'=>'[]', 'updated_at'=>time(),
        ]);
        $this->claim($old, 'host:'.self::LEAD, 'finding:'.$finding);
        $options = ['--host'=>self::LEAD, '--run-id'=>$old];
        $preview = $this->command('close-duplicate', $options, 'preview');
        self::assertSame($next, $preview['resumed_run_id']);
        self::assertSame('open', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$round]));
        $apply = $options + ['--yes'=>true, '--revision'=>$preview['revision']];
        $this->db->update('disclosure_stage_run', ['target'=>4], ['id'=>$next]);
        $this->command('close-duplicate', $apply, 'run_changed', Command::FAILURE);
        $this->db->update('disclosure_stage_run', ['target'=>5], ['id'=>$next]);

        [$peerRun, $peer] = $this->createRun(self::LEAD, 1, 5, 'running', url: '<PoC> peer');
        if ($conflict === 'claim') {
            $this->db->delete('pipeline_claim', ['item_id'=>$old, 'resource_key'=>'host:'.self::LEAD]);
            $this->claim($peerRun, 'host:'.self::LEAD);
        } else {
            $this->draftAttempt($peer, ['attempt_id'=>$peerRun, 'draft_id'=>'peer-draft', 'message_id'=>'peer-message']);
        }
        $this->command('close-duplicate', $options, 'duplicate_still_blocked', Command::FAILURE);
        $this->command('close-duplicate', $apply, 'duplicate_still_blocked', Command::FAILURE);
        self::assertSame('open', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$round]));
        self::assertSame('duplicate', $this->row($next)['reason']);
        if ($conflict === 'claim') {
            $this->db->delete('pipeline_claim', ['item_id'=>$peerRun]);
            $this->claim($old, 'host:'.self::LEAD);
        } else {
            $this->db->delete('gmail_draft_attempt', ['attempt_id'=>$peerRun]);
        }
        $this->command('close-duplicate', $apply, 'applied');
        self::assertSame('superseded', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$round]));
        self::assertSame('stale', $this->row($old)['reason']);
        self::assertSame('close_duplicate', $this->row($next)['history'][0]['operation']);
        self::assertSame('running', $this->row($next)['state']);
        self::assertNotNull($this->db->fetchOne('SELECT released_at FROM pipeline_claim WHERE item_id=?', [$old]));
    }

    public function testStageCliDefersReplacementAndRequiresAmbiguousSentConfirmation(): void
    {
        [$run, $binding] = $this->replacement('missing');
        $this->db->delete('gmail_draft_follow_up', ['attempt_id'=>$binding['attemptId']]);
        $stages = self::getContainer()->get(DisclosureStageQueue::class);
        $before = $this->row($run);
        $details = $before['details'];
        unset($details['replaceRequest']);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run]);
        $before = $this->row($run);
        self::assertSame(['defer', null], DisclosureStageQueue::bulkAction($before, 'defer'));
        $deferred = $stages->change($before['finding_id'], 'defer', revision: DisclosureStageQueue::revision($before));
        self::assertSame('deferred', $deferred['reason']);
        $ready = $stages->change($before['finding_id'], 'resume', revision: DisclosureStageQueue::revision($deferred));
        self::assertSame('replace_ready', $ready['reason']);
        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        $this->command('close-sent-replacement', $options, 'send_evidence_ambiguous', Command::FAILURE);
        $confirm = $options + ['--confirm-sent'=>true];
        $this->command('close-sent-replacement', $confirm, 'sent_evidence_ambiguous', Command::FAILURE);
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.replaceRequest',1) WHERE id=?", [$run]);
        $this->command('close-sent-replacement', $confirm, 'sent_evidence_ambiguous', Command::FAILURE);
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_remove(details,'$.replaceRequest') WHERE id=?", [$run]);
        $this->db->insert('gmail_draft_follow_up', ['attempt_id'=>$binding['attemptId'], 'finding_id'=>$before['finding_id'],
            'status'=>'sent', 'sent_message_id'=>$binding['messageId'], 'sent_at'=>time(), 'sent_match'=>'draft_message_id']);
        $preview = $this->command('close-sent-replacement', $confirm, 'preview');
        self::assertTrue($preview['operator_confirmed']);
        self::assertSame([$binding['draftId'], $binding['messageId'], $binding['messageId']],
            [$preview['draft_id'], $preview['message_id'], $preview['sent_message_id']]);
        $apply = $confirm + $this->sentReplacementOptions($preview);
        foreach (['--revision', '--draft-id', '--message-id'] as $option) {
            $this->command('close-sent-replacement', array_diff_key($apply, [$option=>true]), 'invalid_input', Command::INVALID);
            $this->command('close-sent-replacement', [$option=>'stale'] + $apply,
                $option === '--revision' ? 'run_changed' : 'gmail_attempt_changed', Command::FAILURE);
        }
        $this->command('close-sent-replacement', $apply, 'applied');
        $after = $this->row($run);
        self::assertSame('draft_sent', $after['reason']);
        self::assertTrue(end($after['history'])['operatorConfirmed']);
        self::assertArrayHasKey('example.org', \App\Service\DisclosureStageGuard::contactedScopes($this->db)['domains']);
    }

    #[TestWith(['app'])]
    #[TestWith(['bridge'])]
    public function testClosesSentReplacementAndReleasesClaim(string $proof): void
    {
        [$run, $binding] = $this->replacement($proof);
        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        $before = $this->row($run);
        $receipts = $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt');
        $preview = $this->command('close-sent-replacement', $options, 'preview');
        self::assertSame($binding['messageId'], $preview['sent_message_id']);
        self::assertSame($before, $this->row($run));
        self::assertNull($this->db->fetchOne('SELECT released_at FROM pipeline_claim WHERE item_id=?', [$run]));

        $this->command('close-sent-replacement', $options + $this->sentReplacementOptions($preview), 'applied');
        $row = $this->row($run);
        self::assertSame([5, 5, 'done', 'draft_sent'], [$row['stage'], $row['target'], $row['state'], $row['reason']]);
        self::assertArrayNotHasKey('replaceOf', $row['details']);
        self::assertArrayNotHasKey('replaceRequest', $row['details']);
        self::assertArrayNotHasKey('draftCheckAt', $row['details']);
        self::assertSame([$binding], $row['details']['replaceHistory']);
        self::assertSame($binding, $row['history'][0]['replaceOf']);
        self::assertSame('draft_sent', $this->db->fetchOne('SELECT reason FROM pipeline_claim WHERE item_id=? AND released_at IS NOT NULL', [$run]));
        self::assertSame($receipts, $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt'));
    }

    #[TestWith(['tracking', 'draft_sent'])]
    #[TestWith(['manual_sent_contact', 'operator_contacted'])]
    public function testConfirmedSentClosesPendingReplacement(string $source, string $reason): void
    {
        $this->installManualSentHistory();
        [$run, $binding] = $this->replacement('weak');
        $before = $this->row($run);
        $now = time();
        $dispatch = $source === 'tracking'
            ? ['replaceRequest'=>['reviewHash'=>str_repeat('a', 64), 'contentSha256'=>str_repeat('b', 64)]]
            : ['gmailDispatch'=>$now];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($before['details'] + $dispatch)], ['id'=>$run]);
        if ($source === 'tracking') {
            $this->db->update('gmail_draft_follow_up', ['sent_message_id'=>'sent-message', 'sent_at'=>$now], ['attempt_id'=>$binding['attemptId']]);
        } else {
            $this->db->update('gmail_draft_follow_up', ['status'=>'replacing', 'sent_message_id'=>null], ['attempt_id'=>$binding['attemptId']]);
            $this->insertManualSend('sent-message', $now, 'cc@example.invalid', extra: ['contact@example.invalid']);
        }

        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        $before = $this->row($run);
        $this->command('close-reported', $options, 'dispatch_open', Command::FAILURE);
        $this->command('close-sent-replacement', $options,
            $source === 'tracking' ? 'replacement_in_flight' : 'replacement_not_ready', Command::FAILURE);
        $confirm = $options + ['--confirm-sent'=>true];
        $preview = $this->command('close-sent-replacement', $confirm, 'preview');
        self::assertSame([$binding['draftId'], $binding['messageId'], 'sent-message', $reason],
            [$preview['draft_id'], $preview['message_id'], $preview['sent_message_id'], $preview['reason']]);
        self::assertSame($before, $this->row($run));
        self::assertSame(['host:'.self::LEAD], $this->activeClaims($run));

        $apply = $confirm + $this->sentReplacementOptions($preview);
        $this->command('close-sent-replacement', ['--sent-message-id'=>$binding['messageId']] + $apply, 'gmail_attempt_changed', Command::FAILURE);
        $this->command('close-sent-replacement', array_diff_key($apply, ['--sent-message-id'=>true]), 'gmail_attempt_changed', Command::FAILURE);
        $this->db->executeStatement('UPDATE gmail_draft_attempt SET receipt_revision=receipt_revision+1');
        $this->command('close-sent-replacement', $apply, 'run_changed', Command::FAILURE);
        $preview = $this->command('close-sent-replacement', $confirm, 'preview');
        $receipts = $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt');
        $this->command('close-sent-replacement', $confirm + $this->sentReplacementOptions($preview), 'applied');
        $after = $this->row($run);
        self::assertSame([5, 5, 'done', $reason], [$after['stage'], $after['target'], $after['state'], $after['reason']]);
        self::assertSame([$binding], $after['details']['replaceHistory']);
        foreach (['replaceOf', 'replaceRequest', 'gmailDispatch', 'draftCheckAt'] as $key) {
            self::assertArrayNotHasKey($key, $after['details']);
        }
        $audit = end($after['history']);
        self::assertSame('close_sent_replacement', $audit['operation']);
        self::assertSame($dispatch, $audit['clearedDispatch']);
        self::assertTrue($audit['confirmSent']);
        self::assertSame(['source'=>$source, 'messageId'=>'sent-message', 'sentAt'=>$now], $audit['sendEvidence']);
        self::assertSame([], $this->activeClaims($run));
        self::assertSame($receipts, $this->db->fetchAllAssociative('SELECT * FROM gmail_draft_attempt'));
        self::assertSame(['status'=>'sent', 'sent_message_id'=>'sent-message'], $this->db->fetchAssociative(
            'SELECT status,sent_message_id FROM gmail_draft_follow_up WHERE attempt_id=?', [$binding['attemptId']]));
        if ($source === 'manual_sent_contact') {
            self::assertSame($source, $after['details']['reportedClosure']['source']);
            self::assertSame(date('Y-m-d H:i:s', $now), $this->db->fetchOne('SELECT reported_at FROM finding WHERE id=?', [$before['finding_id']]));
        }
    }

    #[TestWith(['no_send'])]
    #[TestWith(['wrong_recipient'])]
    #[TestWith(['wrong_subject'])]
    #[TestWith(['old_send'])]
    #[TestWith(['ambiguous_send'])]
    #[TestWith(['unrelated_dispatch'])]
    public function testPendingReplacementRequiresBoundSentEvidence(string $fixture): void
    {
        $this->installManualSentHistory();
        [$run, $binding] = $this->replacement('weak');
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.replaceRequest',json('{}')) WHERE id=?", [$run]);
        $this->db->update('gmail_draft_follow_up', ['sent_message_id'=>null], ['attempt_id'=>$binding['attemptId']]);
        $now = time();
        match ($fixture) {
            'no_send' => null,
            'wrong_recipient' => $this->insertManualSend('manual-message', $now, 'other@example.invalid'),
            'wrong_subject' => $this->insertManualSend('manual-message', $now, subject: 'Another report'),
            'old_send' => $this->insertManualSend('manual-message', $now - 60),
            'ambiguous_send' => [$this->insertManualSend('manual-one', $now), $this->insertManualSend('manual-two', $now)],
            'unrelated_dispatch' => $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.contactDispatch',1) WHERE id=?", [$run]),
        };
        if ($fixture === 'unrelated_dispatch') $this->insertManualSend('manual-message', $now);
        $before = $this->row($run);
        $this->command('close-sent-replacement', ['--host'=>self::LEAD, '--run-id'=>$run, '--confirm-sent'=>true],
            match ($fixture) {
                'unrelated_dispatch' => 'dispatch_open',
                default => 'sent_evidence_ambiguous',
            }, Command::FAILURE);
        self::assertSame($before, $this->row($run));
        self::assertSame(['host:'.self::LEAD], $this->activeClaims($run));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testManualSentEvidenceRejectsAnotherCaseOrBundleRegardlessOfStatus(bool $bundle): void
    {
        $this->installManualSentHistory();
        [$run, $binding] = $this->replacement('weak');
        $this->db->update('gmail_draft_follow_up', ['status'=>'replacing', 'sent_message_id'=>null], ['attempt_id'=>$binding['attemptId']]);
        $this->insertManualSend('sent-shared', time());
        $options = ['--host'=>self::LEAD, '--run-id'=>$run, '--confirm-sent'=>true];
        $preview = $this->command('close-sent-replacement', $options, 'preview');

        $otherFinding = $this->finding(self::MEMBER);
        $this->draftAttempt($otherFinding, ['attempt_id'=>(string)Uuid::v7(), 'draft_id'=>'draft-peer', 'message_id'=>'message-peer',
            'case_key'=>str_repeat('d', 64), 'recipient'=>' CONTACT@example.invalid ']);
        if ($bundle) {
            $this->createRun('other.example.org', 5, 5, 'done', 'operator_contacted', ['members'=>[$otherFinding=>str_repeat('a', 64)]]);
        }
        $before = $this->row($run);
        $apply = $options + $this->sentReplacementOptions($preview);
        $this->command('close-sent-replacement', $options, 'sent_evidence_ambiguous', Command::FAILURE);
        $this->command('close-sent-replacement', $apply, 'sent_evidence_ambiguous', Command::FAILURE);
        $now = date('Y-m-d H:i:s');
        $this->db->update('finding', ['reported_at'=>$now], ['id'=>$otherFinding]);
        $this->command('close-sent-replacement', $apply, 'sent_evidence_ambiguous', Command::FAILURE);
        $this->db->update('finding', ['reported_at'=>null, 'contacted_at'=>$now], ['id'=>$otherFinding]);
        $this->command('close-sent-replacement', $apply, 'sent_evidence_ambiguous', Command::FAILURE);
        self::assertSame($before, $this->row($run));
        self::assertSame(['host:'.self::LEAD], $this->activeClaims($run));
    }

    #[TestWith(['sent-shared'])]
    #[TestWith(['fixture-message'])]
    public function testRecipientSubjectTrackingRejectsAnotherCaseEvenWithASyncCopy(string $sentId): void
    {
        [$run, $binding] = $this->replacement('weak');
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.replaceRequest',1) WHERE id=?", [$run]);
        $before = $this->row($run);
        $now = time();
        $this->db->update('gmail_draft_follow_up', ['sent_message_id'=>$sentId, 'sent_at'=>$now], ['attempt_id'=>$binding['attemptId']]);
        $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('f', 64), 'account'=>self::ACCOUNT, 'finding_id'=>$before['finding_id'],
            'draft_id'=>$binding['draftId'], 'message_id'=>$sentId, 'sent_at'=>$now, 'status'=>'sent']);
        $options = ['--host'=>self::LEAD, '--run-id'=>$run, '--confirm-sent'=>true];
        $preview = $this->command('close-sent-replacement', $options, 'preview');
        self::assertSame($sentId, $preview['sent_message_id']);

        [, $otherFinding] = $this->createRun(self::MEMBER, 5, 5, 'done', 'draft_sent');
        $this->draftAttempt($otherFinding, ['attempt_id'=>(string)Uuid::v7(), 'case_key'=>str_repeat('d', 64),
            'draft_id'=>'draft-peer', 'message_id'=>'message-peer']);
        $this->db->update('finding', ['reported_at'=>date('Y-m-d H:i:s', $now)], ['id'=>$otherFinding]);
        $this->command('close-sent-replacement', $options, 'sent_evidence_ambiguous', Command::FAILURE);
        $this->command('close-sent-replacement', $options + $this->sentReplacementOptions($preview), 'sent_evidence_ambiguous', Command::FAILURE);
        self::assertSame($before, $this->row($run));
        self::assertSame(['host:'.self::LEAD], $this->activeClaims($run));
    }

    #[TestWith(['tracking'])]
    #[TestWith(['sync_tracking'])]
    public function testBoundTrackingWinsAndItsSentMessageCannotCloseAnotherCase(string $source): void
    {
        $this->installManualSentHistory();
        [$run, $binding] = $this->replacement('weak');
        $finding = $this->row($run)['finding_id'];
        $other = ['attemptId'=>(string)Uuid::v7(), 'draftId'=>'draft-peer', 'messageId'=>'message-peer',
            'contentSha256'=>str_repeat('c', 64)];
        [$otherRun, $otherFinding] = $this->createRun(self::MEMBER, 4, 4, 'waiting', 'replace_ready', ['replaceOf'=>$other]);
        $this->draftAttempt($otherFinding, ['attempt_id'=>$other['attemptId'], 'draft_id'=>$other['draftId'], 'message_id'=>$other['messageId'],
            'case_key'=>str_repeat('d', 64)]);
        $this->insertManualSend('sent-bound', time());
        if ($source === 'tracking') {
            $this->db->update('gmail_draft_follow_up', ['sent_message_id'=>'sent-bound', 'sent_at'=>time(), 'sent_match'=>'lbb_marker'],
                ['attempt_id'=>$binding['attemptId']]);
        } else {
            $this->db->update('gmail_draft_follow_up', ['status'=>'replacing', 'sent_message_id'=>null], ['attempt_id'=>$binding['attemptId']]);
            $this->db->insert('gmail_sync_receipt', ['id'=>str_repeat('f', 64), 'account'=>self::ACCOUNT, 'finding_id'=>$finding,
                'draft_id'=>$binding['draftId'], 'message_id'=>'sent-bound', 'sent_at'=>time(), 'status'=>'sent']);
        }

        $options = ['--host'=>self::LEAD, '--run-id'=>$run, '--confirm-sent'=>true];
        $preview = $this->command('close-sent-replacement', $options, 'preview');
        self::assertSame('sent-bound', $preview['sent_message_id']);
        self::assertSame('draft_sent', $preview['reason']);
        $this->command('close-sent-replacement', $options + $this->sentReplacementOptions($preview), 'applied');
        $after = $this->row($run);
        self::assertSame($source, end($after['history'])['sendEvidence']['source']);
        self::assertSame('sent', $this->db->fetchOne('SELECT status FROM gmail_draft_follow_up WHERE attempt_id=?', [$binding['attemptId']]));

        $before = $this->row($otherRun);
        $this->command('close-sent-replacement', ['--host'=>self::MEMBER, '--run-id'=>$otherRun, '--confirm-sent'=>true],
            'sent_evidence_ambiguous', Command::FAILURE);
        self::assertSame($before, $this->row($otherRun));
    }

    public function testSentReplacementPreviewAndApplyRefuseTheHeldReplacementLock(): void
    {
        [$run] = $this->replacement('app');
        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        $preview = $this->command('close-sent-replacement', $options, 'preview');
        $apply = $options + $this->sentReplacementOptions($preview);
        $before = $this->row($run);
        $lock = fopen(realpath($this->db->getParams()['path']).'.gmail-replace.lock', 'c');
        self::assertIsResource($lock);
        try {
            self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->command('close-sent-replacement', $options, 'replacement_in_flight', Command::FAILURE);
            $this->command('close-sent-replacement', $apply, 'replacement_in_flight', Command::FAILURE);
            self::assertSame($before, $this->row($run));
        } finally {
            fclose($lock);
        }
        $this->command('close-sent-replacement', $apply, 'applied');
    }

    #[TestWith(['missing_attempt', 'sent_evidence_missing'])]
    #[TestWith(['recipient_subject', 'send_evidence_ambiguous'])]
    #[TestWith(['same_id_without_content', 'send_evidence_ambiguous'])]
    #[TestWith(['verified_wrong_message', 'send_evidence_ambiguous'])]
    #[TestWith(['app_error_only', 'send_evidence_ambiguous'])]
    #[TestWith(['missing_bridge', 'send_evidence_ambiguous'])]
    #[TestWith(['other_draft', 'send_evidence_ambiguous'])]
    #[TestWith(['other_attempt', 'send_evidence_ambiguous'])]
    #[TestWith(['pending_replacement', 'send_evidence_ambiguous'])]
    #[TestWith(['wrong_state', 'replacement_not_ready'])]
    public function testReplacementRejectsMissingProofOrWrongState(string $fixture, string $status): void
    {
        [$run, $binding] = $this->replacement(match ($fixture) {
            'recipient_subject', 'same_id_without_content', 'app_error_only' => 'weak',
            'verified_wrong_message' => 'app',
            default => 'bridge',
        });
        match ($fixture) {
            'missing_attempt' => $this->db->executeStatement('DELETE FROM gmail_draft_attempt'),
            'recipient_subject' => $this->db->executeStatement("UPDATE gmail_draft_follow_up SET sent_message_id='other-message'"),
            'same_id_without_content' => null,
            'verified_wrong_message' => $this->db->executeStatement("UPDATE gmail_draft_follow_up SET sent_message_id='other-message'"),
            'app_error_only' => $this->db->executeStatement("UPDATE gmail_draft_attempt SET error_code='draft_sent'"),
            'missing_bridge' => $this->ledger->exec('DELETE FROM gmail_attempt'),
            'other_draft' => $this->ledger->exec("UPDATE gmail_attempt SET content_sha256='different'"),
            'other_attempt' => $this->ledger->exec("UPDATE gmail_attempt SET attempt_id='other-attempt'"),
            'pending_replacement' => $this->ledger->prepare("INSERT INTO gmail_replacement VALUES (?, ?, 'updating')")
                ->execute([self::ACCOUNT, $binding['attemptId']]),
            'wrong_state' => $this->db->update('disclosure_stage_run', ['state'=>'running'], ['id'=>$run]),
        };
        $before = $this->row($run);
        $this->command('close-sent-replacement', ['--host'=>self::LEAD, '--run-id'=>$run], $status, Command::FAILURE);
        self::assertSame($before, $this->row($run));
        self::assertNull($this->db->fetchOne('SELECT released_at FROM pipeline_claim WHERE item_id=?', [$run]));
    }

    #[TestWith(['covered'])]
    #[TestWith(['manual_same_bundle'])]
    #[TestWith(['added'])]
    #[TestWith(['legacy'])]
    #[TestWith(['missing_round'])]
    public function testCloseRequiresCoverageOfCurrentBundle(string $fixture): void
    {
        $manual = $fixture === 'manual_same_bundle';
        [$run, $binding] = $this->replacement($manual ? 'weak' : 'bridge');
        $before = $this->row($run);
        $member = $this->finding(self::MEMBER);
        $original = [$member=>hash('sha256', $member)];
        $current = $original;
        if ($fixture === 'added') {
            $added = $this->finding('added.example.net');
            $current[$added] = hash('sha256', $added);
        }
        [$replacementRound] = $this->draftRound($before['finding_id'], $current);
        if ($fixture !== 'legacy') {
            [$round, $writer, $hash] = $this->draftRound($before['finding_id'], $original, 'superseded');
            $fingerprint = 'round-v1:'.implode(':', [$round, $writer, $hash, str_repeat('a', 64)]);
            $this->db->update('gmail_draft_attempt', ['fingerprint'=>$fingerprint], ['attempt_id'=>$binding['attemptId']]);
            if ($fixture === 'missing_round') $this->db->delete('ai_text_round', ['id'=>$round]);
        }
        $this->db->update('disclosure_stage_run', ['details'=>json_encode(
            $before['details'] + ['members'=>$current, 'round'=>$replacementRound], JSON_THROW_ON_ERROR
        )], ['id'=>$run]);
        $this->claim($run, 'host:'.self::MEMBER, 'finding:'.$member);
        $before = $this->row($run);
        $claims = $this->activeClaims($run);
        $options = ['--host'=>self::LEAD, '--run-id'=>$run];
        if ($manual) {
            $this->installManualSentHistory();
            $this->db->update('gmail_draft_follow_up', ['status'=>'replacing', 'sent_message_id'=>null], ['attempt_id'=>$binding['attemptId']]);
            $this->draftAttempt($member, ['attempt_id'=>(string)Uuid::v7(), 'draft_id'=>'draft-member', 'message_id'=>'message-member',
                'case_key'=>str_repeat('d', 64)]);
            $this->insertManualSend('sent-bundle', time());
            $options['--confirm-sent'] = true;
        }
        if ($fixture === 'covered' || $manual) {
            $preview = $this->command('close-sent-replacement', $options, 'preview');
            $this->command('close-sent-replacement', $options + $this->sentReplacementOptions($preview), 'applied');
            self::assertSame($manual ? 'operator_contacted' : 'draft_sent', $this->row($run)['reason']);
            if ($manual) self::assertNotNull($this->db->fetchOne('SELECT reported_at FROM finding WHERE id=?', [$member]));
            self::assertSame([], $this->activeClaims($run));
        } else {
            $this->command('close-sent-replacement', $options, 'bundle_changed', Command::FAILURE);
            self::assertSame($before, $this->row($run));
            self::assertSame($claims, $this->activeClaims($run));
        }
    }

    public function testUnbundlesAndRestoresDeferredMemberWithRedraftOnResume(): void
    {
        [$lead, $member, $finding, $alias, $round, $writer] = $this->bundle();
        $options = ['--lead-run'=>$lead, '--member-host'=>self::MEMBER, '--reason'=>'Separate operator'];
        $before = [$this->row($lead), $this->row($member)];
        $claims = $this->activeClaims($lead);
        $preview = $this->command('unbundle', $options, 'preview');
        self::assertSame($member, $preview['member_run_id']);
        self::assertSame($before, [$this->row($lead), $this->row($member)]);
        self::assertSame($claims, $this->activeClaims($lead));
        self::assertSame([], $this->activeClaims($member));
        self::assertSame('open', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$round]));

        $this->command('unbundle', $options + ['--yes'=>true], 'applied');
        $run = $this->row($lead);
        self::assertSame([3, 'waiting', 'deferred'], [$run['stage'], $run['state'], $run['reason']]);
        self::assertSame([], $run['details']['members']);
        self::assertSame([], $run['details']['duplicates']);
        self::assertSame(['state'=>'running', 'reason'=>null], $run['details']['deferred']);
        self::assertArrayNotHasKey('round', $run['details']);
        self::assertArrayNotHasKey('writer', $run['details']);
        self::assertSame('Separate operator', $run['history'][0]['adminReason']);
        self::assertSame('superseded', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$round]));
        self::assertSame('cancelled', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$writer]));

        $restored = $this->row($member);
        self::assertSame([2, 'waiting', 'deferred'], [$restored['stage'], $restored['state'], $restored['reason']]);
        self::assertSame($lead, $restored['details']['restoredFrom']);
        self::assertSame('contact_decision', $restored['details']['deferred']['reason']);
        self::assertSame('Separate operator', $restored['history'][0]['adminReason']);
        self::assertSame($member, DisclosureStageQueue::currentRun($this->db, $finding)['id']);
        self::assertSame($member, DisclosureStageQueue::currentRun($this->db, $alias)['id']);
        self::assertSame(['finding:'.$run['finding_id'], 'host:'.self::LEAD], $this->activeClaims($lead));
        self::assertSame(['finding:'.$finding, 'host:'.self::MEMBER], $this->activeClaims($member));

        $queue = self::getContainer()->get(DisclosureStageQueue::class);
        $leadResumed = $queue->change($run['finding_id'], 'resume', revision: DisclosureStageQueue::revision($run));
        self::assertSame([3, 'running', null], [$leadResumed['stage'], $leadResumed['state'], $leadResumed['reason']]);
        $memberResumed = $queue->change($finding, 'resume', revision: DisclosureStageQueue::revision($restored));
        self::assertSame([2, 'waiting', 'contact_decision'], [$memberResumed['stage'], $memberResumed['state'], $memberResumed['reason']]);
    }

    public function testUnbundleKeepsTheRestoredMembersActiveAndHistoricalRejections(): void
    {
        [$lead, $member, $finding] = $this->bundle();
        $before = $this->row($member);
        $fix = ['id'=>(string) Uuid::v7(), 'hint'=>'Clarify the earlier draft.', 'auditVersion'=>7,
            'contentSha256'=>str_repeat('a', 64), 'at'=>time()];
        $older = [['id'=>(string) Uuid::v7(), 'auditVersion'=>6, 'contentSha256'=>str_repeat('b', 64), 'supersededAt'=>time()] + $fix];
        $decision = ['source'=>'external_audit', 'verdict'=>'fix', 'auditVersion'=>5, 'contentSha256'=>str_repeat('c', 64)];
        $this->db->update('disclosure_stage_run', [
            'details'=>ReportRoundCatalog::json($before['details'] + ['externalFix'=>$fix, 'externalFixHistory'=>$older]),
            'history'=>ReportRoundCatalog::json([['reviewDecision'=>$decision]]),
        ], ['id'=>$member]);

        $this->command('unbundle', ['--lead-run'=>$lead, '--member-host'=>self::MEMBER, '--reason'=>'Separate operator', '--yes'=>true], 'applied');
        $restored = DisclosureStageQueue::currentRun($this->db, $finding);
        self::assertSame($member, $restored['id']);
        self::assertSame($fix, $restored['details']['externalFix']);
        self::assertSame($older, $restored['details']['externalFixHistory']);
        self::assertContains($decision, array_column($restored['history'], 'reviewDecision'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testUnbundleRejectsDispatchedLeadOrWrongMember(bool $dispatch): void
    {
        [$lead, $member] = $this->bundle($dispatch);
        $before = [$this->row($lead), $this->row($member)];
        $this->command('unbundle', ['--lead-run'=>$lead, '--yes'=>true, '--member-host'=>$dispatch ? self::MEMBER : 'other.example.org'],
            $dispatch ? 'lead_draft_bound' : 'member_not_found', Command::FAILURE);
        self::assertSame($before, [$this->row($lead), $this->row($member)]);
    }

    #[TestWith(['verified', null])]
    #[TestWith(['pending', null])]
    #[TestWith(['rejected', null])]
    #[TestWith([null, 'draft'])]
    #[TestWith(['verified', 'unresolved'])]
    public function testUnbundleRejectsLocalLeadAttempts(string|null $state, string|null $tracking): void
    {
        [$lead, $member] = $this->bundle();
        $finding = $this->row($lead)['finding_id'];
        $attempt = (string)Uuid::v7();
        if ($state !== null) {
            $this->draftAttempt($finding, ['attempt_id'=>$attempt, 'state'=>$state, 'safe_to_retry'=>(int)($state === 'rejected')]);
        }
        if ($tracking !== null) {
            $this->db->insert('gmail_draft_follow_up', ['attempt_id'=>$attempt, 'finding_id'=>$finding, 'status'=>$tracking]);
        }
        $before = [$this->row($lead), $this->row($member), $this->activeClaims($lead)];
        $options = ['--lead-run'=>$lead, '--member-host'=>self::MEMBER];
        $this->command('unbundle', $options, 'lead_draft_bound', Command::FAILURE);
        $this->command('unbundle', $options + ['--yes'=>true], 'lead_draft_bound', Command::FAILURE);
        self::assertSame($before, [$this->row($lead), $this->row($member), $this->activeClaims($lead)]);
        self::assertSame([], $this->activeClaims($member));
    }

    #[TestWith(['deleted_internal', 'deleted_internal'])]
    #[TestWith(['verified', 'deleted'])]
    public function testUnbundleAllowsDeletedLeadAttempts(string $state, string $tracking): void
    {
        [$lead] = $this->bundle();
        $finding = $this->row($lead)['finding_id'];
        $attempt = (string)Uuid::v7();
        $this->draftAttempt($finding, ['attempt_id'=>$attempt, 'state'=>$state]);
        $this->db->insert('gmail_draft_follow_up', ['attempt_id'=>$attempt, 'finding_id'=>$finding, 'status'=>$tracking]);
        $this->command('unbundle', ['--lead-run'=>$lead, '--member-host'=>self::MEMBER, '--yes'=>true], 'applied');
    }

    public function testUnbundleRollsBackWhenMemberCannotReserveClaims(): void
    {
        [$lead, $member, $finding, , $round, $writer] = $this->bundle();
        $this->db->delete('pipeline_claim', ['resource_key'=>'finding:'.$finding, 'item_id'=>$lead]);
        [$other] = $this->createRun('other.example.net', 2, 4, 'running');
        $this->claim($other, 'finding:'.$finding);

        $before = [$this->row($lead), $this->row($member), $this->activeClaims($lead)];
        $this->command('unbundle', ['--lead-run'=>$lead, '--member-host'=>self::MEMBER, '--yes'=>true], 'claim_conflict', Command::FAILURE);
        self::assertSame($before, [$this->row($lead), $this->row($member), $this->activeClaims($lead)]);
        self::assertSame([], $this->activeClaims($member));
        self::assertSame(['finding:'.$finding], $this->activeClaims($other));
        self::assertSame('open', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$round]));
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$writer]));
    }

    public function testUnbundleKeepsTheBlockedLeadsSharedHostClaim(): void
    {
        [$lead, $member, $finding] = $this->bundle();
        $domain = $this->db->fetchOne('SELECT domain_id FROM finding WHERE id=?', [$this->row($lead)['finding_id']]);
        $this->db->update('finding', ['domain_id'=>$domain, 'url'=>'<PoC> member'], ['id'=>$finding]);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'stale'], ['id'=>$lead]);

        $before = [$this->row($lead), $this->row($member), $this->activeClaims($lead)];
        $this->command('unbundle', ['--lead-run'=>$lead, '--member-host'=>self::LEAD, '--yes'=>true], 'claim_conflict', Command::FAILURE);
        self::assertSame($before, [$this->row($lead), $this->row($member), $this->activeClaims($lead)]);
        self::assertSame([], $this->activeClaims($member));
    }

    public function testRetargetFiltersPreviewAndChangesOnlyTheTargetAndHistory(): void
    {
        [$first] = $this->createRun('a.example.org', 1, 4, 'waiting', 'deferred', ['deferred'=>['state'=>'running','reason'=>null]]);
        [$second] = $this->createRun('b.example.org', 1, 4, 'waiting', 'deferred');
        [$other] = $this->createRun('c.example.org', 2, 4, 'running');
        $before = [$this->row($first), $this->row($second), $this->row($other)];
        $options = ['--target'=>'2', '--stage'=>'1', '--state'=>'waiting', '--reason'=>'deferred', '--max'=>'1'];
        $preview = $this->command('retarget', $options + ['--dry-run'=>true], 'preview');
        self::assertSame([['run_id'=>$first, 'stage'=>1, 'previous_target'=>4]], $preview['runs']);
        self::assertSame($before, [$this->row($first), $this->row($second), $this->row($other)]);

        $this->command('retarget', $options + ['--yes'=>true], 'applied');
        $row = $this->row($first);
        self::assertSame([1, 2, 'waiting', 'deferred'], [$row['stage'], $row['target'], $row['state'], $row['reason']]);
        self::assertSame($before[0]['details'], $row['details']);
        self::assertSame('target_changed', $row['history'][0]['adminReason']);
        self::assertSame($before[1], $this->row($second));
        self::assertSame($before[2], $this->row($other));

        $this->command('retarget', ['--target'=>'5', '--host'=>['a.example.org'], '--yes'=>true], 'applied');
        self::assertSame(5, $this->row($first)['target']);
    }

    #[TestWith([3, []])]
    #[TestWith([2, ['gmailDispatch'=>123]])]
    public function testRetargetRejectsCurrentStageAboveTargetOrDispatchedRun(int $stage, array $details): void
    {
        [$run] = $this->createRun(self::LEAD, $stage, 4, 'running', details: $details);
        $before = $this->row($run);
        $this->command('retarget', ['--target'=>'2', '--host'=>[self::LEAD], '--yes'=>true], 'no_eligible_runs', Command::FAILURE);
        self::assertSame($before, $this->row($run));
    }

    public function testRetargetRollsBackAllChangesOnARevisionConflict(): void
    {
        [$first] = $this->createRun('a.example.org', 1, 4, 'running');
        [$second] = $this->createRun('b.example.org', 1, 4, 'running');
        $before = [$this->row($first), $this->row($second)];
        $this->db->executeStatement("CREATE TEMP TRIGGER change_next_run AFTER UPDATE ON disclosure_stage_run
            WHEN NEW.id=".$this->db->quote($first)." BEGIN
                UPDATE disclosure_stage_run SET details='{\"changed\":true}' WHERE id=".$this->db->quote($second).";
            END");
        $this->command('retarget', ['--target'=>'2', '--yes'=>true], 'run_changed', Command::FAILURE);
        self::assertSame($before, [$this->row($first), $this->row($second)]);
    }

    private function replacement(string $proof = 'bridge'): array
    {
        $binding = ['attemptId'=>(string)Uuid::v7(), 'draftId'=>'fixture-draft', 'messageId'=>'fixture-message',
            'contentSha256'=>str_repeat('c', 64)];
        [$run, $finding] = $this->createRun(self::LEAD, 4, 4, 'waiting', 'replace_ready',
            ['replaceOf'=>$binding, 'draftCheckAt'=>time()]);
        $attempt = ['account'=>self::ACCOUNT, 'attempt_id'=>$binding['attemptId'], 'case_key'=>str_repeat('e', 64),
            'draft_id'=>$binding['draftId'], 'message_id'=>$binding['messageId'], 'content_sha256'=>$binding['contentSha256']];
        $this->draftAttempt($finding, $attempt);
        if ($proof !== 'bridge') {
            $this->db->insert('gmail_draft_follow_up', ['attempt_id'=>$binding['attemptId'], 'finding_id'=>$finding, 'status'=>'sent',
                'sent_message_id'=>$binding['messageId'], 'content_verified'=>(int)($proof === 'app'),
                'sent_match'=>$proof === 'app' ? 'draft_message_id' : 'recipient_subject']);
        }
        if ($proof !== 'app') {
            $this->ledger->prepare('INSERT INTO gmail_attempt VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)')->execute([
                ...array_values($attempt), $proof === 'bridge' ? 'verification_failed' : 'verified', $proof === 'bridge' ? 'draft_sent' : null,
            ]);
        }
        $this->claim($run, 'host:'.self::LEAD);
        return [$run, $binding];
    }

    private function installManualSentHistory(): void
    {
        $this->db->executeStatement('DROP TABLE IF EXISTS manual_sent_contact');
        require_once dirname(__DIR__).'/migrations/Version20261129160000.php';
        $migration = new \DoctrineMigrations\Version20261129160000($this->db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) {
            $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }
    }

    private function insertManualSend(string $message, int $at, string $recipient = 'contact@example.invalid',
        string $subject = self::TEXT, array $extra = []): int|string
    {
        return $this->db->insert('manual_sent_contact', ['message_id'=>$message, 'recipient'=>$recipient,
            'recipient_domain'=>'example.invalid', 'subject'=>$subject, 'sent_at'=>$at, 'additional_recipients'=>ReportRoundCatalog::json($extra)]);
    }

    private function draftAttempt(string $finding, array $fields): void
    {
        $this->db->insert('gmail_draft_attempt', $fields + [
            'finding_id'=>$finding, 'account'=>self::ACCOUNT, 'case_key'=>str_repeat('e', 64), 'fingerprint'=>str_repeat('a', 64),
            'content_sha256'=>str_repeat('c', 64), 'recipient'=>'contact@example.invalid', 'subject'=>self::TEXT,
            'state'=>'verified', 'language'=>'en', 'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM),
        ]);
    }

    private function claim(string $run, string ...$resources): void
    {
        foreach ($resources as $resource) {
            $this->db->insert('pipeline_claim', ['resource_key'=>$resource, 'item_id'=>$run,
                'holder'=>'disclosure-stages', 'generation'=>1, 'fence'=>1, 'acquired_at'=>date(DATE_ATOM),
                'lease_until'=>date(DATE_ATOM, time()+600)]);
        }
    }

    private function activeClaims(string $run): array
    {
        return $this->db->fetchFirstColumn('SELECT resource_key FROM pipeline_claim WHERE item_id=? AND released_at IS NULL ORDER BY resource_key', [$run]);
    }

    private function draftRound(string $finding, array $members, string $state = 'open'): array
    {
        $round = (string)Uuid::v7();
        $writer = (string)Uuid::v7();
        $basis = json_encode(['bundle'=>$members, 'emailContact'=>['destination'=>'contact@example.invalid']], JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $basis);
        $this->db->insert('ai_text_round', ['id'=>$round, 'finding_id'=>$finding, 'basis'=>$basis,
            'basis_hash'=>$hash, 'state'=>$state, 'created_at'=>time()]);
        $this->db->insert('ai_text_job', ['id'=>$writer, 'round_id'=>$round, 'kind'=>'writer', 'identity'=>'fixture',
            'config'=>'{}', 'state'=>'done', 'created_at'=>time()]);
        return [$round, $writer, $hash];
    }

    private function bundle(bool $dispatch = false): array
    {
        [$member, $finding, $basis] = $this->createRun(self::MEMBER, 2, 4, 'blocked', 'merged_into', ['snapshot'=>'fixture-snapshot']);
        $alias = $this->finding('alias.example.com');
        $round = (string)Uuid::v7();
        $writer = (string)Uuid::v7();
        $details = ['members'=>[$finding=>$basis], 'preChoiceMembers'=>[$finding=>true], 'sharedContact'=>[$finding=>true],
            'duplicates'=>[$alias=>['findingId'=>$finding, 'basis'=>$basis]], 'deferred'=>['state'=>'waiting', 'reason'=>'review_decision'],
            'round'=>$round, 'writer'=>$writer, 'reviewHash'=>str_repeat('a', 64)];
        if ($dispatch) $details['gmailDispatch'] = time();
        [$lead, $leadFinding] = $this->createRun(self::LEAD, 4, 4, 'waiting', 'deferred', $details);
        $this->db->update('disclosure_stage_run', ['details'=>json_encode(['mergedInto'=>['runId'=>$lead], 'snapshot'=>'fixture-snapshot'])],
            ['id'=>$member]);
        $this->db->insert('ai_text_round', ['id'=>$round, 'finding_id'=>$leadFinding, 'basis'=>'{}',
            'basis_hash'=>hash('sha256', '{}'), 'state'=>'open', 'created_at'=>time()]);
        $this->db->insert('ai_text_job', ['id'=>$writer, 'round_id'=>$round, 'kind'=>'writer', 'identity'=>'fixture',
            'config'=>'{}', 'state'=>'queued', 'created_at'=>time()]);
        $this->claim($lead, 'host:'.self::LEAD, 'finding:'.$leadFinding, 'host:'.self::MEMBER, 'finding:'.$finding);
        return [$lead, $member, $finding, $alias, $round, $writer];
    }

    private function createRun(string $host, int $stage, int $target, string $state, ?string $reason = null, array $details = [], string $url = '<PoC>'): array
    {
        $finding = $this->finding($host, $url);
        $id = (string)Uuid::v7();
        $basis = hash('sha256', $finding);
        $this->db->insert('disclosure_stage_run', ['id'=>$id, 'finding_id'=>$finding, 'basis'=>$basis,
            'stage'=>$stage, 'target'=>$target, 'state'=>$state, 'reason'=>$reason, 'history'=>'[]',
            'details'=>json_encode($details, JSON_THROW_ON_ERROR), 'updated_at'=>time()]);
        return [$id, $finding, $basis];
    }

    private function reproductionFailureRun(bool $deferred): array
    {
        $failure = ['state'=>'blocked', 'reason'=>'cribrum_failed'];
        $details = $deferred ? ['deferred'=>$failure] : [];
        [$run, $finding] = $this->createRun(self::LEAD, 3, 4, $deferred ? 'waiting' : 'blocked', $deferred ? 'deferred' : 'cribrum_failed', $details);
        $history = [$failure, ['state'=>'running', 'reason'=>null, 'retryReason'=>'cribrum_failed'], $failure];
        if ($deferred) $history[] = ['state'=>'waiting', 'reason'=>'deferred'];
        $this->db->update('disclosure_stage_run', ['history'=>ReportRoundCatalog::json(array_map(
            static fn (array $event): array => ['stage'=>3, 'target'=>4, 'at'=>time()] + $event, $history))], ['id'=>$run]);
        return [$run, $finding];
    }

    private function researchedNoContactRun(string $reason = 'contact_decision'): array
    {
        $previous = (string)Uuid::v7();
        $details = [];
        if ($reason === 'deferred') $details['deferred'] = ['state'=>'waiting', 'reason'=>'contact_decision'];
        [$run, $finding] = $this->createRun(self::LEAD, 2, 4, 'waiting', $reason, $details);
        $lookup = $this->researchMiss($finding, 'ai_web');
        $details['research'] = ['security_txt'=>$this->researchMiss($finding, 'security_txt'), 'ai_web'=>$lookup];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details),
            'history'=>ReportRoundCatalog::json([['reason'=>'refresh_web', 'lookup'=>$previous, 'at'=>time()-1]])], ['id'=>$run]);
        return [$run, $finding, $lookup];
    }

    private function researchMiss(string $finding, string $provider): string
    {
        $lookup = (string)Uuid::v7();
        $binding = $this->researchBinding($finding);
        $now = date('Y-m-d H:i:s');
        $this->db->insert('contact_research_job', ['id'=>$lookup, 'finding_id'=>$finding, 'provider'=>$provider,
            'hostname'=>$binding['queried_domain'], 'case_binding'=>$binding['case_binding'], 'consent'=>0,
            'state'=>'completed', 'created_at'=>$now]);
        $this->db->insert('contact_discovery', ['id'=>$lookup, 'finding_id'=>$finding, 'provider'=>$provider,
            'fetched_at'=>$now, 'result'=>ReportRoundCatalog::json(['status'=>'not_found', 'contacts'=>[]] + $binding)]);
        return $lookup;
    }

    private function researchBinding(string $finding): array
    {
        $binding = ContactDiscoveryService::bindingFor($this->db, $this->entityManager->find(Finding::class, $finding));
        return ['queried_domain'=>$binding['domain'], 'case_binding'=>$binding['fingerprint']];
    }

    private function finding(string $host, string $url = '<PoC>'): string
    {
        $domain = $this->entityManager->getRepository(Domain::class)->findOneBy(['hostname'=>$host]) ?? (new Domain())->setHostname($host);
        $finding = (new Finding())->setDomain($domain)->setUrl($url)->setTitle(self::TEXT)->setType('unclassified');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();
        return $finding->getId();
    }

    private function row(string $run): array
    {
        return DisclosureStageQueue::decode($this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$run]));
    }

    private function command(string $command, array $options, string $status, int $exit = Command::SUCCESS): array
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:stages:'.$command));
        self::assertSame($exit, $tester->execute($options), $tester->getDisplay());
        $display = $tester->getDisplay();
        self::assertSame(1, substr_count($display, "\n"));
        $result = json_decode($display, true, flags: JSON_THROW_ON_ERROR);
        $privateOutput = $command === 'close-sent-replacement' && $status === 'preview'
            ? ReportRoundCatalog::json(array_diff_key($result, ['draft_id'=>true, 'message_id'=>true, 'sent_message_id'=>true])) : $display;
        foreach (['@', 'example.org', 'example.net', 'example.com', self::TEXT, 'Separate operator', 'fixture-draft', '<PoC>'] as $privateValue) {
            self::assertStringNotContainsString($privateValue, $privateOutput);
        }
        self::assertSame($status, $result['status'], $display);
        return $result;
    }

    private function sentReplacementOptions(array $preview): array
    {
        $options = ['--yes'=>true, '--revision'=>$preview['revision'], '--draft-id'=>$preview['draft_id'], '--message-id'=>$preview['message_id']];
        return $preview['sent_message_id'] === null ? $options : $options + ['--sent-message-id'=>$preview['sent_message_id']];
    }
}
