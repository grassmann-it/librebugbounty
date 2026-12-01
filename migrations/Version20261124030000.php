<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124030000 extends AbstractMigration
{
    public function getDescription(): string { return 'Local report rounds, revision dependencies and separate per-attempt budget receipts.'; }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE ai_text_round (
            id TEXT PRIMARY KEY NOT NULL, finding_id TEXT NOT NULL REFERENCES finding(id) ON DELETE CASCADE,
            basis TEXT NOT NULL, basis_hash TEXT NOT NULL, state TEXT NOT NULL, accepted_id TEXT, created_at INTEGER NOT NULL)");
        $this->addSql('CREATE INDEX ai_round_finding ON ai_text_round(finding_id, created_at)');
        $this->addSql("CREATE TABLE ai_text_job (
            id TEXT PRIMARY KEY NOT NULL, round_id TEXT NOT NULL REFERENCES ai_text_round(id) ON DELETE CASCADE,
            kind TEXT NOT NULL, parent_id TEXT, review_id TEXT, identity TEXT NOT NULL, config TEXT NOT NULL,
            estimate INTEGER, state TEXT NOT NULL, result TEXT, after_time INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL, UNIQUE(round_id, identity))");
        $this->addSql('CREATE INDEX ai_job_queue ON ai_text_job(state, after_time, created_at)');
        // Accounting survives deletion of private case and text data. Contains no prompt or generated prose.
        $this->addSql("CREATE TABLE ai_text_attempt (
            id TEXT PRIMARY KEY NOT NULL, job_id TEXT NOT NULL, attempt_no INTEGER NOT NULL, pool TEXT NOT NULL,
            state TEXT NOT NULL, started INTEGER NOT NULL, expires INTEGER NOT NULL, finished INTEGER,
            reserved INTEGER NOT NULL, calculated INTEGER, provider_cost INTEGER, reconciled INTEGER,
            quota_used INTEGER, comparison_cost INTEGER, usage_json TEXT, simulated INTEGER NOT NULL,
            retry_after INTEGER NOT NULL DEFAULT 0, UNIQUE(job_id, attempt_no))");
        $this->addSql('CREATE INDEX ai_attempt_pool ON ai_text_attempt(pool, state, retry_after)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((int)$this->connection->fetchOne('SELECT COUNT(*) FROM ai_text_round') > 0
            || (int)$this->connection->fetchOne('SELECT COUNT(*) FROM ai_text_attempt') > 0, 'Retain report rounds and cost receipts before rollback.');
        foreach (['ai_text_attempt', 'ai_text_job', 'ai_text_round'] as $table) $this->addSql('DROP TABLE '.$table);
    }
}
