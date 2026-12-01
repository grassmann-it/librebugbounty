<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\RetestRun;
use App\Repository\FindingRepository;
use App\Service\{AiConnectionStore, EmailPreparationService, FindingService, ReportProjectionService, ReportRoundAdapter, ReportRoundCatalog, ReportRoundService, ReportRoundWorker, WorkerProofResolver};
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;

final class ReviewOutputLimitTest extends DatabaseTestCase
{
    public function testHaikuRequestsAndReservationsUseTheLimitForEachJob(): void
    {
        $db = $this->entityManager->getConnection();
        foreach (['20261022000000', '20261124030000', '20261124040000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        }
        $container = self::getContainer();
        $finding = $container->get(FindingService::class)->createFinding('https://review-fixture.invalid/', type: 'unclassified',
            expectedEvidence: 'die bestätigte Fundstelle');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult([
                'proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'die bestätigte Fundstelle']],
            ]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $container->get(ReportProjectionService::class)->refresh($finding);

        $model = 'claude-haiku-5-5';
        $store = new AiConnectionStore(APP_TEST_ROOT.'/ai-setup');
        $store->connect('anthropic', 'fixture-key', models: [$model]);
        $store->assign('anthropic', $model, ['writer', 'reviewer'], null,
            ['source'=>'fixture', 'checked'=>'2026-11-28', 'currency'=>'USD', 'input'=>1000, 'cached'=>1000, 'output'=>5000],
            100000, $store->connections()['anthropic']['generation']);
        $catalog = new ReportRoundCatalog(setup: $store);
        $registry = $catalog->read();
        $profileId = AiConnectionStore::profileId('anthropic', $model);

        $limits = [];
        $http = new MockHttpClient(static function ($method, $url, $options) use ($model, &$limits): MockResponse {
            $limits[] = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)['max_tokens'];
            $review = count($limits) === 2;
            $result = $review ? ['verdict'=>'approved', 'feedback'=>'Clear.']
                : ['subject'=>'Security report', 'opening'=>'I am writing to share a security finding.', 'closing'=>'Thank you for your time.'];
            return new MockResponse(ReportRoundCatalog::json([
                'type'=>'message', 'role'=>'assistant', 'model'=>$model, 'stop_reason'=>'end_turn',
                'content'=>[['type'=>'text', 'text'=>ReportRoundCatalog::json($result)]],
                'usage'=>['input_tokens'=>100, 'output_tokens'=>$review ? 2993 : 50],
            ]));
        });
        $adapter = new ReportRoundAdapter($http, setup: $store, publicClient: $http);
        $rounds = new ReportRoundService($db, $container->get(EmailPreparationService::class), $catalog, $adapter);
        $worker = new ReportRoundWorker($db, $rounds, $catalog, $container->get(FindingRepository::class), $adapter);
        $round = $rounds->start($finding, (string)Uuid::v7(), 'en', $rounds->basis($finding, 'en')['hash'],
            [$profileId], $profileId, false, true, hash('sha256', ReportRoundCatalog::json($registry)));

        $estimates = ['writer'=>67584, 'review'=>67584];
        self::assertSame($estimates, $db->fetchAllKeyValue('SELECT kind,estimate FROM ai_text_job WHERE round_id=? ORDER BY rowid', [$round]));

        // Reinsert the review with the estimate that was frozen before this change.
        $reviewJob = $db->fetchAssociative('SELECT * FROM ai_text_job WHERE round_id=? AND kind=?', [$round, 'review']);
        $db->delete('ai_text_job', ['id'=>$reviewJob['id']]);
        $reviewJob['estimate'] = $estimates['writer'];
        $db->insert('ai_text_job', $reviewJob);

        self::assertSame('done', $worker->once()['state']);
        self::assertSame('done', $worker->once()['state']);
        self::assertSame(AiConnectionStore::REPORT_OUTPUT, $limits[0]);
        self::assertGreaterThanOrEqual(6000, $limits[1]);
        self::assertSame($estimates, $db->fetchAllKeyValue('SELECT j.kind,a.reserved FROM ai_text_attempt a
            JOIN ai_text_job j ON j.id=a.job_id WHERE j.round_id=? ORDER BY a.rowid', [$round]));
        self::assertSame(67584, $db->fetchOne('SELECT estimate FROM ai_text_job WHERE id=?', [$reviewJob['id']]));
        $revision = ReportRoundAdapter::requestBody($registry['profiles'][$profileId], 'Revise the opening.', [], 'revision');
        self::assertSame(AiConnectionStore::REPORT_OUTPUT, $revision['max_tokens']);
    }
}
