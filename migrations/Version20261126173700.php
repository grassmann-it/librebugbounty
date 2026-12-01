<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126173700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track shared disclosure queue budgets and AI provider spending.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE disclosure_budget (id VARCHAR(36) NOT NULL PRIMARY KEY, limit_microusd INTEGER NOT NULL)');
        $this->addSql('CREATE TABLE disclosure_spend (id VARCHAR(36) NOT NULL PRIMARY KEY, budget_id VARCHAR(36) DEFAULT NULL, provider VARCHAR(32) NOT NULL, reserved INTEGER NOT NULL, charged INTEGER DEFAULT NULL)');
        $this->addSql('CREATE INDEX disclosure_spend_budget ON disclosure_spend (budget_id)');
        $this->addSql('CREATE INDEX disclosure_spend_provider ON disclosure_spend (provider)');
        $this->addSql("INSERT INTO disclosure_budget (id,limit_microusd)
            SELECT id, COALESCE((SELECT MIN(1000000000,MAX(0,CAST(value AS INTEGER))) FROM setting WHERE id='stages.budget'),25000000)
            FROM disclosure_stage_run");
        $this->addSql("UPDATE disclosure_stage_run SET details=json_set(details,'$.budgetId',id)");
        $this->addSql("WITH stage_jobs AS (
            SELECT id,json_extract(details,'$.writer') AS job FROM disclosure_stage_run
            UNION ALL SELECT id,json_extract(details,'$.review') FROM disclosure_stage_run
        ), report_spend AS (
            SELECT a.id, (SELECT id FROM stage_jobs WHERE job=j.id LIMIT 1) AS budget_id,
                CASE WHEN json_extract(j.config,'$.profile.connection.endpoint') LIKE 'https://api.openai.com/%' THEN 'openai'
                    WHEN json_extract(j.config,'$.profile.connection.endpoint') LIKE 'https://api.anthropic.com/%' THEN 'anthropic'
                    WHEN json_extract(j.config,'$.profile.connection.endpoint') LIKE 'https://api.commandcode.ai/%' THEN 'commandcode'
                    ELSE 'other' END AS provider,
                a.reserved, COALESCE(a.reconciled,a.provider_cost,a.calculated) AS charged
            FROM ai_text_attempt a JOIN ai_text_job j ON j.id=a.job_id WHERE a.simulated=0
        )
        INSERT INTO disclosure_spend (id,budget_id,provider,reserved,charged)
            SELECT id,budget_id,provider,reserved,charged FROM report_spend
            WHERE budget_id IS NOT NULL OR provider IN ('openai','anthropic')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE disclosure_stage_run SET details=json_remove(details,'$.budgetId')");
        $this->addSql('DROP TABLE disclosure_spend');
        $this->addSql('DROP TABLE disclosure_budget');
    }
}
