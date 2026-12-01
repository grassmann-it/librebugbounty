<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};
use Symfony\Component\Uid\Uuid;

final class DisclosureBudget
{
    public const MAX = 1000000000;
    public const DEFAULTS = [
        'stages.budget' => 25000000,
        'ai.budget.openai' => 50000000,
        'ai.budget.anthropic' => 20000000,
        'ai.budget.google' => 40000000,
        CommandCodeBudget::SETTING => CommandCodeBudget::DEFAULT,
    ];
    private const CASE_WEB_DISCOVERIES = "d.finding_id=? AND d.provider='ai_web'
        AND json_type(d.result,'$.metadata.cached_from') IS NULL AND json_type(d.result,'$.metadata.reused_from') IS NULL";

    public function __construct(private readonly Connection $db) {}

    public static function parse(mixed $usd): int
    {
        if (is_float($usd)) {
            if (!is_finite($usd) || $usd < 0 || $usd > self::MAX / 1000000) throw new \DomainException('budget_invalid');
            $amount = (int)round($usd * 1000000);
            if ((float)($amount / 1000000) !== $usd) throw new \DomainException('budget_invalid');
            return $amount;
        }
        if (!is_string($usd) && !is_int($usd)) throw new \DomainException('budget_invalid');
        try {
            $amount = ReportRoundCatalog::parseBudget((string)$usd);
        } catch (\DomainException) {
            throw new \DomainException('budget_invalid');
        }
        if ($amount > self::MAX) throw new \DomainException('budget_invalid');
        return $amount;
    }

    public function limit(string $key): int
    {
        $value = $this->db->fetchOne('SELECT value FROM setting WHERE id=?', [$key]);
        return $value === false ? self::DEFAULTS[$key] : max(0, min(self::MAX, (int)$value));
    }

    public function create(?int $limit = null): string
    {
        $id = (string)Uuid::v7();
        $this->db->insert('disclosure_budget', ['id'=>$id, 'limit_microusd'=>$limit ?? $this->limit('stages.budget')]);
        return $id;
    }

    public function discardUnused(string $id): void
    {
        $this->db->executeStatement("DELETE FROM disclosure_budget WHERE id=:id
            AND NOT EXISTS (SELECT 1 FROM disclosure_stage_run WHERE json_extract(details,'$.budgetId')=:id)
            AND NOT EXISTS (SELECT 1 FROM disclosure_spend WHERE budget_id=:id)", ['id'=>$id]);
    }

    public function reset(string $id, int $limit): void
    {
        $this->db->update('disclosure_budget', ['limit_microusd'=>$limit], ['id'=>$id]);
    }

    public function queueBlocked(?string $id, int $estimate = 0, int $released = 0): bool
    {
        if ($id === null) return false;
        $limit = (int)$this->db->fetchOne('SELECT limit_microusd FROM disclosure_budget WHERE id=?', [$id]);
        $spent = $this->queueSpent($id) - $released;
        return $spent >= $limit || $estimate > $limit - $spent;
    }

    public function providerBlocked(string $provider, int $estimate): bool
    {
        if (!in_array($provider, ['openai', 'anthropic', 'google'], true)) return false;
        $limit = $this->limit('ai.budget.'.$provider);
        $spent = $this->providerSpent($provider);
        return $spent >= $limit || $estimate > $limit - $spent;
    }

    public function queueSpent(string $id): int
    {
        return $this->spent('budget_id', $id);
    }

    public function providerSpent(string $provider): int
    {
        return $this->spent('provider', $provider);
    }

    private function spent(string $field, string $value): int
    {
        return (int)$this->db->fetchOne('SELECT COALESCE(SUM(COALESCE(charged,reserved)),0) FROM disclosure_spend WHERE '.$field.'=?', [$value]);
    }

    public function caseWebSpent(string $finding): int
    {
        return (int)$this->db->fetchOne("SELECT COALESCE(SUM(COALESCE(charged,reserved)),0) FROM disclosure_spend
            WHERE id IN (SELECT json_extract(d.result,'$.metadata.lookup_id') FROM contact_discovery d
                WHERE ".self::CASE_WEB_DISCOVERIES.")", [$finding]);
    }

    public function webRetrySettlements(string $finding, string $domain, array $jobs, array $recoverable): array
    {
        // Uncertain bookings stay reserved. A confirmed result without metering uses the estimate.
        return $this->db->fetchAllAssociative("SELECT s.id,s.budget_id,s.reserved,
                MAX(COALESCE(json_extract(w.result,'$.metadata.cost_microusd'),
                    json_extract(d.result,'$.metadata.cost_microusd'), CASE
                    WHEN w.state='unknown' THEN NULL
                    WHEN w.state='completed' OR json_extract(d.result,'$.status') IN ('found','not_found')
                        THEN s.reserved
                    WHEN w.state='rejected' THEN 0 END)) AS charge
            FROM contact_discovery d JOIN disclosure_spend s ON s.id=json_extract(d.result,'$.metadata.lookup_id')
            JOIN ai_web_domain_lookup w ON w.id=s.id
            WHERE ".self::CASE_WEB_DISCOVERIES." AND s.charged IS NULL AND w.domain=?
                AND (w.id IN (?) OR (d.id IN (?) AND w.state IN ('completed','rejected','failed')))
            GROUP BY s.id HAVING charge IS NOT NULL ORDER BY s.id", [$finding, $domain, $recoverable, $jobs],
            [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING, ArrayParameterType::STRING]);
    }

    public static function provider(array $connection): string
    {
        $host = strtolower((string)parse_url($connection['endpoint'] ?? '', PHP_URL_HOST));
        return match ($host) {
            'api.openai.com' => 'openai',
            'api.anthropic.com' => 'anthropic',
            'generativelanguage.googleapis.com' => 'google',
            default => CommandCodeAdapter::usesConnection($connection) ? 'commandcode' : 'other',
        };
    }

    /** The installation-wide text budget counts each metered model attempt once. */
    public static function textSpent(Connection $db): int
    {
        $spent = 0;
        if ($db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='ai_text_attempt' AND type='table'")) {
            $spent = (int)$db->fetchOne("SELECT COALESCE(SUM(COALESCE(reconciled,provider_cost,calculated,reserved)),0)
                FROM ai_text_attempt WHERE simulated=0 AND json_extract(tariff, '$.billing') IS NOT 'subscription'");
        }
        if ($db->fetchOne("SELECT 1 FROM pragma_table_info('disclosure_spend') WHERE name='finding_analysis'")) {
            $choice = $db->fetchOne("SELECT 1 FROM pragma_table_info('disclosure_spend') WHERE name='contact_choice'") ? ' OR contact_choice=1' : '';
            $bundle = $db->fetchOne("SELECT 1 FROM pragma_table_info('disclosure_spend') WHERE name='operator_bundle'") ? ' OR operator_bundle=1' : '';
            $spent += (int)$db->fetchOne('SELECT COALESCE(SUM(COALESCE(charged,reserved)),0) FROM disclosure_spend WHERE finding_analysis=1'.$choice.$bundle);
        }
        return $spent;
    }

    /** Reserve under a SQLite write lock. Null means the reservation is committed. */
    public function reserve(string $id, ?string $budget, string $provider, int $estimate, ?int $textLimit = null, bool $contactChoice = false, bool $operatorBundle = false): ?string
    {
        return $this->db->transactional(function () use ($id, $budget, $provider, $estimate, $textLimit, $contactChoice, $operatorBundle): ?string {
            $this->db->executeStatement('UPDATE disclosure_spend SET reserved=reserved WHERE 0');
            if ($this->queueBlocked($budget, $estimate)) return 'budget_reached';
            if ($this->providerBlocked($provider, $estimate)) return 'provider_budget';
            if ($textLimit !== null && $estimate > $textLimit - self::textSpent($this->db)) return 'route_budget';
            [$purpose, $flags] = match (true) {
                $operatorBundle => ['operator_bundle', ['operator_bundle'=>1]],
                $contactChoice => ['contact', ['contact_choice'=>1]],
                $textLimit !== null => ['cribrum', ['finding_analysis'=>1]],
                default => ['provider_request', []],
            };
            $booking = ['id'=>$id, 'budget_id'=>$budget, 'provider'=>$provider, 'reserved'=>$estimate] + $flags;
            // The booking metadata is additive to the legacy budget schema.
            $columns = $this->db->fetchFirstColumn("SELECT name FROM pragma_table_info('disclosure_spend') WHERE name IN ('created_at','purpose')");
            $this->db->insert('disclosure_spend', $booking + array_intersect_key(
                ['created_at'=>time(), 'purpose'=>$purpose], array_flip($columns),
            ));
            return null;
        });
    }

    public function settle(string $id, ?int $charged): void
    {
        if ($charged !== null) {
            $this->db->update('disclosure_spend', ['charged'=>$charged], ['id'=>$id, 'charged'=>null]);
        }
    }
}
