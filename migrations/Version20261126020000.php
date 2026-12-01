<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retain versioned REPORT-GEN manifests and project disclosure protection.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE legacy_import_batch (
            batch_id TEXT PRIMARY KEY NOT NULL, observed_at TEXT NOT NULL, coverage_json TEXT NOT NULL
        )');
        $this->addSql('CREATE TABLE legacy_import_head (
            id INTEGER PRIMARY KEY CHECK (id=1), generation INTEGER NOT NULL,
            batch_id TEXT REFERENCES legacy_import_batch(batch_id)
        )');
        $this->addSql('INSERT INTO legacy_import_head VALUES (1, 0, NULL)');
        $this->addSql('CREATE TABLE legacy_import_entry (
            id TEXT PRIMARY KEY NOT NULL, source_kind TEXT NOT NULL, source_key TEXT NOT NULL,
            content_hash TEXT NOT NULL, mapping_state TEXT NOT NULL, target_ref TEXT, diagnostic TEXT,
            details_json TEXT NOT NULL
        )');
        $this->addSql('CREATE TABLE legacy_import_membership (
            batch_id TEXT NOT NULL REFERENCES legacy_import_batch(batch_id),
            entry_id TEXT NOT NULL REFERENCES legacy_import_entry(id), PRIMARY KEY(batch_id, entry_id)
        )');
        $this->addSql('CREATE TABLE disclosure_protection (
            id TEXT PRIMARY KEY NOT NULL, entry_id TEXT NOT NULL REFERENCES legacy_import_entry(id),
            operator_id TEXT, exact_host TEXT, finding_id TEXT, account_ref TEXT, recipient_key TEXT,
            kind TEXT NOT NULL, source_ref TEXT NOT NULL, source_hash TEXT NOT NULL,
            observed_at TEXT NOT NULL, resolution_ref TEXT REFERENCES legacy_import_entry(id)
        )');
        foreach (['finding_id', 'exact_host', 'source_ref'] as $column) {
            $this->addSql("CREATE INDEX disclosure_protection_$column ON disclosure_protection($column) WHERE resolution_ref IS NULL");
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM legacy_import_batch
            UNION ALL SELECT 1 FROM legacy_import_entry
            UNION ALL SELECT 1 FROM legacy_import_membership
            UNION ALL SELECT 1 FROM disclosure_protection
            UNION ALL SELECT 1 FROM legacy_import_head WHERE generation <> 0 OR batch_id IS NOT NULL LIMIT 1'),
            'Retain imported disclosure evidence and manifests.');
        foreach (['disclosure_protection', 'legacy_import_membership', 'legacy_import_entry', 'legacy_import_head', 'legacy_import_batch'] as $table) {
            $this->addSql('DROP TABLE '.$table);
        }
    }
}
