<?php
namespace App\Service;

use App\Entity\Finding;
use Doctrine\DBAL\Connection;

/** Observations are current only for the PoC URL and revisions they tested. */
final class PocObservation
{
    public const AUTOMATIC_DECISION_KEY = '__automatic_browser_decision';

    public static function currentSql(Connection $connection, string $findingAlias = 'f', string $runAlias = 'latest'): string
    {
        $columns = array_column($connection->fetchAllAssociative('PRAGMA table_info(finding)'), 'name');
        if (!in_array('poc_revision', $columns, true)) return '1 = 1';
        $raw = "CASE WHEN json_valid($runAlias.raw_result) THEN $runAlias.raw_result ELSE '{}' END";
        $marker = in_array('expected_marker_revision', $columns, true)
            ? " AND COALESCE(json_extract($raw, '$.expectedMarkerRevision'), 0) = $findingAlias.expected_marker_revision" : '';
        return self::validSql($runAlias)
            ." AND COALESCE(json_extract($raw, '$.pocRevision'), 0) = COALESCE($findingAlias.poc_revision, 0)"
            ." AND (json_extract($raw, '$.pocUrl') IS NULL OR json_extract($raw, '$.pocUrl') = COALESCE($findingAlias.poc_url, $findingAlias.url))".$marker;
    }

    public static function validSql(string $runAlias = 'latest'): string
    {
        $raw = "CASE WHEN json_valid($runAlias.raw_result) THEN $runAlias.raw_result ELSE '{}' END";
        return "COALESCE(json_extract($raw, '$.stalePoc'), 0) = 0 AND COALESCE(json_extract($raw, '$.staleFindingContext'), 0) = 0";
    }

    public static function browserResultSql(): string
    {
        return "COALESCE(json_extract(CASE WHEN json_valid(latest.raw_result) THEN latest.raw_result ELSE '{}' END, '$.reviewResult'), latest.result)";
    }

    /** Latest decisive or inconclusive browser result on the currently selected PoC. */
    public static function latestBrowserDecision(Connection $connection, Finding $finding, array $excludeIds = []): ?array
    {
        $result = self::browserResultSql();
        $exclude = $excludeIds === [] ? '' : ' AND latest.id NOT IN ('.implode(',', array_fill(0, count($excludeIds), '?')).')';
        $row = $connection->fetchAssociative(
            "SELECT latest.id, $result AS result FROM retest_run latest JOIN finding f ON f.id = latest.finding_id
             WHERE f.id = ? AND latest.mode = 'browser' AND latest.finished_at IS NOT NULL
               AND $result IN ('still_vulnerable', 'fixed', 'inconclusive') AND ".self::currentSql($connection)
            .$exclude.' ORDER BY latest.finished_at DESC, latest.rowid DESC LIMIT 1',
            [$finding->getId(), ...$excludeIds],
        );

        return $row === false ? null : $row + ['pocRevision' => $finding->getPocRevision()];
    }

    public static function current(array $run, array $finding): bool
    {
        $raw = json_decode($run['raw_result'] ?? '{}', true);
        return self::contextError(
            is_array($raw) ? $raw : [],
            (int) ($finding['poc_revision'] ?? 0),
            (int) ($finding['expected_marker_revision'] ?? 0),
            $finding['poc_url'] ?? $finding['url'] ?? null,
        ) === null;
    }

    public static function currentForFinding(array $raw, Finding $finding): bool
    {
        return self::findingContextError($raw, $finding) === null;
    }

    public static function assertBasisContext(array $raw, Finding $finding): void
    {
        $error = self::findingContextError($raw, $finding);
        if ($error !== null) {
            throw new \UnexpectedValueException($error);
        }
    }

    private static function findingContextError(array $raw, Finding $finding): ?string
    {
        return self::contextError($raw, $finding->getPocRevision(), $finding->getExpectedMarkerRevision(), $finding->getPocUrl());
    }

    private static function contextError(array $raw, int $pocRevision, int $markerRevision, ?string $pocUrl): ?string
    {
        if ((int) ($raw['pocRevision'] ?? 0) !== $pocRevision) {
            return 'Die gewählte Beobachtung stammt von einer früheren PoC-Revision. Bitte den Fall erneut prüfen.';
        }
        if ((int) ($raw['expectedMarkerRevision'] ?? 0) !== $markerRevision) {
            return 'Die gewählte Beobachtung stammt von einem früheren Kennzeichen. Bitte den Fall erneut prüfen.';
        }
        if (($raw['stalePoc'] ?? false) || ($raw['staleFindingContext'] ?? false)
            || (isset($raw['pocUrl']) && $raw['pocUrl'] !== $pocUrl)) {
            return 'Die gewählte Beobachtung ist veraltet. Bitte den Fall erneut prüfen.';
        }

        return null;
    }
}
