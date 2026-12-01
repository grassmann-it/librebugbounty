<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126173400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track the delivery, follow-up and editorial feedback of locally created Gmail drafts.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE gmail_draft_follow_up (
            attempt_id VARCHAR(36) NOT NULL, finding_id VARCHAR(36) NOT NULL, status VARCHAR(16) NOT NULL,
            checked_at INTEGER DEFAULT NULL, due_at INTEGER DEFAULT NULL,
            sent_at INTEGER DEFAULT NULL, sent_on VARCHAR(10) DEFAULT NULL, sent_message_id VARCHAR(128) DEFAULT NULL, thread_id VARCHAR(128) DEFAULT NULL,
            sent_match VARCHAR(20) DEFAULT NULL, contact_evidence VARCHAR(24) DEFAULT NULL, content_verified BOOLEAN DEFAULT NULL,
            answered_at INTEGER DEFAULT NULL, reply_checked_at INTEGER DEFAULT NULL, resolved_at INTEGER DEFAULT NULL, reason VARCHAR(20) DEFAULT NULL,
            feedback CLOB DEFAULT NULL, writer_model VARCHAR(255) DEFAULT NULL, style_id VARCHAR(64) DEFAULT NULL,
            style_revision INTEGER DEFAULT NULL, style_hash VARCHAR(64) DEFAULT NULL,
            contact_revision VARCHAR(36) DEFAULT NULL, retest_requested_at INTEGER DEFAULT NULL,
            PRIMARY KEY (attempt_id), FOREIGN KEY (finding_id) REFERENCES finding (id) ON DELETE CASCADE
        )');
        $this->addSql('CREATE INDEX IDX_9D6FA84F4323B5E7 ON gmail_draft_follow_up (finding_id)');
        $this->addSql('CREATE INDEX idx_gmail_follow_up_due ON gmail_draft_follow_up (status, due_at)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'Restore a deliberate backup to preserve Gmail follow-up and editorial feedback.');
    }
}
