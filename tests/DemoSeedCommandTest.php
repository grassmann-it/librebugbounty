<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\DemoSeedCommand;
use App\Demo\DemoDatabase;
use App\Service\EmailWritingProfileService;
use App\Service\ReviewNoticeService;
use App\Service\ReviewSchema;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class DemoSeedCommandTest extends TestCase
{
    private string $directory;
    private CommandTester $command;

    protected function setUp(): void
    {
        $this->directory = APP_TEST_ROOT.'/demo-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->command = new CommandTester(new DemoSeedCommand());
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testRefusesMissingAndLivePathsBeforeCreatingFiles(): void
    {
        self::assertSame(Command::INVALID, $this->command->execute(['--database' => '']));
        self::assertStringContainsString('Specify a local SQLite file', $this->command->getDisplay());
        foreach (['storage/database/app.sqlite', $this->directory.'/storage/database/../database/app.sqlite'] as $path) {
            self::assertSame(Command::INVALID, $this->command->execute(['--database' => $path, '--force-demo' => true]));
            self::assertStringContainsString('Refusing the live database path', $this->command->getDisplay());
        }
        self::assertSame([], glob($this->directory.'/*'));
    }

    public function testForceCannotReplaceAnUnmarkedFileOrAnAlias(): void
    {
        $path = $this->directory.'/other.sqlite';
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->exec('CREATE TABLE original (value TEXT); INSERT INTO original VALUES (\'keep\')');
        $pdo = null;
        $before = hash_file('sha256', $path);
        foreach ([false, true] as $force) {
            self::assertSame(Command::INVALID, $this->command->execute(['--database' => $path, '--force-demo' => $force]));
        }
        symlink($path, $this->directory.'/alias.sqlite');
        link($path, $this->directory.'/hardlink.sqlite');
        foreach (['alias.sqlite', 'hardlink.sqlite'] as $name) {
            self::assertSame(Command::INVALID, $this->command->execute(['--database' => $this->directory.'/'.$name, '--force-demo' => true]));
        }
        self::assertSame($before, hash_file('sha256', $path));
    }

    public function testSeedsMigratedDatabaseWithWorkflowStatesAndRegeneratesOnlyWithForce(): void
    {
        $path = $this->directory.'/demo.sqlite';
        touch($path);
        self::assertSame(Command::SUCCESS, $this->command->execute(['--database' => $path]), $this->command->getDisplay());
        $marker = DemoDatabase::readMarker($path);
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        try {
            self::assertSame(60, $marker['findingCount']);
            self::assertSame(60, (int) $db->fetchOne('SELECT COUNT(*) FROM finding'));
            self::assertSame(count(glob(dirname(__DIR__).'/migrations/Version*.php')), (int) $db->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
            self::assertSame([], $db->fetchAllAssociative('PRAGMA foreign_key_check'));
            foreach ($db->fetchFirstColumn('SELECT hostname FROM domain') as $host) {
                self::assertMatchesRegularExpression('/(?:^|\.)example\.(?:com|org|net|test)$/D', $host);
            }
            self::assertSame(['available', 'failed', 'queued'], $db->fetchFirstColumn('SELECT DISTINCT status FROM screenshot_job ORDER BY status'));
            self::assertSame(['error', 'fixed', 'inconclusive', 'pending', 'still_vulnerable'], $db->fetchFirstColumn('SELECT DISTINCT result FROM retest_run ORDER BY result'));
            self::assertSame(['confirmed', 'fixed', 'open'], $db->fetchFirstColumn("SELECT DISTINCT COALESCE(manual_assessment, 'open') AS verdict FROM finding ORDER BY verdict"));
            self::assertGreaterThan(0, (int) $db->fetchOne("SELECT COUNT(*) FROM finding_report_current p, json_each(p.tags_json) t WHERE p.is_current=1 AND t.value='xss_execution_confirmed'"));
            self::assertSame(5, (int) $db->fetchOne("SELECT COUNT(*) FROM http_observation WHERE http_status=403 AND classification LIKE '%waf_challenge%'"));
            self::assertSame(5, (int) $db->fetchOne("SELECT COUNT(*) FROM http_observation WHERE json_extract(metadata, '$.error') IS NOT NULL"));
            $manual = $db->fetchAllKeyValue("SELECT f.id, r.id FROM retest_run r JOIN finding f ON f.id=r.finding_id
                JOIN finding_assessment a ON a.finding_id=f.id JOIN retest_run prior ON prior.id=a.observation_id
                WHERE f.manual_assessment='confirmed' AND f.fixed_review_due_at IS NULL AND prior.result='inconclusive'
                  AND r.result='inconclusive' AND json_extract(r.raw_result, '$.inconclusiveTransition.decision')='manual_review'");
            self::assertCount(5, $manual);
            $notices = (new ReviewNoticeService($db, new ReviewSchema($db)))->forFindings(array_keys($manual));
            foreach ($manual as $findingId => $runId) {
                self::assertSame([$runId], array_column($notices[$findingId]->observations, 'id'));
            }
            foreach (['>', '<='] as $comparison) {
                self::assertSame(5, (int) $db->fetchOne("SELECT COUNT(*) FROM finding f JOIN retest_run r ON r.id=f.fixed_review_observation_id
                    WHERE f.status='fixed' AND f.fixed_review_due_at $comparison datetime('now') AND r.result='inconclusive'"));
            }
            self::assertSame(['found', 'not_found'], $db->fetchFirstColumn("SELECT DISTINCT json_extract(result, '$.status') AS outcome FROM contact_discovery ORDER BY outcome"));
            self::assertSame(5, (int) $db->fetchOne('SELECT COUNT(*) FROM finding_contact_route'));
            self::assertSame(15, (int) $db->fetchOne('SELECT COUNT(*) FROM contact_work_item'));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(DISTINCT exact_host) FROM pipeline_member'));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM pipeline_claim WHERE released_at IS NULL'));
            self::assertSame(['accepted', 'open', 'stopped'], $db->fetchFirstColumn('SELECT DISTINCT state FROM ai_text_round ORDER BY state'));
            self::assertSame(4, (int) $db->fetchOne("SELECT COUNT(*) FROM ai_text_round r JOIN ai_text_job j ON j.id=r.accepted_review
                WHERE r.state='accepted' AND j.kind='review' AND j.parent_id=r.accepted_id"));
            self::assertSame(8, (int) $db->fetchOne('SELECT COUNT(*) FROM disclosure_stage_run'));
            self::assertSame(2, (int) $db->fetchOne("SELECT COUNT(*) FROM disclosure_stage_run WHERE state='waiting' AND reason='gmail_ready'"));
            self::assertSame(1, (int) $db->fetchOne("SELECT COUNT(*) FROM gmail_draft_follow_up WHERE status='deleted'"));
            self::assertSame(10, (int) $db->fetchOne("SELECT COUNT(*) FROM ai_text_round r JOIN finding_report_current p ON p.finding_id=r.finding_id
                WHERE p.is_current=1 AND p.snapshot_sha256=json_extract(r.basis, '$.snapshotSha256')"));
            $profiles = new EmailWritingProfileService($db);
            self::assertSame('Demo · neutral disclosure', $profiles->get($profiles->defaultSelection()['id'])['name']);

            $image = $db->fetchOne('SELECT file_path FROM evidence WHERE finding_id=? AND kind=\'screenshot\'', [$marker['reviewId']]);
            $imagePath = DemoDatabase::artifacts($path, $marker['artifacts']).'/'.substr($image, strlen('storage/artifacts/'));
            self::assertSame([1440, 900, IMAGETYPE_PNG], array_slice(getimagesize($imagePath), 0, 3));
        } finally {
            $db->close();
        }

        self::assertSame(Command::INVALID, $this->command->execute(['--database' => $path]));
        self::assertSame($marker, DemoDatabase::readMarker($path));
        $previous = getenv('LBB_DEMO_DATABASE');
        putenv('LBB_DEMO_DATABASE='.$path);
        try {
            self::assertSame(Command::SUCCESS, $this->command->execute(['--force-demo' => true]), $this->command->getDisplay());
        } finally {
            putenv($previous === false ? 'LBB_DEMO_DATABASE' : 'LBB_DEMO_DATABASE='.$previous);
        }
        self::assertNotSame($marker['artifacts'], DemoDatabase::readMarker($path)['artifacts']);
    }
}
