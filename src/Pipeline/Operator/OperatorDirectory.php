<?php

declare(strict_types=1);

namespace App\Pipeline\Operator;

use App\Doctrine\SqliteConnection;
use App\Service\ReportRoundCatalog;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final class OperatorDirectory
{
    public function __construct(private readonly Connection $db) {}

    /**
     * identityKey is a verified stable legal identity supplied by the resolver,
     * for example jurisdiction + register + registration ID.
     *
     * @return array{operatorRef: string, revision: int}
     */
    public function recordSeat(
        string $identityKey,
        string $legalName,
        string $registeredAddress,
        string $countryOrTerritory,
        OperatorEvidence $evidence,
    ): array {
        $identityKey = trim($identityKey);
        $countryOrTerritory = strtoupper(trim($countryOrTerritory));
        if ($identityKey === '' || trim($legalName) === '' || trim($registeredAddress) === ''
            || !preg_match('/^[A-Z]{2}$/D', $countryOrTerritory)) {
            throw new \InvalidArgumentException('A legal identity, registered seat and country code are required.');
        }

        return $this->db->transactional(function () use ($identityKey, $legalName, $registeredAddress, $countryOrTerritory, $evidence): array {
            // The evidence insert takes the SQLite writer lock before reading the current revision.
            $seat = $this->saveEvidence('seat', $identityKey, $evidence);
            $current = $this->db->fetchAssociative('SELECT o.id, o.revision, e.fetched_at
                FROM disclosure_operator o JOIN disclosure_operator_revision r ON r.operator_id = o.id AND r.revision = o.revision
                JOIN disclosure_evidence e ON e.id = r.seat_evidence_id WHERE o.identity_key = ?', [$identityKey]);

            $operator = $current['id'] ?? Uuid::v7()->toRfc4122();
            $data = ['legal_name' => trim($legalName), 'registered_address' => trim($registeredAddress),
                'country_or_territory' => $countryOrTerritory, 'seat_evidence_id' => $seat];
            $revision = (int) ($current['revision'] ?? 0) + 1;
            if ($current) {
                $recorded = $this->db->fetchOne('SELECT revision FROM disclosure_operator_revision WHERE operator_id = ?
                    AND legal_name = ? AND registered_address = ? AND country_or_territory = ? AND seat_evidence_id = ?',
                    [$operator, ...array_values($data)]);
                if ($recorded !== false) {
                    return ['operatorRef' => $operator, 'revision' => (int) $recorded];
                }
                if ($current['fetched_at'] > OperatorTime::stamp($evidence->fetchedAt)) {
                    throw new \InvalidArgumentException('Seat evidence predates the current revision.');
                }
                $this->db->update('disclosure_operator', ['revision' => $revision], ['id' => $operator]);
            } else {
                $this->db->insert('disclosure_operator', ['id' => $operator, 'identity_key' => $identityKey, 'revision' => $revision]);
            }
            $this->db->insert('disclosure_operator_revision', ['operator_id' => $operator, 'revision' => $revision] + $data);

            return ['operatorRef' => $operator, 'revision' => $revision];
        });
    }

    /** Record an exact-host assignment and return its reference. */
    public function recordHost(string $operatorRef, string $role, OperatorEvidence $evidence): string
    {
        if (!in_array($role, ['operator', 'responsible_provider', 'agent'], true)) {
            throw new \InvalidArgumentException('Unknown host role.');
        }

        return $this->db->transactional(function () use ($operatorRef, $role, $evidence): string {
            $proof = $this->saveEvidence('host_scope', $operatorRef.'/'.$role, $evidence);
            if (!$this->db->fetchOne('SELECT 1 FROM disclosure_operator WHERE id = ?', [$operatorRef])) {
                throw new \InvalidArgumentException('Unknown operator reference.');
            }
            $start = OperatorTime::stamp($evidence->fetchedAt);
            $id = $this->db->fetchOne('SELECT id FROM operator_host WHERE operator_id = ? AND role = ? AND scope_evidence_id = ? AND valid_from = ?',
                [$operatorRef, $role, $proof, $start]);
            if ($id !== false) {
                return $id;
            }

            $id = Uuid::v7()->toRfc4122();
            $this->db->insert('operator_host', ['id' => $id, 'operator_id' => $operatorRef, 'exact_host' => $evidence->exactHost,
                'role' => $role, 'scope_evidence_id' => $proof, 'valid_from' => $start]);

            return $id;
        });
    }

    public function endHostAssignment(string $assignmentRef, \DateTimeImmutable $at): bool
    {
        $stamp = OperatorTime::stamp($at);

        return $this->db->executeStatement('UPDATE operator_host SET valid_to = ? WHERE id = ? AND valid_to IS NULL AND valid_from <= ?',
            [$stamp, $assignmentRef, $stamp]) === 1;
    }

    public function withdrawEvidence(string $evidenceRef, \DateTimeImmutable $at): bool
    {
        $stamp = OperatorTime::stamp($at);

        return $this->db->executeStatement("UPDATE disclosure_evidence SET status = 'withdrawn', withdrawn_at = ?
            WHERE id = ? AND withdrawn_at IS NULL AND fetched_at <= ?", [$stamp, $evidenceRef, $stamp]) === 1;
    }

    /** A null country list applies the research scope. All reads use the same SQLite snapshot. */
    public function resolve(string $exactHost, ?EpcSepaList $countries, \DateTimeImmutable $at): array
    {
        $host = ExactHost::normalize($exactHost);
        return $this->resolveHosts([$host], $countries, $at)[$host];
    }

    /** Resolve canonical exact hosts at one instant using a shared directory snapshot. */
    public function resolveHosts(array $hosts, ?EpcSepaList $countries, \DateTimeImmutable $at): array
    {
        if (!$hosts) return [];
        $stamp = OperatorTime::stamp($at);
        $read = function () use ($hosts, $countries, $stamp): array {
            $assignments = $this->db->iterateAssociative("WITH active AS MATERIALIZED (
                SELECT h.operator_id, h.exact_host, h.role, h.scope_evidence_id FROM operator_host h
                JOIN disclosure_evidence e ON e.id = h.scope_evidence_id
                WHERE h.role IN ('operator', 'responsible_provider')
                  AND h.valid_from <= :now AND (h.valid_to IS NULL OR h.valid_to > :now)
                  AND e.fetched_at <= :now AND (e.expires_at IS NULL OR e.expires_at > :now)
                  AND (e.withdrawn_at IS NULL OR e.withdrawn_at > :now)
            ), known_hosts AS (
                SELECT exact_host FROM active WHERE operator_id IN (
                    SELECT operator_id FROM active WHERE exact_host IN (SELECT value FROM json_each(:hosts))
                )
            )
            SELECT DISTINCT * FROM active WHERE exact_host IN (SELECT exact_host FROM known_hosts)
            ORDER BY exact_host, role, scope_evidence_id",
                ['now'=>$stamp, 'hosts'=>ReportRoundCatalog::json(array_values($hosts))]);
            $requested = array_fill_keys($hosts, true);
            $owners = $hostEvidence = $operators = [];
            foreach ($assignments as $entry) {
                $host = $entry['exact_host'];
                $operator = $entry['operator_id'];
                $owners[$host][$operator] = true;
                $hostEvidence[$operator][$host][] = ['evidenceRef' => $entry['scope_evidence_id'], 'role' => $entry['role']];
                if (isset($requested[$host])) $operators[$operator] = true;
            }
            $conflicts = [];
            foreach ($owners as $host => $hostOwners) {
                if (count($hostOwners) < 2) continue;
                foreach ($hostOwners as $operator => $_) $conflicts[$operator] ??= $host;
            }
            $seats = $operators ? $this->db->fetchAllAssociativeIndexed('SELECT o.id, o.identity_key, o.revision, r.legal_name,
                    r.registered_address, r.country_or_territory, r.seat_evidence_id, e.exact_host, e.fetched_at, e.expires_at, e.withdrawn_at
                FROM disclosure_operator o JOIN disclosure_operator_revision r ON r.operator_id = o.id AND r.revision = o.revision
                JOIN disclosure_evidence e ON e.id = r.seat_evidence_id
                WHERE o.id IN (SELECT value FROM json_each(?))', [ReportRoundCatalog::json(array_keys($operators))]) : [];

            $resolved = $identities = [];
            foreach ($hosts as $host) {
                if (!isset($owners[$host])) {
                    $resolved[$host] = ['scopeState' => 'hold_identity', 'exactHost' => $host];
                    continue;
                }
                $operator = (string) array_key_first($owners[$host]);
                if (isset($conflicts[$operator])) {
                    // A shared host inherits the first conflict across all of its operators' scopes.
                    $conflictingHost = $conflicts[$operator];
                    foreach ($owners[$host] as $owner => $_) {
                        if (strcmp($conflicts[$owner], $conflictingHost) < 0) $conflictingHost = $conflicts[$owner];
                    }
                    $resolved[$host] = ['scopeState' => 'hold_host_conflict', 'exactHost' => $host, 'conflictingHost' => $conflictingHost];
                    continue;
                }
                $identities[$operator] ??= self::resolveIdentity(
                    $operator, $hostEvidence[$operator], $seats[$operator] ?? null, $countries, $stamp,
                );
                $resolved[$host] = ['operatorRef' => $operator, 'exactHost' => $host] + $identities[$operator];
            }
            return $resolved;
        };
        return $this->db->isTransactionActive() ? $read() : SqliteConnection::readTransactional($this->db, $read);
    }

    private static function resolveIdentity(string $operator, array $hostEvidence, ?array $seat, ?EpcSepaList $countries, string $stamp): array
    {
        $result = ['hostEvidence' => $hostEvidence];
        if (!$seat || !isset($hostEvidence[$seat['exact_host']]) || $seat['fetched_at'] > $stamp
            || ($seat['expires_at'] !== null && $seat['expires_at'] <= $stamp)
            || ($seat['withdrawn_at'] !== null && $seat['withdrawn_at'] <= $stamp)) {
            return $result + ['scopeState' => 'hold_seat'];
        }

        $territory = $seat['country_or_territory'];
        return $result + [
            'scopeState' => $countries === null || $countries->contains($territory) ? 'eligible' : 'outside_sepa',
            'identityKey' => $seat['identity_key'],
            'revision' => (int) $seat['revision'],
            'legalName' => $seat['legal_name'],
            'seat' => $seat['registered_address'],
            'territory' => $territory,
            'seatEvidence' => $seat['seat_evidence_id'],
            'countryListRef' => $countries?->ref,
            'evidenceHash' => hash('sha256', json_encode(
                [$operator, (int) $seat['revision'], $seat['seat_evidence_id'], $countries?->sha256, $hostEvidence],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            )),
        ];
    }

    private function saveEvidence(string $kind, string $scope, OperatorEvidence $evidence): string
    {
        $data = [
            'kind' => $kind,
            'source_url_or_local_ref' => $evidence->sourceUrl,
            'quote_or_span_ref' => $evidence->spanRef,
            'source_hash' => $evidence->sourceHash,
            'fetched_at' => OperatorTime::stamp($evidence->fetchedAt),
            'expires_at' => $evidence->expiresAt === null ? null : OperatorTime::stamp($evidence->expiresAt),
            'exact_host' => $evidence->exactHost,
            'scope' => $scope,
            'link_source_url' => $evidence->linkSourceUrl,
            'link_span_ref' => $evidence->linkSpanRef,
            'link_source_hash' => $evidence->linkSourceHash,
        ];
        ksort($data, SORT_STRING);
        $id = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->db->executeStatement('INSERT INTO disclosure_evidence (id, '.implode(', ', array_keys($data)).')
            VALUES ('.implode(', ', array_fill(0, count($data) + 1, '?')).') ON CONFLICT (id) DO NOTHING', [$id, ...array_values($data)]);

        return $id;
    }
}
