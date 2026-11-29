<?php

namespace App\Service;

use App\Value\FindingProblemCause;
use App\Value\FindingReadLabels;
use Doctrine\DBAL\Connection;

/** One read-only row per case, independently of its number of historical jobs. */
final class FindingProblemService
{
    public const KINDS = ['all', 'screenshot', 'missing', 'technical'];

    public function __construct(
        private readonly Connection $connection,
        private readonly StoredImageInspector $images,
        private readonly SettingsService $settings,
        private readonly FindingProblemCauseNormalizer $normalizer,
    ) {
    }

    private function latestJoins(): string
    {
        $metadata = "CASE WHEN json_valid(sj.capture_metadata) THEN sj.capture_metadata ELSE '{}' END";
        return ' LEFT JOIN screenshot_job j ON j.id = (SELECT sj.id FROM screenshot_job sj WHERE sj.finding_id = f.id '
            ."AND COALESCE(json_extract($metadata, '$.queuedPocRevision'), 0) = f.poc_revision "
            ."AND COALESCE(json_extract($metadata, '$.pocUrl'), sj.url) = COALESCE(f.poc_url, f.url) "
            .'ORDER BY sj.requested_at DESC, sj.rowid DESC LIMIT 1)'
            .' LEFT JOIN retest_run r ON r.id = (SELECT rr.id FROM retest_run rr WHERE rr.finding_id = f.id AND '
            .PocObservation::currentSql($this->connection, 'f', 'rr')
            .' ORDER BY COALESCE(rr.finished_at, rr.started_at) DESC, rr.rowid DESC LIMIT 1)';
    }

    /** Metadata only: no filesystem scan, browser request or ORM flush on Settings. */
    public function currentCounts(): array
    {
        $row = $this->connection->fetchAssociative("SELECT COALESCE(SUM(CASE WHEN j.status = 'failed' THEN 1 ELSE 0 END), 0) AS screenshot, COALESCE(SUM(CASE WHEN r.result = 'error' THEN 1 ELSE 0 END), 0) AS technical FROM finding f".$this->latestJoins());
        return ['screenshot' => (int) $row['screenshot'], 'technical' => (int) $row['technical']];
    }

    /** @param array<string, mixed> $query @return array{kind: string, q: string, page: int, pageSize: int, cause?: string} */
    public function parse(array $query): array
    {
        foreach (['kind', 'q', 'page', 'pageSize', 'cause'] as $key) {
            if (array_key_exists($key, $query) && !is_string($query[$key])) {
                throw new \InvalidArgumentException('Filterangaben müssen einzelne Textwerte sein.');
            }
        }
        $kind = trim($query['kind'] ?? 'all');
        $page = filter_var($query['page'] ?? '1', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $size = $query['pageSize'] ?? (string) $this->settings->getInventoryPageSize();
        $cause = $query['cause'] ?? '';
        if (!in_array($kind, self::KINDS, true) || $page === false || !in_array($size, ['10', '25', '50', '100'], true)
            || ($cause !== '' && FindingProblemCause::tryFrom($cause) === null)) {
            throw new \InvalidArgumentException('Ungültiger Fehlerfilter oder ungültige Seite.');
        }
        return ['kind' => $kind, 'q' => trim($query['q'] ?? ''), 'page' => $page, 'pageSize' => (int) $size]
            + ($cause === '' ? [] : ['cause' => $cause]);
    }

    /** @param array<string, mixed> $query @return array<string, mixed> */
    public function get(array $query, bool $paginate = true): array
    {
        $filter = $this->parse($query);
        $allowed = FindingWorkPolicy::checksAllowedSql($this->connection).' AND '.ReviewDispositionService::activeSql($this->connection)
            ." AND f.status NOT IN ('discarded', 'duplicate') AND (f.manual_assessment IS NULL OR f.manual_assessment <> 'discarded')";
        $rows = $this->connection->fetchAllAssociative(
            'SELECT CASE WHEN '.$allowed.' THEN 1 ELSE 0 END AS recovery_allowed, f.id, f.poc_revision, COALESCE(f.poc_url, f.url) AS url, f.url AS original_url, f.title, f.manual_assessment, f.status, d.hostname, j.status AS job_status, j.error_message AS job_error, COALESCE(j.finished_at, j.started_at, j.requested_at) AS job_at, r.result AS run_result, r.error_message AS run_error, r.http_status AS run_http_status, COALESCE(r.finished_at, r.started_at) AS run_at FROM finding f INNER JOIN domain d ON d.id = f.domain_id'.$this->latestJoins()
        );
        $byId = [];
        foreach ($rows as $row) {
            $row['problems'] = [];
            if ($row['job_status'] === 'failed') {
                $row['problems']['screenshot'] = ['message' => $row['job_error'], 'at' => $row['job_at']];
            }
            if ($row['run_result'] === 'error') {
                $row['problems']['technical'] = ['message' => $row['run_error'], 'at' => $row['run_at']];
            }
            $byId[$row['id']] = $row;
        }
        foreach ((new CurrentPocImageService($this->connection, $this->images))->missing() as $id => $problem) {
            if (isset($byId[$id])) $byId[$id]['problems']['missing'] = $problem;
        }
        $counts = array_fill_keys(self::KINDS, 0);
        $selected = [];
        foreach ($byId as $row) {
            if ($row['problems'] === []) continue;
            ++$counts['all'];
            foreach (array_keys($row['problems']) as $kind) ++$counts[$kind];
            if ($filter['q'] !== '' && !str_contains(mb_strtolower($row['hostname'].' '.$row['url'].' '.$row['original_url'].' '.$row['title']), mb_strtolower($filter['q']))) continue;
            foreach ($row['problems'] as $kind => $problem) {
                $cause = match ($kind) {
                    'missing' => FindingProblemCause::MISSING_IMAGE,
                    'technical' => $this->normalizer->normalize($problem['message'], $row['run_http_status']),
                    default => $this->normalizer->normalize($problem['message']),
                };
                if (($filter['kind'] !== 'all' && $filter['kind'] !== $kind)
                    || (isset($filter['cause']) && $filter['cause'] !== $cause->value)) {
                    unset($row['problems'][$kind]);
                    continue;
                }
                if ($kind !== 'missing' && trim($problem['message'] ?? '') !== '') {
                    $problem['message'] = $cause === FindingProblemCause::OTHER ? match ($kind) {
                        'screenshot' => FindingReadLabels::captureError($problem['message']),
                        default => 'Die technische Prüfung konnte nicht abgeschlossen werden.',
                    } : $cause->value;
                }
                $row['problems'][$kind] = $problem + ['cause' => $cause->value];
            }
            if ($row['problems'] === []) continue;
            unset($row['job_error'], $row['run_error']);
            $row['latestAt'] = max(array_column($row['problems'], 'at'));
            $selected[] = $row;
        }
        usort($selected, static fn (array $a, array $b): int => [$b['latestAt'], $b['id']] <=> [$a['latestAt'], $a['id']]);
        $total = count($selected);
        $pages = max(1, (int) ceil($total / $filter['pageSize']));
        $filter['page'] = min($filter['page'], $pages);
        $rows = $paginate ? array_slice($selected, ($filter['page'] - 1) * $filter['pageSize'], $filter['pageSize']) : $selected;
        return $filter + [
            'rows' => $rows,
            'groups' => $this->groupByCause($selected, $rows),
            'counts' => $counts,
            'total' => $total,
            'pages' => $pages,
            'checkedAt' => new \DateTimeImmutable(),
        ];
    }

    /** Count each case once per cause across the filter, while listing only cases on this page. */
    private function groupByCause(array $selected, array $rows): array
    {
        $pageIds = array_fill_keys(array_column($rows, 'id'), true);
        $groups = [];
        foreach ($selected as $row) {
            $byCause = [];
            foreach ($row['problems'] as $kind => $problem) {
                $byCause[$problem['cause']][$kind] = $problem;
            }
            foreach ($byCause as $cause => $problems) {
                $groups[$cause] ??= ['count' => 0, 'rows' => []];
                ++$groups[$cause]['count'];
                if (isset($pageIds[$row['id']])) {
                    $groups[$cause]['rows'][] = array_replace($row, ['problems' => $problems]);
                }
            }
        }
        uasort($groups, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        return $groups;
    }
}
