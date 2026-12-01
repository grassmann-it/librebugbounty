<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};

final class DisclosureStageOwnership
{
    /** @return array<string,int> The newest run containing each case, before following merged or duplicate references. */
    public static function latest(Connection $db, array $cases, int $firstRow, bool $includeDuplicates = true): array
    {
        if (!$cases) return [];
        $direct = $db->fetchAllKeyValue('SELECT finding_id,MAX(rowid) FROM disclosure_stage_run
            WHERE finding_id IN (?) AND rowid>=? GROUP BY finding_id', [$cases, $firstRow],
            [ArrayParameterType::STRING, ParameterType::INTEGER]);
        $paths = $includeDuplicates ? "('members','duplicates')" : "('members')";
        // Walk the run JSON once for this batch. Only rows at least as new as a known owner can change the result.
        $memberships = $db->fetchAllKeyValue("SELECT member.key,MAX(r.rowid) FROM disclosure_stage_run r
            JOIN json_each(CASE WHEN json_valid(r.details) THEN r.details END) relation ON relation.key IN $paths
            JOIN json_each(CASE WHEN relation.type='object' THEN relation.value END) member ON member.key IN (:cases)
            WHERE r.rowid>=:first GROUP BY member.key", ['cases'=>$cases,'first'=>$firstRow],
            ['cases'=>ArrayParameterType::STRING,'first'=>ParameterType::INTEGER]);
        foreach ($memberships as $id => $row) $direct[$id] = max($row, $direct[$id] ?? 0);
        ksort($direct);
        return $direct;
    }
}
