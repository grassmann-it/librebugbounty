<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

/** A complete ccusage day replaces the previous observation for that source and date. */
final class CcusageDaily
{
    public const SOURCES = ['claude'=>'Claude Code', 'codex'=>'Codex', 'codex-v'=>'Codex-V', 'opencode'=>'OpenCode'];
    public const MAX_BYTES = 2097152;

    public function __construct(private readonly Connection $db) {}

    public function import(string $source, string $json): int
    {
        if (!isset(self::SOURCES[$source]) || strlen($json) > self::MAX_BYTES) throw new \DomainException('usage_format');
        try { $doc = json_decode($json, true, 24, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new \DomainException('usage_format'); }
        $rows = $doc['daily'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 3660) throw new \DomainException('usage_format');
        $days = [];
        foreach ($rows as $row) {
            $date = $row['date'] ?? $row['period'] ?? '';
            $tokens = $row['totalTokens'] ?? null;
            if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) || isset($days[$date])
                || !is_int($tokens) || $tokens < 0) throw new \DomainException('usage_format');
            $agent = $source === 'codex-v' ? 'codex' : $source;
            if (isset($row['agent']) && $row['agent'] !== $agent
                && !($row['agent'] === 'all' && ($row['metadata']['agents'] ?? null) === [$agent])) throw new \DomainException('usage_format');
            $cost = $row['totalCost'] ?? $row['costUSD'] ?? null;
            if ($cost !== null && ((!is_float($cost) && !is_int($cost)) || !is_finite((float)$cost) || $cost < 0)) throw new \DomainException('usage_format');
            if (!is_array($row['modelBreakdowns'] ?? [])) throw new \DomainException('usage_format');
            if (!empty($doc['totals']['unpricedModels']) || !empty($row['unpricedModels'])
                || array_filter($row['modelBreakdowns'] ?? [], static fn ($part) => !empty($part['missingPricing']))) $cost = null;
            $days[$date] = ['source'=>$source,'date'=>$date,'tokens'=>$tokens,'comparisonUsd'=>$cost];
        }
        $this->db->transactional(function () use ($source, $days): void {
            foreach ($days as $date=>$day) {
                $this->db->executeStatement('INSERT INTO setting (id,value,updated_at) VALUES (?,?,CURRENT_TIMESTAMP)
                    ON CONFLICT(id) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at',
                    ['ai.ccusage.'.$date.'.'.$source, ReportRoundCatalog::json($day)]);
            }
        });
        return count($days);
    }

    public function recent(): array
    {
        return array_map(static fn (string $s) => json_decode($s, true, flags:JSON_THROW_ON_ERROR),
            $this->db->fetchFirstColumn("SELECT value FROM setting WHERE id LIKE 'ai.ccusage.%' ORDER BY id DESC LIMIT 60"));
    }
}
