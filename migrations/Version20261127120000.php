<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127120000 extends AbstractMigration
{
    public function getDescription(): string { return 'Index stage lease renewal and local contact protection lookups.'; }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE INDEX stage_claim_due ON pipeline_claim(item_id, lease_until)
            WHERE holder='disclosure-stages' AND released_at IS NULL");
        $this->addSql("CREATE INDEX finding_contact_markers ON finding(domain_id)
            WHERE (contacted_at IS NOT NULL OR reported_at IS NOT NULL
            OR notified_owner_at IS NOT NULL OR status IN ('contacted','reported')
            OR instr(lower(COALESCE(private_notes,'')), '[report-gen email_generated ')>0) = 1");
        $this->addSql('CREATE INDEX disclosure_activity_kind_case ON disclosure_activity(activity, finding_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX disclosure_activity_kind_case');
        $this->addSql('DROP INDEX finding_contact_markers');
        $this->addSql('DROP INDEX stage_claim_due');
    }
}
