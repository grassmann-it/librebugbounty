<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OpenRouter chat-completions contract for Zero Data Retention.
 *
 * Strict ZDR requires the OpenRouter account to use "ZDR only" for both
 * Google models and all other models, with Safety Retention fallbacks excluded.
 * Account-wide default plugins must be disabled, including web search.
 * Requests set `provider.zdr = true` and `provider.data_collection = 'deny'`
 * for inference routing. OpenRouter applies account defaults for plugins
 * when the request omits `plugins`.
 * A pinned upstream restricts provider selection to the pin and disables fallbacks.
 *
 * Catalog prices are converted to integer micro-USD per one million tokens
 * with exact decimal string arithmetic. An unknown price stays `null`.
 */
final class OpenRouterAdapter
{
    public const BASE = 'https://openrouter.ai/api/v1';
    public const CHAT_ENDPOINT = self::BASE.'/chat/completions';
    public const MODELS_ENDPOINT = 'https://openrouter.ai/api/v1/models';
    public const TITLE = 'LibreBugBounty';
    public const PRICE_UNIT = 'micro_usd_per_million_tokens';

    /** USD per token × 10^12 = micro-USD per 1M tokens. */
    private const PRICE_SCALE = 12;
    /** Prices above 10,000 USD per 1M tokens are treated as implausible and therefore unknown. */
    private const MAX_RATE = 10_000_000_000;
    private const MAX_CONTEXT = 100_000_000;
    private const UPSTREAM = '#^[a-z0-9][a-z0-9._-]{0,63}(?:/[a-z0-9][a-z0-9._-]{0,63}){0,3}$#D';

    public static function usesConnection(array $connection): bool
    {
        return ($connection['protocol'] ?? 'chat-completions') === 'chat-completions'
            && ($connection['endpoint'] ?? null) === self::CHAT_ENDPOINT;
    }

    /** @return array<string,string> */
    public static function headers(#[\SensitiveParameter] string $key, ?string $referer = null, string $title = self::TITLE): array
    {
        if ($key === '' || strlen($key) > 512 || preg_match('/^[\x21-\x7e]+$/D', $key) !== 1) {
            throw new \DomainException('openrouter_auth');
        }
        if ($title === '' || strlen($title) > 80 || preg_match('/^[\x20-\x7e]+$/D', $title) !== 1) {
            throw new \DomainException('openrouter_config');
        }
        $headers = ['Authorization'=>'Bearer '.$key, 'Accept'=>'application/json', 'X-Title'=>$title];
        if ($referer !== null) {
            $url = parse_url($referer);
            if (strlen($referer) > 512 || preg_match('/^[\x21-\x7e]+$/D', $referer) !== 1 || !is_array($url)
                || !in_array($url['scheme'] ?? null, ['https', 'http'], true) || ($url['host'] ?? '') === ''
                || isset($url['user']) || isset($url['pass'])) {
                throw new \DomainException('openrouter_config');
            }
            $headers['HTTP-Referer'] = $referer;
        }
        return $headers;
    }

    /**
     * Adds the fail-closed `provider` routing object to a chat-completions body.
     *
     * The account must use "ZDR only" without Safety Retention fallbacks and
     * have all default plugins disabled, including web search. The adapter
     * rejects request-level plugins and OpenRouter server tools.
     *
     * @throws \DomainException when the request violates ZDR or its routing constraints
     */
    public static function chatBody(
        #[\SensitiveParameter] array $body,
        #[\SensitiveParameter] ?string $upstream = null,
        bool $requireZdr = true,
    ): array
    {
        if (!$requireZdr) {
            throw new \DomainException('openrouter_zdr_required');
        }
        // Validate and return the same JSON snapshot even for stateful serializers.
        try {
            $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 64);
            $decoded = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new \DomainException('openrouter_body');
        }
        $body = (array)self::normalizeJsonValue($decoded);

        $model = $body['model'] ?? null;
        if (!self::validModelId($model)) {
            throw new \DomainException('openrouter_model');
        }
        // Plugins and server tools can process data outside the provider's ZDR policy.
        if (array_key_exists('plugins', $body)) {
            throw new \DomainException('openrouter_plugins');
        }
        foreach ((array)($body['tools'] ?? []) as $tool) {
            $tool = (array)$tool;
            $function = (array)($tool['function'] ?? []);
            foreach ([$tool['type'] ?? null, $tool['id'] ?? null, $function['name'] ?? null] as $identifier) {
                if (is_string($identifier) && stripos($identifier, 'openrouter:') === 0) {
                    throw new \DomainException('openrouter_server_tool_disallowed');
                }
            }
        }
        $provider = $body['provider'] ?? [];
        if ($provider instanceof \stdClass) {
            $provider = (array)$provider;
        }
        if (!is_array($provider) || ($provider !== [] && array_is_list($provider))) {
            throw new \DomainException('openrouter_provider');
        }
        if ($upstream !== null && preg_match(self::UPSTREAM, $upstream) !== 1) {
            throw new \DomainException('openrouter_provider');
        }

        if (array_key_exists('zdr', $provider) && $provider['zdr'] !== true) {
            throw new \DomainException('openrouter_zdr_required');
        }
        if (array_key_exists('data_collection', $provider) && $provider['data_collection'] !== 'deny') {
            throw new \DomainException('openrouter_zdr_required');
        }
        // Presets can add model fallbacks, just like explicit fallback fields.
        if (array_key_exists('models', $body) || array_key_exists('route', $body) || array_key_exists('preset', $body)) {
            throw new \DomainException('openrouter_fallback');
        }
        $provider['zdr'] = true;
        $provider['data_collection'] = 'deny';

        if (array_key_exists('ignore', $provider)) {
            $ignore = $provider['ignore'];
            if (!is_array($ignore) || !array_is_list($ignore)) {
                throw new \DomainException('openrouter_fallback');
            }
            foreach ($ignore as $entry) {
                $slug = is_string($entry) ? strtolower($entry) : '';
                // The trailing slash makes a full slug or any of its segment prefixes match.
                if (preg_match(self::UPSTREAM, $slug) !== 1
                    || ($upstream !== null && str_starts_with($upstream.'/', $slug.'/'))) {
                    throw new \DomainException('openrouter_fallback');
                }
            }
        }

        if ($upstream !== null) {
            if (array_key_exists('allow_fallbacks', $provider) && $provider['allow_fallbacks'] !== false) {
                throw new \DomainException('openrouter_fallback');
            }
            if (array_key_exists('order', $provider) && $provider['order'] !== [$upstream]) {
                throw new \DomainException('openrouter_fallback');
            }
            if (array_key_exists('only', $provider) && $provider['only'] !== [$upstream]) {
                throw new \DomainException('openrouter_fallback');
            }
            $provider['order'] = [$upstream];
            $provider['only'] = [$upstream];
            $provider['allow_fallbacks'] = false;
        } elseif (array_key_exists('order', $provider)) {
            // An ordering without a verified pin would still fall back silently.
            throw new \DomainException('openrouter_fallback');
        }

        $body['provider'] = $provider;
        return $body;
    }

    private static function normalizeJsonValue(#[\SensitiveParameter] mixed $value): mixed
    {
        if (!is_array($value) && !($value instanceof \stdClass)) {
            return $value;
        }

        $entries = array_map(self::normalizeJsonValue(...), (array)$value);
        // Empty and sequentially numbered JSON objects would re-encode as lists.
        return $value instanceof \stdClass && array_is_list($entries) ? (object)$entries : $entries;
    }

    /** OpenRouter must report exactly the requested model; aliases or silent substitutions count as `model_mismatch`. */
    public static function exactModelMatch(string $requested, ?string $reported): bool
    {
        return $requested === $reported && self::validModelId($requested);
    }

    /**
     * @return array<string,array{id:string,name:string,contextLength:int,pricing:array{unit:string,input:?int,output:?int,cacheRead:?int}}>
     */
    public static function parseCatalog(#[\SensitiveParameter] mixed $payload): array
    {
        if (is_string($payload)) {
            if (strlen($payload) > AiModelImport::MAX_BYTES) throw new \DomainException('openrouter_response');
            $payload = json_decode($payload, false, 24);
        }
        $rows = $payload instanceof \stdClass
            ? ($payload->data ?? null)
            : (is_array($payload) ? ($payload['data'] ?? null) : null);
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > AiModelImport::MAX_MODELS) {
            throw new \DomainException('openrouter_response');
        }
        // An ID listed twice has ambiguous limits and prices, even if one row is invalid.
        $seen = [];
        $models = [];
        foreach ($rows as $row) {
            if ($row instanceof \stdClass) {
                $row = (array)$row;
            }
            $id = is_array($row) ? ($row['id'] ?? null) : null;
            if (!is_string($id)) {
                continue;
            }
            if (isset($seen[$id])) {
                unset($models[$id]);
                continue;
            }
            $seen[$id] = true;
            $model = self::catalogEntry($row);
            if ($model !== null) {
                $models[$id] = $model;
            }
        }
        if (!$models) throw new \DomainException('openrouter_response');
        return $models;
    }

    /** Converts an OpenRouter per-token USD decimal string to micro-USD per 1M tokens, rounding up. */
    public static function microUsdPerMillion(mixed $value): ?int
    {
        if (!is_string($value) || preg_match('/^(0|[1-9][0-9]{0,5})(?:\.([0-9]{1,24}))?$/D', $value, $match) !== 1) {
            return null;
        }
        $fraction = $match[2] ?? '';
        $digits = ltrim($match[1].substr(str_pad($fraction, self::PRICE_SCALE, '0'), 0, self::PRICE_SCALE), '0');
        $rate = $digits === '' ? 0 : (int)$digits;
        if (trim(substr($fraction, self::PRICE_SCALE), '0') !== '') $rate++;
        return $rate <= self::MAX_RATE ? $rate : null;
    }

    public static function error(int $status, #[\SensitiveParameter] mixed $body = null): string
    {
        return match (true) {
            $status === 401, $status === 403 => 'openrouter_auth',
            $status === 402 => 'openrouter_credits',
            $status === 429 => 'openrouter_rate_limit',
            $status >= 500 => 'openrouter_response',
            $status === 404, $status === 400 && self::noZdrRoute($body) => 'openrouter_no_zdr_route',
            default => 'openrouter_response',
        };
    }

    /** Builds an exception that carries only the mapped code — never the key or the raw response. */
    public static function failure(int $status, #[\SensitiveParameter] mixed $body = null): \DomainException
    {
        return new \DomainException(self::error($status, $body));
    }

    public static function errorMessage(string $code): ?string
    {
        return match ($code) {
            'openrouter_auth' => 'OpenRouter hat den API-Schlüssel abgelehnt.',
            'openrouter_credits' => 'Das OpenRouter-Guthaben reicht für diese Anfrage nicht aus.',
            'openrouter_rate_limit' => 'OpenRouter hat das Anfragelimit erreicht. Versuche es später erneut.',
            'openrouter_no_zdr_route' => 'OpenRouter bietet für dieses Modell keinen passenden Anbieter mit Zero Data Retention an.',
            'openrouter_zdr_required' => 'Für OpenRouter ist Zero Data Retention vorgeschrieben.',
            'openrouter_body' => 'Die OpenRouter-Anfrage konnte nicht als JSON kodiert werden.',
            'openrouter_fallback' => 'OpenRouter darf nicht stillschweigend auf andere Modelle oder Anbieter ausweichen.',
            'openrouter_model' => 'Die OpenRouter-Modellkennung ist ungültig.',
            'openrouter_plugins' => 'OpenRouter-Plugins sind bei Zero Data Retention nicht zulässig.',
            'openrouter_server_tool_disallowed' => 'OpenRouter-Server-Tools sind bei Zero Data Retention nicht zulässig.',
            'openrouter_provider' => 'Die OpenRouter-Anbieterauswahl ist ungültig.',
            'openrouter_config' => 'Die OpenRouter-Kopfzeilen sind ungültig.',
            'openrouter_response' => 'OpenRouter hat keine lesbaren Daten geliefert.',
            default => null,
        };
    }

    /**
     * Use a production client with HTTP tracing disabled. Symfony's
     * TraceableHttpClient records request options, including `headers` and
     * `auth_bearer`, even with `extra.trace_content` set to false.
     *
     * @return array<string,array{id:string,name:string,contextLength:int,pricing:array{unit:string,input:?int,output:?int,cacheRead:?int}}>
     */
    public static function fetchCatalog(
        #[\SensitiveParameter] HttpClientInterface $client,
        #[\SensitiveParameter] string $key,
        ?string $referer = null,
    ): array
    {
        $headers = self::headers($key, $referer);
        $maxBytes = AiModelImport::MAX_BYTES;
        $response = null;
        $status = 0;
        $progressStatus = 0;
        $data = null;
        try {
            $response = $client->request('GET', self::MODELS_ENDPOINT, [
                'headers'=>$headers, 'proxy'=>'', 'max_redirects'=>0, 'timeout'=>6, 'max_duration'=>8,
                'extra'=>['trace_content'=>false],
                'on_progress'=>static function (int $got, int $size, array $info) use ($maxBytes, &$progressStatus): void {
                    if (max($got, $size) > $maxBytes) {
                        // The limit can fire before the client returns the status or response.
                        $progressStatus = $info['http_code'] ?? 0;
                        throw new \LengthException();
                    }
                },
            ]);
            try {
                $status = $response->getStatusCode();
            } finally {
                // Headers may already carry a status when waiting for them fails.
                if ($status === 0) {
                    $status = $response->getInfo('http_code') ?? 0;
                }
            }
            // Only HTTP 400 needs a body to distinguish routing failures from other errors.
            if ($status === 200 || $status === 400) {
                $content = $response->getContent(false);
                if (strlen($content) <= $maxBytes && !str_contains($content, $key)) {
                    $decoded = json_decode($content, $status === 400, 24);
                    // JSON escapes can hide the key in the raw body.
                    if (($decoded instanceof \stdClass || is_array($decoded)) && !self::containsApiKey($decoded, $key)) {
                        $data = $decoded;
                    }
                }
            }
        } catch (\Throwable) {
            // Client exceptions can retain request options and raw responses in their traces.
            $status = $status ?: $progressStatus;
        } finally {
            try {
                $response?->cancel();
            } catch (\Throwable) {
                // Cancellation can invoke the progress callback again.
            }
        }
        if ($status !== 200 || $data === null) throw self::failure($status, $data);
        return self::parseCatalog($data);
    }

    private static function containsApiKey(#[\SensitiveParameter] mixed $value, #[\SensitiveParameter] string $key): bool
    {
        if ($value instanceof \stdClass) {
            $value = (array)$value;
        }
        if (!is_array($value)) {
            return is_string($value) && str_contains($value, $key);
        }
        foreach ($value as $field => $item) {
            if (str_contains((string)$field, $key) || self::containsApiKey($item, $key)) {
                return true;
            }
        }
        return false;
    }

    private static function validModelId(mixed $id): bool
    {
        return AiModelImport::validId($id)
            && stripos($id, 'openrouter/') !== 0
            && stripos($id, '@preset/') === false
            && !str_ends_with(strtolower($id), ':online');
    }

    private static function catalogEntry(array $row): ?array
    {
        $id = $row['id'] ?? null;
        $name = $row['name'] ?? null;
        $context = $row['context_length'] ?? null;
        if (!self::validModelId($id) || !is_string($name) || $name === '' || strlen($name) > 200
            || preg_match('/^[^\x00-\x1f\x7f]+$/Du', $name) !== 1
            || !is_int($context) || $context < 1 || $context > self::MAX_CONTEXT) {
            return null;
        }
        $pricing = $row['pricing'] ?? null;
        if ($pricing instanceof \stdClass) {
            $pricing = (array)$pricing;
        }
        $pricing = is_array($pricing) ? $pricing : [];
        return ['id'=>$id, 'name'=>$name, 'contextLength'=>$context, 'pricing'=>[
            'unit'=>self::PRICE_UNIT,
            'input'=>self::microUsdPerMillion($pricing['prompt'] ?? null),
            'output'=>self::microUsdPerMillion($pricing['completion'] ?? null),
            'cacheRead'=>self::microUsdPerMillion($pricing['input_cache_read'] ?? null),
        ]];
    }

    private static function noZdrRoute(#[\SensitiveParameter] mixed $body): bool
    {
        $error = is_array($body) ? ($body['error'] ?? null) : null;
        if (!is_array($error)) return false;
        if (($error['code'] ?? null) === 'no_zdr_endpoint') return true;
        $message = $error['message'] ?? null;
        return is_string($message) && preg_match(
            '/\A(?:no (?:(?:zdr|zero[- ]data[- ]retention) )?(?:endpoints?|providers?|routes?)'
            .'(?: (?:(?:(?:are|were) )?(?:found|available|eligible)|match(?:es|ing)?)\b|[.!]?\z)'
            .'|no allowed providers are available\b|0 endpoints out of [0-9]+ requested are available\b)/i',
            trim($message),
        ) === 1;
    }
}
