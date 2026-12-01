<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class NanoGptAdapter
{
    public const BASE = 'https://api.nano-gpt.com/api/v1';
    private const SUBSCRIPTION_BASE = 'https://api.nano-gpt.com/api/subscription/v1';
    public const SUBSCRIPTION_USAGE_ENDPOINT = self::SUBSCRIPTION_BASE.'/usage';
    public const QUOTA_ENDPOINT = 'https://nano-gpt.com/api/management/v1/subscription/usage';
    public const KEY_PAGE = 'https://nano-gpt.com/api';
    public const TOKEN_PAGE = 'https://nano-gpt.com/settings#management-api-tokens';

    public static function isManagementToken(#[\SensitiveParameter] string $key): bool
    {
        return preg_match('/^sk-nano-mgmt-[A-Za-z0-9_-]+$/D', $key) === 1 && strlen($key) <= 512;
    }

    public static function usesConnection(array $connection): bool
    {
        return ($connection['endpoint'] ?? null) === self::BASE.'/chat/completions'
            && str_starts_with($connection['credential'] ?? '', 'setup:nanogpt:');
    }

    public static function chatBody(array $body, string $billing): array
    {
        $body['provider']['data_collection'] = 'deny';
        $body['provider']['zdr'] = true;
        if ($billing === 'metered') $body['billing_mode'] = 'paygo';
        return $body;
    }

    public static function fetchCatalog(HttpClientInterface $client, #[\SensitiveParameter] string $key): array
    {
        // /models is public and can return HTTP 200 even with the wrong key.
        self::subscriptionUsage($client, $key);
        $url = self::BASE.'/models?detailed=true';
        $models = self::models(self::get($client, $url, $key, AiModelImport::MAX_BYTES));
        $included = self::models(self::get($client, self::SUBSCRIPTION_BASE.'/models?detailed=true', $key, AiModelImport::MAX_BYTES));
        $models += $included;
        if (!$models || count($models) > AiModelImport::MAX_MODELS) throw new \DomainException('nanogpt_response');
        $rates = [];
        foreach ($models as $model => $row) {
            $price = self::rates($row['pricing'] ?? null, $url);
            if ($price !== null) $rates[$model] = $price;
        }
        return ['models'=>array_column($models, 'id'), 'included'=>array_fill_keys(array_keys($included), true), 'rates'=>$rates];
    }

    public static function allowsPaidBalance(HttpClientInterface $client, #[\SensitiveParameter] string $key): bool
    {
        $usage = self::subscriptionUsage($client, $key);
        if ($usage['active'] !== true) throw new \DomainException('nanogpt_response');
        return $usage['routing']['paidSpendPolicyAllowsBalance'];
    }

    public static function quota(HttpClientInterface $client, #[\SensitiveParameter] string $key): array
    {
        $data = self::get($client, self::QUOTA_ENDPOINT, $key, 131072);
        if (!is_bool($data['active'] ?? null) || !in_array($data['state'] ?? null, ['active','grace','inactive'], true)) {
            throw new \DomainException('quota_unavailable');
        }
        $windows = [];
        $fields = [
            'dailyInputTokens'=>['day', 'input_tokens', $data['limits']['dailyInputTokens'] ?? null],
            'weeklyInputTokens'=>['week', 'input_tokens', $data['limits']['weeklyInputTokens'] ?? null],
            'dailyImages'=>['day', 'images', $data['limits']['dailyImages'] ?? null],
        ];
        if (($data['usageUnits'] ?? null) === 'tokens') $fields['tokens'] = ['trial', 'tokens', $data['tokenLimits']['total'] ?? null];
        foreach ($fields as $field => [$window, $unit, $limit]) {
            $row = $data[$field] ?? null;
            $max = self::number($limit);
            if ($row === null && $max === null) continue;
            $degraded = !is_array($row) || ($row['degraded'] ?? false) !== false;
            $used = $degraded ? null : self::number($row['used'] ?? null);
            $left = $degraded ? null : self::number($row['remaining'] ?? null);
            $fraction = $degraded ? null : self::number($row['percentUsed'] ?? null);
            $ms = $row['resetAt'] ?? null;
            $windows[] = ['window'=>$window, 'unit'=>$unit, 'used'=>$used, 'left'=>$left, 'max'=>$max,
                'percent'=>$fraction === null ? null : 100 * max(0, 1 - $fraction),
                'reset'=>is_int($ms) && $ms >= 1000 && $ms < 4102444800000 ? intdiv($ms, 1000) : null,
                'unknown'=>$used === null && $left === null && $fraction === null];
        }
        return ['windows'=>$windows, 'state'=>$data['active'] ? $data['state'] : 'inactive'];
    }

    private static function subscriptionUsage(HttpClientInterface $client, #[\SensitiveParameter] string $key): array
    {
        $usage = self::get($client, self::SUBSCRIPTION_USAGE_ENDPOINT, $key, 131072);
        if (!is_bool($usage['active'] ?? null) || !is_bool($usage['routing']['paidSpendPolicyAllowsBalance'] ?? null)) {
            throw new \DomainException('nanogpt_response');
        }
        return $usage;
    }

    private static function models(array $payload): array
    {
        $rows = $payload['data'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) throw new \DomainException('nanogpt_response');
        $models = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            if (!AiModelImport::validId($id)) throw new \DomainException('nanogpt_response');
            if (($row['available'] ?? true) === false || in_array($row['visibility'] ?? null, ['hide','hidden'], true)) continue;
            $models[$id] = $row;
        }
        return $models;
    }

    private static function rates(mixed $pricing, string $source): ?array
    {
        if (!is_array($pricing) || ($pricing['currency'] ?? null) !== 'USD' || ($pricing['unit'] ?? null) !== 'per_million_tokens'
            || isset($pricing['note']) || isset($pricing['firstContextThresholdTokens']) || isset($pricing['highContextThresholdTokens'])) return null;
        $input = self::number($pricing['prompt'] ?? null);
        $output = self::number($pricing['completion'] ?? null);
        $cacheRead = self::number($pricing['cacheReadInputPer1kTokens'] ?? null);
        $cached = $cacheRead === null ? $input : $cacheRead * 1000;
        if (!$input || !$output || max($input, $output, $cached) > 10000) return null;
        return ['source'=>$source, 'checked'=>gmdate('Y-m-d'), 'currency'=>'USD',
            'input'=>(int)ceil($input * 1000), 'cached'=>(int)ceil($cached * 1000), 'output'=>(int)ceil($output * 1000)];
    }

    private static function number(mixed $value): int|float|null
    {
        return (is_int($value) || is_float($value)) && is_finite((float)$value) && $value >= 0 ? $value : null;
    }

    private static function get(HttpClientInterface $client, string $url, #[\SensitiveParameter] string $key, int $maxBytes): array
    {
        $response = null;
        try {
            $response = $client->request('GET', $url, [
                'auth_bearer'=>$key, 'headers'=>['Accept'=>'application/json'], 'proxy'=>'', 'max_redirects'=>0,
                'timeout'=>6, 'max_duration'=>8, 'on_progress'=>static function (int $got, int $size) use ($maxBytes): void {
                    if (max($got, $size) > $maxBytes) throw new \LengthException();
                },
            ]);
            $status = $response->getStatusCode();
            $data = null;
            if ($status === 200) {
                $body = $response->getContent(false);
                if (strlen($body) <= $maxBytes && !str_contains($body, $key)) $data = json_decode($body, true, 24);
            }
        } catch (\Throwable) {
            throw new \DomainException('nanogpt_response');
        } finally {
            $response?->cancel();
        }
        if (!is_array($data)) throw new \DomainException(match ($status) {
            401, 403 => 'nanogpt_auth', 429 => 'nanogpt_rate_limit', default => 'nanogpt_response',
        });
        return $data;
    }
}
