<?php

declare(strict_types=1);

namespace App\Pipeline\Legacy;

use Doctrine\DBAL\Connection;

final class LegacyImport
{
    public function __construct(
        private readonly Connection $db,
        private readonly LegacyCases $cases,
        private readonly LegacyLedgers $ledgers,
    ) {
    }

    /** With no expected ID this is a read-only preview. */
    public function run(string $directory, array $ledgerPaths = [], ?string $expected = null): array
    {
        $root = realpath($directory);
        if ($root === false || !is_dir($root)) {
            throw new \InvalidArgumentException('source_unavailable');
        }
        $generation = $expected === null ? null : $this->db->fetchOne('SELECT generation FROM legacy_import_head WHERE id=1');
        [$observations, $coverage] = $this->capture($root, $ledgerPaths);

        return $this->db->transactional(function () use ($observations, $coverage, $expected, $generation): array {
            if ($expected !== null) {
                // Acquire the target write lock before mapping findings. A concurrent import
                // may have captured a newer state of the foreign claims while we were reading.
                $this->db->executeStatement('UPDATE legacy_import_head SET generation=generation WHERE id=1');
                if ($generation !== $this->db->fetchOne('SELECT generation FROM legacy_import_head WHERE id=1')) {
                    throw new \DomainException('import_changed');
                }
            }

            $entries = $this->map($observations);
            $id = hash('sha256', LegacySource::json([$coverage, array_keys($entries)]));
            if ($expected !== null) {
                if (!hash_equals($id, $expected)) {
                    throw new \DomainException('snapshot_changed');
                }
                $this->store($id, $entries, $coverage);
            }

            return $this->report($id, $entries, $coverage);
        });
    }

    public function snapshot(string $id): ?array
    {
        $coverage = $this->db->fetchOne('SELECT coverage_json FROM legacy_import_batch WHERE batch_id=?', [$id]);
        if ($coverage === false) {
            return null;
        }
        $entries = $this->db->fetchAllAssociative('SELECT e.* FROM legacy_import_membership m
            JOIN legacy_import_entry e ON e.id=m.entry_id WHERE m.batch_id=? ORDER BY e.source_kind, e.source_key, e.id', [$id]);
        foreach ($entries as &$entry) {
            $entry['details'] = json_decode($entry['details_json'], true, flags: JSON_THROW_ON_ERROR);
            unset($entry['details_json']);
        }
        unset($entry);

        return $this->report($id, $entries, json_decode($coverage, true, flags: JSON_THROW_ON_ERROR));
    }

    private function capture(string $root, array $paths): array
    {
        $entries = [];
        $coverage = [];
        $cases = $this->readSource('cases', $coverage, fn (): array => $this->cases->read($root));
        array_push($entries, ...($cases['entries'] ?? []));

        if ($paths === []) {
            $paths = array_map(static fn (string $path): string => substr($path, strlen($root) + 1), [
                ...(glob($root.'/.local/pipeline/ledger-*/ledger.sqlite3') ?: []),
                ...(glob($root.'/.local/resume-*/all-sepa-local-merged-basis-'.str_repeat('[0-9]', 8).'.json') ?: []),
            ]);
        }
        if ($paths === []) {
            $coverage['ledger'] = 'source_unavailable';
        }
        foreach (array_unique($paths) as $path) {
            $merged = preg_match('~\A\.local/resume-[A-Za-z0-9_-]+/all-sepa-local-merged-basis-[0-9]{8}\.json\z~', $path);
            if (!$merged && !preg_match('~\A\.local/(?:[A-Za-z0-9_-]+/)*ledger\.sqlite3\z~', $path)) {
                throw new \InvalidArgumentException('invalid_ledger_path');
            }
            array_push($entries, ...$this->readSource($path, $coverage, fn (): array => $merged
                ? $this->ledgers->mergedBasis($root, $path) : $this->ledgers->ledger($root, $path)));
        }
        array_push($entries, ...$this->readSource('.local/writer-queue.sqlite3', $coverage,
            fn (): array => $this->ledgers->writerQueue($root, $cases['scopes'] ?? [])));
        array_push($entries, ...$this->readSource('.local/hunter-budget.sqlite3', $coverage, fn (): array => $this->ledgers->budget($root)));
        if (file_exists($root.'/.local/case-index.sqlite3')) {
            array_push($entries, ...$this->readSource('.local/case-index.sqlite3', $coverage, fn (): array => $this->ledgers->caseIndex($root)));
        }
        // Take the claim snapshot last, after the slower case and receipt scan.
        $claims = $this->readSource(LegacyLedgers::CLAIMS, $coverage, fn (): array => $this->ledgers->claims($root));
        foreach ($claims as $claim) {
            $claim['details']['origin'] = hash('sha256', $root);
            $entries[] = $claim;
        }
        ksort($coverage);

        return [$entries, $coverage];
    }

    private function readSource(string $source, array &$coverage, callable $read): array
    {
        try {
            $rows = $read();
            $coverage[$source] = 'complete';
        } catch (\RuntimeException $error) {
            $coverage[$source] = $error->getMessage();

            return [];
        }

        return $rows;
    }

    private function map(array $observations): array
    {
        $findings = [];
        $markers = [];
        foreach ($this->db->iterateAssociative('SELECT f.id, d.hostname,
                CASE WHEN instr(f.private_notes, ?) > 0 THEN f.private_notes END AS notes
            FROM finding f JOIN domain d ON d.id=f.domain_id', [LegacySource::MARKER]) as $finding) {
            $findings[$finding['id']] = LegacySource::host($finding['hostname']);
            if ($finding['notes'] === null) {
                continue;
            }
            foreach (array_slice(explode(LegacySource::MARKER, $finding['notes']), 1) as $tail) {
                $marker = substr($tail, 0, strcspn($tail, "\r\n]"));
                $closing = ($tail[strlen($marker)] ?? '') === ']';
                $valid = $closing && preg_match('/\Acase=([A-Za-z0-9_-]+) version=([1-9][0-9]*) \z/', $marker, $parts);
                $hash = hash('sha256', LegacySource::MARKER.$marker.($closing ? ']' : ''));
                $scope = LegacySource::scope($finding['id'], $finding['hostname']);
                if ($valid) {
                    $markers[$parts[1]][(int) $parts[2]][] = $scope;
                }
                $observations[] = LegacySource::entry('marker', 'finding/'.$finding['id'].'#'.$hash, null,
                    [$scope], 'legacy_marker',
                    $valid ? ['case_id' => $parts[1], 'version' => (int) $parts[2]] : [],
                    $valid ? null : 'incomplete_marker', $hash);
            }
        }
        $instance = $this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='report_source_contract'")
            ? $this->db->fetchOne('SELECT source_instance_id FROM report_source_contract WHERE id=1') : null;

        $entries = [];
        foreach ($observations as $observation) {
            $details = $observation['details'];
            $count = $details['lead_scope_count'] ?? 0;
            if ($count > 0 && isset($markers[$details['case_id']][$details['version']])) {
                $markerScopes = $markers[$details['case_id']][$details['version']];
                // A marker binds its own local finding. Keep other explicit or
                // conflicting scopes and all frozen bundle members.
                $hosts = array_column($markerScopes, 'exact_host');
                for ($index = 0; $index < $count; ++$index) {
                    $lead = $observation['scopes'][$index];
                    if ($lead['finding_id'] === null
                        && ($lead['exact_host'] === null || in_array($lead['exact_host'], $hosts, true))) {
                        unset($observation['scopes'][$index]);
                    }
                }
                array_push($observation['scopes'], ...$markerScopes);
            }
            $entry = $this->mapEntry($observation, $findings, $instance ?: null);
            $id = hash('sha256', LegacySource::json($entry));
            $entries[$id] = ['id' => $id] + $entry;
        }
        ksort($entries);

        return $entries;
    }

    private function mapEntry(array $entry, array $findings, ?string $instance): array
    {
        $diagnostic = $entry['diagnostic'];
        $targets = [];
        $states = [];
        foreach ($entry['scopes'] as $scope) {
            $id = $scope['finding_id'];
            $host = $scope['exact_host'];
            $local = $id === null ? null : ($findings[$id] ?? null);
            $wrongInstance = $scope['source_instance'] !== null && $scope['source_instance'] !== $instance;
            if ($wrongInstance || ($local !== null && $host !== null && $host !== $local)) {
                $states[] = 'conflict';
                $diagnostic ??= $wrongInstance ? 'source_instance_mismatch' : 'finding_host_mismatch';
                if (!$wrongInstance) {
                    $targets[] = ['finding_id' => $id, 'exact_host' => $local];
                }
                $id = null;
            } elseif ($local !== null) {
                $states[] = 'mapped';
                $host = $local;
            } elseif ($id !== null || $host === null) {
                $states[] = 'unmapped';
                $diagnostic ??= $id === null ? 'missing_scope' : 'unknown_finding_id';
                $id = null;
            } else {
                $states[] = 'host_only';
            }
            $targets[] = ['finding_id' => $id, 'exact_host' => $host];
        }
        $state = 'not_applicable';
        foreach (['conflict', 'unmapped', 'host_only', 'mapped'] as $candidate) {
            if (in_array($candidate, $states, true)) {
                $state = $candidate;
                break;
            }
        }
        if (in_array($diagnostic, ['conflicting_case_identity', 'receipt_version_mismatch'], true)) {
            $state = 'conflict';
        }
        $details = $entry['details'];
        $details['reported_finding_ids'] = array_values(array_unique(array_filter(array_column($entry['scopes'], 'finding_id'))));
        $details['targets'] = array_values(array_unique($targets, SORT_REGULAR));
        $details['protection'] = $entry['protection'];
        $exactTargets = array_values(array_unique(array_filter(array_column($targets, 'finding_id'))));

        return [
            'source_kind' => $entry['source_kind'], 'source_key' => $entry['source_key'], 'content_hash' => $entry['content_hash'],
            'mapping_state' => $state, 'target_ref' => $state === 'mapped' && count($exactTargets) === 1 ? $exactTargets[0] : null,
            'diagnostic' => $diagnostic, 'details' => $details,
        ];
    }

    private function store(string $id, array $entries, array $coverage): void
    {
        if ($id === $this->db->fetchOne('SELECT batch_id FROM legacy_import_head WHERE id=1')) {
            return;
        }
        $at = gmdate('Y-m-d\TH:i:s\Z');
        $newBatch = $this->db->executeStatement('INSERT INTO legacy_import_batch VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
            [$id, $at, LegacySource::json($coverage)]);

        foreach ($entries as $entry) {
            $entryId = $entry['id'];
            $data = $entry['details'];
            if ($newBatch) {
                $record = $entry;
                unset($record['details']);
                $record['details_json'] = LegacySource::json($data);
                $this->db->executeStatement('INSERT INTO legacy_import_entry VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING',
                    array_values($record));
                $this->db->insert('legacy_import_membership', ['batch_id' => $id, 'entry_id' => $entryId]);
            }
            $this->project($entry, $at);
        }
        $this->db->executeStatement('UPDATE legacy_import_head SET batch_id=?, generation=generation+1 WHERE id=1', [$id]);
    }

    private function project(array $entry, string $at): void
    {
        $details = $entry['details'];
        $kind = $details['protection'];
        $pendingRelease = $entry['source_kind'] === 'claim' && in_array($details['state'], ['queued', 'done'], true);
        if ($kind === null && !$pendingRelease) {
            return;
        }
        $ref = isset($details['origin']) ? $details['origin'].':'.$entry['source_key'] : $entry['source_key'];
        $targets = $details['targets'];
        $scopeKnown = !in_array(['finding_id' => null, 'exact_host' => null], $targets, true);
        if ($pendingRelease) {
            $this->db->executeStatement("UPDATE disclosure_protection SET resolution_ref=? WHERE source_ref=?
                AND resolution_ref IS NULL AND kind IN ('foreign_claim', 'legacy_claim_unknown')", [$entry['id'], $ref]);
        }
        if ($pendingRelease || ($kind !== null && $scopeKnown)) {
            $this->db->executeStatement("UPDATE disclosure_protection SET resolution_ref=? WHERE source_ref=?
                AND resolution_ref IS NULL AND kind='legacy_unscoped'", [$entry['id'], $ref]);
        }
        if ($kind === null) {
            return;
        }
        foreach ($targets as $scope) {
            $projection = $scope['finding_id'] === null && $scope['exact_host'] === null ? 'legacy_unscoped' : $kind;
            $protectionId = hash('sha256', LegacySource::json([$entry['id'], $projection, $scope]));
            $this->db->executeStatement('INSERT INTO disclosure_protection
                (id, entry_id, exact_host, finding_id, account_ref, recipient_key, kind, source_ref, source_hash, observed_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(id) DO UPDATE SET resolution_ref=NULL
                WHERE disclosure_protection.resolution_ref IS NOT NULL', [
                $protectionId, $entry['id'], $scope['exact_host'], $scope['finding_id'], $details['account_ref'] ?? null,
                $details['recipient_key'] ?? null, $projection, $ref, $entry['content_hash'], $at,
            ]);
        }
    }

    private function report(string $id, array $entries, array $coverage): array
    {
        $totals = [];
        $diagnostics = [];
        $denominators = [];
        foreach ($entries as $entry) {
            $kind = $entry['source_kind'];
            $totals[$kind] ??= ['read' => 0, 'mapped' => 0, 'conflict' => 0, 'unmapped' => 0, 'host_only' => 0, 'not_applicable' => 0];
            ++$totals[$kind]['read'];
            ++$totals[$kind][$entry['mapping_state']];
            if ($entry['diagnostic'] !== null) {
                $diagnostics[] = array_intersect_key($entry, array_flip(['source_kind', 'source_key', 'mapping_state', 'diagnostic']))
                    + ['reported_finding_ids' => $entry['details']['reported_finding_ids']];
            }
            if ($kind === 'ledger_metadata' && is_int($entry['details']['value'] ?? null)) {
                [$path, $name] = explode('#metadata:', $entry['source_key'], 2);
                $denominators[$path][$name] = $entry['details']['value'];
            } elseif ($kind === 'merged_basis_metadata') {
                $denominators[$entry['source_key']] = array_filter($entry['details'], 'is_int');
            }
        }
        ksort($totals);
        ksort($denominators);
        foreach ($denominators as &$metrics) {
            ksort($metrics);
        }
        unset($metrics);
        usort($diagnostics, static fn (array $a, array $b): int => [$a['source_kind'], $a['source_key']] <=> [$b['source_kind'], $b['source_key']]);

        return ['snapshot_id' => $id, 'coverage' => $coverage, 'totals' => $totals,
            'source_denominators' => $denominators, 'diagnostics' => $diagnostics];
    }
}
