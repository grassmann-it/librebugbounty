<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130010300 extends AbstractMigration
{
    public function getDescription(): string { return 'Bind queued MCP work to its original client and action grant.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mcp_budget ADD COLUMN authorization TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM mcp_budget WHERE authorization IS NOT NULL LIMIT 1'),
            'Keep existing MCP dispatch authorizations.');
        $this->addSql('ALTER TABLE mcp_budget DROP COLUMN authorization');
    }
}
