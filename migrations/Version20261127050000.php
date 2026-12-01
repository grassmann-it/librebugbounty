<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127050000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Queue observation-bound error reviews and keep AI suggestions outside the report basis.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE VIEW error_lead_candidate AS
            SELECT o.id AS observation_id, o.artifact_sha256, o.finding_id, COALESCE(o.classified_at,o.created_at) AS classified_at
            FROM http_observation o JOIN finding f ON f.id=o.finding_id
            WHERE f.status NOT IN ('duplicate','discarded') AND COALESCE(f.manual_assessment,'') <> 'discarded'
              AND o.artifact_sha256 IS NOT NULL AND json_valid(o.classification)
              AND (EXISTS (SELECT 1 FROM json_each(o.classification,'$.suggestions') s
                    WHERE s.type='object' AND json_extract(s.value,'$.claim') IN ('error_disclosure','information_disclosure','stack_trace','sql_error_observed'))
                OR EXISTS (SELECT 1 FROM json_each(o.classification,'$.signals') s
                    WHERE s.type='object' AND json_extract(s.value,'$.code')='sql_error_observed' AND COALESCE(json_extract(s.value,'$.mode'),'active')='active'))
            SQL);
        $this->addSql("CREATE TABLE error_lead_run (
            observation_id TEXT NOT NULL REFERENCES http_observation(id) ON DELETE CASCADE, artifact_sha256 TEXT NOT NULL,
            state TEXT NOT NULL DEFAULT 'queued', model TEXT, reservation_id TEXT, updated_at INTEGER NOT NULL DEFAULT (unixepoch()),
            PRIMARY KEY (observation_id,artifact_sha256))");
        $this->addSql('CREATE INDEX error_lead_work ON error_lead_run(state,updated_at,observation_id)');
        $this->addSql("CREATE TABLE error_lead_proposal (
            id INTEGER PRIMARY KEY AUTOINCREMENT, observation_id TEXT NOT NULL, artifact_sha256 TEXT NOT NULL,
            category TEXT NOT NULL, confidence REAL NOT NULL, rationale TEXT NOT NULL, evidence_span TEXT NOT NULL,
            source TEXT NOT NULL DEFAULT 'ai' CHECK(source='ai'), state TEXT NOT NULL DEFAULT 'suspected' CHECK(state='suspected'),
            decision TEXT CHECK(decision IN ('accepted','rejected')),
            FOREIGN KEY(observation_id,artifact_sha256) REFERENCES error_lead_run(observation_id,artifact_sha256) ON DELETE CASCADE)");
        $this->addSql('CREATE INDEX error_lead_review ON error_lead_proposal(observation_id,artifact_sha256,decision)');
        foreach (['insert' => 'INSERT', 'update' => 'UPDATE OF classification,artifact_sha256'] as $name => $event) {
            $this->addSql("CREATE TRIGGER error_lead_$name AFTER $event ON http_observation WHEN NEW.classification IS NOT NULL
                BEGIN INSERT INTO error_lead_run(observation_id,artifact_sha256)
                SELECT observation_id,artifact_sha256 FROM error_lead_candidate WHERE observation_id=NEW.id
                ON CONFLICT DO NOTHING; END");
        }
        foreach (['delete'=>'DELETE', 'update'=>'UPDATE OF artifact_sha256,metadata,poc_revision'] as $name=>$event) {
            $changed = $name === 'update'
                ? '(OLD.artifact_sha256 IS NOT NEW.artifact_sha256 OR OLD.metadata IS NOT NEW.metadata OR OLD.poc_revision IS NOT NEW.poc_revision) AND '
                : '';
            $this->addSql("CREATE TRIGGER report_basis_error_lead_$name AFTER $event ON http_observation WHEN {$changed}EXISTS(
                SELECT 1 FROM finding_claim WHERE finding_id=OLD.finding_id AND observation_id=OLD.id
                AND claim='information_disclosure' AND report_selected=1 AND evidence_span IS NOT NULL)
                BEGIN UPDATE finding_report_context SET basis_revision=basis_revision+1 WHERE finding_id=OLD.finding_id; END");
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM error_lead_run LIMIT 1'), 'Archive review history before rollback.');
        foreach (['report_basis_error_lead_delete','report_basis_error_lead_update','error_lead_insert','error_lead_update'] as $name) {
            $this->addSql('DROP TRIGGER '.$name);
        }
        $this->addSql('DROP TABLE error_lead_proposal');
        $this->addSql('DROP TABLE error_lead_run');
        $this->addSql('DROP VIEW error_lead_candidate');
    }
}
