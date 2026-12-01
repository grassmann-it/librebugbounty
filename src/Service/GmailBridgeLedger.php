<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class GmailBridgeLedger
{
    public function __construct(
        private readonly Connection $db,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%env(default::EMAIL_GMAIL_LEDGER)%')]
        private readonly ?string $ledgerPath = null,
    ) {}

    public function matchesSentDraft(array $attempt): bool
    {
        $database = $this->db->getParams()['path'] ?? '';
        $storage = str_ends_with($database, '/storage/database/app.sqlite') ? dirname($database, 2) : $this->projectDir.'/storage';
        $path = $this->ledgerPath ?: $storage.'/gmail-drafts/gmail-drafts.sqlite3';
        if (!is_file($path)) return false;

        try {
            // SQLite must fail on a missing or inaccessible file, even if it changes after is_file().
            $options = class_exists(\Pdo\Sqlite::class)
                ? [\Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY]
                : [\PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY];
            $ledger = new \PDO('sqlite:'.$path, options: $options + [\PDO::ATTR_TIMEOUT=>2]);
            $query = $ledger->prepare("SELECT 1 FROM gmail_attempt a
                WHERE a.account=? AND a.attempt_id=? AND a.case_key=? AND a.draft_id=? AND a.message_id=?
                    AND a.content_sha256=? AND a.safe_to_retry=0
                    AND a.state='verification_failed' AND a.error_code='draft_sent'
                    AND NOT EXISTS (SELECT 1 FROM gmail_replacement r
                        WHERE r.account=a.account AND r.attempt_id=a.attempt_id AND r.phase<>'done')");
            $query->execute([$attempt['account'], $attempt['attempt_id'], $attempt['case_key'], $attempt['draft_id'],
                $attempt['message_id'], $attempt['content_sha256']]);
            return (bool)$query->fetchColumn();
        } catch (\PDOException) {
            return false;
        }
    }
}
