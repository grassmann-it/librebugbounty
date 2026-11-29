<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind technical review observations to the expected marker revision.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE finding ADD COLUMN expected_marker_revision INTEGER DEFAULT 0 NOT NULL');
        $this->addSql('CREATE TRIGGER review_supply_marker_update AFTER UPDATE OF expected_marker_revision ON finding
            WHEN old.expected_marker_revision <> new.expected_marker_revision
            BEGIN UPDATE review_supply_revision SET revision = lower(hex(randomblob(16))); END');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER review_supply_marker_update');
        $this->addSql('ALTER TABLE finding DROP COLUMN expected_marker_revision');
    }
}
