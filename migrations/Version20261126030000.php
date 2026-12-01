<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store operator evidence and revisions, immutable bundle membership and fenced resource claims.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE disclosure_evidence (
            id TEXT PRIMARY KEY NOT NULL, kind TEXT NOT NULL CHECK (kind IN ('seat', 'host_scope')),
            source_url_or_local_ref TEXT NOT NULL, quote_or_span_ref TEXT NOT NULL, source_hash TEXT NOT NULL,
            fetched_at TEXT NOT NULL, expires_at TEXT, exact_host TEXT NOT NULL, scope TEXT NOT NULL,
            link_source_url TEXT, link_span_ref TEXT, link_source_hash TEXT,
            status TEXT NOT NULL DEFAULT 'verified' CHECK (status IN ('verified', 'withdrawn')),
            withdrawn_at TEXT
        )");
        $this->addSql('CREATE TABLE disclosure_operator (
            id TEXT PRIMARY KEY NOT NULL, identity_key TEXT NOT NULL UNIQUE, revision INTEGER NOT NULL CHECK (revision > 0)
        )');
        $this->addSql('CREATE TABLE disclosure_operator_revision (
            operator_id TEXT NOT NULL REFERENCES disclosure_operator(id), revision INTEGER NOT NULL CHECK (revision > 0),
            legal_name TEXT NOT NULL, registered_address TEXT NOT NULL, country_or_territory TEXT NOT NULL,
            seat_evidence_id TEXT NOT NULL REFERENCES disclosure_evidence(id),
            PRIMARY KEY (operator_id, revision)
        )');
        $this->addSql("CREATE TABLE operator_host (
            id TEXT PRIMARY KEY NOT NULL, operator_id TEXT NOT NULL REFERENCES disclosure_operator(id),
            exact_host TEXT NOT NULL, role TEXT NOT NULL CHECK (role IN ('operator', 'responsible_provider', 'agent')),
            scope_evidence_id TEXT NOT NULL REFERENCES disclosure_evidence(id),
            valid_from TEXT NOT NULL, valid_to TEXT,
            CHECK (valid_to IS NULL OR valid_to >= valid_from),
            UNIQUE (operator_id, role, scope_evidence_id, valid_from)
        )");
        $this->addSql('CREATE INDEX operator_host_exact ON operator_host(exact_host, valid_to)');
        $this->addSql('CREATE INDEX operator_host_operator ON operator_host(operator_id, valid_to)');

        // Item IDs are allocated by the run controller. Bundle generations
        // remain readable independently of the live item and finding rows.
        $this->addSql('CREATE TABLE pipeline_bundle (
            item_id TEXT NOT NULL, generation INTEGER NOT NULL CHECK (generation > 0),
            operator_id TEXT NOT NULL, operator_revision INTEGER NOT NULL, lead_host TEXT NOT NULL,
            country_list_ref TEXT, evidence_hash TEXT NOT NULL, evidence_refs_json TEXT NOT NULL,
            member_hash TEXT NOT NULL, created_at TEXT NOT NULL,
            PRIMARY KEY (item_id, generation),
            FOREIGN KEY (operator_id, operator_revision) REFERENCES disclosure_operator_revision(operator_id, revision)
        )');
        $this->addSql('CREATE TABLE pipeline_member (
            item_id TEXT NOT NULL, generation INTEGER NOT NULL, finding_id TEXT NOT NULL, exact_host TEXT NOT NULL,
            decision_revision INTEGER NOT NULL CHECK (decision_revision > 0), snapshot_hash TEXT NOT NULL,
            original_hash TEXT NOT NULL, scope_ref TEXT NOT NULL, position INTEGER NOT NULL CHECK (position >= 0),
            PRIMARY KEY (item_id, generation, finding_id), UNIQUE (item_id, generation, position),
            FOREIGN KEY (item_id, generation) REFERENCES pipeline_bundle(item_id, generation) DEFERRABLE INITIALLY DEFERRED
        )');
        $this->addSql("CREATE TRIGGER pipeline_member_sealed BEFORE INSERT ON pipeline_member
            WHEN EXISTS (SELECT 1 FROM pipeline_bundle WHERE item_id = NEW.item_id AND generation = NEW.generation)
            BEGIN SELECT RAISE(ABORT, 'bundle generation already sealed'); END");
        foreach (['pipeline_member', 'pipeline_bundle', 'disclosure_operator_revision'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $event) {
                $this->addSql("CREATE TRIGGER {$table}_immutable_{$event} BEFORE $event ON $table
                    BEGIN SELECT RAISE(ABORT, 'immutable operator or bundle revision'); END");
            }
        }

        $this->addSql('CREATE TABLE pipeline_claim (
            id INTEGER PRIMARY KEY, resource_key TEXT NOT NULL, item_id TEXT NOT NULL, holder TEXT NOT NULL,
            generation INTEGER NOT NULL CHECK (generation > 0), fence INTEGER NOT NULL CHECK (fence > 0),
            acquired_at TEXT NOT NULL, lease_until TEXT NOT NULL, handed_at TEXT, released_at TEXT,
            reason TEXT, reconciliation_ref TEXT
        )');
        $this->addSql('CREATE UNIQUE INDEX pipeline_claim_active_resource ON pipeline_claim(resource_key) WHERE released_at IS NULL');
        $this->addSql('CREATE INDEX pipeline_claim_item ON pipeline_claim(item_id, generation, released_at)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM disclosure_evidence
            UNION ALL SELECT 1 FROM disclosure_operator
            UNION ALL SELECT 1 FROM disclosure_operator_revision
            UNION ALL SELECT 1 FROM operator_host
            UNION ALL SELECT 1 FROM pipeline_bundle
            UNION ALL SELECT 1 FROM pipeline_member
            UNION ALL SELECT 1 FROM pipeline_claim LIMIT 1'),
            'Retain operator evidence, bundle revisions and claim receipts.');
        foreach (['pipeline_claim', 'pipeline_member', 'pipeline_bundle', 'operator_host', 'disclosure_operator_revision', 'disclosure_operator', 'disclosure_evidence'] as $table) {
            $this->addSql('DROP TABLE '.$table);
        }
    }
}
