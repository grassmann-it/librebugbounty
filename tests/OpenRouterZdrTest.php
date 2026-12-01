<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{AiModelImport, OpenRouterAdapter};
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\{Exception\TransportException, MockHttpClient, Response\MockResponse, TraceableHttpClient};
use Symfony\Contracts\HttpClient\{HttpClientInterface, ResponseInterface};

final class OpenRouterZdrTest extends TestCase
{
    private const KEY = 'sk-or-v1-0123456789abcdef0123456789abcdef';
    private const BODY = ['model'=>'moonshotai/kimi-k3', 'messages'=>[['role'=>'user', 'content'=>'Hallo']], 'max_tokens'=>64];

    public function testEndpointsAndConnectionMatch(): void
    {
        self::assertSame('https://openrouter.ai/api/v1', OpenRouterAdapter::BASE);
        self::assertSame('https://openrouter.ai/api/v1/models', OpenRouterAdapter::MODELS_ENDPOINT);
        self::assertTrue(OpenRouterAdapter::usesConnection(['protocol'=>'chat-completions', 'endpoint'=>OpenRouterAdapter::CHAT_ENDPOINT]));
        self::assertFalse(OpenRouterAdapter::usesConnection(['protocol'=>'chat-completions', 'endpoint'=>'https://openrouter.ai.example/api/v1/chat/completions']));
        self::assertFalse(OpenRouterAdapter::usesConnection(['protocol'=>'anthropic-messages', 'endpoint'=>OpenRouterAdapter::CHAT_ENDPOINT]));
    }

    public function testHeadersAreNormalized(): void
    {
        self::assertSame(
            ['Authorization'=>'Bearer '.self::KEY, 'Accept'=>'application/json', 'X-Title'=>'LibreBugBounty'],
            OpenRouterAdapter::headers(self::KEY),
        );
        $headers = OpenRouterAdapter::headers(self::KEY, 'https://lbb.example/');
        self::assertSame('https://lbb.example/', $headers['HTTP-Referer']);
    }

    #[TestWith(['', null])]
    #[TestWith(["sk-or-v1-abc\r\nX-Evil: 1", null])]
    #[TestWith([self::KEY, "https://lbb.example/\r\nX-Evil: 1"])]
    #[TestWith([self::KEY, 'javascript:alert(1)'])]
    #[TestWith([self::KEY, 'https://user:pass@lbb.example/'])]
    public function testHeadersRejectInjection(string $key, ?string $referer): void
    {
        $this->expectException(\DomainException::class);
        OpenRouterAdapter::headers($key, $referer);
    }

    public function testZdrIsAlwaysEnforced(): void
    {
        $body = OpenRouterAdapter::chatBody(self::BODY);
        self::assertTrue($body['provider']['zdr']);
        self::assertSame('deny', $body['provider']['data_collection']);
        self::assertSame(self::BODY['messages'], $body['messages']);

        $explicit = OpenRouterAdapter::chatBody(self::BODY + ['provider'=>['zdr'=>true, 'sort'=>'price']]);
        self::assertTrue($explicit['provider']['zdr']);
        self::assertSame('price', $explicit['provider']['sort']);
    }

    #[TestWith([false, []])]
    #[TestWith([true, ['provider'=>['data_collection'=>'allow']]])]
    public function testRejectedChatRedactsSensitiveArguments(bool $requireZdr, array $extra): void
    {
        $content = 'private chat message for trace test';
        $pin = 'private-upstream-for-trace-test';
        $body = ['messages'=>[['role'=>'user', 'content'=>$content]]] + $extra + self::BODY;
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            self::assertSame('0', ini_get('zend.exception_ignore_args'));
            OpenRouterAdapter::chatBody($body, $pin, requireZdr: $requireZdr);
            self::fail('Chat must be rejected.');
        } catch (\DomainException $e) {
            self::assertSame('openrouter_zdr_required', $e->getMessage());
            $trace = $e->getTrace();
            $printedTrace = print_r($trace, true);
            self::assertFalse(str_contains($printedTrace, $content), 'Exception exposes chat content.');
            self::assertFalse(str_contains($printedTrace, $pin), 'Exception exposes the upstream.');
            self::assertInstanceOf(\SensitiveParameterValue::class, $trace[0]['args'][0] ?? null);
            self::assertInstanceOf(\SensitiveParameterValue::class, $trace[0]['args'][1] ?? null);
        } finally {
            if ($ignoreArgs !== false) ini_set('zend.exception_ignore_args', $ignoreArgs);
        }
    }

    #[TestWith([['zdr'=>false]])]
    #[TestWith([['zdr'=>'true']])]
    #[TestWith([['zdr'=>1]])]
    #[TestWith([['zdr'=>null]])]
    #[TestWith([['data_collection'=>'allow']])]
    public function testRetentionRequestsAreRejected(array $provider): void
    {
        try {
            OpenRouterAdapter::chatBody(self::BODY + ['provider'=>$provider]);
            self::fail('Retention must be rejected.');
        } catch (\DomainException $e) {
            self::assertSame('openrouter_zdr_required', $e->getMessage());
        }
    }

    #[TestWith([[['id'=>'web']], null])]
    #[TestWith([[['id'=>'web']], 'moonshotai'])]
    #[TestWith([[['id'=>'web', 'enabled'=>false]], 'moonshotai'])]
    #[TestWith([[['id'=>'response-healing']], null])]
    #[TestWith([[], null])]
    #[TestWith([null, null])]
    public function testChatPluginsAreRejected(?array $plugins, ?string $pin): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('openrouter_plugins');

        OpenRouterAdapter::chatBody(self::BODY + ['plugins'=>$plugins], $pin);
    }

    #[TestWith([[['type'=>'openrouter:web_search']], 'moonshotai'])]
    #[TestWith([[['type'=>'OpenRouter:WEB_SEARCH']], null])]
    #[TestWith([[['type'=>'function', 'function'=>['name'=>'lookup']], ['id'=>'OPENROUTER:web_fetch']], 'moonshotai'])]
    #[TestWith([[['type'=>'function', 'function'=>['name'=>'OpenRouter:web_search']]], 'moonshotai'])]
    #[TestWith([[['type'=>OpenRouterServerTool::WebSearch]], 'moonshotai'])]
    #[TestWith([[['id'=>OpenRouterServerTool::WebSearch]], 'moonshotai'])]
    #[TestWith([[['type'=>'function', 'function'=>['name'=>OpenRouterServerTool::WebSearch]]], 'moonshotai'])]
    public function testChatServerToolsAreRejected(array $tools, ?string $pin): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('openrouter_server_tool_disallowed');

        OpenRouterAdapter::chatBody(self::BODY + ['tools'=>$tools], $pin);
    }

    public function testChatClientToolsArePreserved(): void
    {
        $tools = [['type'=>'function', 'function'=>[
            'name'=>'lookup', 'description'=>'Look up an OpenRouter:web_search label',
            'parameters'=>['type'=>'object', 'properties'=>(object)[]],
        ]]];
        $body = OpenRouterAdapter::chatBody(self::BODY + ['tools'=>$tools], 'moonshotai');

        self::assertSame(json_encode($tools, JSON_THROW_ON_ERROR), json_encode($body['tools'], JSON_THROW_ON_ERROR));
    }

    public function testChatChecksJsonSerializableToolIdentifier(): void
    {
        $identifier = new class implements \JsonSerializable {
            public function jsonSerialize(): string
            {
                return 'openrouter:web_search';
            }
        };
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('openrouter_server_tool_disallowed');

        OpenRouterAdapter::chatBody(self::BODY + ['tools'=>[['id'=>$identifier]]], 'moonshotai');
    }

    public function testChatSerializationFailureIsRedacted(): void
    {
        $value = new class implements \JsonSerializable {
            public function jsonSerialize(): never
            {
                throw new \RuntimeException('private payload from serializer');
            }
        };
        try {
            OpenRouterAdapter::chatBody(self::BODY + ['metadata'=>$value]);
            self::fail('Serialization failure must reject the chat.');
        } catch (\DomainException $e) {
            self::assertSame('openrouter_body', $e->getMessage());
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('private payload from serializer', (string)$e);
        }
    }

    public function testUpstreamPinDisablesFallbacks(): void
    {
        $body = OpenRouterAdapter::chatBody(self::BODY, 'moonshotai');
        self::assertSame(['moonshotai'], $body['provider']['order']);
        self::assertSame(['moonshotai'], $body['provider']['only']);
        self::assertFalse($body['provider']['allow_fallbacks']);
        self::assertTrue($body['provider']['zdr']);

        $variant = OpenRouterAdapter::chatBody(self::BODY + ['provider'=>[
            'order'=>['fireworks/fp8'], 'only'=>['fireworks/fp8'], 'allow_fallbacks'=>false, 'ignore'=>['fireworks/fp4'],
        ]], 'fireworks/fp8');
        self::assertSame(['fireworks/fp8'], $variant['provider']['order']);
        self::assertSame(['fireworks/fp8'], $variant['provider']['only']);
        self::assertSame(['fireworks/fp4'], $variant['provider']['ignore']);

        $ignore = ['baseten/fp4/eu', 'baseten/fp'];
        foreach (['baseten/fp4/us', 'baseten/fp4/us/priority'] as $pin) {
            $regional = OpenRouterAdapter::chatBody(self::BODY + ['provider'=>['ignore'=>$ignore]], $pin);
            self::assertSame([$pin], $regional['provider']['order']);
            self::assertSame([$pin], $regional['provider']['only']);
            self::assertFalse($regional['provider']['allow_fallbacks']);
            self::assertSame($ignore, $regional['provider']['ignore']);
        }
    }

    #[TestWith([['models'=>['openai/gpt-5.1']], null])]
    #[TestWith([['route'=>'fallback'], null])]
    #[TestWith([['preset'=>'@preset/name'], null])]
    #[TestWith([['preset'=>'@preset/name'], 'moonshotai'])]
    #[TestWith([['preset'=>null], 'moonshotai'])]
    #[TestWith([['provider'=>['order'=>['together']]], null])]
    #[TestWith([['provider'=>['allow_fallbacks'=>true]], 'moonshotai'])]
    #[TestWith([['provider'=>['allow_fallbacks'=>null]], 'moonshotai'])]
    #[TestWith([['provider'=>['order'=>['moonshotai', 'together']]], 'moonshotai'])]
    #[TestWith([['provider'=>['only'=>['together']]], 'moonshotai'])]
    #[TestWith([['provider'=>['only'=>['moonshotai', 'together']]], 'moonshotai'])]
    #[TestWith([['provider'=>['only'=>['deepinfra']]], 'deepinfra/turbo'])]
    #[TestWith([['provider'=>['ignore'=>['moonshotai']]], 'moonshotai'])]
    #[TestWith([['provider'=>['ignore'=>['deepinfra']]], 'deepinfra/turbo'])]
    #[TestWith([['provider'=>['ignore'=>['Baseten']]], 'baseten/fp4/us'])]
    #[TestWith([['provider'=>['ignore'=>['baseten/fp4']]], 'baseten/fp4/us'])]
    #[TestWith([['provider'=>['ignore'=>['BaseTen/FP4']]], 'baseten/fp4/us'])]
    #[TestWith([['provider'=>['ignore'=>['BaseTen/FP4/US']]], 'baseten/fp4/us/priority'])]
    #[TestWith([['provider'=>['ignore'=>['BaseTen/FP4/US']]], 'baseten/fp4/us'])]
    #[TestWith([['provider'=>['ignore'=>['provider'=>'together']]], 'moonshotai'])]
    #[TestWith([['provider'=>['ignore'=>[1=>'together']]], 'moonshotai'])]
    #[TestWith([['provider'=>['ignore'=>[101]]], 'moonshotai'])]
    #[TestWith([['provider'=>['ignore'=>['invalid//slug']]], 'moonshotai'])]
    #[TestWith([['provider'=>['ignore'=>null]], 'moonshotai'])]
    #[TestWith([['provider'=>['ignore'=>['provider'=>'together']]], null])]
    public function testUnsafeFallbacksAreRejected(array $extra, ?string $pin): void
    {
        try {
            OpenRouterAdapter::chatBody($extra + self::BODY, $pin);
            self::fail('Fallback must be rejected.');
        } catch (\DomainException $e) {
            self::assertSame('openrouter_fallback', $e->getMessage());
        }
    }

    #[TestWith([['model'=>'openrouter/auto'], null, 'openrouter_model'])]
    #[TestWith([['model'=>'OpenRouter/auto'], null, 'openrouter_model'])]
    #[TestWith([['model'=>'@preset/name'], null, 'openrouter_model'])]
    #[TestWith([['model'=>'vendor/model@preset/name'], null, 'openrouter_model'])]
    #[TestWith([['model'=>'vendor/model@PreSet/name'], 'vendor', 'openrouter_model'])]
    #[TestWith([['model'=>'vendor/model:online'], null, 'openrouter_model'])]
    #[TestWith([['model'=>'vendor/model:OnLiNe'], 'vendor', 'openrouter_model'])]
    #[TestWith([['model'=>''], null, 'openrouter_model'])]
    #[TestWith([['provider'=>['moonshotai']], null, 'openrouter_provider'])]
    #[TestWith([['provider'=>'zdr'], null, 'openrouter_provider'])]
    #[TestWith([[], 'Moonshot AI', 'openrouter_provider'])]
    #[TestWith([[], '../x', 'openrouter_provider'])]
    #[TestWith([[], 'baseten/fp4/us/priority/extra', 'openrouter_provider'])]
    public function testInvalidRoutingInputIsRejected(array $extra, ?string $pin, string $code): void
    {
        try {
            OpenRouterAdapter::chatBody($extra + self::BODY, $pin);
            self::fail('Invalid routing must be rejected.');
        } catch (\DomainException $e) {
            self::assertSame($code, $e->getMessage());
        }
    }

    public function testCatalogConvertsPricesExactly(): void
    {
        $models = OpenRouterAdapter::parseCatalog(json_encode(['data'=>[
            ['id'=>'moonshotai/kimi-k3', 'name'=>'MoonshotAI: Kimi K3', 'context_length'=>262144,
                'pricing'=>['prompt'=>'0.0000006', 'completion'=>'0.0000025', 'input_cache_read'=>'0.00000015']],
            // 0.1 + 0.2 style values would drift as floats; the string conversion stays exact.
            ['id'=>'vendor/drift', 'name'=>'Drift', 'context_length'=>8192,
                'pricing'=>['prompt'=>'0.0000003', 'completion'=>'0.0000001', 'input_cache_read'=>'0']],
            ['id'=>'vendor/sub-micro', 'name'=>'Sub micro', 'context_length'=>4096,
                'pricing'=>['prompt'=>'0.0000000000001', 'completion'=>'0.000000000001000000001']],
            ['id'=>'vendor/unpriced', 'name'=>'Unpriced', 'context_length'=>4096],
            ['id'=>'vendor/dynamic', 'name'=>'Dynamic', 'context_length'=>4096,
                'pricing'=>['prompt'=>'-1', 'completion'=>0.000001, 'input_cache_read'=>'1e-7']],
        ]], JSON_THROW_ON_ERROR));

        self::assertSame(['moonshotai/kimi-k3', 'vendor/drift', 'vendor/sub-micro', 'vendor/unpriced', 'vendor/dynamic'], array_keys($models));
        self::assertSame(['id'=>'moonshotai/kimi-k3', 'name'=>'MoonshotAI: Kimi K3', 'contextLength'=>262144, 'pricing'=>[
            'unit'=>'micro_usd_per_million_tokens', 'input'=>600000, 'output'=>2500000, 'cacheRead'=>150000,
        ]], $models['moonshotai/kimi-k3']);
        self::assertSame(['unit'=>'micro_usd_per_million_tokens', 'input'=>300000, 'output'=>100000, 'cacheRead'=>0], $models['vendor/drift']['pricing']);
        // Fractions of a micro-USD round up, never down to free.
        self::assertSame(1, $models['vendor/sub-micro']['pricing']['input']);
        self::assertSame(2, $models['vendor/sub-micro']['pricing']['output']);
        // Missing, dynamic, float or exponent prices are unknown — not free.
        self::assertSame(['unit'=>'micro_usd_per_million_tokens', 'input'=>null, 'output'=>null, 'cacheRead'=>null], $models['vendor/unpriced']['pricing']);
        self::assertSame(['unit'=>'micro_usd_per_million_tokens', 'input'=>null, 'output'=>null, 'cacheRead'=>null], $models['vendor/dynamic']['pricing']);
    }

    #[TestWith(['0', 0])]
    #[TestWith(['0.000000000000', 0])]
    #[TestWith(['0.000001', 1000000])]
    #[TestWith(['0.00001', 10000000])]
    #[TestWith(['0.01', 10000000000])]
    #[TestWith(['0.010000000001', null])]
    #[TestWith(['1', null])]
    #[TestWith(['', null])]
    #[TestWith(['00.1', null])]
    #[TestWith(['.5', null])]
    #[TestWith([' 0.1', null])]
    #[TestWith(['NaN', null])]
    public function testPriceConversionIsStrict(string $price, ?int $rate): void
    {
        self::assertSame($rate, OpenRouterAdapter::microUsdPerMillion($price));
    }

    public function testCatalogDropsInvalidEntriesFailClosed(): void
    {
        $valid = ['id'=>'vendor/ok', 'name'=>'OK', 'context_length'=>1000, 'pricing'=>['prompt'=>'0.000001', 'completion'=>'0.000002']];
        $models = OpenRouterAdapter::parseCatalog(['data'=>[
            $valid,
            ['id'=>'vendor/dup', 'name'=>'Dup A', 'context_length'=>1000, 'pricing'=>['prompt'=>'0.000001']],
            ['id'=>'vendor/dup', 'name'=>'Dup B', 'context_length'=>9000, 'pricing'=>['prompt'=>'0']],
            ['id'=>'vendor/dup-invalid-first', 'name'=>'Invalid', 'context_length'=>0],
            ['id'=>'vendor/dup-invalid-first', 'name'=>'Valid', 'context_length'=>1000],
            ['id'=>'vendor/dup-invalid-last', 'name'=>'Valid', 'context_length'=>1000],
            ['id'=>'vendor/dup-invalid-last', 'name'=>'Invalid', 'context_length'=>0],
            ['id'=>'openrouter/auto', 'name'=>'Auto', 'context_length'=>1000],
            ['id'=>'OpenRouter/auto', 'name'=>'Auto', 'context_length'=>1000],
            ['id'=>'vendor/model@preset/name', 'name'=>'Preset', 'context_length'=>1000],
            ['id'=>'vendor/model@PreSet/name', 'name'=>'Preset', 'context_length'=>1000],
            ['id'=>'vendor/model:online', 'name'=>'Web Search', 'context_length'=>1000],
            ['id'=>'bad id with spaces', 'name'=>'Bad', 'context_length'=>1000],
            ['id'=>'vendor/no-name', 'context_length'=>1000],
            ['id'=>'vendor/ctl-name', 'name'=>"Evil\nName", 'context_length'=>1000],
            ['id'=>'vendor/string-context', 'name'=>'S', 'context_length'=>'1000'],
            ['id'=>'vendor/zero-context', 'name'=>'Z', 'context_length'=>0],
            ['id'=>'vendor/float-context', 'name'=>'F', 'context_length'=>1000.0],
            'not-an-object',
            null,
        ]]);
        self::assertSame(['vendor/ok'], array_keys($models));
    }

    #[TestWith(['{"data":{}}'])]
    #[TestWith(['{"data":{"0":{"id":"a/b","name":"A","context_length":1}}}'])]
    #[TestWith(['{"data":[]}'])]
    #[TestWith(['{"models":[{"id":"a/b","name":"A","context_length":1}]}'])]
    #[TestWith(['{"data":[{"id":"bad id","name":"A","context_length":1}]}'])]
    #[TestWith(['not json'])]
    public function testCatalogWithoutValidEntriesFails(string $payload): void
    {
        try {
            OpenRouterAdapter::parseCatalog($payload);
            self::fail('Catalog must fail.');
        } catch (\DomainException $e) {
            self::assertSame('openrouter_response', $e->getMessage());
        }
    }

    public function testCatalogParserRedactsPayloadInExceptionTrace(): void
    {
        try {
            OpenRouterAdapter::parseCatalog(['error'=>['message'=>self::KEY]]);
            self::fail('Catalog must fail.');
        } catch (\DomainException $e) {
            self::assertSame('openrouter_response', $e->getMessage());
            if (!ini_get('zend.exception_ignore_args')) {
                self::assertInstanceOf(\SensitiveParameterValue::class, $e->getTrace()[0]['args'][0] ?? null);
            }
        }
    }

    public function testExactModelMatch(): void
    {
        self::assertTrue(OpenRouterAdapter::exactModelMatch('moonshotai/kimi-k3', 'moonshotai/kimi-k3'));
        foreach ([null, '', 'moonshotai/kimi-k3.1', 'MoonshotAI/Kimi-K3', 'moonshotai/kimi-k3 ', 'moonshotai/kimi-k3:free',
            'kimi-k3', 'openrouter/auto', "moonshotai/kimi-k3\0", 'moonshotai/kimi-k2'] as $reported) {
            self::assertFalse(OpenRouterAdapter::exactModelMatch('moonshotai/kimi-k3', $reported), var_export($reported, true));
        }
        self::assertFalse(OpenRouterAdapter::exactModelMatch('', ''));
        self::assertFalse(OpenRouterAdapter::exactModelMatch('openrouter/auto', 'openrouter/auto'));
        self::assertFalse(OpenRouterAdapter::exactModelMatch('OpenRouter/auto', 'OpenRouter/auto'));
        self::assertFalse(OpenRouterAdapter::exactModelMatch('vendor/model@preset/name', 'vendor/model@preset/name'));
        self::assertFalse(OpenRouterAdapter::exactModelMatch('vendor/model@PreSet/name', 'vendor/model@PreSet/name'));
    }

    #[TestWith([401, ['error'=>['message'=>'ZDR']], 'openrouter_auth'])]
    #[TestWith([403, ['error'=>['message'=>'ZDR']], 'openrouter_auth'])]
    #[TestWith([402, ['error'=>['message'=>'ZDR']], 'openrouter_credits'])]
    #[TestWith([429, ['error'=>['message'=>'ZDR']], 'openrouter_rate_limit'])]
    #[TestWith([404, null, 'openrouter_no_zdr_route'])]
    #[TestWith([400, ['error'=>['code'=>'no_zdr_endpoint']], 'openrouter_no_zdr_route'])]
    #[TestWith([400, ['error'=>['message'=>'No endpoints found matching your data policy (Zero data retention)']], 'openrouter_no_zdr_route'])]
    #[TestWith([400, ['error'=>['message'=>'No ZDR endpoints are available']], 'openrouter_no_zdr_route'])]
    #[TestWith([400, ['error'=>['message'=>'No allowed providers are available for the selected model']], 'openrouter_no_zdr_route'])]
    #[TestWith([400, ['error'=>['message'=>'Invalid type for provider.zdr']], 'openrouter_response'])]
    #[TestWith([400, ['error'=>['message'=>'No ZDR endpoints parameter is allowed']], 'openrouter_response'])]
    #[TestWith([400, ['error'=>['message'=>'Zero data retention flag is invalid']], 'openrouter_response'])]
    #[TestWith([400, ['error'=>['message'=>'Unknown data policy value']], 'openrouter_response'])]
    #[TestWith([400, ['error'=>['message'=>'Bad request']], 'openrouter_response'])]
    #[TestWith([422, ['error'=>['code'=>'no_zdr_endpoint']], 'openrouter_response'])]
    #[TestWith([500, null, 'openrouter_response'])]
    #[TestWith([502, null, 'openrouter_response'])]
    #[TestWith([503, ['error'=>['message'=>'upstream down']], 'openrouter_response'])]
    #[TestWith([500, ['error'=>['message'=>'ZDR lookup unavailable']], 'openrouter_response'])]
    #[TestWith([503, ['error'=>['message'=>'data policy service unavailable']], 'openrouter_response'])]
    #[TestWith([599, ['error'=>['code'=>'no_zdr_endpoint']], 'openrouter_response'])]
    public function testErrorMapping(int $status, ?array $body, string $code): void
    {
        self::assertSame($code, OpenRouterAdapter::error($status, $body));
        self::assertIsString(OpenRouterAdapter::errorMessage($code));
    }

    public function testErrorsNeverLeakKeysOrRawResponses(): void
    {
        $body = ['error'=>['code'=>401, 'message'=>'Invalid key '.self::KEY.' Bearer '.self::KEY, 'metadata'=>['raw'=>'upstream secret blob']]];
        $failure = OpenRouterAdapter::failure(401, $body);
        self::assertSame('openrouter_auth', $failure->getMessage());
        self::assertNull($failure->getPrevious());
        foreach ([(string)$failure, $failure->getMessage(), (string)OpenRouterAdapter::errorMessage($failure->getMessage())] as $text) {
            self::assertStringNotContainsString(self::KEY, $text);
            self::assertStringNotContainsString('upstream secret blob', $text);
        }
        foreach (['openrouter_auth', 'openrouter_credits', 'openrouter_rate_limit', 'openrouter_no_zdr_route', 'openrouter_response'] as $code) {
            self::assertStringNotContainsString('sk-or', (string)OpenRouterAdapter::errorMessage($code));
        }
    }

    public function testFetchCatalogUsesNormalizedHeadersWithoutNetwork(): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame(OpenRouterAdapter::MODELS_ENDPOINT, $url);
            $headers = implode("\n", $options['headers']);
            self::assertStringContainsString('Authorization: Bearer '.self::KEY, $headers);
            self::assertStringContainsString('Accept: application/json', $headers);
            self::assertStringContainsString('X-Title: LibreBugBounty', $headers);
            self::assertStringContainsString('HTTP-Referer: https://lbb.example/', $headers);
            return new MockResponse(json_encode(['data'=>[
                ['id'=>'moonshotai/kimi-k3', 'name'=>'Kimi K3', 'context_length'=>262144, 'pricing'=>['prompt'=>'0.0000006', 'completion'=>'0.0000025']],
            ]], JSON_THROW_ON_ERROR));
        });
        $models = OpenRouterAdapter::fetchCatalog($client, self::KEY, 'https://lbb.example/');
        self::assertSame(600000, $models['moonshotai/kimi-k3']['pricing']['input']);
    }

    #[TestWith([401, 'openrouter_auth'])]
    #[TestWith([402, 'openrouter_credits'])]
    #[TestWith([429, 'openrouter_rate_limit'])]
    #[TestWith([200, 'openrouter_response'])]
    public function testFetchCatalogFailuresAreRedacted(int $status, string $code): void
    {
        $key = self::KEY;
        $body = '{"error":{"message":"raw upstream response"},"data":[{"id":"vendor/model","name":"echo '.$key.'","context_length":1000}]}';
        $client = new TraceableHttpClient(new MockHttpClient(new MockResponse($body, ['http_code'=>$status])));
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            self::assertSame('0', ini_get('zend.exception_ignore_args'));
            try {
                OpenRouterAdapter::fetchCatalog($client, $key);
                self::fail('Fetch must fail.');
            } catch (\DomainException $e) {
                self::assertSame($code, $e->getMessage());
                self::assertNull($e->getPrevious());
                $trace = $e->getTrace();
                $frames = array_filter($trace, static fn (array $frame): bool =>
                    ($frame['class'] ?? null) === OpenRouterAdapter::class && $frame['function'] === 'fetchCatalog');
                $fetchFrame = reset($frames);
                self::assertInstanceOf(\SensitiveParameterValue::class, $fetchFrame['args'][0] ?? null);
                self::assertInstanceOf(\SensitiveParameterValue::class, $fetchFrame['args'][1] ?? null);
                foreach ([$e->getMessage(), (string)$e, print_r($trace, true)] as $text) {
                    self::assertFalse(str_contains($text, $key), 'Exception exposes the API key.');
                    self::assertFalse(str_contains($text, $body), 'Exception exposes the raw body.');
                    self::assertFalse(str_contains($text, 'raw upstream response'), 'Exception exposes response content.');
                }
            }
        } finally {
            if ($ignoreArgs !== false) ini_set('zend.exception_ignore_args', $ignoreArgs);
        }
    }

    #[TestWith([401, false, 'openrouter_auth'])]
    #[TestWith([401, true, 'openrouter_auth'])]
    #[TestWith([200, false, 'openrouter_response'])]
    #[TestWith([200, true, 'openrouter_response'])]
    public function testFetchCatalogPreservesStatusWhenResponseIsTooLarge(int $status, bool $hasContentLength, string $code): void
    {
        $body = str_repeat('x', AiModelImport::MAX_BYTES + 1);
        $headers = $hasContentLength ? ['content-length: '.strlen($body)] : [];
        $client = new MockHttpClient(new MockResponse($body, ['http_code'=>$status, 'response_headers'=>$headers]));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage($code);
        OpenRouterAdapter::fetchCatalog($client, self::KEY);
    }

    public function testFetchCatalogSkipsUnauthorizedBody(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->expects(self::once())->method('getStatusCode')->willReturn(401);
        $response->expects(self::never())->method('getContent');
        $response->expects(self::once())->method('cancel')->willThrowException(new \LengthException());
        $client = $this->createStub(HttpClientInterface::class);
        $client->method('request')->willReturn($response);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('openrouter_auth');
        OpenRouterAdapter::fetchCatalog($client, self::KEY);
    }

    public function testFetchCatalogDoesNotChainTransportErrors(): void
    {
        $body = 'raw transport response '.self::KEY;
        $client = new TraceableHttpClient(new MockHttpClient(static function () use ($body): never {
            throw new TransportException($body);
        }));
        try {
            OpenRouterAdapter::fetchCatalog($client, self::KEY);
            self::fail('Fetch must fail.');
        } catch (\DomainException $e) {
            self::assertSame('openrouter_response', $e->getMessage());
            self::assertNull($e->getPrevious());
            $trace = (string)$e.print_r($e->getTrace(), true);
            self::assertFalse(str_contains($trace, self::KEY), 'Exception exposes the API key.');
            self::assertFalse(str_contains($trace, $body), 'Exception exposes the raw body.');
        }
    }

    #[TestWith([400, '{"error":{"message":"No ZDR endpoints available"}}', 'openrouter_no_zdr_route'])]
    #[TestWith([400, '{"error":{"message":"Invalid type for provider.zdr"}}', 'openrouter_response'])]
    #[TestWith([200, '{"data":{"0":{"id":"a/b","name":"A","context_length":1}}}', 'openrouter_response'])]
    #[TestWith([200, '"{\"data\":[{\"id\":\"a/b\",\"name\":\"A\",\"context_length\":1}]}"', 'openrouter_response'])]
    public function testFetchCatalogClassifiesResponse(int $status, string $body, string $code): void
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code'=>$status]));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage($code);
        OpenRouterAdapter::fetchCatalog($client, self::KEY);
    }

    #[TestWith([['name'=>'echo '.self::KEY]])]
    #[TestWith([['metadata'=>[self::KEY=>'echo']]])]
    public function testFetchCatalogRejectsJsonEscapedKeyEchoes(array $extra): void
    {
        $content = json_encode(['data'=>[
            $extra + ['id'=>'vendor/model', 'name'=>'Model', 'context_length'=>1000],
        ]], JSON_THROW_ON_ERROR);
        $content = str_replace(self::KEY, '\u0073'.substr(self::KEY, 1), $content);
        self::assertStringNotContainsString(self::KEY, $content);
        $client = new MockHttpClient(new MockResponse($content, ['http_code'=>200]));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('openrouter_response');
        OpenRouterAdapter::fetchCatalog($client, self::KEY);
    }
}

enum OpenRouterServerTool: string
{
    case WebSearch = 'openrouter:web_search';
}
