<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126173500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track reservations and charges for the Command Code provider budget.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE commandcode_spend (id VARCHAR(36) NOT NULL PRIMARY KEY, reserved INTEGER NOT NULL, charged INTEGER DEFAULT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE commandcode_spend');
    }
}
