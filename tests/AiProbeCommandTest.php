<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\AiProbeCommand;
use App\Service\{AiConnectionStore, AiProbe, CommandCodeAdapter, NanoGptAdapter, UiTranslator};
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\{Exception\TransportException, MockHttpClient, Response\MockResponse};

final class AiProbeCommandTest extends KernelTestCase
{
    private const KEY = 'probe-fixture/+key-1234';
    private const OTHER_KEY = 'probe-foreign-fixture-key-1234';
    private AiConnectionStore $store;

    protected function setUp(): void
    {
        $this->store = new AiConnectionStore(APP_TEST_ROOT.'/probe-'.bin2hex(random_bytes(6)));
    }

    public function testAllPilotRoutesUseTheExpectedWireFormatsAndGiveSafeReceipts(): void
    {
        foreach (['openai', 'anthropic', 'zaicoding', 'commandcode', 'nanogpt'] as $provider) {
            $this->store->connect($provider, self::KEY);
        }
        $this->store->connect('custom', self::OTHER_KEY, 'https://unrelated.example.org');
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $body = isset($options['body']) && $options['body'] !== '' ? json_decode($options['body'], true) : null;
            $requests[] = [$method, $url, $options['headers'], $body, $options['max_redirects']];
            if ($url === CommandCodeAdapter::QUOTA_ENDPOINT) {
                return self::response(['org' => ['id' => self::KEY, 'name' => 'private organization'], 'orgLimits' => [
                    ['scope' => 'model', 'model' => 'moonshotai/Kimi-K3', 'limit' => 22, 'spent' => 3],
                    ['scope' => 'model', 'model' => self::OTHER_KEY, 'limit' => 22, 'spent' => 7],
                ]]);
            }
            if ($url === NanoGptAdapter::SUBSCRIPTION_USAGE_ENDPOINT) {
                return self::response(['active' => true, 'routing' => ['paidSpendPolicyAllowsBalance' => false]]);
            }
            $model = $body['model'];
            if (str_ends_with($url, '/responses')) {
                $answer = isset($body['text']) ? '{"ok":true}' : 'OK';
                return self::response(self::openai($answer));
            }
            if (str_ends_with($url, '/messages')) {
                $data = [
                    'model' => $model, 'role' => 'assistant', 'stop_reason' => 'end_turn',
                    'content' => [['type' => 'text', 'text' => 'OK']],
                    'usage' => ['input_tokens' => 11, 'output_tokens' => 2, 'cache_read_input_tokens' => 4],
                ];
                if (isset($body['tools'])) {
                    $data['usage']['server_tool_use'] = ['web_search_requests' => 1];
                    $data['content'] = [
                        ['type' => 'web_search_tool_result', 'content' => [
                            ['type' => 'web_search_result', 'url' => 'https://example.com'],
                            ['type' => 'web_search_result', 'url' => 'https://others.example.org/'],
                            ['type' => 'web_search_result', 'url' => 'https://example.com/'.self::OTHER_KEY],
                        ]],
                        ['type' => 'web_fetch_tool_result', 'content' => ['type' => 'web_fetch_result', 'url' => 'https://example.com/']],
                        ['type' => 'text', 'text' => str_repeat('ä', 90), 'citations' => [['url' => 'https://example.com/']]],
                    ];
                }
                return self::response($data);
            }
            return self::response([
                'model' => $model, 'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'OK']]],
                'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 2],
            ]);
        });

        [$tester, $report] = $this->runProbe($http);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertCount(9, $requests);
        self::assertSame([
            'https://api.openai.com/v1/responses', 'https://api.openai.com/v1/responses',
            'https://api.anthropic.com/v1/messages', 'https://api.anthropic.com/v1/messages',
            'https://api.z.ai/api/coding/paas/v4/chat/completions', CommandCodeAdapter::CHAT_ENDPOINT,
            CommandCodeAdapter::QUOTA_ENDPOINT, NanoGptAdapter::SUBSCRIPTION_USAGE_ENDPOINT,
            NanoGptAdapter::BASE.'/chat/completions',
        ], array_column($requests, 1));
        self::assertSame(['POST', 'POST', 'POST', 'POST', 'POST', 'POST', 'GET', 'GET', 'POST'], array_column($requests, 0));
        foreach ($requests as $index => [, , $headers, , $redirects]) {
            self::assertContains(in_array($index, [2, 3], true) ? 'x-api-key: '.self::KEY : 'Authorization: Bearer '.self::KEY, $headers);
            self::assertSame(0, $redirects);
        }
        self::assertSame('gpt-6.2-sol', $requests[0][3]['model']);
        self::assertSame('Antworte nur mit OK', $requests[0][3]['input']);
        self::assertSame(16, $requests[0][3]['max_output_tokens']);
        self::assertFalse($requests[0][3]['store']);
        self::assertFalse($requests[1][3]['store']);
        self::assertTrue($requests[1][3]['text']['format']['strict']);
        self::assertFalse($requests[1][3]['text']['format']['schema']['additionalProperties']);
        self::assertSame('claude-opus-5-5', $requests[2][3]['model']);
        self::assertSame(16, $requests[2][3]['max_tokens']);
        self::assertContains('anthropic-beta: web-fetch-2025-09-10', $requests[3][2]);
        self::assertSame('claude-haiku-5-5', $requests[3][3]['model']);
        self::assertSame(['web_search_20250305', 'web_fetch_20250910'], array_column($requests[3][3]['tools'], 'type'));
        self::assertSame([1, 1], array_column($requests[3][3]['tools'], 'max_uses'));
        self::assertSame([['example.com'], ['example.com']], array_column($requests[3][3]['tools'], 'allowed_domains'));
        self::assertSame('glm-5.4', $requests[4][3]['model']);
        self::assertContains('x-cmd-zdr: 1', $requests[5][2]);
        self::assertSame('moonshotai/Kimi-K3', $requests[5][3]['model']);
        self::assertSame('z-ai/glm-5.3:thinking', $requests[8][3]['model']);
        self::assertSame(['data_collection' => 'deny', 'zdr' => true], $requests[8][3]['provider']);
        self::assertArrayNotHasKey('billing_mode', $requests[8][3]);

        $results = $report['results'];
        self::assertSame(array_fill(0, 9, true), array_column($results, 'ok'));
        self::assertSame(array_fill(0, 9, 200), array_column($results, 'httpStatus'));
        self::assertLessThanOrEqual(0.10, $report['reservedUsd']);
        self::assertSame('{"ok":true}', $results[1]['excerpt']);
        self::assertSame(['input' => 15, 'output' => 2], $results[2]['usage']);
        self::assertSame(['https://example.com/'], $results[3]['sources']);
        self::assertSame(1, $results[3]['sourceCount']);
        self::assertSame(str_repeat('ä', 80), $results[3]['excerpt']);
        self::assertGreaterThan(0.01, $results[3]['estimatedUsd']);
        self::assertSame(3, $results[6]['limits'][0]['used']);
        self::assertSame(0, $results[8]['estimatedUsd']);
        self::assertStringContainsString('Target', $tester->getErrorOutput());
        self::assertStringContainsString('anthropic-websearch', $tester->getErrorOutput());
        self::assertStringNotContainsString('private organization', $tester->getDisplay().$tester->getErrorOutput());
    }

    #[DataProvider('errors')]
    public function testHttpErrorsReportOnlySafeClassesAndCodes(int $status, string $providerCode, string $class, string $code): void
    {
        $this->store->connect('anthropic', self::KEY);
        $http = new MockHttpClient(self::response(['error' => ['code' => $providerCode, 'message' => self::KEY]], $status,
            ['Authorization: Bearer '.self::KEY]));
        [$tester, $report] = $this->runProbe($http, ['--target' => ['anthropic-reviewer']]);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $row = $report['results'][0];
        self::assertSame($status, $row['httpStatus']);
        self::assertFalse($row['ok']);
        self::assertSame($class, $row['errorClass']);
        self::assertSame($code, $row['errorCode']);
        self::assertNull($row['excerpt']);
    }

    public static function errors(): iterable
    {
        yield [401, 'authentication_error', 'authentication', 'authentication_error'];
        yield [404, 'model_not_found', 'model', 'model_not_found'];
        yield [429, 'rate_limit_error', 'rate_limit', 'rate_limit_error'];
        yield [429, self::KEY, 'rate_limit', 'http_429'];
    }

    public function testSecretsInTransportExceptionsAndSuccessfulResponsesAreRedacted(): void
    {
        $this->store->connect('openai', self::KEY);
        $this->store->connect('custom', self::OTHER_KEY, 'https://unrelated.example.org');
        $calls = 0;
        $http = new MockHttpClient(static function () use (&$calls): MockResponse {
            if (++$calls === 1) throw new TransportException('Authorization: Bearer '.self::KEY);
            return self::response(self::openai(str_repeat('x', 90).' '.self::OTHER_KEY.' '.rawurlencode(self::KEY)));
        });
        [$tester, $report] = $this->runProbe($http);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(['request_failed', 'credential_redacted'], array_column($report['results'], 'errorCode'));
        self::assertSame([null, null], array_column($report['results'], 'excerpt'));
        self::assertSame(2, $calls);
    }

    public function testSubscriptionCheckBlocksNanoGptChatIfPaidFallbackIsEnabled(): void
    {
        $this->store->connect('nanogpt', self::KEY);
        $http = new MockHttpClient(self::response(['active' => true, 'routing' => ['paidSpendPolicyAllowsBalance' => true]]));
        [$tester, $report] = $this->runProbe($http, ['--max-usd' => '0']);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame(['subscription_not_safe', 'subscription_not_verified'], array_column($report['results'], 'errorCode'));
    }

    public function testDryRunUsesTheSamePlanAndExposesOnlyHeaderNames(): void
    {
        $this->store->connect('commandcode', self::KEY);
        $http = new MockHttpClient();
        [$tester, $report] = $this->runProbe($http, ['--dry-run' => true, '--target' => ['commandcode', 'commandcode']]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(0, $http->getRequestsCount());
        self::assertTrue($report['dryRun']);
        self::assertSame([null, null], array_column($report['results'], 'ok'));
        $request = $report['results'][0]['request'];
        self::assertSame(CommandCodeAdapter::CHAT_ENDPOINT, $request['url']);
        self::assertSame(['Accept', 'Content-Type', 'Authorization', 'x-cmd-zdr'], $request['headers']);
        self::assertSame('moonshotai/Kimi-K3', $request['body']['model']);
        self::assertStringNotContainsString('Bearer', $tester->getDisplay().$tester->getErrorOutput());
    }

    public function testPreflightBlocksTheWholeRunAndReservesBothOpenAiRequests(): void
    {
        $this->store->connect('openai', self::KEY);
        $this->store->connect('zaicoding', self::KEY);
        $http = new MockHttpClient();
        [$tester, $report] = $this->runProbe($http, ['--max-usd' => '0.002']);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(0, $http->getRequestsCount());
        self::assertTrue($report['budgetBlocked']);
        self::assertSame(0.002368, $report['reservedUsd']);
        self::assertSame(array_fill(0, 3, 'budget_blocked'), array_column($report['results'], 'errorCode'));
    }

    public function testSavedRatesAffectPreflightAndReportedUsageAndOverageStopsLaterRequests(): void
    {
        $this->store->connect('openai', self::KEY, models: ['gpt-6.2-sol']);
        $generation = $this->store->connections()['openai']['generation'];
        $this->store->assign('openai', 'gpt-6.2-sol', ['writer'], null,
            ['input' => 4000, 'cached' => 400, 'output' => 20000], null, $generation);
        $http = new MockHttpClient(self::response(self::openai('OK', 2000)));
        [$tester, $report] = $this->runProbe($http, ['--max-usd' => '0.005']);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame(0.004736, $report['reservedUsd']);
        self::assertSame(0.00804, $report['results'][0]['estimatedUsd']);
        self::assertSame(['budget_exceeded', 'budget_blocked'], array_column($report['results'], 'errorCode'));
    }

    public function testStrictSchemaAndExactKimiReleaseAreValidated(): void
    {
        $this->store->connect('openai', self::KEY);
        $this->store->connect('commandcode', self::KEY);
        $http = new MockHttpClient([
            self::response(self::openai('OK')), self::response(self::openai('{"ok":true,"extra":true}')),
            self::response(['model' => 'moonshotai/Kimi-K3.1']), self::response(['orgLimits' => []]),
        ]);
        [$tester, $report] = $this->runProbe($http);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([null, 'invalid_output', 'model_mismatch', null], array_column($report['results'], 'errorCode'));
    }

    public function testAnHttpSuccessDoesNotHideAFailedWebTool(): void
    {
        $this->store->connect('anthropic', self::KEY);
        $http = new MockHttpClient(self::response([
            'model' => 'claude-haiku-5-5', 'role' => 'assistant', 'stop_reason' => 'end_turn',
            'content' => [
                ['type' => 'web_search_tool_result', 'content' => [['type' => 'web_search_result', 'url' => 'https://example.com/']]],
                ['type' => 'web_fetch_tool_result', 'content' => ['type' => 'web_fetch_tool_result_error', 'error_code' => self::KEY]],
                ['type' => 'text', 'text' => 'Keine Kontaktadresse gefunden.'],
            ],
            'usage' => ['input_tokens' => 25, 'output_tokens' => 12, 'server_tool_use' => ['web_search_requests' => 1]],
        ]));
        [$tester, $report] = $this->runProbe($http, ['--target' => ['anthropic-websearch']]);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $row = $report['results'][0];
        self::assertSame(200, $row['httpStatus']);
        self::assertSame('web_tool_unverified', $row['errorCode']);
        self::assertSame(['web_search' => true, 'web_fetch' => false], $row['toolUses']);
        self::assertSame(1, $row['sourceCount']);
    }

    public function testCommandIsRegisteredByTheApplicationAndHandlesMissingConnections(): void
    {
        $application = new Application(self::bootKernel());
        $tester = new CommandTester($application->find('app:ai:probe'));
        $tester->execute(['--target' => ['openai-writer'], '--dry-run' => true], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('not_configured', $report['results'][0]['errorCode']);
    }

    private function runProbe(MockHttpClient $http, array $options = []): array
    {
        $tester = new CommandTester(new AiProbeCommand(new AiProbe($this->store, $http), new UiTranslator('en')));
        $tester->execute($options, ['capture_stderr_separately' => true]);
        foreach ([self::KEY, rawurlencode(self::KEY), self::OTHER_KEY] as $secret) {
            self::assertStringNotContainsString($secret, $tester->getDisplay().$tester->getErrorOutput());
        }
        return [$tester, json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)];
    }

    private static function response(array $data, int $status = 200, array $headers = []): MockResponse
    {
        return new MockResponse(json_encode($data, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => $headers]);
    }

    private static function openai(string $text, int $input = 20): array
    {
        return ['model' => 'gpt-6.2-sol-2026-11-25', 'status' => 'completed', 'output' => [
            ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text]]],
        ], 'usage' => ['input_tokens' => $input, 'output_tokens' => 2]];
    }
}
