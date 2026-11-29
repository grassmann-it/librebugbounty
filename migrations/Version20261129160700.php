<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129160700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index submitted dates for recent intake history with a stable SQLite rowid tie-break.';
    }

    public function up(Schema $schema): void
    {
        // SQLite stores rowids in the index, so a reverse scan also preserves
        // the latest-first order of imports with identical timestamps.
        $this->addSql('CREATE INDEX idx_finding_intake_submitted_at ON finding (submitted_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_finding_intake_submitted_at');
    }
}
