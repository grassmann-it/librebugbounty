<?php

namespace App\Tests;

use App\Entity\Domain;
use App\Entity\Evidence;
use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Service\EvidenceStorageInterface;
use App\Service\FindingService;
use App\Service\ReviewQueueService;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\KernelInterface;

final class ReviewQueuePerformanceTest extends DatabaseTestCase
{
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new ReviewQueuePerformanceKernel('test', false);
    }

    public function testReviewReadBudgetAndCachedSupplyUnderAWalWriter(): void
    {
        $db = $this->entityManager->getConnection();
        $this->migrate('20261022000000');
        $this->migrate('20261129130000');
        $db->executeStatement('ALTER TABLE finding DROP COLUMN expected_marker_revision');
        $this->migrate('20261129140000');
        try {
            $this->checkWarmedReview();
        } finally {
            $this->migrate('20261129140000', false);
            $this->migrate('20261129130000', false);
            $db->executeStatement('DROP TABLE report_source_contract');
        }
    }

    private function checkWarmedReview(): void
    {
        $db = $this->entityManager->getConnection();
        $domain = (new Domain())->setHostname('review-fixture.test')->setScheme('http');
        $this->entityManager->persist($domain);
        $queue = self::getContainer()->get(ReviewQueueService::class);
        $storage = self::getContainer()->get(EvidenceStorageInterface::class);
        $ids = [];
        for ($index = 0; $index < 40; ++$index) {
            $finding = (new Finding())->setDomain($domain)->setTitle('Fixture '.$index)->setType('synthetic')
                ->setMethod('GET')->setUrl('http://review-fixture.test/case/'.$index);
            $this->entityManager->persist($finding);
            $ids[] = $finding->getId();
            if ($index !== 39) {
                $stored = $storage->storeContents($finding, 'local fixture image', 'fixture.png');
                $this->entityManager->persist((new Evidence())->setFinding($finding)->setKind('screenshot')->setFilePath($stored->relativePath));
            }
        }
        $this->entityManager->flush();
        foreach ($ids as $index => $id) {
            $db->update('finding', ['created_at' => sprintf('2026-01-01 12:%02d:00', $index)], ['id' => $id]);
        }
        // Simulate 30 skip rows issued before the batching change. Their
        // fingerprint is the exact legacy SELECT * layout with empty histories.
        foreach (array_slice($ids, 0, 30) as $id) {
            $row = $db->fetchAssociative('SELECT * FROM finding WHERE id = ?', [$id]);
            unset($row['expected_marker_revision']);
            $fingerprint = hash('sha256', json_encode([
                $row, [], false, false, false, false, [], [], false, false,
            ], JSON_THROW_ON_ERROR));
            $db->insert('finding_review_skip', ['finding_id' => $id, 'context_fingerprint' => $fingerprint, 'actions' => '[]', 'skip_count' => 1, 'prompted' => 0]);
        }
        self::assertSame('wal', $db->fetchOne('PRAGMA journal_mode'));
        $db->executeStatement('PRAGMA busy_timeout=50');
        $writer = DriverManager::getConnection($db->getParams(), $db->getConfiguration());
        $writer->beginTransaction();
        try {
            // A cold read and a warm read must both finish while another
            // connection holds the writer lock. Read snapshots stay deferred.
            $writer->update('finding', ['private_notes' => 'uncommitted'], ['id' => $ids[30]]);
            $profile = self::getContainer()->get('doctrine.debug_data_holder');
            $profile->reset();
            $cold = $this->request();
            $coldSQL = array_column($profile->getData()['default'], 'sql');
            $profile->reset();
            $warm = $this->request();
            $warmSQL = array_column($profile->getData()['default'], 'sql');
            foreach ([$cold, $warm] as $response) {
                self::assertSame(200, $response->getStatusCode());
                self::assertStringContainsString('data-current-id="'.$ids[30].'"', $response->getContent());
                self::assertStringNotContainsString('uncommitted', $response->getContent());
            }
            self::assertLessThanOrEqual(205, count($coldSQL), 'Cold GET /review SQL budget with 30 skipped candidates and a supply read transaction');
            self::assertLessThanOrEqual(180, count($warmSQL), 'Warm GET /review SQL budget with 30 skipped candidates');
            $scan = static fn (string $sql): bool => str_contains($sql, 'SELECT id, finding_id, file_path, sha256 FROM evidence');
            self::assertCount(1, array_filter($coldSQL, $scan));
            self::assertCount(0, array_filter($warmSQL, $scan));
            self::assertSame(39, $queue->readyCount());
        } finally {
            $writer->rollBack();
            $writer->close();
        }

        $profile->reset();
        self::assertSame(39, $queue->readyCount());
        self::assertCount(2, $profile->getData()['default'], 'Warm footer count reuses the supply');
        self::assertStringContainsString('data-studio-review-ready-count="39"', $this->request('/findings')->getContent());
        $db->update('finding', ['manual_assessment' => 'confirmed'], ['id' => $ids[30]]);
        self::assertSame(38, $queue->readyCount(), 'Committed assessment invalidates the ready count');
        self::assertStringContainsString('data-studio-review-ready-count="38"', $this->request('/findings')->getContent());
        $finding = $this->entityManager->find(Finding::class, $ids[39]);
        $stored = $storage->storeContents($finding, 'new local fixture image', 'new.png');
        $this->entityManager->persist((new Evidence())->setFinding($finding)->setKind('screenshot')->setFilePath($stored->relativePath));
        $this->entityManager->flush();
        self::assertSame(39, $queue->readyCount(), 'Committed evidence makes the new screenshot visible immediately');
        $db->delete('finding_review_skip', ['finding_id' => $ids[0]]);
        self::assertSame($ids[0], $queue->get([])->detail->finding->getId(), 'Changing a skip invalidates the cached ordering input');

        $this->entityManager->persist((new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable'));
        $this->entityManager->flush();
        self::assertSame(38, $queue->readyCount());
        self::assertTrue(self::getContainer()->get(FindingService::class)->updateIntakeConfiguration($finding, ['payload' => 'NEW'], ['payload' => '']));
        self::assertSame(39, $queue->readyCount(), 'The marker change invalidates the cached supply immediately');
    }

    private function request(string $path = '/review'): Response
    {
        $request = Request::create($path);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }

    private function migrate(string $version, bool $up = true): void
    {
        require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
        $class = 'DoctrineMigrations\\Version'.$version;
        $db = $this->entityManager->getConnection();
        $migration = new $class($db, new NullLogger());
        $up ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement(), $sql->getParameters());
    }
}

final class ReviewQueuePerformanceKernel extends \App\Kernel
{
    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->extension('doctrine', ['dbal' => ['profiling' => true]]);
    }

    public function getCacheDir(): string { return APP_TEST_ROOT.'/review-perf-cache'; }
    public function getLogDir(): string { return APP_TEST_ROOT.'/logs'; }
}
