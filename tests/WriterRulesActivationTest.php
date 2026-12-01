<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\RetestRun;
use App\Service\{CribrumObservationStore, DisclosureStageQueue, EmailPreparationService, EmailWritingBlocks, FindingService, PublishedContactPage, ReportProjectionService, ReportRoundAdapter, ReportRoundCatalog, ReportRoundService, ReportRoundWorker, WorkerProofResolver};
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;

final class WriterRulesActivationTest extends DatabaseTestCase
{
    public function testNewRoundsFreezeVerifiedControlsAndPreserveOlderRoundAndStageBases(): void
    {
        foreach (['20261022000000', '20261124030000', '20261124040000', '20261127110000'] as $version) {
            $this->migrate($version);
        }
        $container = self::getContainer();
        $db = $this->entityManager->getConnection();
        $findings = $container->get(FindingService::class);
        $location = 'https://routing.invalid/catalog?'.http_build_query(['p'=>1]);
        $finding = $findings->createFinding($location, type:'unclassified', expectedEvidence:'fixture');
        $proof = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult([
                'proofContext'=>WorkerProofResolver::captureContext($finding), 'dialogEvents'=>[['message'=>'fixture']],
            ]);
        $this->entityManager->persist($proof);
        $this->entityManager->flush();
        $findings->assess($finding, 'confirmed');

        $html = '<a href="?p=3">Next</a><a href="?p=2">2</a>';
        $observation = $container->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1, 'httpStatus'=>200, 'finalUrl'=>$finding->getPocUrl(), 'contentType'=>'text/html',
            'redirectChain'=>[], 'headers'=>[], 'rawHtml'=>$html, 'rawHtmlBytes'=>strlen($html), 'rawHtmlTruncated'=>false,
            'domText'=>null, 'domTextBytes'=>null, 'domTextTruncated'=>false,
        ], requestContextSha256: WorkerProofResolver::requestContextSha256($finding));
        $container->get(ReportProjectionService::class)->refresh($finding);
        $queue = $container->get(DisclosureStageQueue::class);
        $stageBasis = $queue->basis($finding);
        self::assertNotNull($stageBasis);

        $rounds = $container->get(ReportRoundService::class);
        $worker = $container->get(ReportRoundWorker::class);
        $catalog = hash('sha256', ReportRoundCatalog::json($container->get(ReportRoundCatalog::class)->read()));
        $start = fn (string $hash, ?string $reviewer = null, ?string $id = null) => $rounds->start(
            $finding, $id ?? (string) Uuid::v7(), 'en', $hash, ['dry-run'], $reviewer, false, false, $catalog);
        $legacy = $rounds->basis($finding, 'en');
        $old = $start($legacy['hash']);
        $legacyInput = $rounds->manualContext($finding, $old, 'en', null)['input'];

        $this->migrate('20261127140000');
        self::assertSame($old, $start($legacy['hash'], id: $old));
        self::assertSame($legacyInput, $rounds->manualContext($finding, $old, 'en', null)['input']);
        self::assertTrue($queue->basisCurrent($finding, $queue->basis($finding), $stageBasis['hash']));
        $rounds->act($finding, $old, 'stop', 'dry-run', null, null, [], false, $catalog, confirmedQueued: 1);

        $source = $rounds->basis($finding, 'en');
        $new = $start($source['hash'], 'dry-run');
        $stored = $db->fetchAssociative('SELECT * FROM ai_text_round WHERE id=?', [$new]);
        self::assertNotSame($old, $new);
        self::assertTrue($rounds->current($finding, $stored));
        self::assertSame($source['basis'], json_decode($stored['basis'], true, flags: JSON_THROW_ON_ERROR));

        $evidence = ['p'=>['kind'=>'pagination','pagination'=>true,'links'=>[['text'=>'2','count'=>1], ['text'=>'Next','count'=>1]]]];
        $writer = $worker->claim();
        self::assertSame($evidence, $writer['input']['function_evidence']);
        self::assertStringContainsString('Pagination requires', $writer['config']['instruction']);
        self::assertSame($writer['input'], $rounds->manualContext($finding, $new, 'en', null)['input']);
        $result = $container->get(ReportRoundAdapter::class)->execute($writer['config']['profile'], 'writer', $writer['config']['instruction'], $writer['input']);
        self::assertSame('done', $worker->finish($writer, $result)['state']);
        $review = $worker->claim();
        self::assertSame($evidence, $review['input']['function_evidence']);
        self::assertStringContainsString('Pagination requires', $review['config']['instruction']);

        $db->update('http_observation', ['artifact_sha256'=>str_repeat('0', 64)], ['id'=>$observation->getId()]);
        self::assertFalse($rounds->current($finding, $stored));
        self::assertSame($evidence, ReportRoundService::modelInput(json_decode($stored['basis'], true, flags: JSON_THROW_ON_ERROR))['function_evidence']);
        self::assertArrayNotHasKey('function_evidence', $rounds->manualContext($finding, null, 'en', null)['input']);
    }

    public function testEmailWriterReadsAgencyEvidenceWithoutAStyleProfile(): void
    {
        foreach (['20261022000000', '20261124030000', '20261124040000', '20261127110000', '20261127140000'] as $version) {
            $this->migrate($version);
        }
        $container = self::getContainer();
        $db = $this->entityManager->getConnection();
        $findings = $container->get(FindingService::class);
        $site = 'https://atelier.invalid';
        $contact = $site.'/kontakt';
        $evidence = 'die bestätigte Fundstelle';
        $finding = $findings->createFinding($site.'/suche?'.http_build_query(['wahl'=>'Ansicht']),
            type:'unclassified', expectedEvidence:$evidence);
        $proof = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult([
                'proofContext'=>WorkerProofResolver::captureContext($finding), 'dialogEvents'=>[['message'=>$evidence]],
            ]);
        $this->entityManager->persist($proof);
        $this->entityManager->flush();
        $findings->assess($finding, 'confirmed');
        $container->get(ReportProjectionService::class)->refresh($finding);
        $db->insert('finding_contact_route', [
            'finding_id'=>$finding->getId(), 'channel'=>'email', 'destination'=>'meldung@studionord.invalid',
            'source'=>$contact, 'provenance'=>'{}', 'revision'=>(string) Uuid::v7(), 'changed_at'=>'2026-11-28 00:00:00',
        ]);

        $catalog = $container->get(ReportRoundCatalog::class);
        $pages = new PublishedContactPage(new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse(
            $url === $contact ? '<p>Webdesign: Studio Nord</p>' : '<title>Atelier</title>',
            ['response_headers'=>['Content-Type: text/html; charset=utf-8']],
        )));
        $rounds = new ReportRoundService($db, $container->get(EmailPreparationService::class), $catalog,
            $container->get(ReportRoundAdapter::class), pages:$pages);
        $source = $rounds->basis($finding, 'de', forEmail:true);
        self::assertSame('direct', $source['basis']['emailContact']['relation']);
        $id = $rounds->start($finding, (string) Uuid::v7(), 'de', $source['hash'], ['dry-run'], null, false, false,
            hash('sha256', ReportRoundCatalog::json($catalog->read())), forEmail:true);
        $config = json_decode($db->fetchOne('SELECT config FROM ai_text_job WHERE round_id=?', [$id]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('agency', $config['contactRole']);
        self::assertSame('Guten Tag an das Team von Studio Nord,', $config['blockValues']['{salutation}']);
        self::assertArrayHasKey(EmailWritingBlocks::THIRD_PARTY, $config['blockValues']);
        self::assertStringContainsString('are inserted locally', $config['instruction']);
        self::assertStringNotContainsString('answer questions', $config['instruction']);
        self::assertStringNotContainsString('introduction and closing', $config['instruction']);
    }

    private function migrate(string $version): void
    {
        require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
        $class = 'DoctrineMigrations\\Version'.$version;
        $db = $this->entityManager->getConnection();
        $migration = new $class($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
    }
}
