<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\RetestRun;
use App\Service\{
    CaseEmailQueue, ContactRouteService, DisclosureStageQueue, FindingService, RecipientDomainCheck, ReportProjectionService,
    ReportRoundAdapter, ReportRoundCatalog, ReportRoundService, ReportRoundWorker, SettingsService, WorkerProofResolver
};
use App\Tests\Support\RecipientDnsFixture;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class AuditDecisionUnchangedSecondReviewTest extends DatabaseTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOkCannotOverrideASecondReviewAfterAnUnchangedAutomaticRevision(bool $legacyRun): void
    {
        $db = $this->entityManager->getConnection();
        $db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261022000000','20261124000000','20261124030000','20261124040000','20261124060000',
            '20261124070000','20261124080000','20261126020000','20261126030000','20261126160000','20261126160200','20261127120000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }

        try {
            $container = self::getContainer();
            $container->set(RecipientDomainCheck::class, new RecipientDomainCheck(new RecipientDnsFixture(), new ArrayAdapter()));
            $container->get(SettingsService::class)->save([
                'ai.round.writer'=>'dry-run', 'ai.round.reviewer'=>'dry-run', 'stages.review_revisions'=>'1',
                DisclosureStageQueue::SECOND_REVIEW_SETTING=>'dry-run-alternative',
            ]);
            $stages = $container->get(DisclosureStageQueue::class);
            $worker = $container->get(ReportRoundWorker::class);
            $findings = $container->get(FindingService::class);
            $host = 'audit-unchanged.example.test';
            $finding = $findings->createFinding('https://'.$host.'/fixture', type:'unclassified', expectedEvidence:'FIXTURE');
            $proof = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
                ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                    'dialogEvents'=>[['message'=>'FIXTURE']]]);
            $this->entityManager->persist($proof);
            $this->entityManager->flush();
            $findings->assess($finding, 'confirmed');
            self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
            $container->get(ContactRouteService::class)->save($finding, [
                'mode'=>'manual', 'revision'=>'none', 'channel'=>'email', 'destination'=>'security@'.$host,
            ]);

            $stages->enqueue($finding, 5, ['gmail_mode'=>'batch']);
            for ($step = 0; $step < 3; ++$step) $stages->once();
            $text = ['subject'=>'Notice', 'opening'=>'The issue affects this section.', 'closing'=>'Thank you.'];
            $writer = self::claim($worker, 'writer');
            $worker->finish($writer, ['state'=>'done', 'result'=>$text]);
            $stages->once();
            $stages->once();
            $checks = array_fill_keys(ReportRoundAdapter::DISCLOSURE_CHECKS, true);
            $worker->finish(self::claim($worker, 'review'), ['state'=>'done', 'result'=>[
                'verdict'=>'approved', 'feedback'=>'Fixture passed.', 'checks'=>$checks, 'coverage'=>[true], 'openPoints'=>[],
            ]]);
            $stages->once();
            $second = self::claim($worker, 'review');
            self::assertSame('dry-run-alternative', $second['config']['profile']['id']);
            $feedback = 'Clarify the opening.';
            $worker->finish($second, ['state'=>'done', 'result'=>[
                'verdict'=>'changes_requested', 'feedback'=>$feedback, 'checks'=>['claims_supported'=>false] + $checks,
                'coverage'=>[false], 'openPoints'=>[$feedback],
            ]]);
            $stages->once();
            $revision = self::claim($worker, 'revision');
            self::assertSame($feedback, $revision['input']['review']['feedback']);
            $worker->finish($revision, ['state'=>'done', 'result'=>$text]);
            $stages->once();

            $run = $stages->current($finding->getId());
            self::assertSame([4, 'waiting', 'review_decision', 'revision_unchanged'],
                [$run['stage'], $run['state'], $run['reason'], $run['details']['reviewNote']]);
            self::assertSame($revision['id'], $run['details']['writer']);
            $rejectedHash = $container->get(CaseEmailQueue::class)->frozenContentHash($finding, $writer['id']);
            self::assertSame(['job'=>$second['id'], 'contentSha256'=>$rejectedHash], $run['details']['secondReviewObjection']);
            if ($legacyRun) {
                unset($run['details']['secondReviewObjection']);
                $db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($run['details'])], ['id'=>$run['id']]);
                $run = $stages->current($finding->getId());
            }
            $options = self::auditOptions($stages, $host, $run['id']);
            self::assertSame($rejectedHash, $options['--content-sha256']);
            $command = new CommandTester((new Application(self::$kernel))->find('app:stages:audit-decision'));
            foreach ([[], ['--yes'=>true]] as $confirm) {
                self::assertSame(Command::FAILURE, $command->execute($options + $confirm, ['interactive'=>false]), $command->getDisplay());
                self::assertSame('second_review_open', json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['code']);
                self::assertSame($run, $stages->current($finding->getId()));
            }

            $container->get(ReportRoundService::class)->act($finding, $run['details']['round'], 'edit', '', $revision['id'], null,
                ['opening'=>'Please review the revised report.'] + $text, false, '');
            $stages->change($finding->getId(), 'advance', revision: DisclosureStageQueue::revision($run));
            $stages->once();
            $worker->finish(self::claim($worker, 'review'), ['state'=>'missing_context', 'result'=>[
                'verdict'=>'missing_context', 'feedback'=>$feedback, 'checks'=>['claims_supported'=>false] + $checks,
                'coverage'=>[false], 'openPoints'=>[$feedback],
            ]]);
            $stages->once();
            $changed = self::auditOptions($stages, $host, $run['id']);
            self::assertNotSame($rejectedHash, $changed['--content-sha256']);
            self::assertSame(Command::SUCCESS, $command->execute($changed + ['--yes'=>true]), $command->getDisplay());
            self::assertSame('gmail_ready', $stages->current($finding->getId())['reason']);
        } finally {
            $db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
            $db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
            foreach (['pipeline_claim','pipeline_member','pipeline_bundle','operator_host','disclosure_operator_revision','disclosure_operator',
                'disclosure_evidence','disclosure_protection','legacy_import_membership','legacy_import_entry','legacy_import_head',
                'legacy_import_batch'] as $table) {
                $db->executeStatement('DROP TABLE IF EXISTS '.$table);
            }
        }
    }

    private static function auditOptions(DisclosureStageQueue $stages, string $host, string $runId): array
    {
        $audit = $stages->gmailAuditSnapshot($host, $runId);
        return ['--host'=>$host, '--run-id'=>$runId, '--revision'=>$audit['revision'], '--audit-version'=>'8',
            '--content-sha256'=>$audit['content_sha256'], '--route-evidence-sha256'=>$audit['route_evidence_sha256'], '--verdict'=>'ok'];
    }

    private static function claim(ReportRoundWorker $worker, string $kind): array
    {
        $claim = $worker->claim();
        self::assertNotNull($claim);
        self::assertSame($kind, $claim['kind']);
        return $claim;
    }
}
