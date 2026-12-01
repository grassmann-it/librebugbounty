<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Give each browser its own writing profiles, defaults and single-use local profile imports.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE email_writing_profile ADD COLUMN owner_key TEXT NOT NULL DEFAULT 'installation'");
        $this->addSql('CREATE INDEX email_writing_profile_owner ON email_writing_profile(owner_key, archived)');
        $this->addSql('CREATE TABLE email_writing_workspace (owner_key TEXT PRIMARY KEY NOT NULL, default_profile_id TEXT NOT NULL, default_revision INTEGER NOT NULL)');
        $this->addSql("INSERT INTO email_writing_workspace SELECT 'installation', default_profile_id, default_revision FROM email_writing_profile_settings WHERE id=1");
        $this->addSql('CREATE TABLE email_writing_import (source_hash TEXT PRIMARY KEY NOT NULL, profile_id TEXT UNIQUE NOT NULL, claim_hash TEXT UNIQUE)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'Private writing profile ownership and import receipts must be retained.');
    }
}
