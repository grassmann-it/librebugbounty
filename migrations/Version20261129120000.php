<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Preserve the origins of merged intake sessions.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE intake_session ADD COLUMN merged_into VARCHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE intake_session ADD COLUMN merged_at INTEGER DEFAULT NULL');
        $this->addSql('ALTER TABLE intake_session ADD COLUMN merged_first_finding_id VARCHAR(36) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_intake_session_merge ON intake_session (merged_into, started_at)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM intake_session WHERE merged_into IS NOT NULL LIMIT 1'),
            'Keep intake session merge history.');
        $this->addSql('DROP INDEX idx_intake_session_merge');
        $this->addSql('ALTER TABLE intake_session DROP COLUMN merged_first_finding_id');
        $this->addSql('ALTER TABLE intake_session DROP COLUMN merged_at');
        $this->addSql('ALTER TABLE intake_session DROP COLUMN merged_into');
    }
}
