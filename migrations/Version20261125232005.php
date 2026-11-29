<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125232005 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the review deadline for findings fixed after an inconclusive retest.';
    }

    public function up(Schema $schema): void
    {
        if (!$this->connection->fetchOne("SELECT 1 FROM pragma_table_info('finding') WHERE name = 'fixed_review_due_at'")) {
            $this->addSql('ALTER TABLE finding ADD COLUMN fixed_review_due_at DATETIME DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Retest review deadlines must be retained. Restore a backup from before the upgrade.');
    }
}
