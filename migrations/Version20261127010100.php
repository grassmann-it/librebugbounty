<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127010100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record optional observation text spans for manual Cribrum claims and their revisions.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE finding_claim ADD COLUMN evidence_span CLOB DEFAULT NULL');
        $this->addSql('ALTER TABLE finding_claim_revision ADD COLUMN evidence_span CLOB DEFAULT NULL');
        $binding = "EXISTS (SELECT 1 FROM finding_claim c WHERE c.finding_id=OLD.finding_id AND c.observation_id=OLD.id
            AND c.claim='sqli_suspected' AND c.report_selected=1)";
        $invalidate = "UPDATE finding_report_context SET basis_revision=basis_revision+1, invalidation_reason='observation_changed' WHERE finding_id=OLD.finding_id";
        $this->addSql("CREATE TRIGGER report_basis_manual_observation_update AFTER UPDATE ON http_observation
            WHEN (OLD.artifact_sha256 IS NOT NEW.artifact_sha256 OR OLD.poc_revision IS NOT NEW.poc_revision OR OLD.metadata IS NOT NEW.metadata)
            AND $binding BEGIN $invalidate; END");
        $this->addSql("CREATE TRIGGER report_basis_manual_observation_delete AFTER DELETE ON http_observation
            WHEN $binding BEGIN $invalidate; END");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((int) $this->connection->fetchOne('SELECT COUNT(*) FROM finding_claim_revision WHERE evidence_span IS NOT NULL') > 0, 'Archive manual claim evidence before rolling back.');
        $this->addSql('DROP TRIGGER report_basis_manual_observation_delete');
        $this->addSql('DROP TRIGGER report_basis_manual_observation_update');
        $this->addSql('ALTER TABLE finding_claim_revision DROP COLUMN evidence_span');
        $this->addSql('ALTER TABLE finding_claim DROP COLUMN evidence_span');
    }
}
