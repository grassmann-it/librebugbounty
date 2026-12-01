<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000100 extends AbstractMigration
{
    public function getDescription(): string { return 'Lease approved report CLI jobs to local MCP clients.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE mcp_job_lease (
            job_id TEXT PRIMARY KEY NOT NULL REFERENCES ai_text_job(id) ON DELETE CASCADE,
            client TEXT NOT NULL, token_sha256 TEXT NOT NULL, expires_at INTEGER NOT NULL,
            handoff_sha256 TEXT NOT NULL
        )');
        $this->addSql("CREATE TRIGGER mcp_clear_finished_job_lease AFTER UPDATE OF state ON ai_text_job
            WHEN NEW.state<>'queued' BEGIN DELETE FROM mcp_job_lease WHERE job_id=NEW.id; END");
        $this->addSql('CREATE TRIGGER mcp_clear_deleted_job_lease AFTER DELETE ON ai_text_job
            BEGIN DELETE FROM mcp_job_lease WHERE job_id=OLD.id; END');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne("SELECT 1 FROM ai_text_job
            WHERE state='queued' AND json_extract(config,'$.handoffApproved') IS TRUE LIMIT 1"),
            'Finish or cancel queued CLI jobs before rollback.');
        $this->addSql('DROP TRIGGER mcp_clear_finished_job_lease');
        $this->addSql('DROP TRIGGER mcp_clear_deleted_job_lease');
        $this->addSql('DROP TABLE mcp_job_lease');
    }
}
