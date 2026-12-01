<?php

namespace App\Service;

use App\Doctrine\SqliteConnection;
use App\Dto\FindingCreateResult;
use App\Entity\Finding;
use App\Repository\FindingRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/** Small browser-intake ledger; polling, review and imports never touch it. */
final class IntakeActivityService
{
    public const IDLE_SECONDS = 150 * 60;
    public const MINUTES = [5, 10, 15, 30, 60, 120];
    private const SCOPE_KEY = 'librebugbounty.intake.browser';
    private const RECEIPT_SECONDS = 7 * 24 * 60 * 60;

    public function __construct(
        private readonly Connection $connection,
        private readonly FindingRepository $findings,
        private readonly IntakeStatusService $status,
    ) {
    }

    public function browserId(Request $request, bool $create = false): ?string
    {
        if (!$request->hasSession()) {
            if ($create) { throw new \RuntimeException('Browser intake requires a session.'); }
            return null;
        }
        $scope = $request->getSession()->get(self::SCOPE_KEY);
        if (is_string($scope) && preg_match('/^[a-f0-9]{64}$/D', $scope) === 1) {
            return $scope;
        }
        if (!$create) { return null; }
        $scope = bin2hex(random_bytes(32));
        $request->getSession()->set(self::SCOPE_KEY, $scope);
        return $scope;
    }

    /**
     * The finding, initial screenshot job and contribution commit together.
     * FindingService invokes the recorder under its queue lock and transaction.
     *
     * @param callable $create Receives the activity recorder and, for keyed requests, a wrapper for the write.
     * @return array{result: FindingCreateResult, sessionId?: string, generation?: int}
     */
    public function capture(?string $browserId, callable $create, ?\DateTimeImmutable $now = null, ?string $clientId = null, ?string $requestHash = null): array
    {
        $fixedTimestamp = $now?->getTimestamp();
        $receipt = [];
        $record = $browserId === null ? null : function (FindingCreateResult $result) use ($browserId, $fixedTimestamp, &$receipt): void {
            if (!$this->connection->isTransactionActive()) {
                throw new \LogicException('Intake attribution must share the finding transaction.');
            }
            $timestamp = $fixedTimestamp ?? time();
            $this->connection->executeStatement(
                'INSERT INTO intake_browser (id, current_session_id, generation) VALUES (?, NULL, 0) ON CONFLICT (id) DO NOTHING',
                [$browserId],
            );
            $browser = $this->browser($browserId);
            $session = $this->current($browser);
            if ($session === null || $session['ended_at'] !== null || $this->idle($session, $timestamp)) {
                $previous = null;
                if ($session !== null && $session['ended_at'] === null) {
                    $previous = $session['id'];
                    $this->connection->executeStatement(
                        'UPDATE intake_session SET ended_at = last_activity_at, end_reason = ? WHERE id = ?',
                        ['idle', $session['id']],
                    );
                }
                $sessionId = Uuid::v7()->toRfc4122();
                $this->connection->insert('intake_session', [
                    'id' => $sessionId, 'browser_id' => $browserId,
                    'started_at' => $timestamp, 'last_activity_at' => $timestamp,
                    'ended_at' => null, 'end_reason' => null, 'continuation_of' => $previous,
                ]);
            } else {
                $sessionId = $session['id'];
                $this->connection->executeStatement('UPDATE intake_session SET last_activity_at = ? WHERE id = ?', [$timestamp, $sessionId]);
            }
            if ($result->created) {
                $this->connection->insert('intake_session_entry', [
                    'finding_id' => $result->finding->getId(), 'session_id' => $sessionId,
                    'browser_id' => $browserId, 'recorded_at' => $timestamp,
                ]);
            }
            $this->connection->executeStatement(
                'UPDATE intake_browser SET current_session_id = ?, generation = generation + 1 WHERE id = ?',
                [$sessionId, $browserId],
            );
            $receipt = ['sessionId' => $sessionId, 'generation' => (int) $browser['generation'] + 1];
        };
        if ($clientId === null) {
            $result = $create($record);
        } else {
            $result = $create($record, function (callable $write) use ($clientId, $browserId, $fixedTimestamp, $requestHash, &$receipt): FindingCreateResult {
                $timestamp = $fixedTimestamp ?? time();
                $previous = $this->connection->fetchAssociative('SELECT * FROM intake_request_receipt WHERE id = ? AND recorded_at > ?',
                    [$clientId, $timestamp - self::RECEIPT_SECONDS]);
                if ($previous !== false) {
                    // Receipts issued before the migration have no recoverable payload.
                    if ($previous['request_hash'] !== null && $previous['request_hash'] !== $requestHash) {
                        throw new IntakeReceiptConflict();
                    }
                    $finding = $this->findings->find($previous['finding_id']);
                    if (!$finding instanceof Finding) {
                        throw new IntakeReceiptGone();
                    }
                    if ($previous['browser_id'] === $browserId && $previous['session_id'] !== null) {
                        $receipt = ['sessionId' => $previous['session_id'], 'generation' => (int) $previous['generation']];
                    }
                    return new FindingCreateResult($finding, (bool) $previous['stored'], replayed: true);
                }

                $result = $write();
                $this->connection->executeStatement(
                    'INSERT INTO intake_request_receipt (id, finding_id, stored, recorded_at, browser_id, session_id, generation, request_hash)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(id) DO UPDATE SET
                        finding_id=excluded.finding_id, stored=excluded.stored, recorded_at=excluded.recorded_at,
                        browser_id=excluded.browser_id, session_id=excluded.session_id, generation=excluded.generation, request_hash=excluded.request_hash
                     WHERE intake_request_receipt.recorded_at <= ?',
                    [$clientId, $result->finding->getId(), (int) $result->created, $timestamp, $browserId,
                        $receipt['sessionId'] ?? null, $receipt['generation'] ?? null, $requestHash, $timestamp - self::RECEIPT_SECONDS],
                );
                return $result;
            });
        }
        if ($browserId !== null && !$result->replayed && $receipt === []) {
            throw new \LogicException('Intake recorder was not called.');
        }
        return ['result' => $result, ...$receipt];
    }

    public function pruneExpiredReceipts(): int
    {
        $cutoff = time() - self::RECEIPT_SECONDS;
        if (!$this->connection->fetchOne('SELECT 1 FROM intake_request_receipt WHERE recorded_at <= ? LIMIT 1', [$cutoff])) {
            return 0;
        }

        return $this->connection->executeStatement('DELETE FROM intake_request_receipt WHERE rowid IN (
            SELECT rowid FROM intake_request_receipt WHERE recorded_at <= ? ORDER BY recorded_at LIMIT 250
        )', [$cutoff]);
    }

    public function change(string $browserId, string $action, string $sessionId, ?string $expectedActiveSessionId, int $expectedGeneration, ?\DateTimeImmutable $now = null, bool $confirmedMerge = false): void
    {
        $timestamp = ($now ?? new \DateTimeImmutable())->getTimestamp();
        $this->connection->transactional(function () use ($browserId, $action, $sessionId, $expectedActiveSessionId, $expectedGeneration, $timestamp, $confirmedMerge): void {
            // Acquire the SQLite writer lock before checking the tab's binding.
            $this->connection->executeStatement('UPDATE intake_browser SET generation = generation WHERE id = ?', [$browserId]);
            $browser = $this->browser($browserId);
            if ($browser === null || (int) $browser['generation'] !== $expectedGeneration) { throw new IntakeActivityConflict(); }
            [$active, $resumable] = $this->sessions($browser, $timestamp);
            if ($action === 'end') {
                if ($active === null || $active['id'] !== $sessionId) { throw new IntakeActivityConflict(); }
                $this->connection->executeStatement('UPDATE intake_session SET ended_at = ?, end_reason = ? WHERE id = ?', [$timestamp, 'manual', $sessionId]);
            } elseif ($action === 'resume') {
                if (($active['id'] ?? null) !== $expectedActiveSessionId || $resumable === null || $resumable['id'] !== $sessionId) {
                    throw new IntakeActivityConflict();
                }
                if ($active !== null) {
                    $firstFindingId = $this->connection->fetchOne(
                        'SELECT finding_id FROM intake_session_entry WHERE session_id = ? AND browser_id = ? ORDER BY rowid LIMIT 1',
                        [$active['id'], $browserId],
                    ) ?: null;
                    if (!$confirmedMerge && $firstFindingId !== null) {
                        throw new IntakeActivityConflict();
                    }
                    $this->connection->executeStatement('UPDATE intake_session_entry SET session_id = ? WHERE session_id = ? AND browser_id = ?', [$sessionId, $active['id'], $browserId]);
                    $this->connection->update('intake_session', [
                        'merged_into' => $sessionId, 'merged_at' => $timestamp, 'merged_first_finding_id' => $firstFindingId,
                    ], ['id' => $active['id']]);
                }
                $this->connection->executeStatement('UPDATE intake_session SET ended_at = NULL, end_reason = NULL, last_activity_at = ? WHERE id = ? AND browser_id = ?', [$timestamp, $sessionId, $browserId]);
                $this->connection->executeStatement('UPDATE intake_browser SET current_session_id = ? WHERE id = ?', [$sessionId, $browserId]);
            } else {
                throw new \InvalidArgumentException('Unknown intake action.');
            }
            $this->connection->executeStatement('UPDATE intake_browser SET generation = generation + 1 WHERE id = ?', [$browserId]);
        });
    }

    /** @return array{olderCount: int, newerCount: int, newerId: ?string} */
    public function splitSession(string $sessionId, \DateTimeImmutable $at, bool $apply = false): array
    {
        $cut = $at->getTimestamp();
        $split = function () use ($sessionId, $cut, $apply): array {
            $session = $this->connection->fetchAssociative('SELECT * FROM intake_session WHERE id = ? AND merged_into IS NULL', [$sessionId]);
            if (!$session) {
                throw new \DomainException('Session not found. Use the ID of the resulting session for a merge.');
            }
            $browserId = $session['browser_id'];
            // A recorded origin also gives us an ordering when captures share
            // the split second. Keep a case ID in the ledger across maintenance.
            $origin = $this->connection->fetchAssociative(
                'SELECT s.id, e.rowid AS first_row
                 FROM intake_session s
                 LEFT JOIN intake_session_entry e ON e.finding_id = s.merged_first_finding_id AND e.session_id = ?
                 WHERE s.merged_into = ? AND s.browser_id = ? AND s.started_at = ?
                 ORDER BY e.rowid IS NULL, e.rowid, s.rowid LIMIT 1',
                [$sessionId, $sessionId, $browserId, $cut],
            ) ?: [];
            $original = $origin['id'] ?? null;
            $firstRow = (int) ($origin['first_row'] ?? 0);
            $groups = $this->connection->fetchAllAssociativeIndexed(
                'SELECT (recorded_at, rowid) >= (?, ?) AS newer, COUNT(*) AS count, MAX(recorded_at) AS last_at
                FROM intake_session_entry WHERE session_id = ? AND browser_id = ? GROUP BY newer',
                [$cut, $firstRow, $sessionId, $browserId],
            );
            $older = $groups[0] ?? null;
            $newer = $groups[1] ?? null;
            if ($older === null || $newer === null) {
                throw new \DomainException('Choose a split time with cases on both sides of the boundary.');
            }
            $plan = ['olderCount' => (int) $older['count'], 'newerCount' => (int) $newer['count'], 'newerId' => $original];
            if (!$apply) {
                return $plan;
            }

            $newerId = $original ?? Uuid::v7()->toRfc4122();
            $newerState = [
                'last_activity_at' => $session['last_activity_at'],
                'ended_at' => $session['ended_at'],
                'end_reason' => $session['end_reason'],
            ];
            if ($original !== null) {
                $this->connection->update('intake_session', $newerState + [
                    'merged_into' => null, 'merged_at' => null, 'merged_first_finding_id' => null,
                ], ['id' => $newerId]);
            } else {
                $this->connection->insert('intake_session', $newerState + [
                    'id' => $newerId, 'browser_id' => $browserId, 'started_at' => $cut, 'continuation_of' => $sessionId,
                ]);
            }
            $this->connection->executeStatement(
                'UPDATE intake_session_entry SET session_id = ? WHERE session_id = ? AND browser_id = ? AND (recorded_at, rowid) >= (?, ?)',
                [$newerId, $sessionId, $browserId, $cut, $firstRow],
            );
            $this->connection->executeStatement(
                'UPDATE intake_session SET merged_into = ?
                 WHERE merged_into = ? AND browser_id = ? AND (started_at, COALESCE((
                    SELECT rowid FROM intake_session_entry WHERE finding_id = intake_session.merged_first_finding_id
                 ), 0)) >= (?, CAST(? AS INTEGER))',
                [$newerId, $sessionId, $browserId, $cut, $firstRow],
            );
            $this->connection->update('intake_session', [
                'last_activity_at' => $older['last_at'], 'ended_at' => $older['last_at'], 'end_reason' => 'split',
            ], ['id' => $sessionId]);
            $this->connection->executeStatement(
                'UPDATE intake_browser SET generation = generation + 1,
                    current_session_id = CASE WHEN current_session_id = ? THEN ? ELSE current_session_id END
                 WHERE id = ?',
                [$sessionId, $newerId, $browserId],
            );
            $plan['newerId'] = $newerId;
            return $plan;
        };

        return $apply ? $this->connection->transactional($split) : SqliteConnection::readTransactional($this->connection, $split);
    }

    public function footerActivity(?string $browserId): array
    {
        $timestamp = time();

        return SqliteConnection::readTransactional($this->connection, function () use ($browserId, $timestamp): array {
            $session = $browserId === null ? null : $this->current($this->browser($browserId));
            $active = $session !== null && $session['ended_at'] === null && !$this->idle($session, $timestamp);

            return $active
                ? ['count' => $this->sessionCount($session['id']), 'duration' => max(0, $timestamp - (int) $session['started_at'])]
                : ['count' => $this->todayCountAt($timestamp), 'duration' => null];
        });
    }

    public function todayCount(): int
    {
        return $this->todayCountAt(time());
    }

    private function todayCountAt(int $timestamp): int
    {
        $dayStart = $this->dayStart($timestamp);

        return $this->globalCounts($dayStart, $dayStart, $dayStart, $dayStart, $timestamp)[0];
    }

    public function snapshot(?string $browserId, string $period = 'session', int $minutes = 15, string $history = 'session', ?\DateTimeImmutable $now = null): array
    {
        if (!in_array($period, ['session', 'today', 'window'], true) || !in_array($minutes, self::MINUTES, true) || !in_array($history, ['session', 'all'], true)) {
            throw new \InvalidArgumentException('Invalid intake activity selection.');
        }
        $timestamp = ($now ?? new \DateTimeImmutable())->getTimestamp();
        $dayStart = $this->dayStart($timestamp);
        // A read transaction keeps generation, counters and rows coherent;
        // nothing here creates a browser/session or renews its activity clock.
        return SqliteConnection::readTransactional($this->connection, function () use ($browserId, $period, $minutes, $history, $timestamp, $dayStart): array {
            $browser = $browserId !== null ? $this->browser($browserId) : null;
            [$active, $resumable] = $this->sessions($browser, $timestamp);
            $display = $active ?? $resumable;
            $stats = $this->stats($browserId, $display, $period, $minutes, $timestamp, $dayStart);
            return [
                'now' => $this->date($timestamp), 'timezone' => 'Europe/Berlin',
                'sessionGeneration' => (int) ($browser['generation'] ?? 0),
                'scopeId' => $browserId,
                'activeSession' => $active !== null ? $this->sessionView($active, $timestamp) : null,
                'resumableSession' => $resumable !== null ? $this->sessionView($resumable, $timestamp) : null,
                'personalTodayCount' => $browser === null ? 0 : $this->count('browser_id = ?', [$browserId], $dayStart, $timestamp, true),
                'stats' => $stats,
                'footerTodayCount' => $active === null ? ($period === 'today' ? $stats['count'] : $this->todayCountAt($timestamp)) : null,
                'history' => [
                    'scope' => $history,
                    'findings' => $this->history($history, $display),
                    'limit' => 50,
                    ...($history === 'all' ? ['sessionUrls' => array_column($this->sessionHistoryRows($display), 'url')] : []),
                ],
            ];
        });
    }

    private function dayStart(int $timestamp): int
    {
        return (new \DateTimeImmutable('@'.$timestamp))->setTimezone(new \DateTimeZone('Europe/Berlin'))->setTime(0, 0)->getTimestamp();
    }

    private function browser(string $id): ?array
    {
        return $this->connection->fetchAssociative('SELECT * FROM intake_browser WHERE id = ?', [$id]) ?: null;
    }

    private function current(?array $browser): ?array
    {
        if ($browser === null || $browser['current_session_id'] === null) { return null; }
        return $this->connection->fetchAssociative('SELECT * FROM intake_session WHERE id = ? AND browser_id = ?', [$browser['current_session_id'], $browser['id']]) ?: null;
    }

    /** @return array{?array, ?array} */
    private function sessions(?array $browser, int $timestamp): array
    {
        $current = $this->current($browser);
        if ($current === null) { return [null, null]; }
        if ($current['ended_at'] !== null || $this->idle($current, $timestamp)) { return [null, $current]; }
        $previous = $this->connection->fetchAssociative(
            'SELECT * FROM intake_session WHERE browser_id = ? AND id <> ? AND merged_into IS NULL ORDER BY started_at DESC, rowid DESC LIMIT 1',
            [$browser['id'], $current['id']],
        ) ?: null;
        return [$current, $previous];
    }

    private function idle(array $session, int $timestamp): bool
    {
        return $timestamp - (int) $session['last_activity_at'] >= self::IDLE_SECONDS;
    }

    private function sessionView(array $session, int $timestamp): array
    {
        $idle = $session['ended_at'] === null && $this->idle($session, $timestamp);
        $end = $session['ended_at'] !== null ? (int) $session['ended_at'] : ($idle ? (int) $session['last_activity_at'] : $timestamp);
        return [
            'id' => $session['id'], 'startedAt' => $this->date((int) $session['started_at']),
            'lastActivityAt' => $this->date((int) $session['last_activity_at']),
            'endedAt' => $session['ended_at'] !== null || $idle ? $this->date($end) : null,
            'count' => $this->sessionCount($session['id']),
            'durationSeconds' => max(0, $end - (int) $session['started_at']),
            'state' => $idle ? 'idle' : ($session['ended_at'] !== null ? 'ended' : 'active'),
        ];
    }

    private function sessionCount(string $sessionId): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM intake_session_entry WHERE session_id = ?', [$sessionId]);
    }

    private function stats(?string $browserId, ?array $session, string $period, int $minutes, int $timestamp, int $dayStart): array
    {
        $unit = $minutes * 60;
        $anchor = $timestamp;
        $where = 'browser_id = ?';
        $parameters = [$browserId ?? ''];
        if ($period === 'session') {
            if ($session !== null) {
                $anchor = (int) ($session['ended_at'] ?? ($this->idle($session, $timestamp) ? $session['last_activity_at'] : $timestamp));
            }
            $start = $session !== null ? (int) $session['started_at'] : $timestamp;
            $where .= ' AND session_id = ?';
            $parameters[] = $session['id'] ?? '';
        } elseif ($period === 'today') {
            $start = $dayStart;
        } else {
            $start = $timestamp - $unit;
        }
        // Window comparisons always use adjacent equal intervals. Session/day
        // choices clip at their own start rather than silently counting others.
        $clip = $period === 'window' ? 0 : $start;
        $currentStart = max($clip, $anchor - $unit);
        $previousStart = max($clip, $anchor - 2 * $unit);
        if ($period === 'session') {
            $count = $this->count($where, $parameters, $start, $anchor, true);
            $current = $this->count($where, $parameters, $currentStart, $anchor, true);
            $previous = $this->count($where, $parameters, $previousStart, $anchor - $unit, false);
        } else {
            [$count, $current, $previous] = $this->globalCounts($start, $currentStart, $previousStart, $anchor - $unit, $anchor);
        }
        $duration = max(0, $anchor - $start);
        return [
            'period' => $period, 'minutes' => $minutes, 'count' => $count,
            'currentCount' => $current, 'previousCount' => $previous,
            'averagePerWindow' => $duration >= $unit ? round($count * $unit / $duration, 1) : null,
            'durationSeconds' => $duration,
        ];
    }

    private function count(string $where, array $parameters, int $start, int $end, bool $inclusiveEnd): int
    {
        if ($start > $end) { return 0; }
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM intake_session_entry WHERE '.$where.' AND recorded_at >= ? AND recorded_at '.($inclusiveEnd ? '<=' : '<').' ?',
            [...$parameters, $start, $end],
        );
    }

    private function globalCounts(int $start, int $currentStart, int $previousStart, int $previousEnd, int $end): array
    {
        // Bound reads to nearby dates, then use the same source-zone parser as
        // StatisticsService. SQL's UTC interpretation of naive timestamps would
        // otherwise miscount Berlin storage and explicit offsets at DST changes.
        // Group repeated import timestamps and stream one scalar pass for all
        // counters instead of loading findings or scanning the entire history.
        $zone = new \DateTimeZone(date_default_timezone_get());
        $earliest = min($start, $currentStart, $previousStart);
        $from = gmdate('Y-m-d', $earliest - 2 * 86400);
        $until = gmdate('Y-m-d', $end + 3 * 86400);
        $count = $current = $previous = 0;
        // Each branch is an indexed range. Only legacy rows use created_at.
        $sql = <<<'SQL'
            SELECT submitted_at AS occurred_at, COUNT(*) AS amount FROM finding
            WHERE submitted_at >= ? AND submitted_at < ? GROUP BY submitted_at
            UNION ALL
            SELECT created_at, COUNT(*) FROM finding
            WHERE submitted_at IS NULL AND created_at >= ? AND created_at < ? GROUP BY created_at
            SQL;
        foreach ($this->connection->iterateAssociative($sql, [$from, $until, $from, $until]) as $row) {
            try { $time = (new \DateTimeImmutable($row['occurred_at'], $zone))->getTimestamp(); }
            catch (\Exception) { continue; }
            $amount = (int) $row['amount'];
            if ($time >= $start && $time <= $end) { $count += $amount; }
            if ($time >= $currentStart && $time <= $end) { $current += $amount; }
            if ($time >= $previousStart && $time < $previousEnd) { $previous += $amount; }
        }
        return [$count, $current, $previous];
    }

    private function history(string $scope, ?array $session): array
    {
        $rows = $scope === 'all'
            ? $this->globalHistoryRows()
            : $this->sessionHistoryRows($session);
        $result = [];
        foreach ($rows as $row) {
            $finding = $this->findings->find($row['id']);
            if (!$finding instanceof Finding) { continue; }
            $date = is_numeric($row['recorded_at']) ? (int) $row['recorded_at'] : (new \DateTimeImmutable($row['recorded_at']))->getTimestamp();
            $result[] = [
                'id' => $finding->getId(),
                'url' => $finding->getUrl(),
                'detailUrl' => '/findings/'.$finding->getId(),
                'createdAt' => $this->date($date),
                'status' => $this->status->status($finding),
                'payload' => $finding->getExpectedEvidence(),
                'notes' => $finding->getPrivateNotes(),
                'declaredType' => $finding->getType() === 'xss' ? 'reflected_xss' : $finding->getType(),
            ];
        }
        return $result;
    }

    private function globalHistoryRows(): array
    {
        // Merge the top rows from the two date indexes before hydrating any
        // findings. The rowid tie-break is retained across both branches.
        return $this->connection->fetchAllAssociative(<<<'SQL'
            WITH submitted AS (
                SELECT id, submitted_at AS recorded_at, rowid AS capture_order FROM finding
                WHERE submitted_at IS NOT NULL ORDER BY submitted_at DESC, rowid DESC LIMIT 50
            ), legacy AS (
                SELECT id, created_at AS recorded_at, rowid AS capture_order FROM finding
                WHERE submitted_at IS NULL ORDER BY created_at DESC, rowid DESC LIMIT 50
            )
            SELECT id, recorded_at FROM (
                SELECT * FROM submitted UNION ALL SELECT * FROM legacy
            ) ORDER BY recorded_at DESC, capture_order DESC LIMIT 50
            SQL);
    }

    private function sessionHistoryRows(?array $session): array
    {
        return $session === null ? [] : $this->connection->fetchAllAssociative(
            'SELECT f.id, f.url, e.recorded_at FROM intake_session_entry e INNER JOIN finding f ON f.id = e.finding_id WHERE e.session_id = ? ORDER BY e.recorded_at DESC, e.rowid DESC LIMIT 50',
            [$session['id']],
        );
    }

    private function date(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
