<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126160100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record each manual inventory deferral at its review disposition revision.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE finding_review_batch_deferral (
            finding_id VARCHAR(36) NOT NULL REFERENCES finding(id) ON DELETE CASCADE,
            revision INTEGER NOT NULL, reason VARCHAR(32) NOT NULL, changed_at DATETIME NOT NULL,
            PRIMARY KEY (finding_id, revision)
        )');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE finding_review_batch_deferral');
    }
}
