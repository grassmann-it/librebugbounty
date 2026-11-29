<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126173900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store short-lived idempotency receipts for intake requests.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE intake_request_receipt (id VARCHAR(36) NOT NULL PRIMARY KEY, finding_id VARCHAR(36) NOT NULL, stored BOOLEAN NOT NULL, recorded_at INTEGER NOT NULL, browser_id VARCHAR(64) DEFAULT NULL, session_id VARCHAR(36) DEFAULT NULL, generation INTEGER DEFAULT NULL)');
        $this->addSql('CREATE INDEX idx_intake_receipt_recorded ON intake_request_receipt (recorded_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE intake_request_receipt');
    }
}
