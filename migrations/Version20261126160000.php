<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind finding analysis corrections and suggestions to the current finding evidence.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE finding_analysis (
            finding_id VARCHAR(36) PRIMARY KEY NOT NULL REFERENCES finding(id) ON DELETE CASCADE,
            revision INTEGER NOT NULL CHECK (revision > 0),
            correction_revision INTEGER NOT NULL CHECK (correction_revision >= 0),
            basis_hash VARCHAR(64) NOT NULL,
            corrections_json CLOB NOT NULL,
            feature_suggestion VARCHAR(80) DEFAULT NULL,
            suggestion_language VARCHAR(2) DEFAULT NULL
        )');
        // Some legacy SQLite installations run with foreign keys disabled.
        $this->addSql('CREATE TRIGGER finding_analysis_remove_case AFTER DELETE ON finding BEGIN
            DELETE FROM finding_analysis WHERE finding_id = OLD.id; END');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER finding_analysis_remove_case');
        $this->addSql('DROP TABLE finding_analysis');
    }
}
