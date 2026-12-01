<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{AiConnectionStore, AnthropicMessages, CommandCodeAdapter, FunctionEvidence, NanoGptAdapter, ReportRoundAdapter, ReportRoundCatalog, ReportRoundService, WorkerFailure};
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Exception\{TimeoutException, TransportException};
use Symfony\Component\HttpClient\Response\MockResponse;

final class ReportRoundAdapterTest extends TestCase
{
    private function profile(): array
    {
        return ['id'=>'fixture','model'=>'exact','context'=>8192,'output'=>512,'price'=>null,'connection'=>[
            'enabled'=>true,'endpoint'=>'https://provider.invalid/v1/chat/completions','protocol'=>'chat-completions','credential'=>'AI_ROUND_API_KEY','usageCostUsd'=>true]];
    }

    #[DataProvider('responses')]
    public function testTerminalProviderOutcomes(array $choice, string $expected, string $returnedModel = 'exact'): void
    {
        $body = ['model'=>$returnedModel,'choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant']+$choice]],
            'usage'=>['prompt_tokens'=>8,'completion_tokens'=>3,'cost'=>'0.000015']];
        $mock = new MockHttpClient(new MockResponse(ReportRoundCatalog::json($body)));
        $adapter = new ReportRoundAdapter($mock,'test-key');
        $response = $adapter->execute($this->profile(),'writer',ReportRoundAdapter::instruction('writer'),['language'=>'en']);
        self::assertSame($expected,$response['state']);
        self::assertSame(15,$response['provider_cost']);
        self::assertSame(['input'=>8,'output'=>3,'cached'=>null,'reasoning'=>null],$response['usage']);
        self::assertArrayNotHasKey('result',$response);
        self::assertSame(1,$mock->getRequestsCount());
    }

    public static function responses(): iterable
    {
        yield 'refusal' => [['refusal'=>'no'],'refused'];
        yield 'context' => [['content'=>'{"status":"missing_context"}'],'missing_context'];
        yield 'tool output' => [['content'=>'{}','tool_calls'=>[['id'=>'x']]],'invalid_output'];
        yield 'wrong model' => [['content'=>'{}'],'model_mismatch','other'];
        yield 'credential reflected' => [['content'=>'{"subject":"Letter","opening":"t\u0065st-key","closing":"Thanks"}'],'invalid_output'];
        yield 'unprotected url' => [['content'=>'{"subject":"Letter","opening":"Visit https://elsewhere.invalid","closing":"Thanks"}'],'invalid_output'];
        yield 'wrong contract' => [['content'=>'{"verdict":"approved","feedback":"ok"}'],'invalid_output'];
    }

    #[DataProvider('writerFormats')]
    public function testWriterExtractsOneJsonObjectAndDiagnosesInvalidContent(string $content, ?string $format, ?string $reason): void
    {
        $body = ['model'=>'exact', 'choices'=>[['finish_reason'=>'stop', 'message'=>[
            'role'=>'assistant', 'content'=>$content, 'reasoning_content'=>'{"unrelated":"separate provider field"}',
        ]]]];
        $http = new MockHttpClient(new MockResponse(ReportRoundCatalog::json($body)));
        $outcome = (new ReportRoundAdapter($http, 'test-key'))->execute($this->profile(), 'writer', 'prompt', []);
        self::assertSame($reason === null ? 'done' : 'invalid_output', $outcome['state']);
        self::assertSame($format, $outcome['output_format'] ?? null);
        self::assertSame($reason, $outcome['invalid_reason'] ?? null);
        if ($reason === null) self::assertSame('Text with } and "quotes".', $outcome['result']['opening']);
        else self::assertArrayNotHasKey('result', $outcome);
    }

    public static function writerFormats(): iterable
    {
        $draft = ReportRoundCatalog::json(['subject'=>'Report', 'opening'=>'Text with } and "quotes".', 'closing'=>'Thanks.']);
        $fence = "```json\n$draft\n```";
        yield 'fence' => [$fence, 'json_in_fence', null];
        yield 'fence with surrounding prose' => ["Answer:\n$fence\nEnd of answer.", 'json_in_fence', null];
        yield 'leading and trailing prose' => ["[Note] Here is the answer.\n$draft\nEnd of answer.", 'extra_text', null];
        yield 'think blocks with a draft of their own' => ["<think>Maybe $draft</think>\n<THINK>Then return the final draft.</THINK>\n$draft", 'leading_reasoning', null];
        yield 'unclosed reasoning' => ["<think>Retracted draft: $draft", null, 'incomplete_reasoning'];
        yield 'unclosed reasoning after prose' => ["Analysis follows. <think>Retracted draft: $draft", null, 'incomplete_reasoning'];
        yield 'nested reasoning with the outer block unclosed' => ["<think><think>Nested.</think>\n$draft", null, 'incomplete_reasoning'];
        yield 'leading reasoning text' => ["Reasoning: choose a neutral subject.\nFinal:\n$draft", 'extra_text', null];
        yield 'two objects across fence boundary' => ["$fence\n{}", null, 'multiple_json_objects'];
        yield 'two consecutive objects' => [$draft.$draft, null, 'multiple_json_objects'];
        yield 'unterminated outer object' => ['{"retracted":'.$draft, null, 'no_json'];
        yield 'unterminated outer array' => ['['.$draft, null, 'no_json'];
        yield 'misnested outer wrapper' => ['{"retracted":'.$draft.']', null, 'no_json'];
        yield 'duplicate field' => [substr($draft, 0, -1).',"opening":"A different opening."}', null, 'duplicate_field'];
        yield 'duplicate escaped field in fence' => ["```json\n".substr($draft, 0, -1).',"\\u006fpening":"A different opening."}'."\n```", null, 'duplicate_field'];
        yield 'array containing an object' => ["Answer: [$draft]", null, 'wrong_type'];
        yield 'nested object is not a second object' => ['{"subject":"Report","opening":{"text":"Hello."},"closing":"Thanks."}', null, 'wrong_type:opening'];
        yield 'blank content' => [' ', null, 'empty'];
        yield 'no object' => ['Ordinary prose.', null, 'no_json'];
        yield 'missing field inside fence' => ["```json\n{\"subject\":\"Report\",\"opening\":\"Hello.\"}\n```", 'json_in_fence', 'missing_field:closing'];
        yield 'unknown field' => [substr($draft, 0, -1).',"unknown":true}', null, 'extra_fields'];
        yield 'overlong opening' => [ReportRoundCatalog::json(['subject'=>'Report', 'opening'=>str_repeat('é', 1201), 'closing'=>'Thanks.']), null, 'field_too_long:opening'];
        yield 'link' => ['{"subject":"Report","opening":"https://fixture.invalid","closing":"Thanks."}', null, 'forbidden_url'];
    }

    public function testDuplicateReviewerVerdictsAreRejectedInsteadOfChoosingAValue(): void
    {
        $http = new MockHttpClient(new MockResponse(ReportRoundCatalog::json(['model'=>'exact', 'choices'=>[
            ['finish_reason'=>'stop', 'message'=>['role'=>'assistant',
                'content'=>'{"verdict":"changes_requested","verdict":"approved","feedback":""}']],
        ]])));
        $instruction = ReportRoundAdapter::instruction('review');
        $result = (new ReportRoundAdapter($http, 'test-key'))->execute($this->profile(), 'review', $instruction, []);
        self::assertSame('invalid_output', $result['state']);
        self::assertSame('duplicate_field', $result['invalid_reason']);
        self::assertArrayNotHasKey('result', $result);
        self::assertStringContainsString('Use each JSON object field only once.',
            ReportRoundAdapter::retryInstruction($instruction, 'review', $result['invalid_reason'], 0));
    }

    public function testPrivacyOptionsAreBoundToTheDirectProvider(): void
    {
        $profile = $this->profile();
        $profile['connection']['endpoint'] = 'https://api.openai.com/v1/chat/completions';
        $http = new MockHttpClient(static function ($method, $url, $options): MockResponse {
            self::assertFalse(json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR)['store']);
            return new MockResponse('', ['http_code'=>400]);
        });
        self::assertSame('provider_error', (new ReportRoundAdapter($http, 'test-key'))->execute($profile, 'writer', 'prompt', [])['state']);
        self::assertSame(1, $http->getRequestsCount());

        $profile['connection']['endpoint'] = NanoGptAdapter::BASE.'/chat/completions';
        $profile['connection']['credential'] = 'setup:nanogpt:abcd0123abcd0123';
        $profile['connection']['billing'] = 'subscription';
        $nano = ReportRoundAdapter::requestBody($profile, 'prompt', []);
        self::assertSame(['data_collection'=>'deny','zdr'=>true], $nano['provider']);
        self::assertArrayNotHasKey('billing_mode', $nano);
        $profile['connection']['billing'] = 'metered';
        self::assertSame('paygo', ReportRoundAdapter::requestBody($profile, 'prompt', [])['billing_mode']);

        $profile['connection']['protocol'] = AnthropicMessages::PROTOCOL;
        self::assertArrayNotHasKey('provider', ReportRoundAdapter::requestBody($profile, 'prompt', []));
        self::assertArrayNotHasKey('store', ReportRoundAdapter::requestBody($profile, 'prompt', []));
    }

    public function testThinkingRoutesWithModelDependentSupportKeepExplicitEffortOptional(): void
    {
        $profile = $this->profile();
        $profile['connection'] += ['billing'=>'metered','tokenField'=>'max_tokens'];
        foreach ([
            NanoGptAdapter::BASE.'/chat/completions' => 'moonshotai/kimi-k2.6:thinking',
            CommandCodeAdapter::CHAT_ENDPOINT => 'moonshotai/Kimi-K3',
        ] as $endpoint => $model) {
            $profile['model'] = $model;
            $profile['connection']['endpoint'] = $endpoint;
            $body = ReportRoundAdapter::requestBody($profile, 'prompt', []);
            self::assertArrayNotHasKey('reasoning_effort', $body);
            self::assertArrayNotHasKey('thinking', $body);
            self::assertSame(512, $body['max_tokens']);
            $configured = ReportRoundAdapter::requestBody($profile + ['reasoningEffort'=>'low'], 'prompt', []);
            self::assertSame('low', $configured['reasoning_effort']);
        }
    }

    #[TestWith(['gemini-4-hydrogen', null, 'low', 'review'])]
    #[TestWith(['gemini-4-hydrogen', 'minimal', 'low', 'writer'])]
    #[TestWith(['gemini-3.8-flash', null, 'low', 'writer'])]
    #[TestWith(['gemini-3.8-flash', 'medium', 'medium', 'review'])]
    #[TestWith(['gemini-3.5-flash-lite', null, null, 'review'])]
    public function testGeminiChatUsesPresetParametersAndSlowRequestTimeout(string $model, ?string $effort, ?string $expectedEffort, string $kind): void
    {
        $profile = $this->profile();
        $profile['model'] = 'models/'.$model;
        $profile['reasoningEffort'] = $effort;
        $profile['connection']['endpoint'] = $endpoint = AiConnectionStore::PRESETS['google']['base'].'/chat/completions';
        $http = new MockHttpClient(static function ($method, $url, $options) use ($endpoint, $model, $expectedEffort): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame($endpoint, $url);
            self::assertSame(200.0, $options['timeout']);
            self::assertSame(215.0, $options['max_duration']);
            $body = json_decode($options['body'], true, flags:JSON_THROW_ON_ERROR);
            $expected = ['model'=>$model, 'messages'=>[['role'=>'system','content'=>'Return a JSON object.'], ['role'=>'user','content'=>'[]']],
                'max_tokens'=>512, 'stream'=>false];
            if ($expectedEffort !== null) $expected['reasoning_effort'] = $expectedEffort;
            self::assertSame($expected, $body);
            return new MockResponse('', ['http_code'=>400]);
        });
        self::assertSame('invalid_request', (new ReportRoundAdapter($http, 'test-key'))->execute($profile, $kind, 'Return a JSON object.', [])['state']);
    }

    public function testOpenAiWriterUsesNeutralContextAndLogsRejectedCertaintyWithoutTheDraft(): void
    {
        $profile = $this->profile();
        $profile['model'] = 'gpt-6.2-sol';
        $profile['connection']['endpoint'] = 'https://api.openai.com/v1/chat/completions';
        $basis = ['language'=>'de', 'selected_findings'=>[['code'=>'xss_confirmed','certainty'=>'confirmed']],
            'finding_analysis'=>['feature'=>'Suche','endpoint'=>'fixture.example.de/suche','parameter'=>['s'],
                'finding_type'=>'Cross-Site Scripting','status'=>'Bestätigt','impact'=>'JavaScript-Ausführung','fix'=>'Ausgabekodierung']];
        $draft = ['subject'=>'Sicherheitshinweis', 'opening'=>'Der Hinweis betrifft vermutlich die Suche und den Parameter s.',
            'closing'=>'Vielen Dank für Ihre Prüfung.'];
        $payload = static fn (array $draft) => new MockResponse(ReportRoundCatalog::json([
            'model'=>'gpt-6.2-sol', 'choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant','content'=>ReportRoundCatalog::json($draft)]]],
            'usage'=>['prompt_tokens'=>344,'completion_tokens'=>107,'completion_tokens_details'=>['reasoning_tokens'=>0]],
        ]));
        $rejected = array_replace($draft, ['opening'=>'Der Befund in der Suche wurde bestätigt.']);
        $http = new MockHttpClient(static function ($method, $url, $options) use ($payload, $draft, $rejected, $basis): MockResponse {
            static $calls = 0;
            $request = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            $input = json_decode($request['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
            self::assertFalse($request['store']);
            self::assertSame(array_intersect_key($basis['finding_analysis'], array_flip(['feature','endpoint','parameter'])), array_intersect_key($input['finding_analysis'], array_flip(['feature','endpoint','parameter'])));
            self::assertArrayHasKey('parameter_location', $input['finding_analysis'], 'The writer gets the generic path for the parameter sentence.');
            self::assertStringContainsString('Use the path form by default', $request['messages'][0]['content']);
            self::assertStringContainsString('Leave the finding type, certainty, impact and fix', $request['messages'][0]['content']);
            return $payload(++$calls === 1 ? $rejected : $draft);
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::anything(), self::callback(static fn (array $context): bool =>
            $context['reference'] === '0123456789ab' && $context['detail'] === 'forbidden_word:bestätigt'));
        $adapter = new ReportRoundAdapter($http, 'test-key', failures:new WorkerFailure($logger));
        $instruction = ReportRoundAdapter::withFindingAnalysis(ReportRoundAdapter::instruction('writer'), 'writer', true);
        $input = ReportRoundService::modelInput($basis);
        $failed = $adapter->execute($profile, 'writer', $instruction, $input, '0123456789ab');
        self::assertSame('invalid_output', $failed['state']);
        self::assertSame('forbidden_word:bestätigt', $failed['invalid_reason']);
        self::assertSame(107, $failed['usage']['output']);
        self::assertSame($draft, $adapter->execute($profile, 'writer', $instruction, $input)['result']);
    }

    public function testFullReviewWithFunctionEvidenceFitsTheExistingContextLimit(): void
    {
        $profile = (new ReportRoundCatalog(ReportRoundCatalog::SIMULATION))->read()['profiles']['dry-run'];
        $label = str_repeat('Scope of the listings ', 5);
        $html = '<h2>'.$label.'</h2><form action="/listings"><input name="q" aria-label="'.$label.'" placeholder="'.$label.'" title="'.$label.'"></form>'
            .'<a href="?page=2">Next</a><a href="?lang=en">'.$label.'</a>';
        $evidence = FunctionEvidence::extract($html, ['q', 'page', 'lang']);
        self::assertGreaterThan(450, strlen(ReportRoundCatalog::json($evidence)));
        $input = ReportRoundService::modelInput(['language'=>'en', 'selected_findings'=>[],
            'finding_analysis'=>['parameter'=>['q', 'page', 'lang'], 'endpoint'=>'fixture.invalid/listings']],
            forReview: true, functionEvidence: $evidence);
        $input['draft'] = ['subject'=>'Report', 'opening'=>'The issue affects the search in the listings.', 'closing'=>'Thank you.'];
        $input['disclosure'] = ['members'=>[['host'=>'fixture.invalid']],
            'body'=>str_repeat("The application also returns an internal error message with technical details for this request.\n", 53)];
        $instruction = ReportRoundAdapter::disclosureReviewInstruction();
        self::assertStringContainsString('A search limited to listings does not support “the site search”', $instruction);
        self::assertStringContainsString('no_invented_facts: unsupported or overstated functions fail', $instruction);
        self::assertSame('done', (new ReportRoundAdapter(new MockHttpClient()))->execute($profile, 'review', $instruction, $input)['state']);
    }

    public function testDisabledOrOverContextNeverCallsTransport(): void
    {
        $http = new MockHttpClient();
        $adapter = new ReportRoundAdapter($http);
        $profile = $this->profile();
        self::assertSame('disabled',$adapter->execute($profile,'writer','prompt',['language'=>'de'])['state']);
        $profile['connection']['credential'] = null;
        $profile['context'] = 600;
        self::assertSame('missing_context',$adapter->execute($profile,'writer',str_repeat('x',1000),[])['state']);
        self::assertSame(0,$http->getRequestsCount());
    }

    public function testSyntheticAcceptsOnlyItsExactUnprefixedModelName(): void
    {
        $profile = $this->profile();
        $profile['model'] = 'hf:lab/model';
        $profile['connection']['endpoint'] = 'https://api.synthetic.new/openai/v1/chat/completions';
        $mock = new MockHttpClient(function ($method, $url, $options) {
            $request = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(512, $request['max_completion_tokens']);
            self::assertArrayNotHasKey('reasoning_effort', $request);
            return new MockResponse(ReportRoundCatalog::json(['model'=>'lab/model', 'choices'=>[['finish_reason'=>'stop',
                'message'=>['role'=>'assistant', 'content'=>'{"verdict":"approved","feedback":"Clear."}']]]]));
        });
        $adapter = new ReportRoundAdapter($mock, 'test-key');
        $result = $adapter->execute($profile, 'review', 'instruction', []);
        self::assertSame('done', $result['state']);
        self::assertSame('lab/model', $result['provider_model']);
        $profile['model'] = 'hf:lab/model.1';
        self::assertSame('model_mismatch', $adapter->execute($profile, 'review', 'instruction', [])['state']);
        $profile['model'] = 'hf:lab/model';
        $profile['connection']['endpoint'] = 'https://provider.invalid/v1/chat/completions';
        self::assertSame('model_mismatch', $adapter->execute($profile, 'review', 'instruction', [])['state']);
    }

    #[DataProvider('nativeOutcomes')]
    public function testNativeMessagesRejectUnusableOutput(string $stop, array $blocks, string $model, string $state): void
    {
        $message = ['type'=>'message', 'role'=>'assistant', 'stop_reason'=>$stop, 'content'=>$blocks, 'model'=>$model];
        $client = new MockHttpClient(new MockResponse(ReportRoundCatalog::json($message)));
        $profile = $this->profile();
        $profile['connection']['protocol'] = AnthropicMessages::PROTOCOL;
        $result = (new ReportRoundAdapter($client, 'test-key'))->execute($profile, 'review', 'instruction', []);
        self::assertSame($state, $result['state']);
        self::assertArrayNotHasKey('result', $result);
    }

    public static function nativeOutcomes(): iterable
    {
        $text = [['type'=>'text','text'=>'{"verdict":"approved","feedback":"Clear."}']];
        yield 'refusal' => ['refusal', [], 'exact', 'refused'];
        yield 'truncated JSON' => ['max_tokens', $text, 'exact', 'invalid_output'];
        yield 'tool block' => ['end_turn', [...$text, ['type'=>'tool_use']], 'exact', 'invalid_output'];
        yield 'different version' => ['end_turn', $text, 'exact-v2', 'model_mismatch'];
    }

    public function testTimeoutIsDistinctAndUnknownUsageIsNotZero(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['http_code'=>504]));
        $adapter = new ReportRoundAdapter($http,'test-key');
        self::assertSame(['state'=>'timeout_unknown', 'http_status'=>504, 'invalid_reason'=>'http_504'],
            $adapter->execute($this->profile(),'writer','prompt',[]));
        self::assertNull(ReportRoundCatalog::estimate($this->profile()));
        $p = ['price'=>['input'=>1000,'cached'=>1,'output'=>2000]] + $this->profile();
        self::assertNull(ReportRoundCatalog::calculated($p,['input'=>10,'cached'=>null,'output'=>4]));
        self::assertSame(14,ReportRoundCatalog::calculated($p,['input'=>10,'cached'=>5,'output'=>4,'reasoning'=>2]));
    }

    #[TestWith([TimeoutException::class, 'fixture timeout'])]
    #[TestWith([TransportException::class, 'Max duration was reached for the fixture request.'])]
    #[TestWith([TransportException::class, 'Operation timed out after 215000 milliseconds.'])]
    public function testGeminiTransportTimeoutHasAReasonWithoutAnHttpStatus(string $exception, string $message): void
    {
        $profile = $this->profile();
        $profile['connection']['endpoint'] = AiConnectionStore::PRESETS['google']['base'].'/chat/completions';
        $http = new MockHttpClient(static function () use ($exception, $message): never { throw new $exception($message); });
        self::assertSame(['state'=>'timeout', 'invalid_reason'=>'timeout'],
            (new ReportRoundAdapter($http, 'test-key'))->execute($profile, 'review', 'prompt', []));
    }

    public function testReviewQuotationUsesExactUtf8BytesOfItsTargetField(): void
    {
        $review = ['verdict'=>'changes_requested','feedback'=>'Shorten this.','citation'=>['field'=>'opening','startByte'=>3,'endByte'=>3 + strlen('Grüß'),'quote'=>'Grüß']];
        $draft = ['opening'=>'→Grüß dich.'];
        self::assertSame($review,ReportRoundAdapter::validate('review',$review,$draft));
        $review['citation']['startByte'] = 1;
        $this->expectException(\DomainException::class);
        ReportRoundAdapter::validate('review',$review,$draft);
    }

    public function testDemoModelsAreOnlyAvailableWhenSelectedExplicitly(): void
    {
        $production = new ReportRoundCatalog();
        $empty = $production->read();
        self::assertSame([], $empty['profiles']);
        $fixture = (new ReportRoundCatalog(ReportRoundCatalog::SIMULATION))->read()['profiles']['dry-run'];
        self::assertSame($fixture, $production->queuedProfile($empty, $fixture));
        $fixture['id'] = 'missing-live-model';
        self::assertNull($production->queuedProfile($empty, $fixture));
    }

    public function testOperatorConfigRejectsUnsafeEndpointsAndImpossibleDates(): void
    {
        $config = json_decode(file_get_contents(ReportRoundCatalog::SIMULATION),true);
        $config['connections']['simulation'] = $this->profile()['connection'] + ['host'=>'test','region'=>'test','billing'=>'metered','parallel'=>1];
        $p = &$config['profiles']['dry-run'];
        $p['price'] = ['currency'=>'USD','checked'=>'2026-02-30','source'=>'fixture','input'=>1,'cached'=>1,'output'=>1];
        $path = APP_TEST_ROOT.'/bad-registry.json';
        foreach (['https://provider.invalid/v1','https://user:password@provider.invalid/v1','https://provider.invalid/v1?k=secret','http://public.invalid'] as $index=>$url) {
            $config['connections']['simulation']['endpoint'] = $url;
            if ($index) $p['price']['checked']='2026-02-20';
            file_put_contents($path,ReportRoundCatalog::json($config));
            try { (new ReportRoundCatalog($path))->read(); self::fail('Invalid registry accepted.'); }
            catch (\DomainException $e) { self::assertStringNotContainsString('secret',$e->getMessage()); }
        }
    }
}
