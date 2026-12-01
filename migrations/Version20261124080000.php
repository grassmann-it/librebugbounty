<?php

declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store optional post-review contact and editorial rules with frozen case receipts.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE contact_workflow_rule (
            id TEXT PRIMARY KEY, revision TEXT NOT NULL, name TEXT NOT NULL, priority INTEGER NOT NULL,
            enabled INTEGER NOT NULL, tld TEXT NOT NULL, component TEXT NOT NULL, trigger TEXT NOT NULL, action TEXT NOT NULL,
            profile TEXT NOT NULL, language TEXT NOT NULL, catalog TEXT NOT NULL, live INTEGER NOT NULL,
            estimate INTEGER NOT NULL, label TEXT NOT NULL
        )");
        $this->addSql("CREATE TABLE contact_workflow_receipt (
            id TEXT PRIMARY KEY, rule_id TEXT NOT NULL, rule_revision TEXT NOT NULL, rule_name TEXT NOT NULL,
            finding_id TEXT NOT NULL REFERENCES finding(id) ON DELETE CASCADE, hostname TEXT NOT NULL,
            binding TEXT NOT NULL, snapshot TEXT NOT NULL, revision TEXT NOT NULL, trigger TEXT NOT NULL, action TEXT NOT NULL,
            state TEXT NOT NULL, message TEXT NOT NULL, round_id TEXT, created_at INTEGER NOT NULL,
            UNIQUE(rule_revision,finding_id,snapshot,binding,revision)
        )");
        $this->addSql("CREATE UNIQUE INDEX contact_workflow_once ON contact_workflow_receipt(finding_id,snapshot,action) WHERE state IN ('queued','done')");
        $this->addSql('CREATE INDEX contact_workflow_pending ON contact_workflow_receipt(state,created_at)');
        $this->addSql("CREATE TRIGGER contact_workflow_withdraw AFTER DELETE ON contact_work_item BEGIN
            UPDATE contact_workflow_receipt SET state='skipped', message='Fall aus der Kontaktliste entfernt.'
            WHERE finding_id=OLD.finding_id AND state='queued'; END");
        $this->addSql('CREATE TRIGGER delete_case_workflow_receipts AFTER DELETE ON finding BEGIN
            DELETE FROM contact_workflow_receipt WHERE finding_id=OLD.id; END');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM contact_workflow_rule UNION ALL SELECT 1 FROM contact_workflow_receipt LIMIT 1'),
            'Retain configured rules and workflow receipts before rollback.');
        $this->addSql('DROP TRIGGER contact_workflow_withdraw');
        $this->addSql('DROP TRIGGER delete_case_workflow_receipts');
        $this->addSql('DROP TABLE contact_workflow_receipt');
        $this->addSql('DROP TABLE contact_workflow_rule');
    }
}
