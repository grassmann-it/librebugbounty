<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127110000 extends AbstractMigration
{
    public function getDescription(): string { return 'Freeze supplemental editorial context for new report rounds.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ai_text_round ADD COLUMN editorial_context TEXT');
        $this->addSql("CREATE TRIGGER ai_round_frozen_editorial_context BEFORE UPDATE OF editorial_context ON ai_text_round
            BEGIN SELECT RAISE(ABORT, 'Frozen editorial context'); END");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM ai_text_round WHERE editorial_context IS NOT NULL LIMIT 1'),
            'Keep the frozen editorial context of existing rounds.');
        $this->addSql('DROP TRIGGER ai_round_frozen_editorial_context');
        $this->addSql('ALTER TABLE ai_text_round DROP COLUMN editorial_context');
    }
}
