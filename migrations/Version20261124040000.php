<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124040000 extends AbstractMigration
{
    public function getDescription(): string { return 'Freeze report revisions, retain exact request receipts and link accepted reviews.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ai_text_round ADD COLUMN accepted_review TEXT');
        // Older attempts have no authenticated request hash or provider model to backfill.
        $this->addSql('ALTER TABLE ai_text_attempt ADD COLUMN request_hash TEXT');
        $this->addSql('ALTER TABLE ai_text_attempt ADD COLUMN tariff TEXT');
        $this->addSql('ALTER TABLE ai_text_attempt ADD COLUMN provider_model TEXT');
        $this->addSql("CREATE TRIGGER ai_round_frozen_basis BEFORE UPDATE OF finding_id,basis,basis_hash ON ai_text_round
            BEGIN SELECT RAISE(ABORT, 'Frozen report basis'); END");
        $this->addSql("CREATE TRIGGER ai_job_frozen_request BEFORE UPDATE OF round_id,kind,parent_id,review_id,identity,config,estimate ON ai_text_job
            BEGIN SELECT RAISE(ABORT, 'Frozen role request'); END");
        $this->addSql("CREATE TRIGGER ai_job_frozen_result BEFORE UPDATE OF result ON ai_text_job WHEN OLD.result IS NOT NULL
            BEGIN SELECT RAISE(ABORT, 'Frozen text revision'); END");
        // Some legacy installations leave SQLite foreign-key enforcement off.
        $this->addSql('CREATE TRIGGER ai_remove_case_text AFTER DELETE ON finding BEGIN
            DELETE FROM ai_text_job WHERE round_id IN (SELECT id FROM ai_text_round WHERE finding_id=OLD.id);
            DELETE FROM ai_text_round WHERE finding_id=OLD.id; END');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((int)$this->connection->fetchOne('SELECT COUNT(*) FROM ai_text_round') > 0
            || (int)$this->connection->fetchOne('SELECT COUNT(*) FROM ai_text_attempt') > 0, 'Retain report rounds and cost receipts before rollback.');
        foreach (['ai_remove_case_text','ai_job_frozen_result','ai_job_frozen_request','ai_round_frozen_basis'] as $trigger) $this->addSql('DROP TRIGGER '.$trigger);
        $this->addSql('ALTER TABLE ai_text_round DROP COLUMN accepted_review');
        foreach (['provider_model','tariff','request_hash'] as $column) $this->addSql('ALTER TABLE ai_text_attempt DROP COLUMN '.$column);
    }
}
