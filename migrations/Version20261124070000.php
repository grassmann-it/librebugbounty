<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124070000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind the optional Hunter follow-up to an enrolled case and its security.txt job.';
    }

    public function up(Schema $schema): void
    {
        if (!$this->connection->fetchOne("SELECT 1 FROM pragma_table_info('contact_research_job') WHERE name='worklist_only'")) {
            $this->addSql('ALTER TABLE contact_research_job ADD COLUMN worklist_only BOOLEAN NOT NULL DEFAULT 0');
        }
        $this->addSql('ALTER TABLE contact_work_item ADD COLUMN security_job_id VARCHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE contact_work_item ADD COLUMN hunter_job_id VARCHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE contact_work_item ADD COLUMN allow_hunter BOOLEAN NOT NULL DEFAULT 0');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM contact_research_job WHERE worklist_only=1
            UNION ALL SELECT 1 FROM contact_work_item WHERE security_job_id IS NOT NULL LIMIT 1'),
            'Retain worklist research jobs and their dispatch guards before rollback.');
        $this->addSql('ALTER TABLE contact_work_item DROP COLUMN allow_hunter');
        $this->addSql('ALTER TABLE contact_work_item DROP COLUMN hunter_job_id');
        $this->addSql('ALTER TABLE contact_work_item DROP COLUMN security_job_id');
        $this->addSql('ALTER TABLE contact_research_job DROP COLUMN worklist_only');
    }
}
