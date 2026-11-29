<?php

namespace App\Repository;

use App\Dto\FindingReadFilter;
use App\Dto\FindingReadView;
use App\Value\HostnameTld;
use App\Service\ReviewNoticeService;
use App\Service\FindingAssessmentEvents;
use App\Service\FindingWorkPolicy;
use App\Service\ReviewDispositionService;
use App\Service\PocObservation;
use App\Service\CribrumFindingQuery;
use App\Pipeline\FindingState\ClaimStateProjection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** A scalar projection for UI and CLI, separate from technical work selection. */
final class FindingReadRepository
{
    private const BASE_FROM = ' FROM finding f INNER JOIN domain d ON d.id = f.domain_id';
    private const FROM = self::BASE_FROM
        .' LEFT JOIN retest_run r ON r.rowid = ('
        .'SELECT latest.rowid FROM retest_run latest WHERE latest.finding_id = f.id '
        .'ORDER BY COALESCE(latest.finished_at, latest.started_at) DESC, latest.rowid DESC LIMIT 1)';

    public const DISCARDED = "(f.manual_assessment = 'discarded' OR f.status IN ('duplicate', 'discarded'))";
    public const ACTIVE = "((f.manual_assessment IS NULL OR f.manual_assessment <> 'discarded') AND f.status NOT IN ('duplicate', 'discarded'))";
    public const DUPLICATES = "(f.status = 'duplicate' OR (f.manual_assessment = 'discarded' AND f.discard_reason = 'duplicate'))";

    public function __construct(private readonly Connection $connection, private readonly ?ReviewNoticeService $reviewNotices = null)
    {
    }

    /** @return list<array{id: string, host: string, title: string}> */
    public function searchPalette(string $query, int $limit, int $offset): array
    {
        $sql = 'SELECT f.id, d.hostname AS host, f.title'.self::BASE_FROM
            .' WHERE '.self::ACTIVE
            .' AND '.FindingWorkPolicy::checksAllowedSql($this->connection)
            .' AND '.FindingWorkPolicy::contactAllowedSql($this->connection)
            .' AND (INSTR(LOWER(f.id), :query) > 0 OR INSTR(LOWER(d.hostname), :query) > 0 OR INSTR(LOWER(f.title), :query) > 0)'
            .' ORDER BY (LOWER(f.id) = :query) DESC, (LOWER(d.hostname) = :query) DESC,'
            .' f.submitted_at DESC, f.created_at DESC, f.id ASC LIMIT :limit OFFSET :offset';

        return $this->connection->fetchAllAssociative(
            $sql,
            ['query' => strtolower($query), 'limit' => $limit, 'offset' => $offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );
    }

    /** @return list<FindingReadView> */
    public function findPage(FindingReadFilter $filter, int $limit = 50, int $offset = 0, bool $includeDisclosureState = false): array
    {
        return $this->readPage($filter, $limit, $offset, includeDisclosureState: $includeDisclosureState);
    }

    public function findOneById(string $id): ?FindingReadView
    {
        return $this->readPage(new FindingReadFilter(scope: 'all'), 1, 0, $id)[0] ?? null;
    }

    /** @return list<FindingReadView> */
    private function readPage(FindingReadFilter $filter, int $limit, int $offset, ?string $id = null, bool $includeDisclosureState = false): array
    {
        if ($limit < 1 || $offset < 0) {
            throw new \InvalidArgumentException('Page limit must be positive and offset must not be negative.');
        }
        [$where, $parameters] = $this->where($filter);
        if ($id !== null) {
            $where .= ($where === '' ? ' WHERE ' : ' AND ').'f.id = :id';
            $parameters['id'] = $id;
        }
        [$workColumns, $workJoins] = $this->workStateProjection($includeDisclosureState || $filter->view === 'workbasket' || $id !== null);
        $hasReviewDisposition = ReviewDispositionService::available($this->connection);
        $deferredColumns = $hasReviewDisposition
            ? "CASE WHEN rd.state = 'deferred' THEN 1 ELSE 0 END AS review_deferred, CASE WHEN rd.state = 'deferred' THEN rd.due_at ELSE NULL END AS review_deferred_until, "
            : '0 AS review_deferred, NULL AS review_deferred_until, ';
        $deferredJoin = $hasReviewDisposition
            ? ' LEFT JOIN finding_review_disposition rd ON rd.finding_id = f.id'
            : '';
        $sql = 'SELECT f.id, d.hostname AS domain, f.title, COALESCE(f.poc_url, f.url) AS url, f.url AS original_url, f.type, f.severity, '
            .'f.status AS legacy_status, f.review_state AS legacy_review_state, '
            .'f.manual_assessment AS assessment, f.discard_reason, f.assessed_at, '
            .'f.submitted_at, f.created_at, f.contacted_at, f.notified_owner_at AS sent_at, '
            .'r.id AS observation_id, r.result AS observation_result, r.mode AS observation_mode, '
            .'COALESCE(r.finished_at, r.started_at) AS observation_at, '
            .'CASE WHEN '.\App\Service\FindingWorkPolicy::pursuitActiveSql($this->connection)." THEN 'active' ELSE 'closed' END AS pursuit, "
            .'CASE WHEN '.\App\Service\FindingWorkPolicy::checksAllowedSql($this->connection).' THEN 0 ELSE 1 END AS checks_blocked, '
            .'CASE WHEN '.\App\Service\FindingWorkPolicy::contactAllowedSql($this->connection).' THEN 0 ELSE 1 END AS contact_blocked, '
            .'CASE WHEN '.self::DISCARDED.' THEN 1 ELSE 0 END AS discarded, '.$this->reportColumns().$deferredColumns.$workColumns
            .$this->from().$workJoins.$deferredJoin.$where
            .' ORDER BY '.$this->orderBy($filter).' LIMIT :limit OFFSET :offset';
        $rows = $this->connection->fetchAllAssociative(
            $sql,
            $parameters + ['limit' => $limit, 'offset' => $offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        $notices = $this->reviewNotices?->forFindings(array_column($rows, 'id')) ?? [];
        $claims = \App\Service\CribrumClaimExport::forFindings($this->connection, array_column($rows, 'id'));
        return array_map(fn (array $row): FindingReadView => $this->view($row, $notices[$row['id']] ?? null, $claims[$row['id']] ?? []), $rows);
    }

    public function count(FindingReadFilter $filter): int
    {
        [$where, $parameters] = $this->where($filter);

        // A count without an observation predicate needs no per-case run sort.
        // The shared WHERE still has exactly the same filter semantics.
        $from = $filter->observation !== '' ? $this->from() : self::BASE_FROM;

        return (int) $this->connection->fetchOne('SELECT COUNT(*)'.$from.$where, $parameters);
    }

    /** @return array<string, int> Counts for the global inventory links, independent of the current filter. */
    public function globalCounts(): array
    {
        // Read the inventory once for all counters, including the two counters
        // sharing the same latest-observation projection. Keep the domain join:
        // legacy orphan rows must remain excluded exactly as in count().
        $conditions = [
            'active' => self::ACTIVE,
            'confirmed' => self::ACTIVE." AND f.manual_assessment = 'confirmed'",
            'fixed' => self::ACTIVE." AND f.manual_assessment = 'fixed'",
            'unknown' => self::ACTIVE.' AND f.manual_assessment IS NULL',
            'inconclusive' => self::ACTIVE." AND r.result = 'inconclusive'",
            'unobserved' => self::ACTIVE.' AND r.id IS NULL',
            'contacted' => self::ACTIVE.' AND f.contacted_at IS NOT NULL',
            'discarded' => self::DISCARDED,
            'duplicates' => self::DUPLICATES,
        ];
        $columns = [];
        foreach ($conditions as $name => $condition) {
            $columns[] = 'COALESCE(SUM(CASE WHEN '.$condition.' THEN 1 ELSE 0 END), 0) AS '.$name;
        }

        return array_map('intval', $this->connection->fetchAssociative('SELECT '.implode(', ', $columns).$this->from()));
    }

    /** @return array<string, int> Active cases per current claim, independent of the inventory search. */
    public function claimCounts(): array
    {
        if (!\App\Service\CribrumClaimService::available($this->connection)) {
            return [];
        }
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT fc.claim, COUNT(DISTINCT f.id) FROM finding_claim fc INNER JOIN finding f ON f.id = fc.finding_id '
            ."INNER JOIN domain d ON d.id = f.domain_id WHERE ".self::ACTIVE.' GROUP BY fc.claim',
        );
        $counts = [];
        foreach (\App\Entity\FindingClaim::CLAIMS as $claim) {
            if (($rows[$claim] ?? 0) > 0) {
                $counts[$claim] = (int) $rows[$claim];
            }
        }

        return $counts;
    }

    private function reportAvailable(): bool
    {
        return (bool) $this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE type = 'view' AND name = 'finding_report_current'");
    }

    private function reportColumns(): string
    {
        return $this->reportAvailable()
            ? '(SELECT rp.snapshot_json FROM finding_report_current rp WHERE rp.finding_id = f.id) AS report_snapshot, (SELECT rp.is_current FROM finding_report_current rp WHERE rp.finding_id = f.id) AS report_current, '
            : 'NULL AS report_snapshot, NULL AS report_current, ';
    }

    private function from(): string
    {
        return str_replace('WHERE latest.finding_id = f.id', 'WHERE latest.finding_id = f.id AND '.PocObservation::currentSql($this->connection), self::FROM);
    }

    /** @return array{string, array<string, string>} */
    private function where(FindingReadFilter $filter): array
    {
        $conditions = match ($filter->scope) {
            'active' => [self::ACTIVE],
            'discarded' => [self::DISCARDED],
            'duplicates' => [self::DUPLICATES],
            'all' => [],
        };
        $parameters = [];
        if ($filter->selectedIds !== null) {
            $conditions[] = 'f.id IN (SELECT value FROM json_each(:selected_ids))';
            $parameters['selected_ids'] = json_encode($filter->selectedIds, JSON_THROW_ON_ERROR);
        }
        if ($filter->machine !== '') {
            $evidence = ClaimStateProjection::machineEvidenceSql($this->connection);
            $conditions[] = "COALESCE(json_extract($evidence, '$.claim.state'), 'open') = :machine";
            $parameters['machine'] = $filter->machine;
        }
        $available = $this->reportAvailable();
        if ($filter->cribrumCodes !== []) {
            $rows = CribrumFindingQuery::badgeRows('f', $available, $filter->cribrumHistory, (bool) $this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'finding_report_revision'"), (bool) $this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'finding_claim_revision'"), true, \App\Service\CribrumDiagnosticHints::available($this->connection));
            $slots = [];
            foreach ($filter->cribrumCodes as $index => $code) {
                $slots[] = ':cribrum_'.$index;
                $parameters['cribrum_'.$index] = \App\Value\CribrumBadgeCatalog::canonicalCode($code);
            }
            $conditions[] = 'EXISTS (SELECT 1 FROM ('.$rows.') cb WHERE cb.code IN ('.implode(',', $slots).'))';
        }
        foreach (['extraFindings' => 'hasExtras'] as $property => $method) {
            if ($filter->$property !== '') {
                $expression = CribrumFindingQuery::$method('f', $available, true, \App\Service\CribrumDiagnosticHints::available($this->connection));
                $conditions[] = ($filter->$property === 'no' ? 'NOT ' : '').'('.$expression.')';
            }
        }
        if ($filter->newFindings !== '') {
            $conditions[] = ($filter->newFindings === 'no' ? 'NOT ' : '').'('.\App\Service\CribrumNewFindingsQuery::predicate($this->connection).')';
        }
        if ($filter->cribrumFreshness !== '') {
            $conditions[] = '('.CribrumFindingQuery::freshness('f', $available).') = :cribrum_freshness';
            $parameters['cribrum_freshness'] = $filter->cribrumFreshness;
        }
        if ($filter->reportKind !== '') {
            if (!$this->reportAvailable()) {
                $conditions[] = in_array($filter->reportKind, ['unknown', 'mixed_or_unknown'], true) ? '1 = 1' : '1 = 0';
            } else {
                $current = 'SELECT 1 FROM finding_report_current rp WHERE rp.finding_id = f.id AND rp.is_current = 1';
                $conditions[] = match ($filter->reportKind) {
                    'unknown' => 'NOT EXISTS ('.$current.") OR EXISTS (".$current." AND rp.purity = 'unknown')",
                    'mixed_or_unknown' => 'NOT EXISTS ('.$current.") OR EXISTS (".$current." AND rp.purity IN ('mixed', 'unknown'))",
                    'mixed' => 'EXISTS ('.$current." AND rp.purity = 'mixed')",
                    'xss_containing' => 'EXISTS ('.$current." AND EXISTS (SELECT 1 FROM json_each(rp.case_summary_json, '$.components') component WHERE component.value = 'xss_confirmed'))",
                    default => 'EXISTS ('.$current.' AND rp.case_kind = :report_kind)',
                };
                // Preserve grouping when combined with archive/search dimensions.
                $conditions[array_key_last($conditions)] = '('.$conditions[array_key_last($conditions)].')';
                if (in_array($filter->reportKind, ['pure_xss', 'only_information_disclosure', 'pure_information_disclosure'], true)) $parameters['report_kind'] = $filter->reportKind === 'only_information_disclosure' ? 'pure_information_disclosure' : $filter->reportKind;
            }
        }
        if (in_array($filter->review, ['open', 'deferred'], true)) {
            $activeReview = ReviewDispositionService::activeSql($this->connection);
            $conditions[] = $filter->review === 'deferred' ? 'NOT ('.$activeReview.')' : '('.$activeReview.')';
        }
        if ($filter->reminder !== '' || $filter->view === 'workbasket') {
            if (!\App\Service\DisclosureRecordService::available($this->connection)) $conditions[] = '1 = 0';
            else {
                $due = match ($filter->reminder) { 'today' => ' AND dr.due_on = :reminder_today', 'overdue' => ' AND dr.due_on < :reminder_today', default => '' };
                $conditions[] = 'EXISTS (SELECT 1 FROM disclosure_reminder dr WHERE dr.finding_id = f.id AND dr.completed_at IS NULL'.$due.')';
                if ($due !== '') $parameters['reminder_today'] = \App\Service\DisclosureRecordService::today();
            }
        }
        if ($filter->claim !== '' || $filter->claimState !== '') {
            if (!\App\Service\CribrumClaimService::available($this->connection)) {
                $conditions[] = '1 = 0';
            } else {
                $claimSql = $filter->claimProjection
                    ? 'EXISTS (SELECT 1 FROM ('.\App\Pipeline\FindingState\ClaimStateProjection::rowsSql($this->connection).') fc WHERE fc.state IS NOT NULL'
                    : 'EXISTS (SELECT 1 FROM finding_claim fc WHERE fc.finding_id = f.id';
                if ($filter->claim !== '') {
                    $claimSql .= $filter->claimProjection ? ' AND fc.code = :claim' : ' AND fc.claim = :claim';
                    $parameters['claim'] = $filter->claim;
                }
                if ($filter->claimState !== '') {
                    $claimSql .= ' AND fc.state = :claim_state';
                    $parameters['claim_state'] = $filter->claimState;
                }
                $conditions[] = $claimSql.')';
            }
        }
        if ($filter->contactWork !== '') $conditions[] = ($filter->contactWork === 'blocked' ? 'NOT (' : '(').\App\Service\FindingWorkPolicy::contactAllowedSql($this->connection).')';
        if ($filter->pursuit !== '' || $filter->closureReason !== '') {
            $available = \App\Service\FindingWorkPolicy::available($this->connection);
            if ($filter->pursuit !== '') $conditions[] = ($filter->pursuit === 'closed' ? 'NOT (' : '(').\App\Service\FindingWorkPolicy::pursuitActiveSql($this->connection).')';
            if ($filter->closureReason !== '') {
                $conditions[] = $available ? "EXISTS (SELECT 1 FROM finding_follow_up fw WHERE fw.finding_id = f.id AND fw.pursuit = 'closed' AND fw.reason = :closure_reason)" : '1 = 0';
                if ($available) $parameters['closure_reason'] = $filter->closureReason;
            }
        }
        $domain = strtolower(trim($filter->domain));
        if ($domain !== '') {
            $conditions[] = $filter->exactDomain ? 'LOWER(d.hostname) = :domain' : 'LOWER(d.hostname) LIKE :domain';
            $parameters['domain'] = $filter->exactDomain ? $domain : '%'.$domain.'%';
        }
        $search = strtolower(trim($filter->q));
        if ($search !== '') {
            // Search terms are literal substrings, including URL punctuation.
            // The shared WHERE keeps page results and counts in agreement.
            $conditions[] = "(LOWER(d.hostname) LIKE :search ESCAPE '!' OR LOWER(f.title) LIKE :search ESCAPE '!' OR LOWER(f.url) LIKE :search ESCAPE '!' OR LOWER(f.poc_url) LIKE :search ESCAPE '!')";
            $parameters['search'] = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        }
        if ($filter->assessment === 'unknown') {
            $conditions[] = 'f.manual_assessment IS NULL';
        } elseif ($filter->assessment !== '') {
            $conditions[] = 'f.manual_assessment = :assessment';
            $parameters['assessment'] = $filter->assessment;
        }
        if ($filter->observation === 'none') {
            $conditions[] = 'r.id IS NULL';
        } elseif ($filter->observation !== '') {
            $conditions[] = 'r.result = :observation';
            $parameters['observation'] = $filter->observation;
        }
        if ($filter->contact !== '') {
            $conditions[] = $filter->contact === 'yes' ? 'f.contacted_at IS NOT NULL' : 'f.contacted_at IS NULL';
        }
        if ($filter->sent !== '') {
            $conditions[] = $filter->sent === 'yes' ? 'f.notified_owner_at IS NOT NULL' : 'f.notified_owner_at IS NULL';
        }
        if ($filter->type !== '') {
            $conditions[] = 'f.type = :type';
            $parameters['type'] = $filter->type;
        }
        if ($filter->severity !== '') {
            $conditions[] = 'f.severity = :severity';
            $parameters['severity'] = $filter->severity;
        }
        if ($filter->event !== '') {
            $this->applyEventFilter($filter, $conditions, $parameters);
        }
        if ($filter->tld !== '') {
            [$tldCondition, $tldParameters] = HostnameTld::sqlCondition($filter->tld);
            $conditions[] = $tldCondition;
            $parameters += $tldParameters;
        }

        // Legacy compatibility is diagnostic. It never changes another filter
        // dimension or invents a manual decision from an old status or bucket.
        if ($filter->legacyStatus === 'discarded') {
            $conditions[] = self::DISCARDED;
        } elseif ($filter->legacyStatus === 'duplicate') {
            $conditions[] = self::DUPLICATES;
        } elseif ($filter->legacyStatus !== '') {
            $conditions[] = 'f.status = :legacy_status';
            $parameters['legacy_status'] = $filter->legacyStatus;
            if ($filter->legacyStatus === 'fixed' && $filter->assessment === 'unknown') {
                $conditions[] = FindingAssessmentEvents::datesSql($this->connection)['automatic_fixed_at'].' IS NULL';
            }
        }
        if ($filter->legacyBucket !== '') {
            $conditions[] = match ($filter->legacyBucket) {
                'open' => "(f.status IN ('new', 'verified', 'reported') AND (f.review_state IS NULL OR f.review_state = 'manually_checked') AND f.last_retested_at IS NOT NULL)",
                'fixed' => "f.status = 'fixed'",
                'manual_review' => "f.review_state = 'manual_checking'",
                'unchecked' => 'f.last_retested_at IS NULL',
            };
        }
        if ($filter->legacyReview !== '') {
            $conditions[] = 'f.review_state = :legacy_review';
            $parameters['legacy_review'] = $filter->legacyReview;
        }

        return [$conditions !== [] ? ' WHERE '.implode(' AND ', $conditions) : '', $parameters];
    }

    private function applyEventFilter(FindingReadFilter $filter, array &$conditions, array &$parameters): void
    {
        $dateSources = match ($filter->event) {
            'reported' => ['COALESCE(f.submitted_at, f.created_at)'],
            'sent' => ['f.notified_owner_at'],
            'contacted' => ['f.contacted_at'],
            'confirmed', 'fixed' => array_filter(
                FindingAssessmentEvents::datesSql($this->connection),
                static fn (string $key): bool => str_ends_with($key, $filter->event.'_at'),
                ARRAY_FILTER_USE_KEY,
            ),
        };
        $conditions[] = '('.implode(' OR ', array_map(static fn (string $date): string => "$date IS NOT NULL", $dateSources)).')';
        $storageZone = new \DateTimeZone(date_default_timezone_get());
        $from = $filter->from === '' ? null : FindingReadFilter::date($filter->from);
        $until = $filter->to === '' ? null : FindingReadFilter::date($filter->to)->modify('+1 day');
        foreach (['event_from' => $from, 'event_until' => $until] as $name => $bound) {
            if ($bound === null) {
                continue;
            }
            $before = [];
            foreach ($dateSources as $source => $sql) {
                $utc = $source === 'cribrum_confirmed_at';
                $parameter = $name.($utc ? '_utc' : '');
                $parameters[$parameter] = $utc
                    ? $bound->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')
                    : $bound->setTimezone($storageZone)->format('Y-m-d H:i:s');
                $before[] = "COALESCE($sql < :$parameter, 0)";
            }
            // The first event must be inside the range: none before the lower
            // bound and at least one before the exclusive upper bound.
            $conditions[] = ($name === 'event_from' ? 'NOT ' : '').'('.implode(' OR ', $before).')';
        }
    }

    /** One row per finding; activity history must never multiply rows or counts. */
    private function workStateProjection(bool $includeWorkState): array
    {
        $columns = [
            'reminder_due_on' => 'NULL', 'reminder_next_step' => 'NULL',
            'contact_route_channel' => 'NULL', 'contact_route_destination' => 'NULL',
            'last_disclosure_activity' => 'NULL', 'last_disclosure_activity_on' => 'NULL',
        ];
        $joins = '';
        if ($includeWorkState) {
            if (\App\Service\DisclosureRecordService::available($this->connection)) {
                $joins .= ' LEFT JOIN disclosure_reminder wr ON wr.finding_id = f.id AND wr.completed_at IS NULL'
                    .' LEFT JOIN disclosure_activity wa ON wa.rowid = (SELECT latest_activity.rowid FROM disclosure_activity latest_activity WHERE latest_activity.finding_id = f.id ORDER BY latest_activity.occurred_on DESC, latest_activity.rowid DESC LIMIT 1)';
                $columns['reminder_due_on'] = 'wr.due_on';
                $columns['reminder_next_step'] = 'wr.next_step';
                $columns['last_disclosure_activity'] = 'wa.activity';
                $columns['last_disclosure_activity_on'] = 'wa.occurred_on';
            }
            if (\App\Service\ContactRouteService::available($this->connection)) {
                $joins .= ' LEFT JOIN finding_contact_route wcr ON wcr.finding_id = f.id';
                $columns['contact_route_channel'] = 'wcr.channel';
                $columns['contact_route_destination'] = 'wcr.destination';
            }
        }

        return [implode(', ', array_map(static fn (string $alias, string $column): string => $column.' AS '.$alias, array_keys($columns), $columns)), $joins];
    }

    private function orderBy(FindingReadFilter $filter): string
    {
        $available = $this->reportAvailable();
        $prefix = match ($filter->sort) {
            'additional_first' => '('.CribrumFindingQuery::hasExtras('f', $available, true, \App\Service\CribrumDiagnosticHints::available($this->connection)).') DESC, ',
            'additional_count' => '('.CribrumFindingQuery::additionalCount('f', $available, true, \App\Service\CribrumDiagnosticHints::available($this->connection)).') DESC, ',
            'cribrum_changed' => 'julianday('.CribrumFindingQuery::changedAt('f', $available, (bool) $this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'finding_report_revision'"), (bool) $this->connection->fetchOne("SELECT 1 FROM sqlite_master WHERE name = 'finding_claim_revision'")).') DESC, ',
            default => $filter->view === 'workbasket' ? 'reminder_due_on ASC, ' : '',
        };
        return $prefix.'f.submitted_at DESC, f.created_at DESC, f.rowid DESC, f.id ASC';
    }

    private function view(array $row, ?\App\Dto\ReviewNoticeView $notice = null, array $claims = []): FindingReadView
    {
        return new FindingReadView(
            id: $row['id'],
            domain: $row['domain'],
            title: $row['title'],
            type: $row['type'],
            severity: $row['severity'],
            legacyStatus: $row['legacy_status'],
            legacyReviewState: $row['legacy_review_state'],
            assessment: $row['assessment'],
            discardReason: $row['discard_reason'],
            assessedAt: $this->date($row['assessed_at']),
            submittedAt: $this->date($row['submitted_at']),
            createdAt: new \DateTimeImmutable($row['created_at']),
            contactedAt: $this->date($row['contacted_at']),
            observationId: $row['observation_id'],
            observationResult: $row['observation_result'],
            observationMode: $row['observation_mode'],
            observationAt: $this->date($row['observation_at']),
            discarded: (bool) $row['discarded'],
            url: $row['url'],
            sentAt: $this->date($row['sent_at']),
            reviewNotice: ($notice?->observations ?? []) !== [],
            noticeReasons: array_values(array_unique(array_column($notice?->observations ?? [], 'reason'))),
            pursuit: $row['pursuit'],
            checksBlocked: (bool) $row['checks_blocked'],
            contactBlocked: (bool) $row['contact_blocked'],
            reminderDueOn: $row['reminder_due_on'],
            reminderNextStep: $row['reminder_next_step'],
            contactRouteChannel: $row['contact_route_channel'],
            contactRouteDestination: $row['contact_route_destination'],
            lastDisclosureActivity: $row['last_disclosure_activity'],
            lastDisclosureActivityOn: $row['last_disclosure_activity_on'],
            reviewDeferred: (bool) $row['review_deferred'],
            reviewDeferredUntil: $this->date($row['review_deferred_until']),
            originalUrl: $row['original_url'],
            cribrumClaims: $claims,
            reportProjectionCurrent: $row['report_current'] === null ? null : (bool) $row['report_current'],
            reportProjection: $row['report_snapshot'] === null ? null : json_decode($row['report_snapshot'], true, 512, JSON_THROW_ON_ERROR),
        );
    }

    private function date(?string $value): ?\DateTimeImmutable
    {
        return $value !== null ? new \DateTimeImmutable($value) : null;
    }
}
