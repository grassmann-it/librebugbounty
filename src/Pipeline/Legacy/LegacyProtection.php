<?php

declare(strict_types=1);

namespace App\Pipeline\Legacy;

use App\Doctrine\SqliteConnection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class LegacyProtection
{
    public function __construct(private readonly Connection $db, private readonly LegacyLedgers $ledgers)
    {
    }

    /**
     * Call for each member. A known native claim key can also identify an overlapping R_GEN operator.
     * Pass the live source for a fresh claim lookup during the parallel run.
     *
     * @return array{decision: string, reasons: list<string>, protectionRefs: list<string>}
     */
    public function check(?string $findingId, array $exactHosts = [], ?string $claimKey = null, ?string $sourceRoot = null): array
    {
        [$reasons, $refs] = SqliteConnection::readTransactional($this->db, function () use ($findingId, &$exactHosts, $claimKey): array {
            $reasons = [];
            $refs = [];
            if ($findingId !== null) {
                $finding = $this->db->fetchAssociative('SELECT d.hostname, instr(f.private_notes, ?) AS marker
                    FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id=?', [LegacySource::MARKER, $findingId]);
                if ($finding) {
                    $exactHosts[] = $finding['hostname'];
                    if ($finding['marker'] > 0) {
                        $reasons[] = 'legacy_marker';
                        $refs[] = 'finding/'.$findingId.'/private_notes';
                    }
                }
            }
            $exactHosts = array_values(array_unique(array_filter(array_map(LegacySource::host(...), $exactHosts))));
            foreach ($this->db->iterateAssociative("SELECT p.id, p.kind FROM disclosure_protection p
                JOIN legacy_import_entry e ON e.id=p.entry_id WHERE p.resolution_ref IS NULL AND (
                    p.finding_id=:finding OR (p.finding_id IS NULL AND p.exact_host IN (:hosts))
                    OR (p.finding_id IS NULL AND p.exact_host IS NULL)
                    OR (e.source_kind='claim' AND json_extract(e.details_json, '$.claim_key')=:claim)
                ) ORDER BY p.id", ['finding' => $findingId, 'hosts' => $exactHosts, 'claim' => $claimKey],
                ['hosts' => ArrayParameterType::STRING]) as $row) {
                $reasons[] = $row['kind'];
                $refs[] = $row['id'];
            }
            $coverage = $this->db->fetchOne('SELECT b.coverage_json FROM legacy_import_head h
                JOIN legacy_import_batch b ON b.batch_id=h.batch_id WHERE h.id=1');
            if ($coverage === false || array_diff(json_decode($coverage, true, flags: JSON_THROW_ON_ERROR), ['complete'])) {
                $reasons[] = 'legacy_coverage_unknown';
            }

            return [$reasons, $refs];
        });

        if ($sourceRoot !== null) {
            $root = realpath($sourceRoot);
            try {
                $claims = $root === false ? throw new \RuntimeException('source_unavailable') : $this->ledgers->claims($root);
                foreach ($claims as $claim) {
                    $hosts = array_column($claim['scopes'], 'exact_host');
                    if ($claim['protection'] !== null && (in_array(null, $hosts, true) || array_intersect($hosts, $exactHosts)
                        || ($claimKey !== null && $claimKey === $claim['details']['claim_key']))) {
                        $reasons[] = in_array(null, $hosts, true) ? 'legacy_unscoped' : $claim['protection'];
                        $refs[] = $claim['source_key'];
                    }
                }
            } catch (\RuntimeException) {
                $reasons[] = 'legacy_coverage_unknown';
            }
        }

        $reasons = array_values(array_unique($reasons));
        $refs = array_values(array_unique($refs));
        sort($reasons);
        sort($refs);
        $positive = array_intersect(['legacy_marker', 'legacy_draft', 'legacy_sent', 'legacy_manual_sent',
            'legacy_contact_history', 'legacy_claim_done'], $reasons);

        return [
            'decision' => $positive ? 'skip' : ($reasons ? 'hold' : 'pass'),
            'reasons' => $reasons,
            'protectionRefs' => $refs,
        ];
    }
}
