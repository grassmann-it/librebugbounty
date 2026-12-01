<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/** Installation-wide spending cap in millionths of USD, shared by all Command Code models and keys. */
final class CommandCodeBudget
{
    public const SETTING = 'ai.budget.commandcode';
    public const DEFAULT = 25000000;
    public const MAX = 1000000000;

    public function __construct(private readonly Connection $db, private readonly SettingsService $settings) {}

    public function save(string $usd): void
    {
        try {
            $amount = ReportRoundCatalog::parseBudget($usd);
        } catch (\DomainException) {
            throw new \DomainException('commandcode_budget');
        }
        if ($amount > self::MAX) throw new \DomainException('commandcode_budget');
        $this->settings->save([self::SETTING=>(string)$amount]);
    }

    public function limit(): int
    {
        return (int)$this->db->fetchOne('SELECT COALESCE((SELECT CAST(value AS INTEGER) FROM setting WHERE id=?), ?)',
            [self::SETTING, self::DEFAULT]);
    }

    public function remaining(): int
    {
        return max(0, $this->limit() - (int)$this->db->fetchOne(
            'SELECT COALESCE(SUM(COALESCE(charged, reserved)), 0) FROM commandcode_spend'));
    }

    /** One write statement checks the live limit and commits the reservation before HTTP. */
    public function reserve(int $estimate): ?string
    {
        $id = Uuid::v7()->toRfc4122();
        $inserted = $this->db->executeStatement('INSERT INTO commandcode_spend (id, reserved)
            SELECT ?, ? FROM (SELECT COALESCE(SUM(COALESCE(charged,reserved)),0) AS spent FROM commandcode_spend),
                (SELECT CAST(COALESCE((SELECT value FROM setting WHERE id=?), ?) AS INTEGER) AS cap)
            WHERE spent < cap AND spent + ? <= cap',
            [$id, $estimate, self::SETTING, self::DEFAULT, $estimate]);
        return $inserted ? $id : null;
    }

    public function settle(string $id, array $profile, array $outcome): void
    {
        // If usage is absent or uncertain, the reservation continues to count.
        $cost = match (true) {
            !empty($outcome['no_charge']) => 0,
            $outcome['state'] === 'model_mismatch' => null,
            default => ReportRoundCatalog::calculated($profile, $outcome['usage'] ?? null),
        };
        if ($cost !== null) {
            $this->db->executeStatement('UPDATE commandcode_spend SET charged=? WHERE id=? AND charged IS NULL', [$cost, $id]);
        }
    }
}
