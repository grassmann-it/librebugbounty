<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124050000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist case-bound contact research requests and their worker state.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE contact_research_job (
            id VARCHAR(36) NOT NULL PRIMARY KEY,
            finding_id VARCHAR(36) NOT NULL REFERENCES finding(id) ON DELETE CASCADE,
            provider VARCHAR(64) NOT NULL, hostname VARCHAR(253) NOT NULL, case_binding VARCHAR(64) NOT NULL,
            consent BOOLEAN NOT NULL, state VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL,
            lease_until INTEGER DEFAULT NULL, error CLOB DEFAULT NULL
        )');
        $this->addSql('CREATE INDEX idx_contact_research_work ON contact_research_job (state, created_at)');
        $this->addSql('CREATE INDEX idx_contact_research_case ON contact_research_job (finding_id, created_at)');
        $this->addSql('CREATE TRIGGER delete_case_contact_research AFTER DELETE ON finding BEGIN
            DELETE FROM contact_research_job WHERE finding_id = OLD.id;
        END');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM contact_research_job LIMIT 1'), 'Retain existing contact research jobs before rollback.');
        $this->addSql('DROP TRIGGER delete_case_contact_research');
        $this->addSql('DROP TABLE contact_research_job');
    }
}
