<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130010200 extends AbstractMigration
{
    public function getDescription(): string { return 'Persist cumulative MCP cost limits for queued work.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mcp_budget ADD COLUMN session_limit_microusd INTEGER NOT NULL DEFAULT 2000000');
        $this->addSql('ALTER TABLE mcp_budget ADD COLUMN client_daily_limit_microusd INTEGER NOT NULL DEFAULT 10000000');
        $this->addSql('CREATE INDEX mcp_budget_client ON mcp_budget(client)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM mcp_budget LIMIT 1'),
            'Keep existing MCP session and daily cost limits.');
        $this->addSql('DROP INDEX mcp_budget_client');
        $this->addSql('ALTER TABLE mcp_budget DROP COLUMN client_daily_limit_microusd');
        $this->addSql('ALTER TABLE mcp_budget DROP COLUMN session_limit_microusd');
    }
}
