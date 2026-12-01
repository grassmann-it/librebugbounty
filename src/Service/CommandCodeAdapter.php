<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class CommandCodeAdapter
{
    public const BASE = 'https://api.commandcode.ai/provider/v1';
    public const CHAT_ENDPOINT = self::BASE.'/chat/completions';
    public const QUOTA_ENDPOINT = 'https://api.commandcode.ai/alpha/whoami?limits=1';
    public const DOCS = 'https://commandcode.ai/docs/provider';
    public const STUDIO = 'https://commandcode.ai/docs/studio';
    private const CREDITS_ENDPOINT = 'https://api.commandcode.ai/alpha/billing/credits';

    public static function usesConnection(array $connection): bool
    {
        return ($connection['protocol'] ?? null) === 'chat-completions'
            && ($connection['endpoint'] ?? null) === self::CHAT_ENDPOINT;
    }

    public static function error(int $status): string
    {
        return match ($status) {
            401, 403 => 'commandcode_auth',
            429 => 'commandcode_rate_limit',
            default => 'commandcode_response',
        };
    }

    public static function errorMessage(string $code): ?string
    {
        return match ($code) {
            'commandcode_auth' => 'Command Code hat den API-Schlüssel abgelehnt.',
            'commandcode_rate_limit' => 'Command Code hat das Anfragelimit erreicht. Versuche es später erneut.',
            'commandcode_response' => 'Command Code hat keine lesbaren Daten geliefert.',
            default => null,
        };
    }

    public static function quota(HttpClientInterface $client, #[\SensitiveParameter] string $key): array
    {
        $identity = self::get($client, self::QUOTA_ENDPOINT, $key);
        $windows = self::identityLimits($identity, $key);

        $org = $identity['org']['id'] ?? null;
        $query = is_string($org) && $org !== '' && strlen($org) <= 200 && !str_contains($org, $key) ? '?orgId='.rawurlencode($org) : '';
        try {
            $billing = self::get($client, self::CREDITS_ENDPOINT.$query, $key);
        } catch (\DomainException) {
            return ['windows'=>$windows, 'partial'=>true];
        }
        foreach (['monthlyCredits'=>'monthly_credits', 'purchasedCredits'=>'purchased_credits', 'freeCredits'=>'free_credits'] as $field => $label) {
            $left = self::number($billing['credits'][$field] ?? null);
            if ($left !== null) $windows[] = ['window'=>$label, 'unit'=>'usd_credits', 'left'=>$left];
        }
        foreach (['fiveHour'=>'five_hours', 'weekly'=>'week'] as $field => $label) {
            $data = $billing['windowLimits'][$field] ?? [];
            $window = self::window($label, $data['cap'] ?? null, $data['used'] ?? null, $data['resetAt'] ?? null);
            if ($window !== null) $windows[] = $window;
        }
        return ['windows'=>$windows];
    }

    public static function identityLimits(#[\SensitiveParameter] array $identity, #[\SensitiveParameter] string $key): array
    {
        $windows = [];
        $limits = $identity['orgLimits'] ?? null;
        foreach (is_array($limits) ? array_slice($limits, 0, 32) : [] as $limit) {
            if (!is_array($limit)) continue;
            $modelScoped = ($limit['scope'] ?? null) === 'model';
            $model = $limit['model'] ?? null;
            if ($modelScoped && (!AiModelImport::validId($model) || str_contains($model, $key))) continue;
            $window = self::window($modelScoped ? 'organization_model' : 'organization',
                $limit['limit'] ?? null, $limit['spent'] ?? null, $limit['resetAt'] ?? null);
            if ($window !== null) $windows[] = $modelScoped ? $window + ['model'=>$model] : $window;
        }
        return $windows;
    }

    private static function window(string $label, mixed $cap, mixed $spent, mixed $reset): ?array
    {
        $max = self::number($cap);
        $used = self::number($spent);
        if ($max === null && $used === null) return null;
        return ['window'=>$label, 'unit'=>'usd_credits', 'max'=>$max, 'used'=>$used,
            'left'=>$max !== null && $used !== null ? max(0, $max - $used) : null, 'reset'=>AiPlanQuota::reset($reset)];
    }

    private static function number(mixed $value): int|float|null
    {
        return (is_int($value) || is_float($value)) && is_finite((float)$value) && $value >= 0 ? $value : null;
    }

    private static function get(HttpClientInterface $client, string $url, #[\SensitiveParameter] string $key): array
    {
        $response = null;
        try {
            $response = $client->request('GET', $url, [
                'auth_bearer'=>$key, 'headers'=>['Accept'=>'application/json'], 'proxy'=>'', 'max_redirects'=>0,
                'timeout'=>6, 'max_duration'=>8, 'on_progress'=>static function (int $got, int $size): void {
                    if (max($got, $size) > 131072) throw new \LengthException();
                },
            ]);
            $status = $response->getStatusCode();
            if ($status === 200) {
                $body = $response->getContent(false);
                if (strlen($body) <= 131072 && str_starts_with(ltrim($body), '{') && !str_contains($body, $key)) {
                    $data = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
                    if (is_array($data)) return $data;
                }
            }
        } catch (\Throwable) {
            $status = 0;
        } finally {
            $response?->cancel();
        }
        throw new \DomainException(self::error($status));
    }
}
