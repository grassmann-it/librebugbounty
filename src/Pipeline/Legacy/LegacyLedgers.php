<?php

declare(strict_types=1);

namespace App\Pipeline\Legacy;

use PDO;

final class LegacyLedgers
{
    public const CLAIMS = '.local/work-claims.sqlite3';

    public function mergedBasis(string $root, string $relative): array
    {
        $path = LegacySource::path($root, $relative);
        $bytes = $path !== null && is_file($path) ? @file_get_contents($path) : false;
        if ($bytes === false) {
            throw new \RuntimeException('source_unavailable');
        }
        $snapshot = LegacySource::object($bytes);
        if (!is_array($snapshot['coordinates'] ?? null) || !array_is_list($snapshot['coordinates'])
            || !is_array($snapshot['stats'] ?? null)) {
            throw new \RuntimeException('invalid_merged_basis');
        }
        $entries = [LegacySource::entry('merged_basis_metadata', $relative, null,
            details: array_filter($snapshot['stats'], 'is_int'), digest: hash('sha256', $bytes))];
        foreach ($snapshot['coordinates'] as $index => $row) {
            $id = LegacySource::id($row['source_id'] ?? null);
            $state = LegacySource::id($row['source_status'] ?? null);
            $protection = match (true) {
                ($row['source_marker_present'] ?? null) === true => 'legacy_marker',
                in_array($state, ['contacted', 'reported', 'sent'], true) => 'legacy_contact_history',
                default => null,
            };
            $entries[] = LegacySource::entry('merged_coordinate', $relative.'#coordinate:'.($id ?? $index), $row,
                [LegacySource::scope($id, $row['host'] ?? null)], $protection,
                ['state' => $state, 'source_date' => $row['source_date_utc'] ?? null]);
        }

        return $entries;
    }

    public function claims(string $root): array
    {
        return $this->read($root, self::CLAIMS, static function (PDO $db): array {
            $rows = $db->query('SELECT t.key, t.owner, t.state, t.updated_at, r.host
                FROM task t LEFT JOIN resource r ON r.task_key=t.key
                UNION ALL SELECT r.task_key, NULL, NULL, NULL, r.host FROM resource r
                LEFT JOIN task t ON t.key=r.task_key WHERE t.key IS NULL ORDER BY 1, 5')->fetchAll();
            $tasks = [];
            foreach ($rows as $row) {
                $tasks[$row['key']][] = $row;
            }
            $entries = [];
            foreach ($tasks as $key => $claim) {
                $first = $claim[0];
                $state = $first['state'];
                $scopes = array_map(static fn (array $row): array => LegacySource::scope(host: $row['host']), $claim);
                $entries[] = LegacySource::entry('claim', self::CLAIMS.'#'.(string) $key, $claim, $scopes, match ($state) {
                    'active' => 'foreign_claim',
                    'done' => 'legacy_claim_done',
                    'queued' => null,
                    default => 'legacy_claim_unknown',
                }, ['state' => $state, 'claim_key' => LegacySource::id((string) $key), 'at' => $first['updated_at']],
                    in_array($state, ['active', 'done', 'queued'], true) ? null : 'unknown_claim_state');
            }

            return $entries;
        });
    }

    public function ledger(string $root, string $relative): array
    {
        return $this->read($root, $relative, static function (PDO $db) use ($relative): array {
            $entries = [];
            foreach ($db->query('SELECT finding_id, host, group_key, status, source_date, claim_key, case_id, version,
                draft_id, updated_at, data FROM finding ORDER BY finding_id') as $row) {
                $data = json_decode($row['data'], true);
                $state = $row['status'];
                $draft = LegacySource::id($row['draft_id']);
                $protection = match (true) {
                    $draft !== null, !empty($data['draft_ids']), $state === 'drafted' => 'legacy_draft',
                    in_array($state, ['contacted', 'reported', 'sent'], true) => 'legacy_contact_history',
                    in_array($state, ['blocked', 'protected_existing', 'previous_batch_protected',
                        'in_progress', 'review', 'writer', 'reserved_existing'], true) => 'legacy_work_unknown',
                    default => null,
                };
                $entries[] = LegacySource::entry('ledger_finding', $relative.'#'.$row['finding_id'], $row,
                    [LegacySource::scope($row['finding_id'], $row['host'])], $protection,
                    ['state' => $state, 'source_date' => $row['source_date'], 'draft_ref' => $draft,
                        'case_id' => LegacySource::id($row['case_id']), 'at' => $row['updated_at']],
                    is_array($data) ? null : 'invalid_ledger_data');
            }
            foreach ($db->query('SELECT key, value FROM metadata ORDER BY key') as $row) {
                $details = in_array($row['key'], ['cutoff_inclusive', 'end_date_inclusive', 'all_source_rows_in_range',
                    'open_source_rows', 'baseline_drafts'], true) ? ['value' => json_decode($row['value'], true)] : [];
                $entries[] = LegacySource::entry('ledger_metadata', $relative.'#metadata:'.$row['key'], $row, details: $details);
            }
            foreach ($db->query('SELECT id, at, group_key, kind, owner, data FROM event ORDER BY id') as $row) {
                $entries[] = LegacySource::entry('ledger_event', $relative.'#event:'.$row['id'], $row,
                    details: ['at' => $row['at'], 'event' => LegacySource::id($row['kind'])]);
            }

            return $entries;
        });
    }

    public function writerQueue(string $root, array $caseScopes): array
    {
        $relative = '.local/writer-queue.sqlite3';

        return $this->read($root, $relative, static function (PDO $db) use ($relative, $caseScopes): array {
            $entries = [];
            foreach ($db->query('SELECT case_id, account, operator_key, handoff_sha256, state, updated_at
                FROM writer_queue ORDER BY case_id') as $row) {
                $entries[] = LegacySource::entry('writer_queue', $relative.'#'.$row['case_id'], $row,
                    $caseScopes[$row['case_id']] ?? [LegacySource::scope()],
                    match ($row['state']) {
                        'writer_done', 'writer_started', 'blocked' => 'legacy_writer_unknown',
                        'ready' => null,
                        default => 'legacy_writer_unknown',
                    },
                    ['state' => $row['state'], 'at' => $row['updated_at'], 'handoff_hash' => LegacySource::digest($row['handoff_sha256'])]);
            }

            return $entries;
        });
    }

    public function caseIndex(string $root): array
    {
        $relative = '.local/case-index.sqlite3';

        return $this->read($root, $relative, static function (PDO $db) use ($relative): array {
            $entries = [];
            foreach ($db->query('SELECT case_id, source_id, host, latest_version, status FROM cases ORDER BY case_id') as $row) {
                $entries[] = LegacySource::entry('case_index', $relative.'#'.$row['case_id'], $row,
                    [LegacySource::scope($row['source_id'], $row['host'])],
                    details: ['latest_version' => (int) $row['latest_version'], 'state' => LegacySource::id($row['status'])]);
            }
            foreach ($db->query('SELECT case_id, reason FROM index_errors ORDER BY case_id') as $row) {
                $entries[] = LegacySource::entry('case_index_error', $relative.'#'.$row['case_id'], $row,
                    diagnostic: 'source_case_index_error');
            }

            return $entries;
        });
    }

    public function budget(string $root): array
    {
        $relative = '.local/hunter-budget.sqlite3';

        return $this->read($root, $relative, static function (PDO $db) use ($relative): array {
            $entries = [];
            foreach ($db->query('SELECT id, domain, operation, fingerprint, reserved, charged, created_at FROM requests ORDER BY id') as $row) {
                $entries[] = LegacySource::entry('hunter_request', $relative.'#'.$row['id'], $row, details: [
                    'budget_operator' => LegacySource::host($row['domain']), 'operation' => LegacySource::id($row['operation']),
                    'fingerprint' => LegacySource::digest($row['fingerprint']), 'reserved_hundredths' => (int) $row['reserved'],
                    'charged_hundredths' => $row['charged'] === null ? null : (int) $row['charged'], 'at' => $row['created_at'],
                ]);
            }
            if ($db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='hunter_domains'")->fetchColumn()) {
                foreach ($db->query('SELECT host, operator FROM hunter_domains ORDER BY host') as $row) {
                    $entries[] = LegacySource::entry('hunter_host', $relative.'#host:'.$row['host'], $row, details: [
                        'exact_host' => LegacySource::host($row['host']), 'budget_operator' => LegacySource::host($row['operator']),
                    ]);
                }
            }

            return $entries;
        });
    }

    private function read(string $root, string $relative, callable $read): array
    {
        $path = LegacySource::path($root, $relative);
        if ($path === null || !is_file($path) || is_link($path.'-wal') || is_link($path.'-shm') || is_link($path.'-journal')) {
            throw new \RuntimeException('source_unavailable');
        }

        try {
            // Never use immutable mode: the active process can have committed rows in the WAL.
            $openFlags = class_exists(\Pdo\Sqlite::class) ? \Pdo\Sqlite::ATTR_OPEN_FLAGS : PDO::SQLITE_ATTR_OPEN_FLAGS;
            $readOnly = class_exists(\Pdo\Sqlite::class) ? \Pdo\Sqlite::OPEN_READONLY : PDO::SQLITE_OPEN_READONLY;
            $db = new PDO('sqlite:'.$path, options: [
                $openFlags => $readOnly,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 3,
            ]);
            $db->exec('PRAGMA trusted_schema=OFF');
            $db->beginTransaction();
            $result = $read($db);
            $db->commit();

            return $result;
        } catch (\PDOException) {
            throw new \RuntimeException('sqlite_unreadable');
        }
    }
}
