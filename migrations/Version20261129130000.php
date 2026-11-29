<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Invalidate the short-lived review supply on committed evidence and review changes.';
    }

    private const TABLES = [
        'finding' => 'status, manual_assessment, assessed_at, fixed_review_due_at, poc_url, poc_revision, url, created_at',
        'evidence' => 'finding_id, kind, file_path, created_at, sha256',
        'retest_run' => null,
        'finding_assessment' => null,
        'finding_review_acknowledgement' => null,
        'finding_assessment_reset' => null,
        'finding_assessment_cancellation' => null,
        'finding_review_disposition' => 'state',
        'finding_follow_up' => 'pursuit',
        'finding_review_skip' => null,
        'finding_report_revision' => null,
        'finding_report_context' => 'finding_id',
        'report_source_contract' => 'id',
    ];

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE review_supply_revision (revision TEXT NOT NULL)');
        $this->addSql('INSERT INTO review_supply_revision VALUES (lower(hex(randomblob(16))))');
        foreach (self::TABLES as $table => $columns) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
                $on = $event === 'UPDATE' && $columns !== null ? 'UPDATE OF '.$columns : $event;
                $when = '';
                if ($table === 'evidence') {
                    $when = match ($event) {
                        'INSERT' => " WHEN new.kind = 'screenshot'",
                        'DELETE' => " WHEN old.kind = 'screenshot'",
                        default => " WHEN old.kind = 'screenshot' OR new.kind = 'screenshot'",
                    };
                }
                $this->addSql('CREATE TRIGGER '.$this->trigger($table, $event)." AFTER $on ON $table$when BEGIN UPDATE review_supply_revision SET revision = lower(hex(randomblob(16))); END");
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
                $this->addSql('DROP TRIGGER '.$this->trigger($table, $event));
            }
        }
        $this->addSql('DROP TABLE review_supply_revision');
    }

    private function trigger(string $table, string $event): string
    {
        return 'review_supply_'.$table.'_'.strtolower($event);
    }
}
