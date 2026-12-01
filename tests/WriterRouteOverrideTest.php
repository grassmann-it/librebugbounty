<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\DisclosureRetryCommand;
use App\Entity\{Finding, RetestRun};
use App\Service\{
    AiConnectionStore, CaseEmailQueue, CommandCodeBudget, ContactRouteService, DisclosureStageQueue, EmailPreparationService, FindingService,
    GmailDraftGatewayInterface, GmailDraftService, ReportProjectionService, ReportRoundAdapter, ReportRoundWorker,
    SettingsService, UiTranslator, WorkerProofResolver
};
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Console\{Application, Command\Command, Helper\QuestionHelper, Tester\CommandTester};

final class WriterRouteOverrideTest extends DatabaseTestCase
{
    private const HOST = 'writer-route.example.test';
    private const MODEL = 'moonshotai/Kimi-K3';
    private const KIMI = 'ui-commandcode-628799ffe62ba69c';
    private const TEXT = ['subject'=>'Notice', 'opening'=>'I am writing about the affected section.', 'closing'=>'Thank you for your time.'];
    private const RATES = ['source'=>'Test fixture', 'checked'=>'2026-11-28', 'currency'=>'USD', 'input'=>1000, 'cached'=>500, 'output'=>3000];

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->entityManager->getConnection();
        $db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261022000000','20261124000000','20261124010000','20261124030000','20261124040000','20261124060000',
            '20261124070000','20261124080000','20261126020000','20261126030000','20261126160000','20261126160200','20261127120000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }
        self::getContainer()->get(SettingsService::class)->save([
            'ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run', 'stages.review_revisions'=>'1',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager)) {
            $db = $this->entityManager->getConnection();
            $db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
            $db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
            foreach (['pipeline_claim','pipeline_member','pipeline_bundle','operator_host','disclosure_operator_revision','disclosure_operator',
                'disclosure_evidence','disclosure_protection','legacy_import_membership','legacy_import_entry','legacy_import_head',
                'legacy_import_batch'] as $table) {
                $db->executeStatement('DROP TABLE IF EXISTS '.$table);
            }
        }
        parent::tearDown();
    }

    #[TestWith(['redraft', 'gmail_ready'])]
    #[TestWith(['replace_draft', 'replace_ready'])]
    public function testWriterAndRevisionUseTheOverrideForOneRound(string $reason, string $checkpoint): void
    {
        $this->configureKimi(['writer'], self::RATES);
        $finding = $this->atReviewedDraft($reason === 'replace_draft');
        $queue = self::getContainer()->get(DisclosureStageQueue::class);
        $retry = $this->retry();
        $args = ['--reason'=>$reason, '--host'=>[self::HOST], '--writer-route'=>self::KIMI];
        $before = $queue->current($finding->getId());
        self::assertSame(Command::SUCCESS, $retry->execute($args + ['--dry-run'=>true]), $retry->getDisplay());
        self::assertSame($before, $queue->current($finding->getId()));
        $retry->setInputs(['yes']);
        self::assertSame(Command::SUCCESS, $retry->execute($args), $retry->getDisplay());
        $override = $queue->current($finding->getId())['details']['writerRouteOverride'];
        self::assertSame(self::KIMI, $override['profile']);

        $queue->once();
        $this->finish('writer', self::KIMI, ['opening'=>'Here is the updated report.'] + self::TEXT);
        $queue->once();
        $queue->once();
        $this->finish('review', 'dry-run', self::review(changes: true));
        $queue->once();
        $this->finish('revision', self::KIMI, ['opening'=>'The affected section is described below.'] + self::TEXT);
        $queue->once();
        $this->finish('review', 'dry-run', self::review());
        $queue->once();
        if ($reason === 'redraft') $queue->once();

        $completed = $queue->current($finding->getId());
        self::assertSame($checkpoint, $completed['reason']);
        self::assertArrayNotHasKey('writerRouteOverride', $completed['details']);
        self::assertSame([$override], array_column($completed['history'], 'writerRouteOverride'));
        self::assertSame('dry-run', self::getContainer()->get(SettingsService::class)->getString('ai.round.writer'));

        $retry->setInputs(['yes']);
        self::assertSame(Command::SUCCESS, $retry->execute(['--reason'=>'redraft', '--host'=>[self::HOST]]), $retry->getDisplay());
        $queue->once();
        $this->finish('writer', 'dry-run', self::TEXT);
    }

    public function testRetryAfterATariffChangeKeepsTheOverrideInItsOpenRound(): void
    {
        $this->configureKimi(['writer'], self::RATES);
        $finding = $this->atReviewedDraft(false);
        $queue = self::getContainer()->get(DisclosureStageQueue::class);
        $retry = $this->retry();
        $retry->setInputs(['yes']);
        self::assertSame(Command::SUCCESS, $retry->execute(['--reason'=>'redraft', '--host'=>[self::HOST], '--writer-route'=>self::KIMI]));
        $queue->once();
        $round = $queue->current($finding->getId())['details']['round'];
        foreach ([4000, self::RATES['output']] as $rate) {
            $this->configureKimi(['writer'], array_replace(self::RATES, ['output'=>$rate]));
            self::assertNull(self::getContainer()->get(ReportRoundWorker::class)->claim());
            $queue->once();
            self::assertSame('route_writer', $queue->current($finding->getId())['reason']);
            $queue->change($finding->getId(), 'advance');
            $queue->once();
            $details = $queue->current($finding->getId())['details'];
            self::assertSame($round, $details['round']);
        }
        $job = $this->finish('writer', self::KIMI, self::TEXT);
        self::assertSame($details['writer'], $job['id']);
        self::assertSame(self::RATES['output'], $job['config']['profile']['price']['output']);
    }

    public function testWebBudgetOptionDoesNotReplaceTheApprovedPreview(): void
    {
        $finding = $this->atReviewedDraft(false);
        $queue = self::getContainer()->get(DisclosureStageQueue::class);
        $confirmation = $this->createMock(QuestionHelper::class);
        $confirmation->expects(self::once())->method('ask')->willReturnCallback(static function () use ($queue, $finding): bool {
            $queue->change($finding->getId(), 'defer');
            return true;
        });
        $retry = $this->retry($confirmation);
        self::assertSame(Command::FAILURE, $retry->execute(['--reason'=>'redraft', '--host'=>[self::HOST],
            '--writer-route'=>'dry-run', '--web-microusd'=>'1000']));
        $run = $queue->current($finding->getId());
        self::assertSame('deferred', $run['reason']);
        self::assertArrayNotHasKey('writerRouteOverride', $run['details']);
    }

    public function testRejectsAnUnknownProfileAndRequiresExactlyOneHost(): void
    {
        $retry = $this->retry();
        foreach ([[], ['--host'=>[self::HOST, self::HOST]], ['--host'=>[self::HOST], '--reason'=>'stale']] as $scope) {
            self::assertSame(Command::INVALID, $retry->execute($scope + ['--reason'=>'redraft', '--writer-route'=>'dry-run-alternative']));
            self::assertStringContainsString('exactly one --host', $retry->getDisplay());
        }
        self::assertSame(Command::INVALID, $retry->execute([
            '--reason'=>'redraft', '--host'=>[self::HOST], '--writer-route'=>'missing-writer', '--dry-run'=>true,
        ]));
        self::assertStringContainsString('profile is unavailable', $retry->getDisplay());
    }

    public function testRejectsProfilesWithoutTheWriterRoleOrAUsableTariff(): void
    {
        $retry = $this->retry();
        $args = ['--reason'=>'replace_draft', '--host'=>[self::HOST], '--writer-route'=>self::KIMI, '--dry-run'=>true];
        $this->configureKimi(['reviewer'], self::RATES);
        self::assertSame(Command::INVALID, $retry->execute($args));
        $this->configureKimi(['writer'], null);
        self::assertSame(Command::INVALID, $retry->execute($args));
        $this->configureKimi(['writer'], self::RATES, 1);
        self::assertSame(Command::INVALID, $retry->execute($args));
        $this->configureKimi(['writer'], self::RATES);
        self::getContainer()->get(CommandCodeBudget::class)->save('0');
        self::assertSame(Command::INVALID, $retry->execute($args));
    }

    private function configureKimi(array $roles, ?array $rates, int $budget = 1000000): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        if (!$store->connections()) $store->connect('commandcode', 'writer-fixture-key', models:[self::MODEL]);
        $store->assign('commandcode', self::MODEL, $roles, null, $rates, $budget, $store->connections()['commandcode']['generation']);
    }

    private function atReviewedDraft(bool $gmail): Finding
    {
        $container = self::getContainer();
        if ($gmail) {
            $gateway = $this->createMock(GmailDraftGatewayInterface::class);
            $gateway->method('configured')->willReturn(true);
            $gateway->expects(self::once())->method('submit')->willReturnCallback(static fn (array $request): array =>
                ['state'=>'verified', 'ok'=>true, 'draft_id'=>'draft-fixture', 'message_id'=>'message-fixture'] + $request);
            $gateway->expects(self::never())->method('replace');
            $container->set(GmailDraftService::class, new GmailDraftService($this->entityManager->getConnection(),
                $container->get(EmailPreparationService::class), $gateway, 'reports@example.test', $container->get(CaseEmailQueue::class)));
        }
        $service = $container->get(FindingService::class);
        $finding = $service->createFinding('https://'.self::HOST, type:'unclassified', expectedEvidence:'die bestätigte Fundstelle');
        $proof = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'die bestätigte Fundstelle']]]);
        $this->entityManager->persist($proof);
        $this->entityManager->flush();
        $service->assess($finding, 'confirmed');
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        $container->get(ContactRouteService::class)->save($finding, [
            'mode'=>'manual', 'revision'=>'none', 'channel'=>'email', 'destination'=>'security@'.self::HOST,
        ]);
        $queue = $container->get(DisclosureStageQueue::class);
        $queue->enqueue($finding, 5, ['gmail_mode'=>$gmail ? 'auto' : 'batch']);
        for ($step = 0; $step < 3; ++$step) $queue->once();
        $this->finish('writer', 'dry-run', self::TEXT);
        $queue->once();
        $queue->once();
        $this->finish('review', 'dry-run', self::review());
        $queue->once();
        $queue->once();
        $run = $queue->current($finding->getId());
        self::assertSame($gmail ? [5, 'done', null] : [5, 'waiting', 'gmail_ready'], [$run['stage'], $run['state'], $run['reason']]);
        return $finding;
    }

    private function finish(string $kind, string $profile, array $result): array
    {
        $worker = self::getContainer()->get(ReportRoundWorker::class);
        $job = $worker->claim();
        self::assertNotNull($job);
        self::assertSame([$kind, $profile], [$job['kind'], $job['config']['profile']['id']]);
        $worker->finish($job, ['state'=>'done', 'result'=>$result, 'usage'=>['input'=>100, 'output'=>20, 'cached'=>null]]);
        return $job;
    }

    private static function review(bool $changes = false): array
    {
        $checks = array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true);
        $checks['claims_supported'] = !$changes;
        return ['verdict'=>$changes ? 'changes_requested' : 'approved', 'feedback'=>$changes ? 'Clarify the opening.' : '',
            'checks'=>$checks, 'coverage'=>[true], 'openPoints'=>$changes ? ['Clarify the opening.'] : []];
    }

    private function retry(?QuestionHelper $confirmation = null): CommandTester
    {
        $command = new DisclosureRetryCommand(self::getContainer()->get(DisclosureStageQueue::class), new UiTranslator('en'));
        $application = new Application();
        if ($confirmation !== null) $application->getHelperSet()->set($confirmation, 'question');
        $application->add($command);
        return new CommandTester($command);
    }
}
