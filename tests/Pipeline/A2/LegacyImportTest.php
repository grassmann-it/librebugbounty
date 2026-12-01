<?php

declare(strict_types=1);

namespace App\Tests\Pipeline\A2;

use App\Command\PipelineImportCommand;
use App\Entity\Domain;
use App\Entity\Finding;
use App\Pipeline\Legacy\LegacyImport;
use App\Pipeline\Legacy\LegacyLedgers;
use App\Pipeline\Legacy\LegacyProtection;
use App\Tests\DatabaseTestCase;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261126020000;
use PDO;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class LegacyImportTest extends DatabaseTestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/pipeline-a2';
    private const LEDGER = '.local/pipeline/ledger-synthetic/ledger.sqlite3';
    private const MERGED_BASIS = '.local/resume-synthetic/all-sepa-local-merged-basis-20261125.json';
    private const CLAIMS = '.local/work-claims.sqlite3';
    private string $root;
    private LegacyImport $import;
    private LegacyProtection $protection;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->entityManager->getConnection();
        foreach (['disclosure_protection', 'legacy_import_membership', 'legacy_import_entry', 'legacy_import_head', 'legacy_import_batch'] as $table) {
            $db->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
        require_once __DIR__.'/../../../migrations/Version20261126020000.php';
        $migration = new Version20261126020000($db, new NullLogger());
        $migration->up(new Schema());
        $db->transactional(function () use ($db, $migration): void {
            foreach ($migration->getSql() as $sql) {
                $db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        });
        $this->import = self::getContainer()->get(LegacyImport::class);
        $this->protection = new LegacyProtection($db, new LegacyLedgers());
        $this->root = APP_TEST_ROOT.'/synthetic-'.bin2hex(random_bytes(6));
        (new Filesystem())->mirror(self::FIXTURES.'/cases', $this->root.'/cases');
        foreach ([
            self::LEDGER => 'ledger.sql', self::CLAIMS => 'claims.sql',
            '.local/writer-queue.sqlite3' => 'writer.sql', '.local/hunter-budget.sqlite3' => 'budget.sql',
            '.local/case-index.sqlite3' => 'index.sql',
        ] as $path => $fixture) {
            (new Filesystem())->mkdir(dirname($this->root.'/'.$path));
            $source = new PDO('sqlite:'.$this->root.'/'.$path);
            $source->exec(file_get_contents(self::FIXTURES.'/'.$fixture));
        }
        (new Filesystem())->copy(self::FIXTURES.'/merged-basis.json', $this->root.'/'.self::MERGED_BASIS);
        $this->finding('synthetic-open', 'open.example.test');
        $this->finding('synthetic-lead', 'lead.example.test');
        $this->finding('synthetic-member', 'member.example.test');
        $this->finding('synthetic-current', 'current.example.test');
        $this->finding('synthetic-manual', 'manual.example.test');
        $this->finding('synthetic-marker', 'marker.example.test', '[REPORT-GEN email_generated case=missing version=1 ]');
        $this->finding('synthetic-linked', 'linked.example.test', '[REPORT-GEN email_generated case=marker-linked version=1 ]');
    }

    public function testCommandPreviewApplyAndHistoricalSnapshotKeepDistinctDenominators(): void
    {
        $db = $this->entityManager->getConnection();
        $command = new CommandTester(self::getContainer()->get(PipelineImportCommand::class));
        $args = ['--source' => $this->root, '--ledger' => [self::MERGED_BASIS, self::LEDGER]];
        self::assertSame(0, $command->execute($args));
        $preview = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM legacy_import_batch'));
        self::assertSame(2, $preview['totals']['ledger_finding']['read']);
        self::assertSame(1, $preview['totals']['ledger_finding']['unmapped']);
        self::assertSame(1, $preview['totals']['ledger_event']['read']);
        self::assertSame(2, $preview['totals']['merged_coordinate']['read']);
        self::assertSame(2, $preview['totals']['draft_receipt']['mapped']);
        self::assertSame(1, $preview['totals']['sent_receipt']['read']);
        self::assertSame(2, $preview['totals']['review']['read']);
        self::assertSame(2, $preview['totals']['marker']['mapped']);
        self::assertSame(1, $preview['totals']['case_index']['read']);
        self::assertSame(1, $preview['totals']['case_index_error']['read']);
        self::assertSame(2, $preview['source_denominators'][self::LEDGER]['all_source_rows_in_range']);
        self::assertSame(20, $preview['source_denominators'][self::MERGED_BASIS]['all_source_rows_read']);
        self::assertContains('synthetic-missing', array_merge(...array_column($preview['diagnostics'], 'reported_finding_ids')));

        $apply = $args + ['--apply' => $preview['snapshot_id']];
        $original = hash_file('sha256', $this->root.'/'.self::LEDGER);
        self::assertSame(0, $command->execute($apply));
        $applied = $command->getDisplay();
        self::assertSame(0, $command->execute($apply));
        self::assertSame($applied, $command->getDisplay());
        self::assertSame($original, hash_file('sha256', $this->root.'/'.self::LEDGER));
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM legacy_import_batch'));
        self::assertSame(1, (int) $db->fetchOne('SELECT generation FROM legacy_import_head'));
        self::assertSame($preview, $this->import->snapshot($preview['snapshot_id']));

        $retained = implode('\n', $db->fetchFirstColumn('SELECT details_json FROM legacy_import_entry'));
        foreach (['Synthetic private', 'fictional@example.test', 'synthetic-field-to-ignore'] as $private) {
            self::assertStringNotContainsString($private, $retained);
        }
        self::assertSame('0', (string) $db->fetchOne("SELECT json_extract(details_json, '$.content_verified')
            FROM legacy_import_entry WHERE source_kind='sent_receipt'"));
        self::assertSame(1, (int) $db->fetchOne("SELECT COUNT(*) FROM legacy_import_entry
            WHERE source_kind='hunter_request' AND json_extract(details_json, '$.reserved_hundredths')=100
            AND json_type(details_json, '$.charged_hundredths')='null'"));

        $source = new PDO('sqlite:'.$this->root.'/'.self::LEDGER);
        $source->exec("UPDATE finding SET status='contacted' WHERE finding_id='synthetic-open'");
        $next = $this->apply([self::LEDGER, self::MERGED_BASIS]);
        self::assertNotSame($preview['snapshot_id'], $next['snapshot_id']);
        self::assertSame($preview['totals'], $next['totals']);
        self::assertSame(1, (int) $db->fetchOne("SELECT COUNT(*) FROM legacy_import_entry WHERE source_kind='ledger_event'"));
        self::assertSame(3, (int) $db->fetchOne("SELECT COUNT(*) FROM legacy_import_entry WHERE source_kind='ledger_finding'"));
        (new Filesystem())->remove($this->root);
        self::assertSame(0, $command->execute(['--snapshot' => $preview['snapshot_id']]));
        self::assertSame($applied, $command->getDisplay());
    }

    public function testMarkersAndFrozenReceiptMembershipProtectWithoutChangingFindings(): void
    {
        $db = $this->entityManager->getConnection();
        $before = $db->fetchAllAssociative('SELECT id, status, reported_at, contacted_at, private_notes FROM finding ORDER BY id');
        $this->apply();
        self::assertSame($before, $db->fetchAllAssociative('SELECT id, status, reported_at, contacted_at, private_notes FROM finding ORDER BY id'));

        self::assertSame(['legacy_marker'], $this->protection->check('synthetic-marker')['reasons']);
        self::assertSame(['legacy_draft', 'legacy_marker'], $this->protection->check('synthetic-linked')['reasons']);
        self::assertSame(['legacy_draft', 'legacy_sent'], $this->protection->check('synthetic-member')['reasons']);
        self::assertSame(['legacy_manual_sent'], $this->protection->check('synthetic-manual')['reasons']);
        self::assertSame('pass', $this->protection->check('synthetic-current')['decision']);
        self::assertSame('skip', $this->protection->check(null, ['orphan.example.test'])['decision']);
        self::assertSame('pass', $this->protection->check(null, ['sub.orphan.example.test'])['decision']);

        // Markers are immediately visible even before the next import. Removing
        // a note later does not remove the previously imported protection.
        $db->executeStatement("UPDATE finding SET private_notes='[REPORT-GEN email_generated partial' WHERE id='synthetic-open'");
        self::assertSame('skip', $this->protection->check('synthetic-open')['decision']);
        $db->executeStatement("UPDATE finding SET private_notes=NULL WHERE id='synthetic-marker'");
        $this->apply();
        self::assertSame('skip', $this->protection->check('synthetic-marker')['decision']);
    }

    public function testClaimsRemainForeignUntilAnExplicitSourceTransition(): void
    {
        $this->apply();
        self::assertSame(['foreign_claim'], $this->protection->check(null, ['alias.example.test'])['reasons']);
        self::assertSame('hold', $this->protection->check(null, claimKey: 'synthetic-operator')['decision']);
        $source = new PDO('sqlite:'.$this->root.'/'.self::CLAIMS);
        $source->exec('PRAGMA journal_mode=WAL');
        $base = $this->import->run($this->root);
        $source->beginTransaction();
        $source->exec("INSERT INTO task VALUES ('synthetic-new', 'worker', 'active', '2026-11-26T00:00:00Z')");
        $source->exec("INSERT INTO resource VALUES ('new.example.test', 'synthetic-new')");
        self::assertSame('pass', $this->protection->check(null, ['new.example.test'], sourceRoot: $this->root)['decision']);
        $source->commit();
        $claimFile = $this->root.'/'.self::CLAIMS;
        $before = [hash_file('sha256', $claimFile), hash_file('sha256', $claimFile.'-wal')];
        self::assertSame('hold', $this->protection->check(null, ['new.example.test'], sourceRoot: $this->root)['decision']);
        try {
            $this->import->run($this->root, expected: $base['snapshot_id']);
            self::fail('A stale preview accepted a new foreign claim.');
        } catch (\DomainException $exception) {
            self::assertSame('snapshot_changed', $exception->getMessage());
        }
        self::assertSame('pass', $this->protection->check(null, ['new.example.test'])['decision']);
        $this->apply();
        self::assertSame($before, [hash_file('sha256', $claimFile), hash_file('sha256', $claimFile.'-wal')]);
        self::assertSame('hold', $this->protection->check(null, ['new.example.test'])['decision']);

        $source->exec("DELETE FROM resource WHERE host='alias.example.test'");
        $this->apply();
        self::assertSame('hold', $this->protection->check(null, ['alias.example.test'])['decision']);
        $source->exec("UPDATE task SET state='queued' WHERE key='synthetic-operator'");
        $this->apply();
        self::assertSame('pass', $this->protection->check(null, ['alias.example.test'])['decision']);
        self::assertSame('pass', $this->protection->check(null, ['busy.example.test'])['decision']);
        $source->exec("UPDATE task SET state='active' WHERE key='synthetic-operator'");
        $this->apply();
        self::assertSame('hold', $this->protection->check(null, ['busy.example.test'])['decision']);
        self::assertSame('pass', $this->protection->check(null, ['alias.example.test'])['decision']);
    }

    public function testUnscopedReceiptIsVisibleAndCorrectionNarrowsItsHold(): void
    {
        $files = new Filesystem();
        $path = $this->root.'/cases/uncertain';
        $files->copy(self::FIXTURES.'/unbounded-case.json', $path.'/source.librebugbounty.json');
        $files->copy(self::FIXTURES.'/uncertain-draft.json', $path.'/gmail.v001.synthetic.json');
        $unscoped = $this->apply();
        self::assertSame('hold', $this->protection->check('synthetic-open')['decision']);
        self::assertSame(['legacy_unscoped'], $this->protection->check('synthetic-open')['reasons']);
        self::assertSame(1, $unscoped['totals']['draft_receipt']['unmapped']);
        self::assertContains('synthetic-unbounded', array_merge(...array_column($unscoped['diagnostics'], 'reported_finding_ids')));

        $files->copy(self::FIXTURES.'/bounded-case.json', $path.'/source.librebugbounty.json', true);
        $this->apply();
        self::assertSame('pass', $this->protection->check('synthetic-open')['decision']);
        self::assertSame(['legacy_draft_unknown'], $this->protection->check(null, ['bounded.example.test'])['reasons']);
        self::assertSame($unscoped, $this->import->snapshot($unscoped['snapshot_id']));

        $files->remove($path.'/gmail.v001.synthetic.json');
        $files->remove($this->root.'/'.self::CLAIMS);
        $incomplete = $this->apply();
        self::assertSame('source_unavailable', $incomplete['coverage'][self::CLAIMS]);
        self::assertSame(['legacy_coverage_unknown'], $this->protection->check('synthetic-open')['reasons']);
        self::assertSame(['foreign_claim', 'legacy_coverage_unknown'], $this->protection->check(null, ['busy.example.test'])['reasons']);
        self::assertContains('legacy_draft_unknown', $this->protection->check(null, ['bounded.example.test'])['reasons']);
    }

    private function apply(array $paths = []): array
    {
        $preview = $this->import->run($this->root, $paths);

        return $this->import->run($this->root, $paths, $preview['snapshot_id']);
    }

    private function finding(string $id, string $host, ?string $notes = null): void
    {
        $domain = (new Domain())->setHostname($host);
        $finding = (new Finding())->setDomain($domain)->setType('stored')->setTitle('Synthetic')
            ->setStatus('verified')->setUrl('https://'.$host.'/')->setPrivateNotes($notes);
        (new \ReflectionProperty(Finding::class, 'id'))->setValue($finding, $id);
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();
    }
}
