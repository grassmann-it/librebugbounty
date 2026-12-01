<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record approved disclosure budget maintenance operations.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE disclosure_budget_audit (
            id INTEGER PRIMARY KEY AUTOINCREMENT, operation TEXT NOT NULL, revision TEXT NOT NULL,
            created_at INTEGER NOT NULL, plan TEXT NOT NULL
        )');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM disclosure_budget_audit LIMIT 1'),
            'Preserve the disclosure budget audit.');
        $this->addSql('DROP TABLE disclosure_budget_audit');
    }
}
