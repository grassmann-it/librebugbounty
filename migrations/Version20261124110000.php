<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Preserve consumed writing profile claim hashes and prevent claim file reuse.';
    }

    public function up(Schema $schema): void
    {
        if (!$this->connection->fetchOne("SELECT 1 FROM pragma_table_info('email_writing_import') WHERE name='claimed'")) {
            $this->addSql('ALTER TABLE email_writing_import ADD COLUMN claimed INTEGER NOT NULL DEFAULT 0');
        }
        // Earlier receipts erased the hash upon redemption. Preserve their terminal state.
        $this->addSql('UPDATE email_writing_import SET claimed=1 WHERE claim_hash IS NULL AND claimed=0');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'Consumed claims must remain single use.');
    }
}
