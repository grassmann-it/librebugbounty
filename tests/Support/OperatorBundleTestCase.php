<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\{Finding, RetestRun};
use App\Pipeline\Operator\{BundleCandidateFinder, OperatorDirectory, OperatorEvidence};
use App\Service\{CaseEmailQueue, ContactDiscoveryService, ContactRouteService, ContactWorklist, DisclosureStageQueue, EmailPreparationService,
    FindingService, GmailDraftGatewayInterface, GmailDraftService, OperatorBundleDecision, PublishedContactPage, ReportProjectionService,
    ReportRoundCatalog, ReportRoundService, SettingsService, WorkerProofResolver};
use App\Tests\DatabaseTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Uid\Uuid;

abstract class OperatorBundleTestCase extends DatabaseTestCase
{
    protected Connection $db;
    protected DisclosureStageQueue $queue;
    protected OperatorBundleDecision $decisions;
    protected BundleCandidateFinder $finder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        foreach (['disclosure_bundle_proposal_member','disclosure_bundle_proposal','disclosure_stage_run','disclosure_spend','disclosure_budget',
            'pipeline_claim','pipeline_member','pipeline_bundle','operator_host','disclosure_operator_revision','disclosure_operator','disclosure_evidence',
            'disclosure_protection','legacy_import_membership','legacy_import_entry','legacy_import_head','legacy_import_batch'] as $table) {
            $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
        foreach (['20261022000000','20261124000000','20261124030000','20261124040000','20261124060000','20261124070000','20261124080000',
            '20261126020000','20261126030000','20261126160000','20261126160200','20261126173700','20261126173800','20261127010000',
            '20261127110000','20261127120000','20261128170500'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }
        $container = self::getContainer();
        $container->set(PublishedContactPage::class, new PublishedContactPage(new MockHttpClient(static fn () =>
            throw new \LogicException('Unexpected public-page request'))));
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        foreach (['submit','replace','delete','reconcile','sync'] as $operation) $gateway->expects(self::never())->method($operation);
        $container->set(GmailDraftService::class, new GmailDraftService($this->db, $container->get(EmailPreparationService::class),
            $gateway, 'reports@example.org', $container->get(CaseEmailQueue::class)));
        $container->get(SettingsService::class)->save(['gmail.auto_mutations'=>'0', 'ai.round.writer'=>'dry-run','ai.round.reviewer'=>'dry-run']);
        $this->decisions = $container->get(OperatorBundleDecision::class);
        $this->finder = $container->get(BundleCandidateFinder::class);
        $this->queue = $container->get(DisclosureStageQueue::class);
    }

    protected function addCase(string $host, int $target = 3, bool $researched = true, string $path = '/catalog?view=fixture'): Finding
    {
        $service = self::getContainer()->get(FindingService::class);
        $finding = $service->createFinding('https://'.$host.$path, type: 'unclassified', expectedEvidence: 'FIXTURE');
        $observation = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'FIXTURE']]]);
        $this->entityManager->persist($observation);
        $this->entityManager->flush();
        $service->assess($finding, 'confirmed');
        self::assertSame('eligible', self::getContainer()->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $run = $this->queue->enqueue($finding, $target, ['hunter_credits'=>0,'web_microusd'=>0]);
        if ($researched) {
            $this->db->update('disclosure_stage_run', ['stage'=>min(2, $target), 'state'=>$target === 1 ? 'done' : 'running'], ['id'=>$run['id']]);
        }
        return $finding;
    }

    protected function runFor(Finding $finding): array
    {
        return $this->queue->current($finding->getId());
    }

    protected function proposalFor(Finding $finding): array
    {
        return $this->decisions->get($this->runFor($finding)['details']['operatorBundleProposal']);
    }

    protected function refreshProposal(string $runId): ?array
    {
        $prepared = $this->decisions->prepareRefresh($runId);
        return $this->db->transactional(fn () => $this->decisions->refresh($runId, $prepared));
    }

    protected function writerActions(Finding $case): array
    {
        $container = self::getContainer();
        $worklist = $container->get(ContactWorklist::class);
        $rounds = $container->get(ReportRoundService::class);
        $id = $case->getId();
        $state = $container->get(CaseEmailQueue::class)->state($case, 'en');
        self::assertNotEmpty($state['basis']);
        $input = [
            'binding'=>ContactDiscoveryService::bindingFor($this->db, $case)['fingerprint'],
            'revision'=>$container->get(ContactRouteService::class)->state($case)['revision'],
            'snapshot'=>$worklist->draftSnapshot($id), 'language'=>'en', 'profile'=>'dry-run', 'catalog'=>$state['catalog'],
        ];
        $start = static fn () => $rounds->start($case, $state['id'], 'en', $state['basis'], ['dry-run'], null, false, false,
            $state['catalog'], forEmail: true, writerPages: []);
        return [static fn () => $worklist->handoff($id, $input, 'draft'), fn () => $this->db->transactional($start)];
    }

    protected function assertWritersHeld(array $actions): void
    {
        foreach ($actions as $write) {
            try {
                $write();
                self::fail('A writer bypassed the operator hold.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('Betreiberentscheidung', $error->getMessage());
            }
        }
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_round'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    protected function recordOperator(array $hosts, string $registration = 'DE:HRB:18427'): string
    {
        $directory = self::getContainer()->get(OperatorDirectory::class);
        $name = $registration === 'DE:HRB:18427' ? 'Example Shop GmbH' : 'Example Retail GmbH';
        $operator = $directory->recordSeat($registration, $name, 'Beispielweg 7, 12345 Musterstadt', 'DE',
            $this->hostEvidence($hosts[0], 'Register '.$registration))['operatorRef'];
        foreach ($hosts as $host) $directory->recordHost($operator, 'operator', $this->hostEvidence($host));
        return $operator;
    }

    protected function hostEvidence(string $host, string $span = 'legal company responsible for site'): OperatorEvidence
    {
        return new OperatorEvidence($host, 'https://'.$host.'/impressum', $span,
            hash('sha256', $host.$span), new \DateTimeImmutable('-1 day'));
    }

    protected function publishMailbox(Finding $case, string $address = 'security@example-shop.de', bool $select = true, bool $legal = false): void
    {
        $host = $case->getDomain()->getHostname();
        $attempt = (string) Uuid::v7();
        $this->db->insert('contact_discovery', ['id'=>$attempt, 'finding_id'=>$case->getId(), 'provider'=>'security_txt',
            'fetched_at'=>date('Y-m-d H:i:s'), 'result'=>ReportRoundCatalog::json([
                'status'=>'found','source'=>'https://'.$host.'/.well-known/security.txt','queried_domain'=>$host,
                'contacts'=>[['channel'=>'email','value'=>$address]],
            ] + ($legal ? ['metadata'=>['operators'=>[
                ['name'=>'Example Shop GmbH','type'=>'imprint','source'=>'https://'.$host.'/impressum'],
            ]]] : []))]);
        if (!$select) return;
        self::getContainer()->get(ContactRouteService::class)->save($case, ['mode'=>'suggestion','revision'=>'none',
            'attempt_id'=>$attempt,'contact_index'=>'0']);
    }
}
