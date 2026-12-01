<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126173600 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Set review and language defaults for DACH, Benelux and the Nordics on new or unmodified workflow rules.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            WITH seeds(tld, number, language) AS (VALUES
                ('de',10,'de'), ('at',20,'de'), ('ch',30,'de'), ('',40,'en'),
                ('nl',50,'en'), ('be',60,'en'), ('lu',70,'en'), ('dk',80,'en'),
                ('se',90,'en'), ('no',100,'en'), ('fi',110,'en'), ('is',120,'en')
            ), defaults AS (
                SELECT printf('e45b0e97-a721-4f32-8dbb-%012d',number) AS id,
                    printf('e45b0e97-a721-4f32-8dbc-%012d',number) AS old_revision,
                    printf('e45b0e97-a721-4f32-8dbd-%012d',number) AS revision,
                    'stages.seed.' || CASE WHEN tld='' THEN 'other' ELSE tld END AS name,
                    CASE WHEN tld='' THEN 130 ELSE number END AS priority,
                    CASE WHEN tld='' THEN 1 ELSE 4 END AS target, tld, number, language
                FROM seeds
            )
            INSERT INTO contact_workflow_rule (
                id,revision,name,priority,enabled,tld,component,trigger,action,profile,language,catalog,live,estimate,label,target_stage,gmail_mode
            )
            SELECT id,revision,name,priority,1,tld,'','auto','security','',language,'',0,0,'',target,'batch'
            FROM defaults
            WHERE NOT EXISTS (SELECT 1 FROM contact_workflow_rule)
                OR ((SELECT COUNT(*) FROM contact_workflow_rule)=4 AND (
                    SELECT COUNT(*) FROM contact_workflow_rule r JOIN defaults s ON s.id=r.id
                    WHERE s.number<=40 AND r.revision=s.old_revision AND r.name=s.name
                        AND r.priority=s.number AND r.enabled=1 AND r.tld=s.tld AND r.target_stage=s.target
                        AND r.gmail_mode='batch' AND r.component='' AND r.trigger='auto' AND r.action='security'
                        AND r.profile='' AND r.language='' AND r.catalog='' AND r.live=0 AND r.estimate=0 AND r.label=''
                        AND r.hunter_credits IS NULL AND r.web_microusd IS NULL
                )=4)
            ON CONFLICT(id) DO UPDATE SET revision=excluded.revision, priority=excluded.priority, language=excluded.language
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore a backup to recover the original workflow rule configuration.');
    }
}
