<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Include HTTP error and disclosure classifications in the error-lead queue.';
    }

    public function up(Schema $schema): void
    {
        $this->replaceCandidateView("'sql_error_observed','error_response','internal_information_exposed','input_in_sql_error'");
    }

    public function down(Schema $schema): void
    {
        $this->replaceCandidateView("'sql_error_observed'");
    }

    private function replaceCandidateView(string $signals): void
    {
        $this->addSql('DROP VIEW error_lead_candidate');
        $this->addSql(<<<SQL
            CREATE VIEW error_lead_candidate AS
            SELECT o.id AS observation_id, o.artifact_sha256, o.finding_id, COALESCE(o.classified_at,o.created_at) AS classified_at
            FROM http_observation o JOIN finding f ON f.id=o.finding_id
            WHERE f.status NOT IN ('duplicate','discarded') AND COALESCE(f.manual_assessment,'') <> 'discarded'
              AND o.artifact_sha256 IS NOT NULL AND json_valid(o.classification)
              AND (EXISTS (SELECT 1 FROM json_each(o.classification,'$.suggestions') s
                    WHERE s.type='object' AND json_extract(s.value,'$.claim') IN ('error_disclosure','information_disclosure','stack_trace','sql_error_observed'))
                OR EXISTS (SELECT 1 FROM json_each(o.classification,'$.signals') s
                    WHERE s.type='object' AND json_extract(s.value,'$.code') IN ($signals)
                    AND COALESCE(json_extract(s.value,'$.mode'),'active')='active'))
            SQL);
    }
}
