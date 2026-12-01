<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124100000 extends AbstractMigration
{
    public function getDescription(): string { return 'Per-domain receipts and case-bound consent for hosted operator and contact research.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE ai_web_domain_lookup (id TEXT PRIMARY KEY NOT NULL, domain TEXT NOT NULL, state TEXT NOT NULL, result TEXT NOT NULL, reserved_credits INTEGER NOT NULL, fetched_at TEXT NOT NULL)');
        $this->addSql('CREATE INDEX ai_web_domain_lookup_domain ON ai_web_domain_lookup(domain)');
        if (!$this->connection->fetchOne("SELECT 1 FROM pragma_table_info('contact_research_job') WHERE name='web_revision'")) {
            $this->addSql('ALTER TABLE contact_research_job ADD COLUMN web_revision TEXT DEFAULT NULL');
        }
        $this->addSql('ALTER TABLE contact_work_item ADD COLUMN web_job_id TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE contact_work_item ADD COLUMN web_security_job_id TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE contact_work_item ADD COLUMN web_revision TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne("SELECT 1 FROM ai_web_domain_lookup
            UNION ALL SELECT 1 FROM contact_research_job WHERE provider='ai_web'
            UNION ALL SELECT 1 FROM contact_work_item WHERE web_revision IS NOT NULL LIMIT 1"),
            'Retain web search receipts and per-case consent.');
        $this->addSql('ALTER TABLE contact_research_job DROP COLUMN web_revision');
        foreach (['web_revision','web_job_id','web_security_job_id'] as $column) {
            $this->addSql('ALTER TABLE contact_work_item DROP COLUMN '.$column);
        }
        $this->addSql('DROP TABLE ai_web_domain_lookup');
    }
}
