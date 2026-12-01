<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125120808 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Share writing profiles across the installation and retain legacy choices and job references.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX email_writing_profile_owner');
        $this->addSql('ALTER TABLE email_writing_profile RENAME COLUMN owner_key TO reference_owner_key');
        $this->addSql('ALTER TABLE email_writing_profile_settings ADD COLUMN legacy_default_pending INTEGER NOT NULL DEFAULT 0');
        $this->addSql("UPDATE email_writing_profile_settings
            SET (default_profile_id, default_revision) = (SELECT default_profile_id, default_revision FROM email_writing_workspace WHERE owner_key='installation'),
                legacy_default_pending = EXISTS(SELECT 1 FROM email_writing_workspace WHERE owner_key<>'installation')
            WHERE id=1");
        $this->addSql('UPDATE email_writing_import SET claimed=1 WHERE claimed=0');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Installation-wide writing profile choices and import receipts must be retained. Restore a backup from before the upgrade.');
    }
}
