<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record contacts imported from Gmail Sent, including copies and blind copies.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE manual_sent_contact (
            message_id TEXT NOT NULL PRIMARY KEY, recipient TEXT NOT NULL, recipient_domain TEXT NOT NULL,
            subject TEXT NOT NULL, sent_at INTEGER NOT NULL, additional_recipients TEXT NOT NULL DEFAULT '[]')");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM manual_sent_contact LIMIT 1'),
            'Archive manually sent contact history before rolling back.');
        $this->addSql('DROP TABLE manual_sent_contact');
    }
}
