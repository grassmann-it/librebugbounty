<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Count provider dispatches per error review so retries of lost or invalid answers stay bounded.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE error_lead_run ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0');
        // Every state after a dispatch implies at least one provider request.
        $this->addSql("UPDATE error_lead_run SET attempts=1 WHERE state NOT IN ('queued','route_cribrum','cribrum_cost','route_budget','provider_budget','missing_context','missing_evidence','stale')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE error_lead_run DROP COLUMN attempts');
    }
}
