<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126160200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add revision-bound disclosure stages and extend contact workflow rules.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE disclosure_stage_run (
            id VARCHAR(36) NOT NULL, basis VARCHAR(64) NOT NULL, stage INTEGER NOT NULL, target INTEGER NOT NULL,
            state VARCHAR(24) NOT NULL, reason VARCHAR(64) DEFAULT NULL, details CLOB NOT NULL, history CLOB NOT NULL,
            updated_at INTEGER NOT NULL, finding_id VARCHAR(36) NOT NULL, PRIMARY KEY(id),
            FOREIGN KEY (finding_id) REFERENCES finding (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE
        )');
        $this->addSql('CREATE INDEX IDX_'.strtoupper(dechex(crc32('disclosure_stage_run')).dechex(crc32('finding_id'))).' ON disclosure_stage_run (finding_id)');
        $this->addSql('CREATE UNIQUE INDEX stage_case_revision ON disclosure_stage_run (finding_id, basis)');
        $this->addSql('CREATE INDEX stage_work ON disclosure_stage_run (state, updated_at)');
        foreach ([
            'target_stage' => 'INTEGER NOT NULL DEFAULT 0',
            'gmail_mode' => "TEXT NOT NULL DEFAULT 'batch'",
            'hunter_credits' => 'INTEGER DEFAULT NULL',
            'web_microusd' => 'INTEGER DEFAULT NULL',
        ] as $column => $type) {
            $this->addSql('ALTER TABLE contact_workflow_rule ADD COLUMN '.$column.' '.$type);
        }
        $this->addSql("UPDATE contact_workflow_rule SET target_stage=CASE action WHEN 'draft' THEN 3 WHEN 'prepare' THEN 3 ELSE 1 END");
        $this->addSql("WITH seed(tld,priority,target) AS (VALUES ('de',10,4),('at',20,4),('ch',30,4),('',40,1))
            INSERT INTO contact_workflow_rule (id,revision,name,priority,enabled,tld,component,trigger,action,profile,language,catalog,live,estimate,label,target_stage,gmail_mode)
            SELECT printf('e45b0e97-a721-4f32-8dbb-%012d',priority), printf('e45b0e97-a721-4f32-8dbc-%012d',priority),
                'stages.seed.' || CASE WHEN tld='' THEN 'other' ELSE tld END, priority,1,tld,'','auto','security','','','','0',0,'',target,'batch'
            FROM seed WHERE NOT EXISTS (SELECT 1 FROM contact_workflow_rule)");
        $this->addSql("CREATE VIEW lbb_disclosure_guard_v1 AS
            SELECT 'lbb' AS system, resource_key, 'active' AS state, item_id AS item_ref, generation, fence,
                NULL AS attempt_ref, NULL AS evidence_ref FROM pipeline_claim WHERE released_at IS NULL
            UNION ALL
            SELECT 'lbb','finding:' || finding_id,state,NULL,NULL,NULL,attempt_id,attempt_id
                FROM gmail_draft_attempt WHERE safe_to_retry=0 OR draft_id IS NOT NULL
            UNION ALL
            SELECT 'lbb','host:' || lower(rtrim(d.hostname,'.')),g.state,NULL,NULL,NULL,g.attempt_id,g.attempt_id
                FROM gmail_draft_attempt g JOIN finding f ON f.id=g.finding_id JOIN domain d ON d.id=f.domain_id
                WHERE g.safe_to_retry=0 OR g.draft_id IS NOT NULL
            UNION ALL
            SELECT 'lbb',c.resource_key,g.state,c.item_id,c.generation,c.fence,g.attempt_id,g.attempt_id
                FROM pipeline_claim c JOIN gmail_draft_attempt g ON g.attempt_id=c.item_id
                WHERE (g.safe_to_retry=0 OR g.draft_id IS NOT NULL) AND c.released_at IS NOT NULL");
        $this->addSql("CREATE TRIGGER disclosure_stage_release_claim AFTER DELETE ON disclosure_stage_run BEGIN
            UPDATE pipeline_claim SET released_at=strftime('%Y-%m-%dT%H:%M:%fZ','now'),reason='stage_removed'
            WHERE item_id=OLD.id AND released_at IS NULL; END");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM disclosure_stage_run LIMIT 1'),
            'Retain staged disclosure history before rollback.');
        $this->addSql('DROP VIEW lbb_disclosure_guard_v1');
        $this->addSql('DROP TRIGGER disclosure_stage_release_claim');
        $this->addSql('DROP TABLE disclosure_stage_run');
        $this->addSql("DELETE FROM contact_workflow_rule WHERE id LIKE 'e45b0e97-a721-4f32-8dbb-%' AND revision LIKE 'e45b0e97-a721-4f32-8dbc-%'");
        foreach (['target_stage','gmail_mode','hunter_credits','web_microusd'] as $column) {
            $this->addSql('ALTER TABLE contact_workflow_rule DROP COLUMN '.$column);
        }
    }
}
