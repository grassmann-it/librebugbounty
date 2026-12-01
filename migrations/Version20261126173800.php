<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126173800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store revision-bound Cribrum AI proposals and opt-in workflow analysis.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE finding_analysis ADD COLUMN ai_proposals CLOB DEFAULT NULL');
        $this->addSql('ALTER TABLE disclosure_spend ADD COLUMN finding_analysis BOOLEAN NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE contact_workflow_rule ADD COLUMN cribrum_ai BOOLEAN NOT NULL DEFAULT 0');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE disclosure_spend DROP COLUMN finding_analysis');
        $this->addSql('ALTER TABLE contact_workflow_rule DROP COLUMN cribrum_ai');
        $this->addSql('ALTER TABLE finding_analysis DROP COLUMN ai_proposals');
    }
}
