<?php

declare(strict_types=1);

namespace App\Pipeline\FindingState;

/** Evidence strength for a canonical Cribrum code in the current projection. */
final class EvidenceState
{
    private const RANKS = ['observed' => 1, 'suspected' => 2, 'confirmed' => 3];

    public static function rank(string $state): int
    {
        return self::RANKS[$state] ?? 0;
    }

    public static function rankSql(string $state): string
    {
        return self::caseSql($state, self::RANKS, 0);
    }

    public static function rankedStateSql(string $rank): string
    {
        return self::caseSql($rank, array_flip(self::RANKS), 'unknown');
    }

    private static function caseSql(string $expression, array $mapping, string|int $default): string
    {
        $literal = static fn (string|int $value): string => is_int($value) ? (string) $value : "'$value'";
        $sql = 'CASE '.$expression;
        foreach ($mapping as $key => $value) {
            $sql .= ' WHEN '.$literal($key).' THEN '.$literal($value);
        }

        return $sql.' ELSE '.$literal($default).' END';
    }
}
