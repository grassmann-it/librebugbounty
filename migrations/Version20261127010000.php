<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Account for automated contact choices in the disclosure text budget.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE disclosure_spend ADD COLUMN contact_choice BOOLEAN NOT NULL DEFAULT 0');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE disclosure_spend DROP COLUMN contact_choice');
    }
}
