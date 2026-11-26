<?php
namespace App\Service;

use App\Entity\Finding;
use Doctrine\DBAL\Connection;

/** Historical observations are current only for the exact PoC revision they tested. */
final class PocObservation
{
    public const AUTOMATIC_DECISION_KEY = '__automatic_browser_decision';

    public static function currentSql(Connection $connection, string $findingAlias = 'f', string $runAlias = 'latest'): string
    {
        $columns = $connection->fetchAllAssociative('PRAGMA table_info(finding)');
        if (!in_array('poc_revision', array_column($columns, 'name'), true)) return '1 = 1';
        $raw = "CASE WHEN json_valid($runAlias.raw_result) THEN $runAlias.raw_result ELSE '{}' END";
        return self::validSql($runAlias)
            ." AND COALESCE(json_extract($raw, '$.pocRevision'), 0) = COALESCE($findingAlias.poc_revision, 0)"
            ." AND (json_extract($raw, '$.pocUrl') IS NULL OR json_extract($raw, '$.pocUrl') = COALESCE($findingAlias.poc_url, $findingAlias.url))";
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
        $raw = json_decode($run['raw_result'] ?? '{}', true) ?: [];
        return !($raw['stalePoc'] ?? false) && !($raw['staleFindingContext'] ?? false)
            && (int) ($raw['pocRevision'] ?? 0) === (int) ($finding['poc_revision'] ?? 0)
            && (!isset($raw['pocUrl']) || $raw['pocUrl'] === ($finding['poc_url'] ?? $finding['url']));
    }
}
