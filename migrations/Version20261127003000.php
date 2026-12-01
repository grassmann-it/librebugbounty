<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127003000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep metadata-only historic Gmail receipts for disclosure tracking.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE gmail_sync_receipt (id VARCHAR(64) NOT NULL PRIMARY KEY, account VARCHAR(254) NOT NULL,
            finding_id VARCHAR(36) DEFAULT NULL, hostname VARCHAR(253) DEFAULT NULL, operator_ref VARCHAR(36) DEFAULT NULL, draft_id VARCHAR(128) DEFAULT NULL,
            message_id VARCHAR(128) DEFAULT NULL, marker VARCHAR(255) DEFAULT NULL, recipient_domain VARCHAR(253) DEFAULT NULL,
            sent_at INTEGER DEFAULT NULL, status VARCHAR(16) NOT NULL)');
        $this->addSql('CREATE INDEX idx_gmail_sync_receipt_scope ON gmail_sync_receipt (hostname, status)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((int)$this->connection->fetchOne('SELECT COUNT(*) FROM gmail_sync_receipt') > 0, 'Archive Gmail receipt evidence before rolling back.');
        $this->addSql('DROP TABLE gmail_sync_receipt');
    }
}
