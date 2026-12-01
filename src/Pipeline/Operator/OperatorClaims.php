<?php

declare(strict_types=1);

namespace App\Pipeline\Operator;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The runtime supplies a foreign registry. Running with an implicit empty
// registry would bypass the shared reservation check in a live installation.
#[Exclude]
final class OperatorClaims
{
    public const LEASE_SECONDS = 90;

    public function __construct(
        private readonly Connection $db,
        private readonly OperatorDirectory $operators,
        private readonly ForeignClaimRegistry $foreign,
        private readonly ?\Closure $clock = null,
    ) {}

    /** Reserve one exact host and case for public identity research. */
    public function acquireProvisional(string $itemRef, int $generation, string $holder, string $exactHost, string $findingRef): ClaimLease
    {
        $host = ExactHost::normalize($exactHost);
        if (trim($findingRef) === '') {
            throw new \InvalidArgumentException('A case reference is required.');
        }

        return $this->locked(function (\DateTimeImmutable $now) use ($itemRef, $generation, $holder, $host, $findingRef): ClaimLease {
            $this->requireNewGeneration($itemRef, $generation, $holder);
            $keys = ['finding:'.$findingRef, 'host:'.$host];
            $this->checkOverlap($keys);
            return $this->writeClaim($itemRef, $generation, $holder, $now, $keys);
        });
    }

    /**
     * The lead case is first. The remaining order comes from the frozen
     * candidate ledger. Only cases with their own passing decisions enter.
     * Known identities can be claimed directly. Pass the current lease when
     * promoting a provisional claim or replaying a sealed generation.
     *
     * @param non-empty-list<BundleCandidate> $candidates
     * @return array{itemRef: string, generation: int, members: array, excluded: array, memberHash: string, claimFence: int, claim: ClaimLease}
     */
    public function claimBundle(
        string $itemRef,
        int $generation,
        string $holder,
        array $candidates,
        ?EpcSepaList $countries,
        ?ClaimLease $current = null,
    ): array {
        $lead = $candidates[0] ?? throw new \InvalidArgumentException('A lead case is required.');
        if (($reason = $lead->exclusionReason()) !== null) {
            throw new ClaimConflict($reason, $lead->findingRef);
        }

        return $this->locked(function (\DateTimeImmutable $now) use ($itemRef, $generation, $holder, $candidates, $countries, $current, $lead): array {
            $owned = [];
            if ($current === null) {
                $this->requireNewGeneration($itemRef, $generation, $holder);
            } else {
                if ($current->itemRef !== $itemRef || $current->generation !== $generation || $current->holder !== $holder) {
                    throw new ClaimConflict('claim_stale');
                }
                $owned = $this->requireOwned($current, $now);
                if (!in_array('host:'.$lead->exactHost, $owned, true) || !in_array('finding:'.$lead->findingRef, $owned, true)) {
                    throw new ClaimConflict('claim_stale');
                }
            }

            $operator = $this->operators->resolve($lead->exactHost, $countries, $now);
            $this->requireEligible($operator);
            [$members, $excluded] = $this->selectMembers($candidates, $operator);
            $memberHash = hash('sha256', json_encode($members, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $keys = ['operator:'.$operator['operatorRef'], 'operator-identity:'.$operator['identityKey']];
            foreach (array_keys($operator['hostEvidence']) as $host) {
                $keys[] = 'host:'.$host;
            }
            foreach ($members as $member) {
                $keys[] = 'finding:'.$member['finding_id'];
            }
            sort($keys, SORT_STRING);
            $this->checkOverlap($keys, $current?->itemRef);

            $sealed = $this->bundleHeader($itemRef, $generation);
            if ($sealed) {
                if ($memberHash !== $sealed['member_hash'] || $operator['evidenceHash'] !== $sealed['evidence_hash']
                    || $lead->exactHost !== $sealed['lead_host'] || $keys !== $owned) {
                    throw new ClaimConflict('bundle_changed');
                }
                $claim = $current;
            } else {
                $binding = ['item_id' => $itemRef, 'generation' => $generation];
                foreach ($members as $member) {
                    $this->db->insert('pipeline_member', $binding + $member);
                }
                $this->db->insert('pipeline_bundle', $binding + [
                    'operator_id' => $operator['operatorRef'], 'operator_revision' => $operator['revision'],
                    'lead_host' => $lead->exactHost, 'country_list_ref' => $operator['countryListRef'],
                    'evidence_hash' => $operator['evidenceHash'],
                    'evidence_refs_json' => json_encode(['hosts' => $operator['hostEvidence'], 'seat' => $operator['seatEvidence']],
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    'member_hash' => $memberHash,
                    'created_at' => OperatorTime::stamp($now),
                ]);
                $claim = $this->writeClaim($itemRef, $generation, $holder, $now, $keys, $owned);
            }

            return ['itemRef' => $itemRef, 'generation' => $generation, 'members' => $members,
                'excluded' => $excluded, 'memberHash' => $memberHash, 'claimFence' => $claim->fence, 'claim' => $claim];
        });
    }

    /** Read an immutable generation for audit, including after claim release. */
    public function bundle(string $itemRef, int $generation): ?array
    {
        $bundle = $this->bundleHeader($itemRef, $generation);
        if (!$bundle) {
            return null;
        }
        $bundle['members'] = $this->db->fetchAllAssociative('SELECT finding_id, exact_host, decision_revision, snapshot_hash,
            original_hash, scope_ref, position FROM pipeline_member WHERE item_id = ? AND generation = ? ORDER BY position', [$itemRef, $generation]);
        $bundle['evidenceRefs'] = json_decode($bundle['evidence_refs_json'], true, 16, JSON_THROW_ON_ERROR);
        unset($bundle['evidence_refs_json']);

        return $bundle;
    }

    /** Check the current fence, operator evidence and foreign claim scope before work. */
    public function assertCurrent(ClaimLease $claim, bool $requireBundle = true): void
    {
        $this->locked(function (\DateTimeImmutable $now) use ($claim, $requireBundle): void {
            $keys = $this->requireOwned($claim, $now);
            $this->recheck($claim, $keys, $now, $requireBundle);
        });
    }

    /** Handoff to a named worker, or renew for the same holder with a new fence. */
    public function handoff(ClaimLease $claim, string $nextHolder): ClaimLease
    {
        return $this->transfer($claim, $nextHolder, null);
    }

    /** The runtime has reconciled the previous holder's attempts and protection ledger. */
    public function recover(ClaimLease $claim, string $nextHolder, string $reconciliationRef): ClaimLease
    {
        if (trim($reconciliationRef) === '') {
            throw new \InvalidArgumentException('A reconciliation reference is required.');
        }

        return $this->transfer($claim, $nextHolder, $reconciliationRef);
    }

    /** Finalize or abandon after resolving any external effects. */
    public function release(ClaimLease $claim, string $reason, ?string $reconciliationRef = null): void
    {
        if (trim($reason) === '' || ($reconciliationRef !== null && trim($reconciliationRef) === '')) {
            throw new \InvalidArgumentException('A claim release reason is required.');
        }

        $this->locked(function (\DateTimeImmutable $now) use ($claim, $reason, $reconciliationRef): void {
            $this->requireOwned($claim, $now, $reconciliationRef !== null);
            $this->db->executeStatement('UPDATE pipeline_claim SET released_at = ?, reason = ?,
                    reconciliation_ref = COALESCE(?, reconciliation_ref)
                WHERE item_id = ? AND generation = ? AND released_at IS NULL',
                [OperatorTime::stamp($now), $reason, $reconciliationRef, $claim->itemRef, $claim->generation]);
        });
    }

    private function transfer(ClaimLease $claim, string $holder, ?string $receipt): ClaimLease
    {
        if (trim($holder) === '') {
            throw new \InvalidArgumentException('A claim holder is required.');
        }

        return $this->locked(function (\DateTimeImmutable $now) use ($claim, $holder, $receipt): ClaimLease {
            $keys = $this->requireOwned($claim, $now, $receipt !== null);
            $this->recheck($claim, $keys, $now);
            return $this->writeClaim($claim->itemRef, $claim->generation, $holder, $now, $keys, $keys, $receipt);
        });
    }

    private function recheck(ClaimLease $claim, array $keys, \DateTimeImmutable $now, bool $requireBundle = false): void
    {
        $bundle = $this->bundleHeader($claim->itemRef, $claim->generation);
        if ($bundle) {
            $countries = $bundle['country_list_ref'] === null ? null : EpcSepaList::load($bundle['country_list_ref']);
            $operator = $this->operators->resolve($bundle['lead_host'], $countries, $now);
            $this->requireEligible($operator);
            if ($operator['evidenceHash'] !== $bundle['evidence_hash']) {
                throw new ClaimConflict('operator_changed');
            }
        } elseif ($requireBundle) {
            throw new ClaimConflict('bundle_required');
        }

        $this->checkOverlap($keys, $claim->itemRef);
    }

    private function requireEligible(array $operator): void
    {
        if ($operator['scopeState'] === 'hold_host_conflict') {
            throw new ClaimConflict('hold_overlap', $operator['conflictingHost']);
        }
        if ($operator['scopeState'] !== 'eligible') {
            throw new ClaimConflict($operator['scopeState']);
        }
    }

    private function selectMembers(array $candidates, array $operator): array
    {
        $members = $excluded = $seen = [];
        foreach ($candidates as $candidate) {
            $finding = $candidate->findingRef;
            if (isset($seen[$finding])) {
                throw new \InvalidArgumentException('Duplicate candidate reference.');
            }
            $seen[$finding] = true;
            $reason = $candidate->exclusionReason();
            if ($reason === null && !isset($operator['hostEvidence'][$candidate->exactHost])) {
                $reason = 'operator_scope';
            }
            if ($reason !== null) {
                $excluded[] = ['findingRef' => $finding, 'reasonCode' => $reason];
                continue;
            }

            // Fixed lexical key order for the canonical hash. The list order
            // remains significant, as do the original byte hashes.
            $members[] = ['decision_revision' => $candidate->decisionRevision, 'exact_host' => $candidate->exactHost,
                'finding_id' => $finding, 'original_hash' => $candidate->originalHash, 'position' => count($members),
                'scope_ref' => $candidate->scopeRef, 'snapshot_hash' => $candidate->snapshotHash];
        }

        return [$members, $excluded];
    }

    private function bundleHeader(string $itemRef, int $generation): array|false
    {
        return $this->db->fetchAssociative('SELECT * FROM pipeline_bundle WHERE item_id = ? AND generation = ?', [$itemRef, $generation]);
    }

    private function checkOverlap(array $keys, ?string $ownItem = null): void
    {
        $local = $this->db->fetchAssociative('SELECT resource_key FROM pipeline_claim
            WHERE released_at IS NULL AND resource_key IN (?) AND item_id <> ?
            ORDER BY resource_key LIMIT 1', [$keys, $ownItem ?? ''], [ArrayParameterType::STRING]);
        if ($local) {
            throw new ClaimConflict('hold_overlap', $local['resource_key']);
        }
        if (($foreign = $this->foreign->conflict($keys)) !== null) {
            throw new ClaimConflict('hold_overlap', $foreign);
        }
    }

    private function requireNewGeneration(string $itemRef, int $generation, string $holder): void
    {
        if (trim($itemRef) === '' || trim($holder) === '' || $generation < 1) {
            throw new \InvalidArgumentException('An item, positive generation and holder are required.');
        }
        if ($this->db->fetchOne('SELECT 1 FROM pipeline_claim WHERE item_id = ? AND released_at IS NULL LIMIT 1', [$itemRef])) {
            throw new ClaimConflict('hold_overlap', $itemRef);
        }
        $latest = $this->db->fetchOne('SELECT MAX(generation) FROM pipeline_claim WHERE item_id = ?', [$itemRef]);
        if ($latest !== null && $generation <= (int) $latest) {
            throw new ClaimConflict('claim_stale');
        }
    }

    /** @return list<string> */
    private function requireOwned(ClaimLease $claim, \DateTimeImmutable $now, bool $allowExpired = false): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT resource_key, holder, generation, fence, lease_until FROM pipeline_claim
            WHERE item_id = ? AND released_at IS NULL ORDER BY resource_key', [$claim->itemRef]);
        if ($rows === []) {
            throw new ClaimConflict('claim_stale');
        }
        $stamp = OperatorTime::stamp($now);
        $keys = [];
        foreach ($rows as $row) {
            if ($row['holder'] !== $claim->holder || (int) $row['generation'] !== $claim->generation || (int) $row['fence'] !== $claim->fence) {
                throw new ClaimConflict('claim_stale');
            }
            if (!$allowExpired && $row['lease_until'] <= $stamp) {
                throw new ClaimConflict('lease_expired');
            }
            $keys[] = $row['resource_key'];
        }

        return $keys;
    }

    private function writeClaim(
        string $itemRef,
        int $generation,
        string $holder,
        \DateTimeImmutable $now,
        array $keys,
        array $owned = [],
        ?string $receipt = null,
    ): ClaimLease {
        $fence = (int) $this->db->fetchOne('SELECT MAX(fence) FROM pipeline_claim WHERE item_id = ?', [$itemRef]) + 1;
        $leaseUntil = $now->modify('+'.self::LEASE_SECONDS.' seconds');
        $stamp = OperatorTime::stamp($now);
        $data = ['holder' => $holder, 'fence' => $fence, 'lease_until' => OperatorTime::stamp($leaseUntil)];
        if ($owned !== []) {
            $this->db->executeStatement('UPDATE pipeline_claim SET holder = ?, fence = ?, lease_until = ?, handed_at = ?,
                    reconciliation_ref = COALESCE(?, reconciliation_ref)
                WHERE item_id = ? AND generation = ? AND released_at IS NULL',
                [$holder, $fence, $data['lease_until'], $stamp, $receipt, $itemRef, $generation]);
        }
        foreach (array_diff($keys, $owned) as $key) {
            $this->db->insert('pipeline_claim', $data + ['resource_key' => $key, 'item_id' => $itemRef,
                'generation' => $generation, 'acquired_at' => $stamp, 'reconciliation_ref' => $receipt]);
        }

        return new ClaimLease($itemRef, $generation, $holder, $fence, $leaseUntil);
    }

    private function locked(callable $operation): mixed
    {
        if ($this->db->isTransactionActive() || !$this->db->isAutoCommit()) {
            throw new \LogicException('Operator claims must own the transaction under the shared registry lock.');
        }

        return $this->foreign->synchronized(function () use ($operation) {
            $this->db->beginTransaction();
            try {
                // Take the SQLite writer lock before any reads. No provider
                // work can run in this short transaction.
                $this->db->executeStatement('UPDATE pipeline_claim SET fence = fence WHERE id = 0');
                $now = $this->clock === null ? new \DateTimeImmutable() : ($this->clock)();
                $result = $operation($now);
                $this->db->commit();

                return $result;
            } catch (\Throwable $error) {
                if ($this->db->isTransactionActive()) {
                    $this->db->rollBack();
                } else {
                    // A busy COMMIT can finish the DBAL transaction while
                    // SQLite still holds it. Roll back at the driver level.
                    $native = $this->db->getNativeConnection();
                    if ($native instanceof \PDO) {
                        if ($native->inTransaction()) {
                            $native->rollBack();
                        }
                    } else {
                        $this->db->close();
                    }
                }
                throw $error;
            }
        });
    }
}
