<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130010100 extends AbstractMigration
{
    public function getDescription(): string { return 'Track MCP cost reservations and keep proposed model prompts inactive.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE mcp_budget (
            budget_id TEXT PRIMARY KEY, parent_id TEXT, receipt TEXT NOT NULL,
            client TEXT NOT NULL, session TEXT NOT NULL, ceiling INTEGER NOT NULL CHECK (ceiling >= 0))');
        $this->addSql('CREATE INDEX mcp_budget_parent ON mcp_budget(parent_id)');
        $this->addSql("CREATE UNIQUE INDEX mcp_budget_receipt ON mcp_budget(receipt, COALESCE(parent_id, ''))");
        $this->addSql('ALTER TABLE disclosure_spend ADD COLUMN mcp_booked_at INTEGER DEFAULT NULL');
        $this->addSql('ALTER TABLE disclosure_spend ADD COLUMN prompt_probe BOOLEAN NOT NULL DEFAULT 0');
        $this->addSql('CREATE TABLE mcp_prompt_proposal (
            id TEXT PRIMARY KEY, client TEXT NOT NULL, route TEXT NOT NULL, scope TEXT NOT NULL,
            role TEXT NOT NULL, base_revision INTEGER NOT NULL, base_sha256 TEXT NOT NULL,
            prompt TEXT NOT NULL, activated_revision INTEGER)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM mcp_budget LIMIT 1')
            || (bool) $this->connection->fetchOne('SELECT 1 FROM mcp_prompt_proposal LIMIT 1')
            || (bool) $this->connection->fetchOne(
                'SELECT 1 FROM disclosure_spend WHERE mcp_booked_at IS NOT NULL OR prompt_probe <> 0 LIMIT 1'),
            'Keep existing MCP cost and prompt history.');
        $this->addSql('DROP TABLE mcp_prompt_proposal');
        $this->addSql('ALTER TABLE disclosure_spend DROP COLUMN prompt_probe');
        $this->addSql('ALTER TABLE disclosure_spend DROP COLUMN mcp_booked_at');
        $this->addSql('DROP TABLE mcp_budget');
    }
}
