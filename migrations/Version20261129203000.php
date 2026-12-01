<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129203000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember completed Gmail Sent import targets by account and import mode.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE gmail_sent_import_checkpoint (
            account TEXT NOT NULL, mode TEXT NOT NULL, scope TEXT NOT NULL, target TEXT NOT NULL, checked_at INTEGER NOT NULL,
            PRIMARY KEY (account, mode, scope, target))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE gmail_sent_import_checkpoint');
    }
}
