<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000200 extends AbstractMigration
{
    public function getDescription(): string { return 'Extend MCP leases to disclosure research, contact choice and finding analysis.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER mcp_clear_finished_job_lease');
        $this->addSql('DROP TRIGGER mcp_clear_deleted_job_lease');
        $this->addSql('ALTER TABLE mcp_job_lease RENAME TO mcp_report_lease_previous');
        $this->addSql("CREATE TABLE mcp_job_lease (
            job_id TEXT PRIMARY KEY NOT NULL, client TEXT NOT NULL, token_sha256 TEXT NOT NULL,
            expires_at INTEGER NOT NULL, handoff_sha256 TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'report'
        )");
        $this->addSql('INSERT INTO mcp_job_lease (job_id,client,token_sha256,expires_at,handoff_sha256)
            SELECT job_id,client,token_sha256,expires_at,handoff_sha256 FROM mcp_report_lease_previous');
        $this->addSql('DROP TABLE mcp_report_lease_previous');
        $this->reportTriggers();
        $this->addSql("CREATE TRIGGER mcp_clear_finished_research_lease AFTER UPDATE OF state ON contact_research_job
            WHEN NEW.state<>'queued' BEGIN DELETE FROM mcp_job_lease WHERE job_id=NEW.id; END");
        $this->addSql('CREATE TRIGGER mcp_clear_deleted_research_lease AFTER DELETE ON contact_research_job
            BEGIN DELETE FROM mcp_job_lease WHERE job_id=OLD.id; END');
        $this->addSql("CREATE TRIGGER mcp_clear_finished_stage_lease AFTER UPDATE OF details ON disclosure_stage_run
            BEGIN
                DELETE FROM mcp_job_lease WHERE job_id IN (
                    CASE WHEN json_extract(OLD.details,'$.contactDispatch.id') IS NOT json_extract(NEW.details,'$.contactDispatch.id')
                        THEN json_extract(OLD.details,'$.contactDispatch.id') END,
                    CASE WHEN json_extract(OLD.details,'$.cribrumDispatch.id') IS NOT json_extract(NEW.details,'$.cribrumDispatch.id')
                        THEN json_extract(OLD.details,'$.cribrumDispatch.id') END);
            END");
        $this->addSql("CREATE TRIGGER mcp_clear_deleted_stage_lease AFTER DELETE ON disclosure_stage_run
            BEGIN DELETE FROM mcp_job_lease WHERE job_id IN (json_extract(OLD.details,'$.contactDispatch.id'),
                json_extract(OLD.details,'$.cribrumDispatch.id')); END");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne("SELECT 1 FROM contact_research_job WHERE state='queued' AND web_revision LIKE 'mcp:%'
            UNION ALL SELECT 1 FROM disclosure_stage_run WHERE state IN ('running','waiting','blocked')
            AND (json_type(details,'$.contactDispatch.mcp') IS NOT NULL OR json_type(details,'$.cribrumDispatch.mcp') IS NOT NULL) LIMIT 1"),
            'Finish or cancel queued stage MCP jobs before rollback.');
        foreach (['finished_job', 'deleted_job', 'finished_research', 'deleted_research', 'finished_stage', 'deleted_stage'] as $name) {
            $this->addSql('DROP TRIGGER mcp_clear_'.$name.'_lease');
        }
        $this->addSql('ALTER TABLE mcp_job_lease RENAME TO mcp_stage_lease_previous');
        $this->addSql('CREATE TABLE mcp_job_lease (
            job_id TEXT PRIMARY KEY NOT NULL REFERENCES ai_text_job(id) ON DELETE CASCADE,
            client TEXT NOT NULL, token_sha256 TEXT NOT NULL, expires_at INTEGER NOT NULL, handoff_sha256 TEXT NOT NULL
        )');
        $this->addSql("INSERT INTO mcp_job_lease SELECT job_id,client,token_sha256,expires_at,handoff_sha256
            FROM mcp_stage_lease_previous WHERE kind='report'");
        $this->addSql('DROP TABLE mcp_stage_lease_previous');
        $this->reportTriggers();
    }

    private function reportTriggers(): void
    {
        $this->addSql("CREATE TRIGGER mcp_clear_finished_job_lease AFTER UPDATE OF state ON ai_text_job
            WHEN NEW.state<>'queued' BEGIN DELETE FROM mcp_job_lease WHERE job_id=NEW.id; END");
        $this->addSql('CREATE TRIGGER mcp_clear_deleted_job_lease AFTER DELETE ON ai_text_job
            BEGIN DELETE FROM mcp_job_lease WHERE job_id=OLD.id; END');
    }
}
