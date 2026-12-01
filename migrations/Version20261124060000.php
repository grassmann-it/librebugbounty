<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124060000 extends AbstractMigration
{
    public function getDescription(): string { return 'Keep a manually selected contact worklist separate from dispatched jobs.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE contact_work_item (
            finding_id TEXT PRIMARY KEY NOT NULL REFERENCES finding(id) ON DELETE CASCADE, added_at INTEGER NOT NULL
        )');
        $this->addSql('CREATE INDEX contact_work_order ON contact_work_item (added_at, finding_id)');
        $this->addSql('CREATE TRIGGER delete_case_contact_work AFTER DELETE ON finding BEGIN
            DELETE FROM contact_work_item WHERE finding_id = OLD.id; END');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM contact_work_item LIMIT 1'), 'Retain the contact worklist before rollback.');
        $this->addSql('DROP TRIGGER delete_case_contact_work');
        $this->addSql('DROP TABLE contact_work_item');
    }
}
