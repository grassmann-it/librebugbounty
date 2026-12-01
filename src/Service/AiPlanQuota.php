<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Read-only provider account limits. Snapshots are bound to the saved account generation. */
final class AiPlanQuota
{
    public const ENDPOINTS = [
        'synthetic' => 'https://api.synthetic.new/v2/quotas',
        'zaicoding' => 'https://api.z.ai/api/monitor/usage/quota/limit',
        'nanogpt' => NanoGptAdapter::QUOTA_ENDPOINT,
        'commandcode' => CommandCodeAdapter::QUOTA_ENDPOINT,
    ];

    public function __construct(private readonly AiConnectionStore $accounts, private readonly HttpClientInterface $client,
        private readonly SettingsService $settings) {}

    public function snapshot(string $id, string $generation): ?array
    {
        $json = $this->settings->getString('ai.quota.'.$id.'.'.$generation);
        return $json === '' ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    public function refresh(string $id, string $generation): ?array
    {
        if (!isset(self::ENDPOINTS[$id])) throw new \DomainException('account');
        if ($id === 'nanogpt') {
            $token = $this->accounts->nanoGptManagementToken($generation);
            if ($token === null) return null;
            return $this->saveSnapshot($id, $generation, NanoGptAdapter::quota($this->client, $token));
        }
        $key = $this->accounts->credential($id, AiConnectionStore::PRESETS[$id]['base'], $generation);
        if (!$key) throw new \DomainException('account');
        if ($id === 'commandcode') {
            return $this->saveSnapshot($id, $generation, CommandCodeAdapter::quota($this->client, $key));
        }
        try {
            $response = $this->client->request('GET', self::ENDPOINTS[$id], [
                'headers'=>['Authorization'=>($id === 'synthetic' ? 'Bearer ' : '').$key, 'Accept'=>'application/json'],
                'max_redirects'=>0, 'timeout'=>6, 'max_duration'=>8,
                'on_progress'=>static function (int $received, int $size): void {
                    if (max($received, $size) > 131072) throw new \LengthException();
                },
            ]);
            if ($response->getStatusCode() !== 200) throw new \UnexpectedValueException();
            $body = $response->getContent(false);
            if (strlen($body) > 131072) throw new \LengthException();
            $data = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
            $windows = $id === 'synthetic' ? self::synthetic($data) : self::zai($data);
            if (!$windows) throw new \UnexpectedValueException();
        } catch (\Throwable) {
            throw new \DomainException('quota_unavailable');
        }
        return $this->saveSnapshot($id, $generation, ['windows'=>$windows]);
    }

    private function saveSnapshot(string $id, string $generation, array $snapshot): array
    {
        $snapshot = ['time'=>time()] + $snapshot;
        $this->settings->save(['ai.quota.'.$id.'.'.$generation=>ReportRoundCatalog::json($snapshot)]);
        return $snapshot;
    }

    private static function number(mixed $v, ?float $max = null): int|float|null
    {
        if (!(is_int($v) || is_float($v)) || !is_finite((float)$v) || $v < 0 || ($max !== null && $v > $max)) return null;
        return $v;
    }

    public static function reset(mixed $value): ?int
    {
        if (is_int($value)) {
            if ($value > 9999999999) $value = intdiv($value, 1000);
            return $value > 0 && $value < 4102444800 ? $value : null;
        }
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T[\d:.]+(?:Z|[+-]\d{2}:?\d{2})$/D', $value)) return null;
        return strtotime($value) ?: null;
    }

    private static function synthetic(array $data): array
    {
        $out = [];
        $plan = $data['planWeeklyLimit'] ?? [];
        $credits = $data['weeklyTokenLimit'] ?? [];
        $percent = self::number($plan['percentRemaining'] ?? null, 100);
        if ($percent !== null) {
            $out[] = ['window'=>'week','percent'=>$percent,'reset'=>self::reset($plan['nextRegenAt'] ?? null)];
        } elseif (is_array($credits)) {
            $percent = self::number($credits['percentRemaining'] ?? null, 100);
            $left = $credits['remainingCredits'] ?? null;
            if (!is_string($left) || !preg_match('/^\d{1,40}(?:\.\d{1,40})?$/D', $left)) $left = null;
            if ($percent !== null || $left !== null) $out[] = ['window'=>'week','unit'=>'credits','percent'=>$percent,'left'=>$left,'reset'=>self::reset($credits['nextRegenAt'] ?? null)];
        }
        $hasWeekly = (bool)$out;
        $rolling = $data['rollingFiveHourLimit'] ?? [];
        $left = self::number($rolling['remaining'] ?? null);
        $max = self::number($rolling['max'] ?? null);
        if ($left !== null || $max !== null) $out[] = ['window'=>'five_hours','unit'=>'units','left'=>$left,'max'=>$max,'reset'=>self::reset($rolling['nextTickAt'] ?? null)];
        $old = $data['subscription'] ?? [];
        $max = self::number($old['limit'] ?? null);
        $used = self::number($old['requests'] ?? null);
        if (!$hasWeekly && ($used !== null || $max !== null)) {
            $out[] = ['window'=>'subscription','unit'=>'units','left'=>($max !== null && $used !== null && $used <= $max) ? $max-$used : null,
                'used'=>$used, 'max'=>$max,'reset'=>self::reset($old['renewsAt'] ?? null)];
        }
        return $out;
    }

    private static function zai(array $data): array
    {
        if (($data['success'] ?? true) !== true || !in_array($data['code'] ?? 200, [200,0,'200','0'], true)) return [];
        $out = [];
        $units = ['CREDIT_LIMIT'=>'credits','TOKENS_LIMIT'=>'tokens','TIME_LIMIT'=>'requests'];
        foreach (array_slice($data['data']['limits'] ?? [], 0, 32) as $window) {
            $unit = $units[$window['type'] ?? ''] ?? null;
            if (!$unit) continue;
            $period = match ([(int)($window['unit'] ?? 0),(int)($window['number'] ?? 0)]) {
                [3,5] => 'five_hours', [6,1] => 'week', default => 'window',
            };
            $usedPercent = self::number($window['percentage'] ?? null, 100);
            $used = self::number($window['currentValue'] ?? null);
            $max = self::number($window['usage'] ?? null);
            $left = self::number($window['remaining'] ?? null);
            if ($usedPercent === null && $used === null && $max === null && $left === null) continue;
            $out[] = ['window'=>$period,'unit'=>$unit,'percent'=>$usedPercent === null ? null : 100-$usedPercent,
                'used'=>$used,'max'=>$max,'left'=>$left,'reset'=>self::reset($window['nextResetTime'] ?? null)];
        }
        return $out;
    }
}
