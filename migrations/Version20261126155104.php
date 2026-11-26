<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126155104 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind the automatic fix review deadline to the retest that opened it.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE finding ADD COLUMN fixed_review_observation_id VARCHAR(36) DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE finding SET fixed_review_observation_id = (
                SELECT r.id FROM retest_run r
                WHERE r.finding_id = finding.id AND r.mode = 'browser' AND r.result = 'inconclusive' AND r.finished_at IS NOT NULL
                  AND json_extract(CASE WHEN json_valid(r.raw_result) THEN r.raw_result ELSE '{}' END, '$.inconclusiveTransition.decision') = 'fixed'
                  AND replace(substr(json_extract(CASE WHEN json_valid(r.raw_result) THEN r.raw_result ELSE '{}' END, '$.inconclusiveTransition.reviewDueAt'), 1, 19), 'T', ' ') = finding.fixed_review_due_at
                ORDER BY r.finished_at DESC, r.rowid DESC LIMIT 1
            ) WHERE fixed_review_due_at IS NOT NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE finding DROP COLUMN fixed_review_observation_id');
    }
}
