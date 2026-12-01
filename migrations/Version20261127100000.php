<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Release internally deleted Gmail drafts from the disclosure guard and keep new attempts bound to their stage run.';
    }

    public function up(Schema $schema): void
    {
        $this->rebuildGuard(true);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne("SELECT 1 FROM gmail_draft_attempt WHERE state='deleted_internal' LIMIT 1"),
            'Retain internal Gmail deletion history before rollback.');
        $this->rebuildGuard(false);
    }

    private function rebuildGuard(bool $internalDeletion): void
    {
        $live = $internalDeletion ? " AND state<>'deleted_internal'" : '';
        $binding = $internalDeletion ? "LEFT JOIN disclosure_stage_run r ON r.id=c.item_id
                JOIN attempts g ON g.attempt_id=COALESCE(json_extract(r.details,'$.gmailAttemptId'),c.item_id)"
            : 'JOIN attempts g ON g.attempt_id=c.item_id';
        $this->addSql('DROP VIEW lbb_disclosure_guard_v1');
        $this->addSql("CREATE VIEW lbb_disclosure_guard_v1 AS
            WITH attempts AS (SELECT * FROM gmail_draft_attempt WHERE (safe_to_retry=0 OR draft_id IS NOT NULL)$live)
            SELECT 'lbb' AS system, resource_key, 'active' AS state, item_id AS item_ref, generation, fence,
                NULL AS attempt_ref, NULL AS evidence_ref FROM pipeline_claim WHERE released_at IS NULL
            UNION ALL
            SELECT 'lbb','finding:' || finding_id,state,NULL,NULL,NULL,attempt_id,attempt_id FROM attempts
            UNION ALL
            SELECT 'lbb','host:' || lower(rtrim(d.hostname,'.')),g.state,NULL,NULL,NULL,g.attempt_id,g.attempt_id
                FROM attempts g JOIN finding f ON f.id=g.finding_id JOIN domain d ON d.id=f.domain_id
            UNION ALL
            SELECT 'lbb',c.resource_key,g.state,c.item_id,c.generation,c.fence,g.attempt_id,g.attempt_id
                FROM pipeline_claim c $binding WHERE c.released_at IS NOT NULL");
    }
}
