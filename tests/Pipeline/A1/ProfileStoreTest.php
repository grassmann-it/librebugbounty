<?php

declare(strict_types=1);

namespace App\Tests\Pipeline\A1;

use App\Pipeline\Profile\ProfileSeeds;
use App\Pipeline\Profile\ProfileStore;
use App\Pipeline\Profile\ProfileValidator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261126010000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ProfileStoreTest extends TestCase
{
    private Connection $db;
    private ProfileStore $store;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        require_once dirname(__DIR__, 3).'/migrations/Version20261126010000.php';
        $migration = new Version20261126010000($this->db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->db->executeStatement($query->getStatement());
        }
        $this->store = new ProfileStore($this->db, new ProfileValidator());
    }

    public function testEditingAndArchivingPreserveTheExactRevisionBoundToARun(): void
    {
        $profile = (new ProfileSeeds())->all()['reviewed-gmail'];
        $first = $this->store->create($profile, 'operator-a');
        $runBinding = [$first['id'], $first['revision']];
        $profile->name = 'Edited profile';
        $profile->routes->reviewer = 'another-review-route';
        $updated = $this->store->update($first['id'], $first['revision'], $profile, 'operator-b');

        self::assertSame(1, $first['revision']);
        self::assertSame(2, $updated['revision']);
        self::assertSame('operator-b', $updated['actor']);
        self::assertStringEndsWith('+00:00', $updated['createdAt']);
        self::assertNotSame($first['sha256'], $updated['sha256']);
        self::assertEquals($updated, $this->store->find($first['id']));
        self::assertEquals($first, $this->store->find(...$runBinding));
        self::assertSame('Edited profile', $this->db->fetchOne('SELECT name FROM pipeline_profile WHERE id = ?', [$first['id']]));

        $this->store->archive($updated['id'], $updated['revision']);
        self::assertNull($this->store->find($updated['id']));
        self::assertEquals($first, $this->store->find(...$runBinding));
        self::assertEquals($updated, $this->store->find($updated['id'], 2));
    }

    public function testCanonicalHashSortsObjectsAndPreservesListsAndEmptyObjects(): void
    {
        $definition = (new ProfileSeeds())->all()['reviewed-text'];
        $first = $this->store->create($definition, 'operator');
        $definition->routes = (object) array_reverse(get_object_vars($definition->routes), true);
        $reordered = (object) array_reverse(get_object_vars($definition), true);
        $second = $this->store->update($first['id'], 1, $reordered, 'operator');
        self::assertSame($first['sha256'], $second['sha256']);
        self::assertSame($definition->steps, $second['definition']->steps);

        $definition->steps = ['select'];
        $definition->routes = new \stdClass();
        $third = $this->store->update($first['id'], 2, $definition, 'operator');
        $json = $this->db->fetchOne('SELECT payload_json FROM pipeline_profile_revision WHERE profile_id = ? AND revision = 3', [$first['id']]);
        self::assertStringContainsString('"routes":{}', $json);
        self::assertSame(hash('sha256', $json), $third['sha256']);
        self::assertNotSame($second['sha256'], $third['sha256']);
    }

    public function testStaleEditCannotOverwriteTheActiveRevision(): void
    {
        $definition = (new ProfileSeeds())->all()['contacts'];
        $first = $this->store->create($definition, 'operator-a');
        $definition->name = 'Latest profile';
        $current = $this->store->update($first['id'], 1, $definition, 'operator-b');
        $definition->name = 'Stale edit';

        try {
            $this->store->update($first['id'], 1, $definition, 'operator-a');
            self::fail('A stale edit was accepted.');
        } catch (\RuntimeException) {
            self::assertEquals($current, $this->store->find($first['id']));
            self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM pipeline_profile_revision'));
        }
    }

    public function testPublishedRevisionsCannotBeUpdatedDeletedOrReplaced(): void
    {
        $definition = (new ProfileSeeds())->all()['contacts'];
        $first = $this->store->create($definition, 'operator');

        foreach ([
            "UPDATE pipeline_profile_revision SET actor = 'replacement'",
            'DELETE FROM pipeline_profile_revision',
            'INSERT OR REPLACE INTO pipeline_profile_revision SELECT * FROM pipeline_profile_revision',
        ] as $sql) {
            try {
                $this->db->executeStatement($sql);
                self::fail('A published revision was mutable.');
            } catch (DbalException) {
                self::assertEquals($first, $this->store->find($first['id'], 1));
            }
        }
    }

    public function testFailedRevisionInsertRollsBackTheActivePointerAndName(): void
    {
        $definition = (new ProfileSeeds())->all()['contacts'];
        $first = $this->store->create($definition, 'operator');
        $this->db->executeStatement("CREATE TRIGGER reject_next_revision BEFORE INSERT ON pipeline_profile_revision
            WHEN NEW.revision = 2 BEGIN SELECT RAISE(ABORT, 'Simulated write failure'); END");
        $definition->name = 'Rejected edit';

        try {
            $this->store->update($first['id'], 1, $definition, 'operator');
            self::fail('The revision insert should fail.');
        } catch (DbalException) {
            self::assertEquals($first, $this->store->find($first['id']));
            self::assertSame($first['definition']->name, $this->db->fetchOne('SELECT name FROM pipeline_profile WHERE id = ?', [$first['id']]));
            self::assertNull($this->store->find($first['id'], 2));
        }
    }

    public function testInvalidDefinitionIsNeverStored(): void
    {
        $definition = (new ProfileSeeds())->all()['contacts'];
        $definition->unknown = 'unexpected field';

        try {
            $this->store->create($definition, 'operator');
            self::fail('An invalid definition was saved.');
        } catch (\InvalidArgumentException) {
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM pipeline_profile'));
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM pipeline_profile_revision'));
        }
    }
}
