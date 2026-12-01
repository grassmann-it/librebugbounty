<?php

declare(strict_types=1);

namespace App\Mcp;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class McpAudit
{
    private readonly \PDO $db;

    public function __construct(private readonly McpAccess $access, public readonly string $session)
    {
        $path = $access->directory.'/audit.sqlite';
        $previous = umask(0077);
        try {
            if (file_exists($path) || is_link($path)) {
                McpAccess::privateMode($path);
                $auditFile = stat($path);
                $databaseFile = stat($access->database);
                if ($auditFile === false || $databaseFile === false
                    || ($auditFile['dev'] === $databaseFile['dev'] && $auditFile['ino'] === $databaseFile['ino'])) {
                    throw new McpFault('audit_unavailable');
                }
            }
            $this->db = new \PDO('sqlite:'.$path);
            $this->db->exec('PRAGMA busy_timeout=3000');
            $this->db->exec('PRAGMA secure_delete=ON');
            $this->db->exec('CREATE TABLE IF NOT EXISTS event (
                seq INTEGER PRIMARY KEY, at INTEGER NOT NULL, client TEXT NOT NULL, profile TEXT NOT NULL,
                tool TEXT NOT NULL, input_hash TEXT NOT NULL, result TEXT NOT NULL, receipt TEXT NOT NULL, session TEXT)');
            $this->db->exec('BEGIN IMMEDIATE');
            try {
                if (!$this->db->query("SELECT 1 FROM pragma_table_info('event') WHERE name='session'")->fetchColumn()) {
                    $this->db->exec('ALTER TABLE event ADD COLUMN session TEXT');
                }
            } finally {
                $this->db->exec('COMMIT');
            }
        } finally {
            umask($previous);
        }
    }

    public function record(string $tool, string $hash, string $result, string $receipt): void
    {
        $this->db->prepare('INSERT INTO event (at,client,profile,tool,input_hash,result,receipt,session) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([time(), $this->access->client, $this->access->profile, $tool, $hash, $result, $receipt, $this->session]);
    }
}
