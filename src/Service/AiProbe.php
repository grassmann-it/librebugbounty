<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Read-only checks of the exact pilot routes, using synthetic inputs. */
final class AiProbe
{
    // Fallback tariffs from the pilot review (2026-11-26), in milli-USD per million tokens.
    private const ROUTES = [
        'openai-writer' => ['openai', 'gpt-6.2-sol', [2000, 100, 10000]],
        'anthropic-reviewer' => ['anthropic', 'claude-opus-5-5', [4000, 400, 20000]],
        'anthropic-websearch' => ['anthropic', 'claude-haiku-5-5', [100, 10, 500]],
        'zai-coding' => ['zaicoding', 'glm-5.4', null],
        'commandcode' => ['commandcode', 'moonshotai/Kimi-K3', [3000, 3000, 15000]],
        'nanogpt' => ['nanogpt', 'z-ai/glm-5.3:thinking', null],
    ];
    private const SEARCH_MICRO_USD = 10000;
    // Allow for three model passes (the two server tools followed by a final answer).
    private const WEB_INPUT_ALLOWANCE = 650000;
    private const MAX_BYTES = 262144;

    public function __construct(private readonly AiConnectionStore $store, private readonly HttpClientInterface $client) {}

    public static function targets(): array
    {
        return array_keys(self::ROUTES);
    }

    public function run(array $targets, int $max, bool $dryRun): array
    {
        $accounts = $this->store->connections();
        $plan = [];
        foreach (array_unique($targets ?: self::targets()) as $target) {
            [$provider, $model, $fallback] = self::ROUTES[$target];
            $account = $accounts[$provider] ?? [];
            $base = AiConnectionStore::PRESETS[$provider]['base'];
            $configured = ($account['hasKey'] ?? false) && ($account['endpoint'] ?? null) === $base;
            if (!$configured && !$targets) continue;

            $default = $fallback === null ? null : array_combine(['input', 'cached', 'output'], $fallback);
            $saved = $account['rates'][$model] ?? null;
            $price = $default === null ? null : self::rates($saved) ?? $default;
            $budgetPrice = $price === null ? null : self::higherRates($price, $default);
            foreach (self::requests($target, $provider, $model, $base) as $check => $request) {
                $reserve = 0;
                if ($budgetPrice !== null && $request['body'] !== null) {
                    $web = $check === 'websearch';
                    $output = $request['body']['max_output_tokens'] ?? $request['body']['max_tokens'];
                    $reserve = ReportRoundCatalog::estimate([
                        'context' => ($web ? self::WEB_INPUT_ALLOWANCE : 512) + $output,
                        'output' => $output, 'connection' => ['protocol' => 'probe'],
                        'price' => $budgetPrice,
                    ]) + ($web ? self::SEARCH_MICRO_USD : 0);
                }
                $plan[] = $request + compact('target', 'provider', 'model', 'base', 'check', 'configured', 'price', 'budgetPrice', 'reserve')
                    + ['generation' => $account['generation'] ?? null];
            }
        }

        $total = array_sum(array_column(array_filter($plan, static fn (array $r): bool => $r['configured']), 'reserve'));
        $accounted = 0;
        $budgetBlocked = $total > $max;
        $nanoReady = false;
        $results = [];
        foreach ($plan as $request) {
            $row = [
                'target' => $request['target'], 'check' => $request['check'], 'provider' => $request['provider'],
                'model' => $request['model'], 'httpStatus' => null, 'ok' => null, 'latencyMs' => null,
                'usage' => null, 'estimatedUsd' => null, 'reservedUsd' => $request['reserve'] / 1000000,
                'excerpt' => null, 'errorClass' => null, 'errorCode' => null, 'privacy' => $request['privacy'],
            ];
            if ($dryRun) {
                $row['request'] = [
                    'method' => $request['body'] === null ? 'GET' : 'POST', 'url' => $request['url'],
                    'headers' => array_keys($request['headers']), 'body' => $request['body'],
                ];
            }
            if (!$request['configured']) {
                $row = self::failure($row, 'configuration', 'not_configured');
            } elseif ($budgetBlocked || $accounted + $request['reserve'] > $max) {
                $budgetBlocked = true;
                $row = self::failure($row, 'budget', 'budget_blocked');
            } elseif (!$dryRun) {
                if ($request['target'] === 'nanogpt' && $request['check'] === 'chat' && !$nanoReady) {
                    $row = self::failure($row, 'subscription', 'subscription_not_verified');
                } else {
                    $key = $this->store->credential($request['provider'], $request['base'], $request['generation']);
                    if ($key === null) {
                        $row = self::failure($row, 'configuration', 'connection_changed');
                    } else {
                        [$row, $charge] = $this->send($request, $row, $key);
                        $accounted += max($request['reserve'], $charge ?? 0);
                        $nanoReady = $nanoReady || ($request['check'] === 'subscription' && $row['ok']);
                        if ($accounted > $max) {
                            $budgetBlocked = true;
                            $row = self::failure($row, 'budget', 'budget_exceeded');
                        }
                    }
                }
            }
            $results[] = $row;
        }

        return [
            'dryRun' => $dryRun, 'maxUsd' => $max / 1000000, 'reservedUsd' => $total / 1000000,
            'budgetBlocked' => $budgetBlocked, 'results' => $results,
        ];
    }

    private static function requests(string $target, string $provider, string $model, string $base): array
    {
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json'];
        $prompt = 'Antworte nur mit OK';
        $make = static fn (string $url, ?array $body, array $headers, array $privacy = []): array => compact('url', 'body', 'headers', 'privacy');

        if ($provider === 'openai') {
            $headers['Authorization'] = '';
            $body = ['model' => $model, 'store' => false, 'max_output_tokens' => 16, 'reasoning' => ['effort' => 'low']];
            return [
                'text' => $make($base.'/responses', $body + ['input' => $prompt], $headers, ['store' => false]),
                'strict-schema' => $make($base.'/responses', $body + [
                    'input' => 'Antworte mit {"ok":true}.',
                    'text' => ['format' => ['type' => 'json_schema', 'name' => 'probe', 'strict' => true, 'schema' => [
                        'type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']],
                        'required' => ['ok'], 'additionalProperties' => false,
                    ]]],
                ], $headers, ['store' => false]),
            ];
        }

        if ($provider === 'anthropic') {
            $headers = AnthropicMessages::headers('') + $headers;
            if ($target === 'anthropic-reviewer') {
                return ['text' => $make($base.'/messages', ['model' => $model, 'max_tokens' => 16,
                    'messages' => [['role' => 'user', 'content' => $prompt]]], $headers)];
            }

            $headers['anthropic-beta'] = 'web-fetch-2025-09-10';
            return ['websearch' => $make($base.'/messages', [
                'model' => $model, 'max_tokens' => 256,
                'system' => 'Verwende web_search und web_fetch für https://example.com/. Nenne die Quelle.',
                'messages' => [['role' => 'user', 'content' => 'Welche Kontaktadresse nennt example.com?']],
                'tools' => [
                    ['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 1, 'allowed_domains' => ['example.com']],
                    ['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'max_uses' => 1, 'allowed_domains' => ['example.com'],
                        'max_content_tokens' => 1024, 'citations' => ['enabled' => true]],
                ],
            ], $headers)];
        }

        $headers['Authorization'] = '';
        $getHeaders = ['Accept' => 'application/json', 'Authorization' => ''];
        $body = ['model' => $model, AiConnectionStore::PRESETS[$provider]['tokenField'] => 256,
            'messages' => [['role' => 'user', 'content' => $prompt]]];
        $url = $base.'/chat/completions';
        if ($provider === 'commandcode') {
            return [
                'chat' => $make(CommandCodeAdapter::CHAT_ENDPOINT, $body, $headers + ['x-cmd-zdr' => '1'], ['zeroDataRetentionRequested' => true]),
                'whoami' => $make(CommandCodeAdapter::QUOTA_ENDPOINT, null, $getHeaders),
            ];
        }
        if ($provider === 'nanogpt') {
            return [
                'subscription' => $make(NanoGptAdapter::SUBSCRIPTION_USAGE_ENDPOINT, null, $getHeaders),
                'chat' => $make($url, NanoGptAdapter::chatBody($body + ['provider' => ['data_collection' => 'deny', 'zdr' => true]], 'subscription'),
                    $headers, ['zeroDataRetentionRequested' => true, 'dataCollection' => 'deny']),
            ];
        }
        return ['chat' => $make($url, $body, $headers)];
    }

    private function send(array $request, array $row, #[\SensitiveParameter] string $key): array
    {
        $start = hrtime(true);
        $response = null;
        try {
            $headers = $request['headers'];
            if (isset($headers['x-api-key'])) {
                $headers['x-api-key'] = $key;
            } else {
                $headers['Authorization'] = 'Bearer '.$key;
            }
            $options = [
                'headers' => $headers, 'proxy' => '', 'max_redirects' => 0, 'timeout' => 15, 'max_duration' => 40,
                'on_progress' => static function (int $received, int $size): void {
                    if (max($received, $size) > self::MAX_BYTES) throw new \LengthException();
                },
            ];
            if ($request['body'] !== null) $options['json'] = $request['body'];
            $response = $this->client->request($request['body'] === null ? 'GET' : 'POST', $request['url'], $options);
            $row['httpStatus'] = $response->getStatusCode();
            $raw = $response->getContent(false);
            $row['latencyMs'] = intdiv(hrtime(true) - $start, 1000000);
            $data = strlen($raw) <= self::MAX_BYTES ? json_decode($raw, true, 32) : null;
            if ($row['httpStatus'] !== 200) return [self::httpFailure($row, $data), null];
            if (!is_array($data)) return [self::failure($row, 'response', 'invalid_json'), null];
            return $this->inspect($request, $row, $data, $key);
        } catch (TimeoutExceptionInterface) {
            $row = self::failure($row, 'transport', 'timeout');
        } catch (\Throwable) {
            // HTTP exceptions can include request headers and response bodies.
            $row = $row['httpStatus'] !== null && $row['httpStatus'] !== 200
                ? self::httpFailure($row, null) : self::failure($row, 'transport', 'request_failed');
        } finally {
            $response?->cancel();
        }
        $row['latencyMs'] = intdiv(hrtime(true) - $start, 1000000);
        return [$row, null];
    }

    private function inspect(array $request, array $row, #[\SensitiveParameter] array $data, #[\SensitiveParameter] string $key): array
    {
        $check = $request['check'];
        if ($check === 'subscription') {
            $ok = ($data['active'] ?? null) === true && ($data['routing']['paidSpendPolicyAllowsBalance'] ?? null) === false;
            $row['ok'] = $ok;
            $row['estimatedUsd'] = 0;
            return [$ok ? $row : self::failure($row, 'subscription', 'subscription_not_safe'), 0];
        }
        if ($check === 'whoami') {
            $row['limits'] = array_values(array_filter(CommandCodeAdapter::identityLimits($data, $key),
                static fn (array $limit): bool => !isset($limit['model']) || $limit['model'] === $request['model']));
            $row['estimatedUsd'] = 0;
            $row['ok'] = is_array($data['org'] ?? null) || is_array($data['orgLimits'] ?? null);
            return [$row['ok'] ? $row : self::failure($row, 'response', 'invalid_identity'), 0];
        }

        $provider = $request['provider'];
        $usage = self::usage($provider, $data['usage'] ?? null);
        $row['usage'] = $usage === null ? null : ['input' => $usage['input'], 'output' => $usage['output']];
        $estimate = $request['price'] === null ? 0 : ReportRoundCatalog::calculated(['price' => $request['price']], $usage);
        $charge = $request['budgetPrice'] === null ? 0 : ReportRoundCatalog::calculated(['price' => $request['budgetPrice']], $usage);
        if ($check === 'websearch') {
            [$sources, $tools] = $this->webEvidence($data['content'] ?? [], $key);
            $row['sourceCount'] = count($sources);
            $row['sources'] = $sources;
            $row['toolUses'] = $tools;
            $searches = $data['usage']['server_tool_use']['web_search_requests'] ?? (int) $tools['web_search'];
            $fee = self::tokens($searches) ? $searches * self::SEARCH_MICRO_USD : null;
            $estimate = $estimate !== null && $fee !== null ? $estimate + $fee : null;
            $charge = $charge !== null && $fee !== null ? $charge + $fee : null;
        }
        $row['estimatedUsd'] = $estimate === null ? null : $estimate / 1000000;

        if (!self::matchesModel($provider, $request['model'], $data['model'] ?? null)) {
            return [self::failure($row, 'model', 'model_mismatch'), $charge];
        }
        [$answer, $finished] = self::answer($provider, $data);
        $safe = preg_replace('/[\p{C}\s]+/u', ' ', $answer) ?? '';
        if ($this->containsKey($answer, $key) || $this->containsKey($safe, $key)) {
            return [self::failure($row, 'response', 'credential_redacted'), $charge];
        }
        $row['excerpt'] = $safe === '' ? null : mb_substr(trim($safe), 0, 80, 'UTF-8');

        $valid = match ($check) {
            'strict-schema' => json_decode($answer, true, 4) === ['ok' => true],
            'websearch' => $row['excerpt'] !== null,
            default => trim($answer) === 'OK',
        };
        if (!$finished || !$valid) return [self::failure($row, 'response', 'invalid_output'), $charge];
        if ($check === 'websearch' && (!$tools['web_search'] || !$tools['web_fetch'])) {
            return [self::failure($row, 'tool', 'web_tool_unverified'), $charge];
        }
        if ($usage === null) return [self::failure($row, 'response', 'missing_usage'), $charge];
        $row['ok'] = true;
        return [$row, $charge];
    }

    private static function usage(string $provider, mixed $usage): ?array
    {
        if (!is_array($usage)) return null;
        [$input, $output, $cached] = match ($provider) {
            'openai' => [$usage['input_tokens'] ?? null, $usage['output_tokens'] ?? null, $usage['input_tokens_details']['cached_tokens'] ?? 0],
            'anthropic' => [$usage['input_tokens'] ?? null, $usage['output_tokens'] ?? null, $usage['cache_read_input_tokens'] ?? 0],
            default => [$usage['prompt_tokens'] ?? null, $usage['completion_tokens'] ?? null, $usage['prompt_tokens_details']['cached_tokens'] ?? 0],
        };
        if (!self::tokens($input) || !self::tokens($output) || !self::tokens($cached)) return null;
        if ($provider === 'anthropic') {
            // These requests do not create prompt caches.
            if (($usage['cache_creation_input_tokens'] ?? 0) !== 0) return null;
            $input += $cached;
        }
        return $cached <= $input ? compact('input', 'output', 'cached') : null;
    }

    private static function tokens(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= 1000000000;
    }

    private static function answer(string $provider, #[\SensitiveParameter] array $data): array
    {
        $texts = [];
        if ($provider === 'openai') {
            foreach ((array) ($data['output'] ?? []) as $item) {
                if (($item['type'] ?? null) !== 'message' || ($item['role'] ?? null) !== 'assistant') continue;
                foreach ((array) ($item['content'] ?? []) as $block) {
                    if (($block['type'] ?? null) === 'output_text' && is_string($block['text'] ?? null)) $texts[] = $block['text'];
                }
            }
            return [implode('', $texts), ($data['status'] ?? null) === 'completed'];
        }
        if ($provider === 'anthropic') {
            foreach ((array) ($data['content'] ?? []) as $block) {
                if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) $texts[] = $block['text'];
            }
            return [implode('', $texts), ($data['role'] ?? null) === 'assistant' && ($data['stop_reason'] ?? null) === 'end_turn'];
        }
        $choice = $data['choices'][0] ?? [];
        $text = $choice['message']['content'] ?? null;
        return [is_string($text) ? $text : '', ($choice['finish_reason'] ?? null) === 'stop' && ($choice['message']['role'] ?? null) === 'assistant'];
    }

    private function webEvidence(#[\SensitiveParameter] mixed $blocks, #[\SensitiveParameter] string $key): array
    {
        $sources = [];
        $tools = ['web_search' => false, 'web_fetch' => false];
        foreach ((array) $blocks as $block) {
            $content = $block['content'] ?? null;
            $type = $block['type'] ?? null;
            $candidates = match ($type) {
                'web_search_tool_result' => is_array($content) && array_is_list($content) ? $content : [],
                'web_fetch_tool_result' => ($content['type'] ?? null) === 'web_fetch_result' ? [$content] : [],
                'text' => (array) ($block['citations'] ?? []),
                default => [],
            };
            if ($type === 'web_search_tool_result' && $candidates) $tools['web_search'] = true;
            if ($type === 'web_fetch_tool_result' && $candidates) $tools['web_fetch'] = true;
            foreach ($candidates as $candidate) {
                $url = $candidate['url'] ?? null;
                if (!is_string($url) || !preg_match('#^https://(?:www\.)?example\.com(?P<path>/[a-zA-Z0-9_./~-]{0,200})?$#D', $url, $match)
                    || $this->containsKey($url, $key)) continue;
                $source = 'https://example.com'.($match['path'] ?? '/');
                if (!$this->containsKey($source, $key)) $sources[$source] = true;
            }
        }
        return [array_keys($sources), $tools];
    }

    private function containsKey(#[\SensitiveParameter] string $text, #[\SensitiveParameter] string $key): bool
    {
        $decoded = rawurldecode($text);
        return str_contains($text, $key) || str_contains($decoded, $key)
            || $this->store->containsKey($text) || ($decoded !== $text && $this->store->containsKey($decoded));
    }

    private static function matchesModel(string $provider, string $expected, mixed $reported): bool
    {
        if ($reported === $expected) return true;
        if (!is_string($reported)) return false;
        return match ($provider) {
            'openai' => preg_match('/^'.preg_quote($expected, '/').'-\d{4}-\d{2}-\d{2}$/D', $reported) === 1,
            'anthropic' => preg_match('/^'.preg_quote($expected, '/').'-\d{8}$/D', $reported) === 1,
            default => false,
        };
    }

    private static function rates(mixed $rates): ?array
    {
        $price = [];
        foreach (['input', 'cached', 'output'] as $name) {
            $rate = $rates[$name] ?? null;
            if (!is_int($rate) || $rate < 0 || $rate > 10000000) return null;
            $price[$name] = $rate;
        }
        return $price;
    }

    private static function higherRates(array $price, array $default): array
    {
        foreach ($price as $unit => $value) $price[$unit] = max($value, $default[$unit]);
        return $price;
    }

    private static function httpFailure(array $row, #[\SensitiveParameter] mixed $data): array
    {
        $status = $row['httpStatus'];
        $providerCode = $data['error']['code'] ?? $data['error']['type'] ?? null;
        [$class, $allowed] = match ($status) {
            401, 403 => ['authentication', ['invalid_api_key', 'authentication_error', 'permission_error']],
            404 => ['not_found', ['model_not_found', 'not_found_error']],
            429 => ['rate_limit', ['rate_limit_exceeded', 'rate_limit_error', 'insufficient_quota']],
            default => ['http', []],
        };
        $code = in_array($providerCode, $allowed, true) ? $providerCode : 'http_'.$status;
        return self::failure($row, $code === 'model_not_found' ? 'model' : $class, $code);
    }

    private static function failure(array $row, string $class, string $code): array
    {
        return array_replace($row, ['ok' => false, 'errorClass' => $class, 'errorCode' => $code]);
    }
}
