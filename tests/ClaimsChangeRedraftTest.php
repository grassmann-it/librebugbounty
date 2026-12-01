<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\ErrorLeadAcceptCommand;
use App\Entity\{Finding, HttpObservation, RetestRun};
use App\Service\{
    CaseEmailQueue, ContactRouteService, CribrumClaimService, CribrumObservationStore, DisclosureStageQueue, EmailPreparationService,
    DisclosureRecordService, ErrorLeadReview, FindingService, GmailDraftGatewayInterface, GmailDraftService, GmailDraftTracking,
    GmailFollowUpService, RecipientDomainCheck, ReportProjectionService, ReportRoundAdapter, ReportRoundCatalog, ReportRoundWorker,
    SettingsService, WorkerProofResolver
};
use App\Tests\Support\RecipientDnsFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\{Application, Command\Command, Tester\CommandTester};

final class ClaimsChangeRedraftTest extends DatabaseTestCase
{
    private const HOST = 'case.example.test';
    private const DIAGNOSTIC = 'SQLSTATE fixture database diagnostic';
    private const REPORT = ['subject'=>'Security report', 'opening'=>'Here is the affected section.', 'closing'=>'Thank you for your time.'];
    private Connection $db;
    private DisclosureStageQueue $stages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261022000000','20261124000000','20261124010000','20261124030000','20261124040000','20261124060000',
            '20261124070000','20261124080000','20261126020000','20261126030000','20261126160000','20261126160200',
            '20261127050000','20261127090000','20261127120000','20261128120000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        }
        $container = self::getContainer();
        $dns = new RecipientDnsFixture();
        $dns->answers[self::HOST] = [DNS_MX=>[['target'=>'mx.example.test']]];
        $container->set(RecipientDomainCheck::class, new RecipientDomainCheck($dns, new ArrayAdapter()));
        $container->get(SettingsService::class)->save(['ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run']);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
            $this->db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
            foreach (['pipeline_claim','pipeline_member','pipeline_bundle','operator_host','disclosure_operator_revision','disclosure_operator',
                'disclosure_evidence','disclosure_protection','legacy_import_membership','legacy_import_entry','legacy_import_head',
                'legacy_import_batch'] as $table) {
                $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
            }
        }
        parent::tearDown();
    }

    #[TestWith(['done'])]
    #[TestWith(['invalid_output'])]
    #[TestWith(['stage_timeout'])]
    #[TestWith(['unknown'])]
    public function testErrorLeadGatesWriterAndRecordsUnavailableChecks(string $outcome): void
    {
        $finding = $this->finding();
        $observation = $this->observation($finding);
        // The observation predates the queue or its classification was added through a backfill.
        $this->db->delete('error_lead_run', ['observation_id'=>$observation->getId()]);
        $this->start($finding, 3);
        $this->stages->once();
        $run = $this->stages->current($finding->getId());
        self::assertSame([3, 'running', 'error_lead_pending'], [$run['stage'], $run['state'], $run['reason']]);
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM error_lead_run'));
        $this->stages->once();
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));

        if ($outcome === 'stage_timeout') {
            $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.errorLeadWaitUntil',unixepoch()-1) WHERE id=?", [$run['id']]);
        } else {
            $this->db->update('error_lead_run', $outcome === 'unknown'
                ? ['state'=>'dispatching','updated_at'=>time()-301] : ['state'=>$outcome], ['observation_id'=>$observation->getId()]);
        }
        $expectedBasis = $run['basis'];
        $expectedSnapshot = $run['details']['snapshot'];
        if ($outcome === 'done') {
            $proposal = $this->proposal($observation, 'sql_query', 0.96);
            self::getContainer()->get(ErrorLeadReview::class)->decide($finding, $proposal, '0', true);
            $basis = $this->stages->basis($finding);
            self::assertNotNull($basis);
            self::assertContains('information_disclosure', $basis['components']);
            self::assertNotSame($expectedBasis, $basis['hash']);
            $expectedBasis = $basis['hash'];
            $expectedSnapshot = $basis['snapshot'];
        }
        $runId = $run['id'];
        $this->stages->once();
        $run = $this->stages->current($finding->getId());
        self::assertSame([$runId, 3, 'running', null], [$run['id'], $run['stage'], $run['state'], $run['reason']]);
        self::assertSame($expectedBasis, $run['basis']);
        self::assertSame($expectedSnapshot, $run['details']['claimSnapshots'][$finding->getId()]);
        self::assertSame($outcome, $run['details']['errorLeadChecks'][$finding->getId()][0]['state']);
        self::assertSame($outcome !== 'done', in_array('error_lead_unavailable', array_column($run['history'], 'reason'), true));
        self::assertSame('queued', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$run['details']['writer']]));
        $this->stages->once();
        self::assertSame(1, (int)$this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE kind='writer'"));
    }

    public function testErrorLeadAcceptFiltersAndSelectsOnlySuspicionsThroughReview(): void
    {
        $finding = $this->finding();
        $observation = $this->observation($finding);
        $valid = $this->proposal($observation, 'sql_injection', 0.93);
        $sameClaim = $this->proposal($observation, 'sql_injection', 0.91);
        $low = $this->proposal($observation, 'sql_query', 0.7);
        $other = $this->proposal($observation, 'stack_trace', 0.99);
        $otherHost = $this->proposal($this->observation($this->finding('other.example.test')), 'sql_injection', 0.99);
        $command = $this->acceptCommand();
        $args = ['--host'=>strtoupper(self::HOST).'.', '--category'=>['sql_injection','sql_query'], '--min-confidence'=>'0.9'];
        self::assertSame(Command::SUCCESS, $command->execute($args + ['--dry-run'=>true, '--yes'=>true], ['interactive'=>false]));
        $preview = $command->getDisplay();
        self::assertStringContainsString(self::HOST, $preview);
        self::assertStringContainsString(self::DIAGNOSTIC, $preview);
        self::assertStringNotContainsString('other.example.test', $preview);
        self::assertStringNotContainsString('stack_trace', $preview);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM error_lead_proposal WHERE decision IS NOT NULL'));
        self::assertSame(Command::INVALID, $command->execute($args, ['interactive'=>false]));
        self::assertSame(Command::SUCCESS, $command->execute($args + ['--yes'=>true], ['interactive'=>false]));
        foreach ([$valid, $sameClaim, $low, $other, $otherHost] as $id) {
            self::assertSame(in_array($id, [$valid, $sameClaim], true) ? 'accepted' : null,
                $this->db->fetchOne('SELECT decision FROM error_lead_proposal WHERE id=?', [$id]));
        }
        $claim = $this->db->fetchAssociative("SELECT state,report_selected FROM finding_claim WHERE finding_id=? AND claim='sqli_suspected'", [$finding->getId()]);
        self::assertSame(['state'=>'suspected','report_selected'=>1], $claim);
    }

    public function testErrorLeadAcceptLeavesAProposalOpenWhenItsEvidenceNoLongerMatches(): void
    {
        $observation = $this->observation($this->finding());
        $id = $this->proposal($observation, 'sql_injection', 0.95);
        $this->db->executeStatement("UPDATE error_lead_proposal SET evidence_span=json_set(evidence_span,'$.quote',?) WHERE id=?",
            ['Beleg geändert', $id]);
        $command = $this->acceptCommand();
        self::assertSame(Command::FAILURE, $command->execute(['--yes'=>true], ['interactive'=>false]));
        self::assertNull($this->db->fetchOne('SELECT decision FROM error_lead_proposal WHERE id=?', [$id]));
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM finding_claim WHERE claim='sqli_suspected'"));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testClaimsChangeRewritesDraftAndKeepsGmailReplacementAtApproval(bool $gmail): void
    {
        $container = self::getContainer();
        if ($gmail) {
            $gateway = $this->createMock(GmailDraftGatewayInterface::class);
            $gateway->method('configured')->willReturn(true);
            $gateway->expects(self::once())->method('submit')->willReturnCallback(static fn (array $request): array =>
                ['state'=>'verified','ok'=>true,'draft_id'=>'fixture-draft','message_id'=>'fixture-message'] + $request);
            $gateway->expects(self::never())->method('replace');
            $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class),
                $gateway, 'reports@example.test', $container->get(CaseEmailQueue::class)));
        }
        $finding = $this->finding();
        $this->start($finding, 5, $gmail);
        $this->stages->once();
        $this->finish('writer', self::REPORT);
        $this->review();
        $this->stages->once();
        $before = $this->stages->current($finding->getId());
        self::assertSame($gmail ? [5, 'done', null] : [5, 'waiting', 'gmail_ready'], [$before['stage'], $before['state'], $before['reason']]);
        $old = $before['details']['writer'];
        // Legacy runs have only the lead snapshot.
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_remove(details,'$.claimSnapshots') WHERE id=?", [$before['id']]);
        $observation = $this->observation($finding);
        $this->db->update('error_lead_run', ['state'=>'done'], ['observation_id'=>$observation->getId()]);
        $id = $this->proposal($observation, 'sql_query', 0.96);
        self::assertFalse($this->stages->pending());
        $container->get(ErrorLeadReview::class)->decide($finding, $id, '0', true);

        self::assertTrue($this->stages->pending());
        $this->stages->once();
        $run = $this->stages->current($finding->getId());
        self::assertSame([$before['id'], 3, 'running', 'claims_changed'], [$run['id'], $run['stage'], $run['state'], $run['reason']]);
        self::assertSame($old, $run['details']['redraftOf']);
        self::assertSame('superseded', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$before['details']['round']]));
        self::assertSame($gmail, isset($run['details']['replaceOf']));
        $this->stages->once();
        $writer = $this->finish('writer', ['opening'=>'The report includes the additional observation.'] + self::REPORT);
        self::assertNotSame($old, $writer['id']);
        $this->review();
        if (!$gmail) $this->stages->once();
        $run = $this->stages->current($finding->getId());
        self::assertSame($gmail ? [4, 'waiting', 'replace_ready'] : [5, 'waiting', 'gmail_ready'], [$run['stage'], $run['state'], $run['reason']]);
        self::assertSame(1, count(array_keys(array_column($run['history'], 'reason'), 'claims_changed', true)));
        self::assertFalse($this->stages->pending());
        if ($gmail) {
            $container->get(SettingsService::class)->save(['gmail.auto_mutations'=>'1']);
            $result = $this->stages->replaceGmailDraft($finding->getId(), DisclosureStageQueue::revision($run));
            self::assertSame('replace_ready', $result['reason']);
            self::assertSame('fixture-draft', $this->db->fetchOne('SELECT draft_id FROM gmail_draft_attempt WHERE attempt_id=?', [$before['id']]));
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testClaimsChangeKeepsDeletedGmailDraftInFollowUp(bool $autoMutations): void
    {
        $container = self::getContainer();
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        $gateway->expects(self::once())->method('submit')->willReturnCallback(static fn (array $request): array =>
            ['state'=>'verified','ok'=>true,'draft_id'=>'fixture-draft','message_id'=>'fixture-message'] + $request);
        $gateway->expects(self::once())->method('track')->willReturnCallback(static fn (array $request): array =>
            ['state'=>'deleted','ok'=>true,'draft_id'=>'fixture-draft'] + $request);
        $gateway->expects(self::never())->method('replace');
        $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class),
            $gateway, 'reports@example.test', $container->get(CaseEmailQueue::class)));
        $settings = $container->get(SettingsService::class);
        $tracking = new GmailDraftTracking($this->db, $gateway, $settings, $container->get(DisclosureRecordService::class), 'reports@example.test');
        $followUp = $container->get(GmailFollowUpService::class);

        $finding = $this->finding();
        $this->start($finding, 5, gmail: true);
        $this->stages->once();
        $this->finish('writer', self::REPORT);
        $this->review();
        $this->stages->once();
        $before = $this->stages->current($finding->getId());
        self::assertSame([5, 'done'], [$before['stage'], $before['state']]);
        $attempt = $before['id'];
        $settings->save(['gmail.auto_mutations'=>$autoMutations ? '1' : '0']);
        self::assertSame(['job'=>$attempt, 'state'=>'deleted'], $tracking->once());
        self::assertSame('verified', $this->db->fetchOne('SELECT state FROM gmail_draft_attempt WHERE attempt_id=?', [$attempt]));
        $reminder = array_column($followUp->queue()['rows'], null, 'attempt_id')[$attempt];
        self::assertGreaterThan(0, $reminder['due_at']);

        $observation = $this->observation($finding);
        $this->db->update('error_lead_run', ['state'=>'done'], ['observation_id'=>$observation->getId()]);
        $proposal = $this->proposal($observation, 'sql_query', 0.96);
        $container->get(ErrorLeadReview::class)->decide($finding, $proposal, '0', true);
        $this->stages->once();

        $run = $this->stages->current($finding->getId());
        self::assertSame([$before['id'], 5, 'waiting', 'draft_removed'], [$run['id'], $run['stage'], $run['state'], $run['reason']]);
        self::assertArrayNotHasKey('replaceOf', $run['details']);
        self::assertSame(['status'=>'deleted', 'due_at'=>$reminder['due_at']],
            $this->db->fetchAssociative('SELECT status,due_at FROM gmail_draft_follow_up WHERE attempt_id=?', [$attempt]));
        self::assertSame($reminder, array_column($followUp->queue()['rows'], null, 'attempt_id')[$attempt] ?? null);
        self::assertFalse($this->stages->pending());
    }

    public function testAcceptingACompletedBundleLeadsProposalWhileAMemberWaitsRebasesBeforeTheFirstWriter(): void
    {
        $lead = $this->finding();
        $member = $this->finding(path: '/second-section');
        $leadObservation = $this->observation($lead);
        $memberObservation = $this->observation($member);
        $this->db->update('error_lead_run', ['state'=>'done'], ['observation_id'=>$leadObservation->getId()]);
        $proposal = $this->proposal($leadObservation, 'sql_query', 0.96);

        $this->stages = self::getContainer()->get(DisclosureStageQueue::class);
        $initial = $this->stages->enqueue($lead, 3);
        self::assertSame($initial['id'], $this->stages->enqueue($member, 3)['id']);
        $this->stages->once();
        $this->stages->once();
        $this->stages->once();
        $pending = $this->stages->current($lead->getId());
        self::assertSame([$initial['id'], 3, 'running', 'error_lead_pending'],
            [$pending['id'], $pending['stage'], $pending['state'], $pending['reason']]);
        self::assertSame('done', $pending['details']['errorLeadChecks'][$lead->getId()][0]['state']);
        self::assertSame('queued', $pending['details']['errorLeadChecks'][$member->getId()][0]['state']);
        self::assertSame([$memberObservation->getId()], $pending['details']['errorLeadPending']);
        self::assertNull($this->db->fetchOne('SELECT decision FROM error_lead_proposal WHERE id=?', [$proposal]));
        self::assertSame(0, (int)$this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE kind='writer'"));

        self::getContainer()->get(ErrorLeadReview::class)->decide($lead, $proposal, '0', true);
        $basis = $this->stages->basis($lead);
        self::assertNotNull($basis);
        self::assertNotSame($pending['basis'], $basis['hash']);
        self::assertNotSame($pending['details']['snapshot'], $basis['snapshot']);
        $this->db->update('error_lead_run', ['state'=>'done'], ['observation_id'=>$memberObservation->getId()]);
        $this->stages->once();
        $this->stages->once();

        $run = $this->stages->current($lead->getId());
        self::assertSame([$initial['id'], 3, 'running', null], [$run['id'], $run['stage'], $run['state'], $run['reason']]);
        self::assertSame($basis['hash'], $run['basis']);
        self::assertSame($basis['snapshot'], $run['details']['snapshot']);
        self::assertSame($basis['snapshot'], $run['details']['claimSnapshots'][$lead->getId()]);
        self::assertArrayHasKey($member->getId(), $run['details']['claimSnapshots']);
        self::assertSame([['id'=>$run['details']['writer'], 'round_id'=>$run['details']['round'], 'state'=>'queued']],
            $this->db->fetchAllAssociative("SELECT id,round_id,state FROM ai_text_job WHERE kind='writer'"));
    }

    public function testClaimsChangeOnABundleMemberGatesAndRewritesTheLeadDraft(): void
    {
        $lead = $this->finding();
        $member = $this->finding(path: '/second-section');
        $observation = $this->observation($member);
        $this->stages = self::getContainer()->get(DisclosureStageQueue::class);
        $initial = $this->stages->enqueue($lead, 3);
        self::assertSame($initial['id'], $this->stages->enqueue($member, 3)['id']);
        $this->stages->once();
        $this->stages->once();
        $this->stages->once();
        $pending = $this->stages->current($lead->getId());
        self::assertSame('error_lead_pending', $pending['reason']);
        self::assertSame([$observation->getId()], $pending['details']['errorLeadPending']);
        $this->db->update('error_lead_run', ['state'=>'done'], ['observation_id'=>$observation->getId()]);
        $this->stages->once();
        $writer = $this->finish('writer', self::REPORT);
        $this->stages->once();
        $before = $this->stages->current($lead->getId());
        self::assertSame([3, 'done'], [$before['stage'], $before['state']]);
        self::assertArrayHasKey($member->getId(), $before['details']['claimSnapshots']);

        $this->proposal($observation, 'sql_query', 0.94);
        self::assertSame(Command::SUCCESS, $this->acceptCommand()->execute(['--yes'=>true], ['interactive'=>false]));
        $this->stages->once();
        $run = $this->stages->current($lead->getId());
        self::assertSame([$before['id'], 3, 'running', 'claims_changed'], [$run['id'], $run['stage'], $run['state'], $run['reason']]);
        self::assertNotSame($before['details']['members'][$member->getId()], $run['details']['members'][$member->getId()]);
        $this->stages->once();
        $rewritten = $this->finish('writer', ['opening'=>'The report covers both sections.'] + self::REPORT);
        self::assertNotSame($writer['id'], $rewritten['id']);
    }

    private function finding(string $host = self::HOST, string $path = ''): Finding
    {
        $container = self::getContainer();
        $service = $container->get(FindingService::class);
        $marker = 'die bestätigte Fundstelle';
        $finding = $service->createFinding('https://'.$host.$path, type:'unclassified', expectedEvidence:$marker);
        $proof = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>$marker]]]);
        $this->entityManager->persist($proof);
        $this->entityManager->flush();
        $service->assess($finding, 'confirmed');
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual','revision'=>'none','channel'=>'email','destination'=>'security@'.$host,
        ]);
        return $finding;
    }

    private function observation(Finding $finding): HttpObservation
    {
        $container = self::getContainer();
        $observation = $container->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1,'httpStatus'=>500,'finalUrl'=>$finding->getPocUrl(),'contentType'=>'text/plain','redirectChain'=>[],
            'headers'=>[],'rawHtml'=>self::DIAGNOSTIC,'rawHtmlBytes'=>strlen(self::DIAGNOSTIC),'rawHtmlTruncated'=>false,
            'domText'=>null,'domTextBytes'=>null,'domTextTruncated'=>false,
        ], requestContextSha256:WorkerProofResolver::requestContextSha256($finding));
        $container->get(CribrumClaimService::class)->attachClassification($observation, [
            'schema'=>1,'signals'=>[['code'=>'error_response','mode'=>'active']],
        ]);
        $container->get(ReportProjectionService::class)->refresh($finding);
        return $observation;
    }

    private function proposal(HttpObservation $observation, string $category, float $confidence): string
    {
        $this->db->insert('error_lead_proposal', [
            'observation_id'=>$observation->getId(),'artifact_sha256'=>$observation->getArtifactSha256(),
            'category'=>$category,'confidence'=>$confidence,'rationale'=>'fixture',
            'evidence_span'=>ReportRoundCatalog::json(['field'=>'html','startByte'=>0,'endByte'=>strlen(self::DIAGNOSTIC),'quote'=>self::DIAGNOSTIC]),
        ]);
        return (string)$this->db->lastInsertId();
    }

    private function acceptCommand(): CommandTester
    {
        $command = new ErrorLeadAcceptCommand($this->entityManager, self::getContainer()->get(ErrorLeadReview::class));
        (new Application())->add($command);
        return new CommandTester($command);
    }

    private function start(Finding $finding, int $target, bool $gmail = false): void
    {
        $this->stages = self::getContainer()->get(DisclosureStageQueue::class);
        $this->stages->enqueue($finding, $target, ['gmail_mode'=>$gmail ? 'auto' : 'batch']);
        $this->stages->once();
        $this->stages->once();
        self::assertSame(3, $this->stages->current($finding->getId())['stage']);
    }

    private function finish(string $kind, array $result): array
    {
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        $job = $worker->claim();
        self::assertNotNull($job);
        self::assertSame($kind, $job['kind']);
        $receipt = $worker->finish($job, ['state'=>'done','result'=>$result,'usage'=>['input'=>100,'output'=>20,'cached'=>null]]);
        self::assertSame('done', $receipt['state']);
        return $job;
    }

    private function review(): void
    {
        $this->stages->once();
        $this->stages->once();
        $this->finish('review', ['verdict'=>'approved','feedback'=>'','checks'=>array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true),
            'coverage'=>[true],'openPoints'=>[]]);
        $this->stages->once();
    }
}
