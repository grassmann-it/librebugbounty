<?php

namespace App\Tests;

use App\AppInfo;
use App\Command\UpdateWorkerCommand;
use App\Service\ReleaseUpdateService;
use App\Service\WorkerHeartbeatService;
use App\Service\WorkerRuntime;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class UpdateWorkerCommandTest extends DatabaseTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recordMigrationsApplied();
        $this->directory = sys_get_temp_dir().'/lbb-update-command-'.bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            unlink($path);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    public function testOnceChecksAndThenUsesSharedCachedResult(): void
    {
        $response = new MockResponse(json_encode(['tag_name' => 'v'.AppInfo::VERSION, 'draft' => false, 'prerelease' => false]), ['response_headers' => ['content-type: application/json']]);
        $client = new MockHttpClient($response);
        $tester = $this->tester($client);

        self::assertSame(Command::SUCCESS, $tester->execute(['--once' => true]));
        self::assertStringContainsString('Release check: current.', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute(['--once' => true, '--force' => true]));
        self::assertStringContainsString('Release check: current (cached).', $tester->getDisplay());
        self::assertSame(1, $client->getRequestsCount());
    }

    public function testOnceReportsFailureWithoutExposingRemoteContent(): void
    {
        $client = new MockHttpClient(new MockResponse('SECRET RESPONSE', ['http_code' => 403]));
        $tester = $this->tester($client);

        self::assertSame(Command::FAILURE, $tester->execute(['--once' => true]));
        self::assertStringContainsString('Release check: error.', $tester->getDisplay());
        self::assertStringNotContainsString('SECRET', $tester->getDisplay());
    }

    public function testInvalidSleepFailsBeforeNetworkOrCacheWrite(): void
    {
        $client = new MockHttpClient();
        $tester = $this->tester($client);

        self::assertSame(Command::INVALID, $tester->execute(['--once' => true, '--sleep' => 'NaN']));
        self::assertSame(0, $client->getRequestsCount());
        self::assertDirectoryDoesNotExist($this->directory);
    }

    public function testEveryContinuousWorkerWaitsForCommittedMigrationsBeforeItsFirstHeartbeat(): void
    {
        $db = $this->entityManager->getConnection();
        $migrationReader = self::getContainer()->get('doctrine.migrations.dependency_factory')->getConnection();
        $migrations = DriverManager::getConnection($migrationReader->getParams());
        $version = $db->fetchOne('SELECT version FROM doctrine_migration_versions ORDER BY version DESC LIMIT 1');
        $runtime = self::getContainer()->get(WorkerRuntime::class);
        $heartbeats = self::getContainer()->get(WorkerHeartbeatService::class);
        foreach ([
            WorkerHeartbeatService::SCREENSHOT,
            WorkerHeartbeatService::RECHECK,
            WorkerHeartbeatService::UPDATE,
            WorkerHeartbeatService::REPORT,
        ] as $kind) {
            $db->delete('doctrine_migration_versions', ['version' => $version]);
            // The report worker can also use the immediate legacy heartbeat.
            $runtime->start($kind, 'upgrade-fixture', true, legacyReportHeartbeat: true);
            $output = new BufferedOutput();

            $migrations->beginTransaction();
            try {
                $migrations->insert('doctrine_migration_versions', ['version' => $version]);
                self::assertFalse($runtime->shouldRestart($output));
                self::assertFalse($runtime->schemaReady($output));
                self::assertNull($heartbeats->lastSeen($kind, 'upgrade-fixture'));
                self::assertStringContainsString('Waiting for 1 pending database migration', $output->fetch());
                $migrations->commit();
            } finally {
                if ($migrations->isTransactionActive()) $migrations->rollBack();
            }

            self::assertFalse($runtime->shouldRestart($output));
            self::assertTrue($runtime->schemaReady($output));
            self::assertNotNull($heartbeats->lastSeen($kind, 'upgrade-fixture'));
        }
    }

    private function tester(MockHttpClient $client): CommandTester
    {
        return new CommandTester(new UpdateWorkerCommand(new ReleaseUpdateService($client, $this->directory), self::getContainer()->get(WorkerRuntime::class)));
    }
}
