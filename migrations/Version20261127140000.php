<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127140000 extends AbstractMigration
{
    public function getDescription(): string { return 'Version operator-managed system prompt additions by model and role.'; }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE ai_model_prompt_revision (
            scope TEXT NOT NULL, role TEXT NOT NULL CHECK (role IN ('writer', 'reviewer')),
            revision INTEGER NOT NULL, prompt TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (scope, role, revision)
        ) WITHOUT ROWID");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM ai_model_prompt_revision LIMIT 1'),
            'Keep the history of saved model prompts.');
        $this->addSql('DROP TABLE ai_model_prompt_revision');
    }
}
