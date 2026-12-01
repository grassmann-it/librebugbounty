<?php

namespace App\Service;

use App\Doctrine\SqliteConnection;
use App\Dto\ReviewQueueView;
use App\Entity\Evidence;
use App\Entity\Finding;
use App\Entity\FindingClaim;
use App\Entity\HttpObservation;
use App\Entity\RetestRun;
use App\Entity\FindingReviewAcknowledgement;
use App\Entity\FindingAssessmentReset;
use App\Entity\FindingAssessmentCancellation;
use App\Pipeline\FindingState\RetestReviewState;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Cache\CacheInterface;

/** Reads an unresolved review supply; GET never creates work or changes a case. */
final class ReviewQueueService
{
    private readonly SettingsService $settings;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EvidenceStorageInterface $storage,
        private readonly FindingDetailService $detail,
        private readonly FindingService $findings,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly ReviewNoticeService $notices,
        private readonly ?CribrumClaimService $claims = null,
        private readonly ?ReportProjectionService $reports = null,
        private readonly ?CribrumReviewSelectionService $selection = null,
        ?SettingsService $settings = null,
        private readonly ?ReviewContactHandoff $contactHandoff = null,
        private readonly ?CacheItemPoolInterface $cache = null,
    ) {
        $this->settings = $settings ?? new SettingsService($entityManager);
    }

    /** @param array<string, mixed> $query */
    public function get(array $query, ?string $currentId = null, bool $explicitReview = false, ?int $cursorRank = null): ReviewQueueView
    {
        return $this->project($query, $currentId, $explicitReview, $this->rankedSupply($query, $currentId), $cursorRank);
    }

    /** The footer cache argument is retained for existing callers. */
    public function readyCount(?CacheInterface $legacyFooterCache = null): int
    {
        return count($this->supply()['ready']);
    }

    public function overdueCount(?\DateTimeImmutable $now = null): int
    {
        $connection = $this->entityManager->getConnection();
        if (!ReviewDispositionService::available($connection)) {
            return 0;
        }

        // A scheduled retry remains outstanding until the worker takes it.
        // E5 confirmation expires automatically and creates no overdue work.
        return (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM finding_review_disposition rd JOIN finding f ON f.id = rd.finding_id
             WHERE rd.state = 'deferred' AND rd.retry_state = 'pending' AND rd.due_at < ?
               AND f.status NOT IN ('discarded', 'duplicate')
               AND (f.manual_assessment IS NULL OR f.manual_assessment <> 'discarded')
               AND ".FindingWorkPolicy::checksAllowedSql($connection),
            [($now ?? new \DateTimeImmutable())->format('Y-m-d H:i:s')],
        );
    }

    /** Upcoming projections share one queue scan; they never alter navigation. */
    public function preview(array $query, int $limit = 5, ?string $exclude = null): array
    {
        return $this->previewBatch($query, $limit, $exclude)['cards'];
    }

    public function previewBatch(array $query, int $limit, ?string $exclude): array
    {
        $supply = $this->rankedSupply($query, $exclude);
        $views = [];
        $end = null;
        for ($i = 0; $i < min(10, max(1, $limit)); ++$i) {
            $view = $this->project($query, null, false, $supply, exclude: $exclude);
            if ($view->detail === null) {
                $end = $view;
                break;
            }
            $views[] = $view;
            $query['after'] = $view->detail->finding->getId();
            $query['after_rank'] = (string) $view->cursorRank;
            unset($query['evidence'], $query['card']);
            if ($view->remaining <= 1) {
                $end = $this->project($query, null, false, $supply, exclude: $exclude);
                break;
            }
        }
        return ['cards' => $views, 'end' => $end];
    }

    private function project(array $query, ?string $currentId, bool $explicitReview, array $supply, ?int $cursorRank = null, ?string $exclude = null): ReviewQueueView
    {
        [$kind, $images, $after, $afterRank] = $this->filters($query);
        $trail = is_string($query['trail'] ?? null) ? $query['trail'] : null;
        $card = $explicitReview ? $currentId : null;
        $connection = $this->entityManager->getConnection();
        $lastReviewedId = $query['reviewed'] ?? null;
        if ($lastReviewedId !== null && (!is_string($lastReviewedId) || !Uuid::isValid($lastReviewedId))) {
            throw new \InvalidArgumentException('Ungültiger zuletzt bewerteter Fall.');
        }
        if ($lastReviewedId !== null && $connection->fetchOne('SELECT id FROM finding WHERE id = ?', [$lastReviewedId]) === false) {
            $lastReviewedId = null;
        }
        [$candidates, $ready, $noticesAvailable, $ranks, $fingerprints] = $supply;
        $now = new \DateTimeImmutable();

        $anchor = $after === null ? null : $this->position($after, $candidates, $afterRank ?? $ranks[$after] ?? 0);
        if ($after !== null && $anchor === null && !$explicitReview) {
            throw new \InvalidArgumentException('Der Ausgangsfall ist nicht mehr vorhanden. Den Review-Vorrat bitte neu öffnen.');
        }
        $afterRank ??= $anchor['skip_rank'] ?? null;
        if ($anchor !== null) {
            $anchor['skip_rank'] = $afterRank;
        }
        $anchorKey = $anchor === null ? null : self::orderKey($anchor);
        $counts = ['all' => 0, 'inconclusive' => 0, 'error' => 0, 'unchecked' => 0, 'ready' => 0, 'missing' => 0, 'changed' => 0];
        $filtered = [];
        $remaining = [];
        $eligible = false;
        foreach ($candidates as $candidate) {
            $candidateKind = $candidate['result'] ?? 'unchecked';
            $independentNotice = $candidate['independent_notice'] ?? false;
            $hasImage = isset($ready[$candidate['id']]);
            ++$counts['all'];
            if (array_key_exists($candidateKind, $counts)) { ++$counts[$candidateKind]; }
            if ($independentNotice) { ++$counts['changed']; }
            ++$counts[$hasImage ? 'ready' : 'missing'];
            if ($candidate['id'] === $currentId) {
                $eligible = true;
            }
            if (!self::matches($candidate, $hasImage, $kind, $images)) {
                continue;
            }
            $filtered[] = $candidate;
            // A skip can move its own anchor past the saved cursor. Allow it
            // later in the round, once another case comes first.
            if ($candidate['id'] !== $exclude && ($anchorKey === null || self::orderKey($candidate) > $anchorKey)
                && ($remaining !== [] || $candidate['id'] !== $after)) {
                $remaining[] = $candidate;
            }
        }
        $id = $currentId ?? ($remaining[0]['id'] ?? null);
        $position = $id === null ? null : $this->position($id, $candidates, $ranks[$id] ?? 0);
        // A reopened card can have a newer live rank than the cursor saved in
        // the trail. Keep the live count for display and the old rank for navigation.
        $skipRank = $position['skip_rank'] ?? 0;
        if ($position !== null) {
            $position['skip_rank'] = $cursorRank ?? $skipRank;
        }
        // Capture the state before hydrating the card. An observation arriving
        // during rendering makes this token stale rather than authorizing a
        // decision about unseen data.
        // Reuse the snapshot that determined the skip rank, when it exists.
        $stateFingerprint = $id === null ? '' : ($fingerprints[$id] ?? SqliteConnection::readTransactional($connection, fn () => $this->fingerprint($id)));
        $currentDetail = $id === null || !$this->exists($id) ? null : $this->detail->get($id, true);
        $reviewDueAt = $currentDetail?->finding->getFixedReviewDueAt();
        $expired = RetestReviewState::deadlineExpired($reviewDueAt, $now);
        $currentNotice = $currentDetail?->notice;
        $selectionView = $currentDetail === null || $this->selection === null ? null : $this->selection->view($currentDetail->finding);
        $claims = $selectionView['rows'] ?? ($currentDetail === null ? [] : $this->claimsFor($currentDetail->finding));
        // An empty selection binding is valid even when legacy HTTP captures exist.
        $claimObservationId = $selectionView !== null
            ? $selectionView['observationId']
            : ($currentDetail === null ? null : $this->claimObservationId($currentDetail->finding));
        $selectedEvidenceId = null;
        if ($currentDetail !== null) {
            foreach ($currentDetail->screenshots as $screenshot) {
                if ($screenshot['available']) {
                    $selectedEvidenceId ??= $screenshot['evidence']->getId();
                }
                if (is_string($query['evidence'] ?? null) && $query['evidence'] === $screenshot['evidence']->getId()) {
                    $selectedEvidenceId = $query['evidence'];
                    break;
                }
            }
            $firstScreenshot = $currentDetail->screenshots[0] ?? null;
            $selectedEvidenceId ??= $firstScreenshot === null ? null : $firstScreenshot['evidence']->getId();
        }

        // Advisory only: use the SAME cursor as the next action, including a
        // card reopened via Back. Never hydrate upcoming cases or open a trail.
        $preloadImages = [];
        if ($position !== null && $currentDetail !== null) {
            $cursor = self::orderKey($position);
            $upcoming = array_slice(array_values(array_filter($filtered,
                static fn (array $candidate): bool => $candidate['id'] !== $id && self::orderKey($candidate) > $cursor,
            )), 0, $this->settings->getReviewPreloadCount());
            foreach ($upcoming as $candidate) {
                $shot = $ready[$candidate['id']] ?? null;
                if ($shot === null) { continue; }
                $path = str_replace('\\', '/', $shot['file_path']);
                if (str_starts_with($path, 'storage/artifacts/')) {
                    $path = substr($path, strlen('storage/artifacts/'));
                }
                $preloadImages[] = [
                    'evidenceId' => $shot['id'],
                    'url' => '/artifacts/'.implode('/', array_map('rawurlencode', explode('/', $path))),
                    'sha256' => $shot['sha256'] ?? '',
                ];
            }
        }

        return new ReviewQueueView(
            detail: $currentDetail,
            kind: $kind,
            images: $images,
            counts: $counts,
            total: count($filtered),
            remaining: count($remaining),
            nextPath: $this->path($kind, $images, $id ?? $after, null, $trail, afterRank: $position['skip_rank'] ?? $afterRank),
            restartPath: $this->path($kind, $images),
            currentPath: $this->path($kind, $images, $after, is_string($query['evidence'] ?? null) && $query['evidence'] === $selectedEvidenceId ? $selectedEvidenceId : null, $trail, $card, $afterRank),
            after: $after,
            eligible: $expired
                ? ($currentNotice?->observations ?? []) !== []
                : ($currentId === null ? $currentDetail !== null : ($eligible || $explicitReview)),
            lastReviewedId: $lastReviewedId,
            stateFingerprint: $stateFingerprint,
            selectedEvidenceId: $selectedEvidenceId,
            notice: ($currentNotice?->observations ?? []) !== [],
            triggeringObservations: $currentNotice?->observations ?? [],
            lastAcknowledgedAt: $currentNotice?->lastAcknowledgedAt,
            baselineKnown: $currentNotice?->baselineKnown ?? true,
            noticesAvailable: $noticesAvailable,
            preloadImages: $preloadImages,
            claims: $claims,
            claimObservationId: $claimObservationId,
            afterRank: $afterRank,
            skipRank: $skipRank,
            cursorRank: $position['skip_rank'] ?? 0,
        );
    }

    private function supply(): array
    {
        return $this->supplyForRevision($this->supplyRevision());
    }

    private function supplyRevision(): ?string
    {
        $connection = $this->entityManager->getConnection();
        if ($this->cache === null || $connection->isTransactionActive() || !$connection->fetchOne("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'review_supply_revision'")) {
            return null;
        }

        return $connection->fetchOne('SELECT revision FROM review_supply_revision') ?: null;
    }

    private function supplyForRevision(?string $revision): array
    {
        if ($revision === null) {
            return $this->loadSupply();
        }

        // The revision changes in the transaction publishing the evidence or
        // decision. An overlapping reader can only cache under the old key.
        $item = $this->cache->getItem('review.supply');
        $cached = $item->get();
        if ($item->isHit() && $cached['revision'] === $revision && $cached['validUntil'] > time()) {
            return $cached['supply'];
        }
        $supply = $this->loadSupply($cached['supply']['checks'] ?? []);
        $validUntil = min([time(), ...array_column($supply['checks'], 0)]) + 5;
        foreach ($supply['candidates'] as $candidate) {
            if (($candidate['fixed_review_due_at'] ?? null) !== null && $candidate['result'] !== 'changed') {
                $validUntil = min($validUntil, (new \DateTimeImmutable($candidate['fixed_review_due_at']))->getTimestamp());
            }
        }
        $this->cache->save($item->set(['revision' => $revision, 'supply' => $supply, 'validUntil' => $validUntil])->expiresAfter(5));
        return $supply;
    }

    private function loadSupply(array $previousChecks = []): array
    {
        $connection = $this->entityManager->getConnection();
        [$candidates, $noticesAvailable, $skips, $paths] = SqliteConnection::readTransactional($connection, $this->scanSupply(...));
        $ready = [];
        $checks = [];
        $checkedAt = time();
        foreach ($paths as $path) {
            if (isset($ready[$path['finding_id']])) continue;
            $file = $path['file_path'];
            $key = $path['id'].'|'.$file.'|'.$path['sha256'];
            $previous = $previousChecks[$key] ?? null;
            $checks[$key] = $previous !== null && $previous[0] > $checkedAt - 5
                ? $previous : [$checkedAt, $this->storage->exists($file)];
            if ($checks[$key][1]) $ready[$path['finding_id']] = $path;
        }

        return compact('candidates', 'ready', 'noticesAvailable', 'skips', 'checks');
    }

    private function scanSupply(): array
    {
        $connection = $this->entityManager->getConnection();
        $now = new \DateTimeImmutable();
        $candidates = $connection->fetchAllAssociative(
            $this->candidatesSql(),
            ['now' => $now->format('Y-m-d H:i:s')],
        );
        $candidates = array_column($candidates, null, 'id');
        $noticesAvailable = $this->notices->available();
        $notices = $this->notices->forFindings();
        $noticeIds = array_keys(array_filter($notices, static fn ($notice): bool => $notice->observations !== []));
        if ($noticeIds !== []) {
            foreach ($connection->fetchAllAssociative('SELECT id, created_at, fixed_review_due_at FROM finding WHERE id IN (SELECT value FROM json_each(?))', [json_encode($noticeIds, JSON_THROW_ON_ERROR)]) as $candidate) {
                if ($candidate['fixed_review_due_at'] !== null && isset($candidates[$candidate['id']])) {
                    $candidates[$candidate['id']]['independent_notice'] = true;
                } else {
                    $candidates[$candidate['id']] = $candidate + ['result' => 'changed'];
                }
            }
        }
        $skips = [];
        if (ReviewDispositionService::available($connection)) {
            foreach ($connection->iterateAssociative('SELECT finding_id, context_fingerprint, skip_count FROM finding_review_skip') as $row) {
                $skips[$row['finding_id']][$row['context_fingerprint']] = (int) $row['skip_count'];
            }
        }
        // All evidence paths are read together. Only the displayed case receives
        // its full entity/detail projection; job status cannot prove file presence.
        $candidateIds = array_column($candidates, 'id');
        $paths = $candidateIds === [] ? [] : $connection->fetchAllAssociative(
            'SELECT id, finding_id, file_path, sha256 FROM evidence WHERE kind = ? AND file_path IS NOT NULL AND file_path <> ? AND finding_id IN (SELECT value FROM json_each(?)) ORDER BY created_at DESC, id DESC',
            ['screenshot', '', json_encode($candidateIds, JSON_THROW_ON_ERROR)],
        );
        return [$candidates, $noticesAvailable, $skips, $paths];
    }

    private function rankedSupply(array $query, ?string $currentId): array
    {
        [$kind, $images, $after, $afterRank] = $this->filters($query);
        ['candidates' => $candidates, 'ready' => $ready, 'noticesAvailable' => $noticesAvailable, 'skips' => $skips] = $this->supply();
        $ids = [];
        foreach (array_intersect_key($candidates, $skips) as $id => $candidate) {
            if ($id === $currentId || $id === $after || self::matches($candidate, isset($ready[$id]), $kind, $images)) {
                $ids[] = $id;
            }
        }
        if ($after !== null && $afterRank === null && isset($skips[$after])) $ids[] = $after;
        if ($currentId !== null && isset($skips[$currentId])) $ids[] = $currentId;
        $connection = $this->entityManager->getConnection();
        $fingerprints = [];
        // Keep observation bodies bounded in memory and release each read
        // snapshot before processing the next group.
        foreach (array_chunk(array_unique($ids), 40) as $batch) {
            $fingerprints += SqliteConnection::readTransactional($connection, fn () => $this->fingerprints($batch));
        }
        $ranks = [];
        foreach ($fingerprints as $id => $fingerprint) {
            $ranks[$id] = $skips[$id][$fingerprint] ?? 0;
        }
        foreach ($candidates as $id => &$candidate) {
            $candidate['skip_rank'] = $ranks[$id] ?? 0;
        }
        unset($candidate);
        uasort($candidates, static fn (array $a, array $b): int => self::orderKey($a) <=> self::orderKey($b));
        return [$candidates, $ready, $noticesAvailable, $ranks, $fingerprints];
    }

    private static function matches(array $candidate, bool $hasImage, string $kind, string $images): bool
    {
        return ($kind === 'all' || $kind === ($candidate['result'] ?? 'unchecked') || ($kind === 'changed' && ($candidate['independent_notice'] ?? false)))
            && ($images !== 'ready' || $hasImage) && ($images !== 'missing' || !$hasImage);
    }

    private static function orderKey(array $position): array
    {
        return [$position['skip_rank'], $position['created_at'], $position['id']];
    }

    private function position(string $id, array $candidates, int $rank): ?array
    {
        if (isset($candidates[$id])) {
            return $candidates[$id];
        }
        $row = $this->entityManager->getConnection()->fetchAssociative('SELECT created_at, id FROM finding WHERE id = ?', [$id]);

        return $row === false ? null : $row + ['skip_rank' => $rank];
    }

    /** @return list<array<string,mixed>> */
    private function claimsFor(Finding $finding): array
    {
        if ($this->claims === null || !CribrumClaimService::available($this->entityManager->getConnection())) return [];
        $rows = [];
        foreach ($this->claims->currentClaims($finding) as $claim) {
            $rows[$claim->claim] = [
                'claim' => $claim->claim,
                'state' => $claim->state,
                'reportSelected' => $claim->reportSelected,
                'revision' => $claim->revision,
                'source' => $claim->source,
                'severity' => $claim->severity,
                'suggestedState' => null,
                'score' => null,
                'reasons' => [],
                'ruleIds' => [],
            ];
        }
        $observation = $this->entityManager->getRepository(HttpObservation::class)->findOneBy(
            ['finding' => $finding],
            ['createdAt' => 'DESC'],
        );
        $classification = $observation?->getClassification() ?? null;
        foreach (is_array($classification['suggestions'] ?? null) ? $classification['suggestions'] : [] as $suggestion) {
            if (!is_array($suggestion) || !is_string($suggestion['claim'] ?? null) || !is_string($suggestion['state'] ?? null)) continue;
            $claim = $suggestion['claim'];
            $row = $rows[$claim] ?? [
                'claim' => $claim, 'state' => null, 'reportSelected' => false, 'revision' => 0,
                'source' => null, 'severity' => null, 'suggestedState' => null, 'score' => null,
                'reasons' => [], 'ruleIds' => [],
            ];
            $row['suggestedState'] = $suggestion['state'];
            $row['score'] = is_int($suggestion['score'] ?? null) ? $suggestion['score'] : null;
            $row['reasons'] = is_array($suggestion['reasons'] ?? null) ? array_values(array_filter($suggestion['reasons'], 'is_string')) : [];
            $row['ruleIds'] = is_array($suggestion['ruleIds'] ?? null) ? array_values(array_filter($suggestion['ruleIds'], 'is_string')) : [];
            $rows[$claim] = $row;
        }
        ksort($rows);
        return array_values($rows);
    }

    private function claimObservationId(Finding $finding): ?string
    {
        $observation = $this->entityManager->getRepository(HttpObservation::class)->findOneBy(
            ['finding' => $finding],
            ['createdAt' => 'DESC'],
        );

        return $observation?->getId();
    }

    /** @param list<array{claim:string,state:string,report:bool,revision:?int}> $decisions */
    private function applyClaimDecisions(Finding $finding, string $assessment, array $decisions): void
    {
        if ($this->claims === null || !CribrumClaimService::available($this->entityManager->getConnection())) return;
        $current = [];
        foreach ($this->claims->currentClaims($finding) as $claim) $current[$claim->claim] = $claim;
        if ($decisions === []) {
            // A case-wide confirmation is not adoption of every classifier claim.
            if ($assessment !== 'fixed') return;
            foreach ($current as $claim) {
                $open = in_array($claim->state, ['observed', 'suspected', 'confirmed'], true);
                if ($assessment === 'fixed' && !$open) continue;
                $decisions[] = [
                    'claim' => $claim->claim,
                    'state' => $assessment === 'fixed' ? 'resolved' : $claim->state,
                    'report' => $assessment === 'fixed' ? false : $claim->reportSelected,
                    'revision' => $claim->revision,
                ];
            }
        }
        foreach ($decisions as $decision) {
            $claimName = $decision['claim'];
            $state = $decision['state'];
            if ($assessment === 'fixed' && in_array($state, ['observed', 'suspected', 'confirmed'], true)) $state = 'resolved';
            if ($state === '') continue;
            $existing = $current[$claimName] ?? null;
            $reportSelected = $decision['report'] && !in_array($state, ['rejected', 'resolved', 'stale'], true);
            if ($existing !== null && $existing->state === $state && $existing->reportSelected === $reportSelected) {
                if (isset($decision['revision']) && $decision['revision'] !== $existing->revision) {
                    throw new \UnexpectedValueException('Cribrum claim revision changed.');
                }
                // Unchanged form defaults retain their original owner and evidence.
                continue;
            }
            $boundManual = isset(FindingClaim::MANUAL_REPORT_TYPES[$claimName]);
            $this->claims->apply(
                $finding,
                $claimName,
                $state,
                $reportSelected,
                'manual',
                [],
                'Review assessment decision',
                $boundManual ? $existing?->observationId : null,
                $existing?->severity,
                $decision['revision'] ?? $existing?->revision,
                $boundManual ? $existing?->evidenceSpan : null,
            );
        }
    }

    /** @return array{string, string, ?string, ?int} */
    public function filters(array $query): array
    {
        $kind = $query['kind'] ?? 'all';
        $images = $query['images'] ?? 'ready';
        $after = $query['after'] ?? null;
        if (!is_string($kind) || !in_array($kind, ['all', 'inconclusive', 'error', 'unchecked', 'changed'], true)
            || !is_string($images) || !in_array($images, ['ready', 'all', 'missing'], true)
            || ($after !== null && (!is_string($after) || ($after !== '' && !Uuid::isValid($after))))
        ) {
            throw new \InvalidArgumentException('Ungültige Review-Auswahl.');
        }

        $after = $after === '' ? null : $after;
        $afterRank = self::parseAfterRank($query['after_rank'] ?? null);
        if ($afterRank !== null && $after === null) {
            throw new \InvalidArgumentException('Ungültige Review-Auswahl.');
        }

        return [$kind, $images, $after, $afterRank];
    }

    public static function parseAfterRank(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $rank = is_string($value) || is_int($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
        if ($rank === false) {
            throw new \InvalidArgumentException('Ungültige Review-Auswahl.');
        }

        return $rank;
    }

    public function path(string $kind, string $images, ?string $after = null, ?string $evidence = null, ?string $trail = null, ?string $card = null, ?int $afterRank = null): string
    {
        $query = [];
        if ($kind !== 'all') {
            $query['kind'] = $kind;
        }
        if ($images !== 'ready') {
            $query['images'] = $images;
        }
        if ($after !== null) {
            $query['after'] = $after;
            if ($afterRank !== null) {
                $query['after_rank'] = $afterRank;
            }
        }
        if ($evidence !== null) {
            $query['evidence'] = $evidence;
        }
        if ($trail !== null) { $query['trail'] = $trail; }
        if ($card !== null) { $query['card'] = $card; }

        return '/review'.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    public function contextToken(string $id, string $fingerprint): string
    {
        // The CSRF manager signs this exact state with the current session. A
        // client cannot forge a fresh context after an intervening decision/run.
        return $fingerprint.':'.$this->csrf->getToken('review_context_'.$id.'_'.$fingerprint)->getValue();
    }

    /** @throws \UnexpectedValueException when the displayed state changed */
    public function assess(string $id, string $assessment, ?string $reason, ?string $observationId, ?string $evidenceId, string $contextToken, bool $explicitReview = false, array $claimDecisions = [], ?array $claimSelection = null, ?array $receipt = null, bool|int|null $contactBoard = null): string
    {
        if (!in_array($assessment, ['confirmed', 'fixed', 'discarded', 'keep', 'acknowledge_waf_block', 'acknowledge_change'], true) || !in_array($reason, [null, 'duplicate'], true)
            || ($assessment !== 'discarded' && $reason !== null)
        ) {
            throw new \InvalidArgumentException('Ungültige Bewertung oder ungültiger Verwerfungsgrund.');
        }
        [$fingerprint, $token] = array_pad(explode(':', $contextToken, 2), 2, '');
        $validContext = $this->csrf->isTokenValid(new CsrfToken('review_context_'.$id.'_'.$fingerprint, $token));
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            // Acquire SQLite's writer lock before reading the decision boundary.
            // Competing POSTs wait and then revalidate; a stale managed entity
            // must not silently replace the newly committed manual assessment.
            if ($connection->executeStatement('UPDATE finding SET id = id WHERE id = ?', [$id]) !== 1) {
                throw new \UnexpectedValueException('Der Fall ist nicht mehr vorhanden.');
            }
            if ($receipt !== null && ($saved = $this->matchingReceipt($id, $receipt)) !== null) {
                $connection->commit();
                return $saved['fingerprint'];
            }
            if (!$validContext || ReviewDispositionService::isDeferred($connection, $id)) {
                throw new \UnexpectedValueException('Der Fall oder seine letzte Beobachtung hat sich geändert. Bitte die angezeigten Daten erneut prüfen.');
            }
            $finding = $this->findings->getFindingOrFail($id);
            $this->entityManager->refresh($finding);
            $now = new \DateTimeImmutable();
            if (RetestReviewState::deadlineExpired($finding->getFixedReviewDueAt(), $now)
                && !in_array($assessment, ['acknowledge_change', 'acknowledge_waf_block'], true)) {
                throw new \UnexpectedValueException(RetestReviewState::EXPIRED_MESSAGE);
            }
            if (!hash_equals($this->fingerprint($id), $fingerprint)
                || (!$explicitReview && $connection->fetchOne('SELECT id FROM ('.$this->candidatesSql().') c WHERE c.id = :id', [
                'id' => $id,
                'now' => $now->format('Y-m-d H:i:s'),
            ]) === false && ($this->notices->get($id)?->observations ?? []) === [])) {
                throw new \UnexpectedValueException('Der Fall oder seine letzte Beobachtung hat sich geändert. Bitte die angezeigten Daten erneut prüfen.');
            }
            $selectionPlan = null;
            if ($claimSelection !== null && $assessment === 'confirmed') {
                if ($this->selection === null) throw new \UnexpectedValueException('Die Schwachstellen-Auswahl ist nicht verfügbar.');
                $selectionPlan = $this->selection->prepare($finding, $claimSelection['version'], $claimSelection['observation'], $claimSelection['rows']);
            }
            if ($evidenceId !== null) {
                $evidence = $connection->fetchAssociative('SELECT kind, file_path FROM evidence WHERE id = ? AND finding_id = ?', [$evidenceId, $id]);
                if ($evidence === false) {
                    throw new \InvalidArgumentException('Der gewählte Beleg gehört nicht zu diesem Fall.');
                }
                if ($evidence['kind'] === 'screenshot' && ($evidence['file_path'] === null || !$this->storage->exists($evidence['file_path']))) {
                    throw new \UnexpectedValueException('Der gewählte Screenshot ist inzwischen nicht mehr lesbar. Bitte die Bewertungsgrundlage erneut prüfen.');
                }
            }
            if (in_array($assessment, ['acknowledge_change', 'acknowledge_waf_block'], true)) {
                $observations = $this->notices->get($id)?->observations ?? [];
                if ($assessment === 'acknowledge_waf_block') {
                    $this->acknowledgeWafNotices($finding, $observations, true);
                }
                $classificationChanges = array_values(array_filter($observations, static fn (array $entry): bool => $entry['reason'] === 'classification_changed'));
                $semantic = $classificationChanges[0] ?? null;
                if ($semantic !== null) {
                    // Semantic acknowledgements must never replace the retest
                    // baseline or the evidence reference of a keep decision.
                    $ack = new FindingReviewAcknowledgement(
                        $finding,
                        'semantic:'.$id,
                        $finding->getManualAssessment() ?? 'observed',
                        ['__report_semantic' => json_encode($semantic['after'], JSON_THROW_ON_ERROR)],
                        [$semantic['id']],
                    );
                    $this->entityManager->persist($ack);
                    $this->entityManager->flush();
                } elseif ($assessment === 'acknowledge_change') {
                    throw new \InvalidArgumentException('Kein offener Klassifikationshinweis vorhanden.');
                }
            } elseif ($assessment === 'keep') {
                $notice = $this->notices->get($id);
                $resumed = ReviewDispositionService::available($connection) && (bool) $connection->fetchOne("SELECT 1 FROM finding_review_disposition WHERE finding_id = ? AND state = 'active'", [$id]);
                if ($finding->getManualAssessment() === null || (($notice === null || $notice->observations === []) && !$resumed)) {
                    throw new \InvalidArgumentException('Ein Hinweis kann nur für einen bereits manuell bewerteten Fall erledigt werden.');
                }
                $this->acknowledgeWafNotices($finding, $notice?->observations ?? [], false);
                $snapshot = [];
                if ($observationId !== null) {
                    $run = $this->entityManager->find(RetestRun::class, $observationId);
                    if (!$run instanceof RetestRun || $run->getFinding()->getId() !== $id) {
                        throw new \InvalidArgumentException('Die gewählte Beobachtung gehört nicht zu diesem Fall.');
                    }
                    PocObservation::assertBasisContext($run->getRawResult() ?? [], $finding);
                    $snapshot['observation'] = ['id' => $run->getId(), 'result' => $run->getResult(), 'mode' => $run->getMode(), 'startedAt' => $run->getStartedAt()->format(DATE_ATOM), 'finishedAt' => $run->getFinishedAt()?->format(DATE_ATOM), 'screenshotPath' => $run->getScreenshotPath()];
                }
                if ($evidenceId !== null) {
                    $item = $this->entityManager->find(Evidence::class, $evidenceId);
                    $snapshot['evidence'] = ['id' => $item->getId(), 'kind' => $item->getKind(), 'storedAt' => $item->getCreatedAt()->format(DATE_ATOM), 'filePath' => $item->getFilePath(), 'sha256' => $item->getSha256()];
                }
                $ack = new FindingReviewAcknowledgement($finding, $notice?->decisionKey ?? 'recovery:'.$id, $finding->getManualAssessment(), $this->notices->states($id), array_column($notice?->observations ?? [], 'id'), $observationId, $evidenceId, $snapshot === [] ? null : $snapshot);
                $this->entityManager->persist($ack);
                $this->entityManager->flush();
            } else {
                $this->findings->assess($finding, $assessment, $reason, $observationId, $evidenceId);
                if ($selectionPlan !== null) {
                    if ($this->reports?->available() && $selectionPlan['observation'] !== null) {
                        $classificationObservation = $this->entityManager->find(HttpObservation::class, $selectionPlan['observation']);
                        if ($classificationObservation === null) throw new \UnexpectedValueException('Die Klassifikation ist nicht mehr verfügbar.');
                        $this->reports->materializeObservationFacts($finding, $classificationObservation);
                    }
                    $this->selection->apply($finding, $selectionPlan);
                }
                else $this->applyClaimDecisions($finding, $assessment, $claimDecisions);
            }
            if (in_array($assessment, ['confirmed', 'fixed', 'discarded', 'keep'], true) && ReviewDispositionService::available($connection)) {
                $connection->executeStatement("UPDATE finding_review_disposition SET state = 'reviewed', revision = revision + 1, changed_at = ? WHERE finding_id = ? AND state = 'active'", [(new \DateTimeImmutable())->format('Y-m-d H:i:s'), $id]);
            }
            if ($selectionPlan !== null && $this->reports?->available()) {
                $classificationObservation = $selectionPlan['observation'] === null ? null : $this->entityManager->find(HttpObservation::class, $selectionPlan['observation']);
                $this->reports->refresh($finding, $classificationObservation);
            }
            if ($assessment === 'confirmed') $this->contactHandoff?->confirmed($finding, $contactBoard);
            // Capture our own committed state while the writer lock is held.
            // A later controller read could accidentally authorize undoing an
            // unseen concurrent decision committed immediately after this one.
            $resultFingerprint = $this->fingerprint($id);
            if ($receipt !== null) {
                $this->storeReceipt($id, $receipt, $resultFingerprint);
            }
            $connection->commit();
            return $resultFingerprint;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public function queuedAvailable(): bool
    {
        return $this->entityManager->getConnection()->fetchOne("SELECT name FROM sqlite_master WHERE name = 'review_queued_assessment_receipt'") !== false;
    }

    public function queuedReceipt(string $operation): ?array
    {
        return $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM review_queued_assessment_receipt WHERE id = ?', [$operation]) ?: null;
    }

    public function matchingReceipt(string $id, array $receipt): ?array
    {
        $saved = $this->queuedReceipt($receipt['id']);
        if ($saved !== null && ($saved['finding_id'] !== $id || $saved['trail_id'] !== $receipt['trail'] || !hash_equals($saved['payload_hash'], $receipt['hash']))) {
            throw new \UnexpectedValueException('Diese Speicheranfrage wurde bereits für eine andere Bewertung verwendet.');
        }
        return $saved;
    }

    public function storeReceipt(string $id, array $receipt, string $fingerprint): void
    {
        // Called inside the same writer transaction as the human decision.
        $connection = $this->entityManager->getConnection();
        $connection->insert('review_queued_assessment_receipt', [
            'id' => $receipt['id'], 'finding_id' => $id, 'trail_id' => $receipt['trail'],
            'payload_hash' => $receipt['hash'], 'fingerprint' => $fingerprint,
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $connection->executeStatement('DELETE FROM review_queued_assessment_receipt WHERE created_at < ?', [(new \DateTimeImmutable('-14 days'))->format('Y-m-d H:i:s')]);
    }

    public function ownsScreenshot(string $findingId, string $evidenceId): bool
    {
        return (bool) $this->entityManager->getConnection()->fetchOne('SELECT 1 FROM evidence WHERE finding_id = ? AND id = ? AND kind = ?', [$findingId, $evidenceId, 'screenshot']);
    }

    private function acknowledgeWafNotices(Finding $finding, array $observations, bool $required): void
    {
        $fingerprints = [];
        foreach ($observations as $observation) {
            if (($observation['reason'] ?? null) === 'waf_block' && is_string($observation['fingerprint'] ?? null)) $fingerprints[$observation['fingerprint']] = true;
        }
        if ($fingerprints === []) {
            if ($required) throw new \InvalidArgumentException('Kein offener WAF-Hinweis zum Sichten vorhanden.');
            return;
        }
        if ($this->reports === null) throw new \UnexpectedValueException('Die Reportprojektion für die WAF-Sichtung ist nicht verfügbar.');
        foreach (array_keys($fingerprints) as $fingerprint) {
            $this->reports->acknowledgeWafBlock($finding, $fingerprint, 'local-review');
        }
    }

    public function fingerprint(string $id): string
    {
        return $this->fingerprints([$id])[$id];
    }

    /** Preserve the row shape and ordering used by previously issued tokens and skip counters. */
    private function fingerprints(array $ids): array
    {
        $connection = $this->entityManager->getConnection();
        $optional = array_flip($connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE name IN ('finding_review_acknowledgement', 'finding_assessment_reset', 'finding_assessment_cancellation', 'finding_review_disposition', 'finding_claim', 'finding_report_context', 'finding_report_current')"));
        $hasNotices = isset($optional['finding_review_acknowledgement']) && $this->notices->available();
        $hasResets = isset($optional['finding_assessment_reset'], $optional['finding_assessment_cancellation']) && AssessmentHistoryProjection::available($connection);
        $parts = [
            ['finding', 'id', 't.*', '', 1, true],
            ['retest_run', 'finding_id', 't.*', 'rowid ASC', null, true],
            ['finding_assessment', 'finding_id', 't.*', 'assessed_at DESC, id DESC', 1, true],
            ['finding_review_acknowledgement', 'finding_id', 't.*', 'reviewed_at DESC, id DESC', 1, $hasNotices],
            ['finding_assessment_reset', 'finding_id', 't.*', 'reset_at DESC, id DESC', 1, $hasResets],
            ['finding_review_disposition', 'finding_id', 't.*', '', 1, isset($optional['finding_review_disposition'])],
            ['finding_claim', 'finding_id', 't.*', 'claim', null, isset($optional['finding_claim'])],
            ['http_observation', 'finding_id', 'id, poc_revision, http_status, classification, classified_at, created_at', 'created_at DESC, rowid DESC', 3, true],
            ['finding_report_context', 'finding_id', 't.*', '', 1, isset($optional['finding_report_context'])],
            ['finding_report_current', 'finding_id', 't.*', '', 1, isset($optional['finding_report_current'])],
        ];
        $parameters = [json_encode($ids, JSON_THROW_ON_ERROR)];
        $rows = array_fill_keys($ids, []);
        foreach ($parts as [$table, $key, $columns, $order, $limit, $available]) {
            $grouped = [];
            if ($available) {
                $query = "SELECT t.$key AS review_id, $columns FROM $table t WHERE t.$key IN (SELECT value FROM json_each(?))";
                if ($order !== '' && $limit !== null) {
                    $query = "SELECT * FROM (SELECT t.$key AS review_id, $columns, ROW_NUMBER() OVER (PARTITION BY t.$key ORDER BY $order) AS review_row FROM $table t WHERE t.$key IN (SELECT value FROM json_each(?))) WHERE review_row <= $limit ORDER BY review_id, review_row";
                } elseif ($order !== '') {
                    $query .= " ORDER BY t.$key, $order";
                }
                foreach ($connection->iterateAssociative($query, $parameters) as $row) {
                    $id = $row['review_id'];
                    unset($row['review_id'], $row['review_row']);
                    if ($table === 'finding' && (int) ($row['expected_marker_revision'] ?? 0) === 0) {
                        unset($row['expected_marker_revision']);
                    }
                    $grouped[$id][] = $row;
                }
            }
            foreach ($rows as $id => &$row) {
                $row[] = $limit === 1 ? ($grouped[$id][0] ?? false) : ($grouped[$id] ?? []);
            }
            unset($row);
        }
        return array_map(static fn (array $row): string => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)), $rows);
    }

    public function exists(string $id): bool
    {
        return $this->entityManager->getConnection()->fetchOne('SELECT id FROM finding WHERE id = ?', [$id]) !== false;
    }

    private function candidatesSql(): string
    {
        [$latestRun, $active, $pending] = $this->candidateStateSql();

        return <<<SQL
            SELECT f.id, f.created_at, f.fixed_review_due_at, CASE
                WHEN f.fixed_review_due_at IS NOT NULL THEN 'inconclusive'
                WHEN r.result NOT IN ('inconclusive', 'error') THEN 'reset'
                ELSE r.result
            END AS result
            FROM finding f
            $latestRun
            WHERE $active AND $pending
            SQL;
    }

    /** @return array{string, string, string} */
    private function candidateStateSql(): array
    {
        $connection = $this->entityManager->getConnection();
        $current = PocObservation::currentSql($connection);
        $unassessed = 'f.manual_assessment IS NULL';
        $pending = ["r.id IS NULL", "r.result IN ('inconclusive', 'error')"];
        if (ReviewDispositionService::available($connection)) {
            $resumed = "EXISTS (SELECT 1 FROM finding_review_disposition resumed WHERE resumed.finding_id = f.id AND resumed.state = 'active')";
            $pending[] = $resumed;
            $unassessed .= ' OR '.$resumed;
        }
        if (AssessmentHistoryProjection::available($connection)) {
            $pending[] = 'EXISTS (SELECT 1 FROM finding_assessment_reset reset WHERE reset.finding_id = f.id)';
        }
        $pending = implode(' OR ', $pending);
        $active = "f.status NOT IN ('duplicate', 'discarded') AND ".FindingWorkPolicy::pursuitActiveSql($connection).' AND '.ReviewDispositionService::activeSql($connection);
        $openAutomaticFix = RetestReviewState::openAutomaticFixSql();

        // The deadline stays on expired fixes so they do not re-enter via the
        // ordinary inconclusive or unchecked supply on a later queue read.
        $pending = "((f.fixed_review_due_at IS NULL AND ($unassessed) AND ($pending)) OR $openAutomaticFix)";
        $latestRun = <<<SQL
            LEFT JOIN retest_run r ON r.rowid = (
                SELECT latest.rowid FROM retest_run latest
                WHERE latest.finding_id = f.id AND $current
                ORDER BY COALESCE(latest.finished_at, latest.started_at) DESC, latest.rowid DESC LIMIT 1
            )
            SQL;

        return [$latestRun, $active, $pending];
    }

    /** Explicitly clear the target judgment, including older assessment history. */
    public function resetForReview(string $id, string $expectedFingerprint, ?string $evidenceId): string
    {
        $connection = $this->entityManager->getConnection();
        if (!AssessmentHistoryProjection::available($connection)) {
            throw new \UnexpectedValueException('Zurücksetzen ist nach der Datenbankaktualisierung verfügbar.');
        }
        $connection->beginTransaction();
        try {
            if ($connection->executeStatement('UPDATE finding SET id = id WHERE id = ?', [$id]) !== 1
                || !hash_equals($this->fingerprint($id), $expectedFingerprint)) {
                throw new \UnexpectedValueException('Der Fall hat sich inzwischen geändert. Seine Bewertung wurde nicht zurückgesetzt.');
            }
            if ($connection->fetchOne('SELECT fixed_review_due_at FROM finding WHERE id = ?', [$id]) !== null) {
                // Returning to a skipped card does not undo the automatic fix.
                $connection->commit();
                return $expectedFingerprint;
            }
            $previous = $connection->fetchAssociative('SELECT manual_assessment, discard_reason, assessed_at, status, review_state FROM finding WHERE id = ?', [$id]);
            $finding = $this->findings->getFindingOrFail($id);
            $reset = new FindingAssessmentReset($finding, $previous, $evidenceId);
            $this->entityManager->persist($reset);
            $assessmentIds = $connection->fetchFirstColumn('SELECT a.id FROM finding_assessment a WHERE a.finding_id = ? AND '.AssessmentHistoryProjection::activeSql($connection), [$id]);
            foreach ($assessmentIds as $assessmentId) {
                $this->entityManager->persist(new FindingAssessmentCancellation($assessmentId, $reset));
            }
            $this->entityManager->flush();
            // Only human-judgment compatibility fields are reset. Technical
            // records, contact fields, notes and timestamps remain untouched.
            $connection->executeStatement("UPDATE finding SET manual_assessment = NULL, discard_reason = NULL, assessed_at = NULL, status = 'new', review_state = NULL WHERE id = ?", [$id]);
            $this->entityManager->refresh($finding);
            $resultFingerprint = $this->fingerprint($id);
            $connection->commit();
            return $resultFingerprint;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) { $connection->rollBack(); }
            throw $exception;
        }
    }
}
