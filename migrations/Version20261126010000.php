<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store versioned pipeline profiles with immutable revisions.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE pipeline_profile (
            id TEXT NOT NULL PRIMARY KEY,
            name TEXT NOT NULL,
            active_revision INTEGER NOT NULL CHECK (active_revision > 0),
            archived_at TEXT DEFAULT NULL,
            FOREIGN KEY (id, active_revision) REFERENCES pipeline_profile_revision(profile_id, revision) DEFERRABLE INITIALLY DEFERRED
        )');
        $this->addSql('CREATE TABLE pipeline_profile_revision (
            profile_id TEXT NOT NULL REFERENCES pipeline_profile(id),
            revision INTEGER NOT NULL CHECK (revision > 0),
            schema_version INTEGER NOT NULL CHECK (schema_version > 0),
            payload_json TEXT NOT NULL,
            sha256 TEXT NOT NULL,
            created_at TEXT NOT NULL,
            actor TEXT NOT NULL,
            PRIMARY KEY (profile_id, revision)
        )');
        $this->addSql("CREATE TRIGGER pipeline_profile_revision_no_update BEFORE UPDATE ON pipeline_profile_revision
            BEGIN SELECT RAISE(ABORT, 'Pipeline profile revisions are immutable.'); END");
        $this->addSql("CREATE TRIGGER pipeline_profile_revision_no_delete BEFORE DELETE ON pipeline_profile_revision
            BEGIN SELECT RAISE(ABORT, 'Pipeline profile revisions are immutable.'); END");
        $this->addSql("CREATE TRIGGER pipeline_profile_revision_no_replace BEFORE INSERT ON pipeline_profile_revision
            WHEN EXISTS (SELECT 1 FROM pipeline_profile_revision WHERE profile_id = NEW.profile_id AND revision = NEW.revision)
            BEGIN SELECT RAISE(ABORT, 'Pipeline profile revisions are immutable.'); END");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'Pipeline profile revisions may be referenced by runs and must be retained.');
    }
}
