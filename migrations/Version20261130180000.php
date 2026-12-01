<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind new intake idempotency receipts to their request payload.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE intake_request_receipt ADD COLUMN request_hash VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE intake_request_receipt DROP COLUMN request_hash');
    }
}
