<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127130000 extends AbstractMigration
{
    public function getDescription(): string { return 'Record contact research claims and interruption details.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contact_research_job ADD COLUMN claim_token VARCHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE contact_research_job ADD COLUMN claimed_at INTEGER DEFAULT NULL');
        $this->addSql('ALTER TABLE contact_research_job ADD COLUMN claimed_by VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE contact_research_job ADD COLUMN interruption CLOB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contact_research_job DROP COLUMN interruption');
        $this->addSql('ALTER TABLE contact_research_job DROP COLUMN claimed_by');
        $this->addSql('ALTER TABLE contact_research_job DROP COLUMN claimed_at');
        $this->addSql('ALTER TABLE contact_research_job DROP COLUMN claim_token');
    }
}
