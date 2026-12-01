<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index email contact routes by normalized mailbox';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE INDEX IF NOT EXISTS idx_finding_contact_route_email_mailbox
            ON finding_contact_route (lower(destination)) WHERE channel='email'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_finding_contact_route_email_mailbox');
    }
}
