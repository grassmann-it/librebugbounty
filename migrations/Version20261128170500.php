<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128170500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist revision-bound cross-TLD operator proposals and first-contact decisions.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE disclosure_spend ADD COLUMN operator_bundle BOOLEAN NOT NULL DEFAULT 0');
        $this->addSql("CREATE TABLE disclosure_bundle_proposal (
            id TEXT PRIMARY KEY NOT NULL, input_hash TEXT NOT NULL UNIQUE,
            revision INTEGER NOT NULL DEFAULT 1 CHECK (revision > 0),
            status TEXT NOT NULL CHECK (status IN ('pending','assessed','decided','superseded')),
            lead_run_id TEXT NOT NULL, input TEXT NOT NULL,
            assessment_state TEXT CHECK (assessment_state IN ('running','done','manual')),
            assessment_started_at INTEGER, model TEXT, model_revision TEXT, assessment_issue TEXT, cost_microusd INTEGER,
            decision TEXT CHECK (decision IN ('bundle','separate','defer')),
            decided_at INTEGER, decided_by TEXT CHECK (decided_by IN ('studio','automatic')),
            applied_run_id TEXT, created_at INTEGER NOT NULL
        )");
        $this->addSql("CREATE TABLE disclosure_bundle_proposal_member (
            proposal_id TEXT NOT NULL REFERENCES disclosure_bundle_proposal(id) ON DELETE CASCADE,
            run_id TEXT NOT NULL, finding_id TEXT NOT NULL, exact_host TEXT NOT NULL, basis TEXT NOT NULL,
            signals TEXT NOT NULL, evidence_ids TEXT NOT NULL, counter_evidence_ids TEXT NOT NULL,
            verdict TEXT CHECK (verdict IN ('same','different','uncertain')), assessment TEXT,
            selected INTEGER NOT NULL DEFAULT 0 CHECK (selected IN (0,1)),
            PRIMARY KEY (proposal_id, run_id), UNIQUE (proposal_id, exact_host)
        )");
        $this->addSql('CREATE INDEX disclosure_bundle_member_run ON disclosure_bundle_proposal_member(run_id, proposal_id)');
        $this->addSql('CREATE INDEX disclosure_bundle_member_finding ON disclosure_bundle_proposal_member(finding_id, proposal_id)');
        $this->addSql('CREATE INDEX disclosure_bundle_member_host ON disclosure_bundle_proposal_member(exact_host, proposal_id, selected)');
        $this->addSql('CREATE INDEX disclosure_bundle_status_decision ON disclosure_bundle_proposal(status, decision)');
        // Support legacy connections that have foreign keys disabled.
        $this->addSql('CREATE TRIGGER delete_operator_bundle_members BEFORE DELETE ON disclosure_bundle_proposal BEGIN
            DELETE FROM disclosure_bundle_proposal_member WHERE proposal_id=OLD.id;
        END');
        // Preserve the decision and its fence for every surviving member.
        $this->addSql('CREATE TRIGGER delete_case_operator_bundle AFTER DELETE ON finding BEGIN
            DELETE FROM disclosure_bundle_proposal_member WHERE finding_id=OLD.id;
            DELETE FROM disclosure_bundle_proposal WHERE changes()>0 AND NOT EXISTS (
                SELECT 1 FROM disclosure_bundle_proposal_member WHERE proposal_id=disclosure_bundle_proposal.id
            );
        END');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM disclosure_bundle_proposal LIMIT 1'),
            'Retain first-contact operator decisions and assessment receipts.');
        $this->addSql('DROP TRIGGER delete_case_operator_bundle');
        $this->addSql('DROP TRIGGER delete_operator_bundle_members');
        $this->addSql('DROP TABLE disclosure_bundle_proposal_member');
        $this->addSql('DROP TABLE disclosure_bundle_proposal');
        $this->addSql('ALTER TABLE disclosure_spend DROP COLUMN operator_bundle');
    }
}
