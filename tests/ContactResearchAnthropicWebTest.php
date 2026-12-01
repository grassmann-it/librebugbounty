<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{AiConnectionStore, AnthropicMessages, AnthropicWebContactProvider, OpenAiWebContactProvider, PublishedContactPage};
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;

final class ContactResearchAnthropicWebTest extends DatabaseTestCase
{
    public function testOnlySourcedAndLocallyCorroboratedContactsArePublishedAndSearchIsMetered(): void
    {
        $key = 'claude-fixture-key';
        $model = AnthropicWebContactProvider::MODEL;
        $target = 'https://example.de/impressum';
        $register = 'https://handelsregister.de/entry';
        $citation = ['type'=>'web_search_result_location','url'=>$target];
        $message = ['type'=>'message','role'=>'assistant','model'=>$model,'stop_reason'=>'end_turn',
            'usage'=>['input_tokens'=>1000,'output_tokens'=>200,'server_tool_use'=>['web_search_requests'=>2]],
            'content'=>[
                ['type'=>'web_search_tool_result','content'=>[]],
                ['type'=>'text','text'=>'Operator evidence.','citations'=>[$citation,
                    ['type'=>'web_search_result_location','url'=>$register],
                    ['type'=>'web_search_result_location','url'=>'https://unrelated.invalid/impressum']]],
                ['type'=>'text','text'=>"\x60\x60\x60json\n".json_encode(['pages'=>[
                    ['source'=>$target,'operator'=>'Fixture GmbH','email'=>'security@example.de','form'=>false],
                    ['source'=>'https://example.de/contact','email'=>'unverified@example.de','form'=>false],
                ]], JSON_THROW_ON_ERROR)."\n\x60\x60\x60"],
            ],
        ];
        $store = new AiConnectionStore(APP_TEST_ROOT.'/anthropic-web-'.Uuid::v7());
        $store->connect('anthropic', $key);
        $db = $this->entityManager->getConnection();
        self::getContainer()->get(\App\Service\SettingsService::class)->save([OpenAiWebContactProvider::SETTING=>'anthropic:'.$model]);
        $ai = new MockHttpClient(static function (string $method, string $url, array $options) use ($message, $key, $model): MockResponse {
            self::assertSame(['POST', AnthropicMessages::BASE.'/messages'], [$method,$url]);
            self::assertContains('x-api-key: '.$key, $options['headers']);
            self::assertContains('anthropic-beta: web-fetch-2025-09-10', $options['headers']);
            self::assertSame(0, $options['max_redirects']);
            $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($model, $body['model']);
            self::assertSame([['role'=>'user','content'=>'https://example.de/']], $body['messages'], 'The fetch tool may open the start page only when it is given as a URL.');
            self::assertSame(AnthropicWebContactProvider::FETCHES, $body['tools'][1]['max_uses']);
            self::assertSame(['web_search','web_fetch'], array_column($body['tools'], 'name'));
            self::assertSame($body['tools'][0]['allowed_domains'], $body['tools'][1]['allowed_domains']);
            self::assertSame(['example.de','handelsregister.de','unternehmensregister.de'], $body['tools'][0]['allowed_domains']);
            self::assertTrue($body['tools'][1]['citations']['enabled']);
            self::assertArrayNotHasKey('store', $body);
            return new MockResponse(json_encode($message, JSON_THROW_ON_ERROR));
        });
        $pages = new MockHttpClient(static function (string $method, string $url, array $options) use ($target): MockResponse {
            self::assertSame(['GET',$target], [$method,$url]);
            self::assertSame(0, $options['max_redirects']);
            return new MockResponse('<p>Fixture GmbH <a href="mailto:security@example.de">Security</a></p>', ['response_headers'=>['Content-Type: text/html']]);
        });
        $openai = new MockHttpClient();
        $provider = new OpenAiWebContactProvider($openai, new PublishedContactPage($pages), $store,
            db:$db, anthropic:new AnthropicWebContactProvider($ai));
        $settings = $provider->publicSettings();
        self::assertSame($model, $settings['model']);
        $hit = $provider->discoverWithRevision('example.de', $settings['revision']);
        self::assertSame('found', $hit->status);
        self::assertSame(['security@example.de'], array_column($hit->contacts, 'value'));
        self::assertSame([$target,$register], array_column($hit->metadata['sources'], 'url'));
        self::assertSame(20200, $hit->metadata['cost_microusd']);
        self::assertSame('rejected', $provider->discoverWithRevision('example.de', 'stale-route')->metadata['request_state']);
        self::assertSame([0,1,1], [$openai->getRequestsCount(),$ai->getRequestsCount(),$pages->getRequestsCount()]);
    }

    public function testFetchOnlyUsesToolUrlWhenCitationsContainDocumentIndexesAndAnExtraFetchHitsTheLimit(): void
    {
        $model = AnthropicWebContactProvider::MODEL;
        $url = 'https://fixture.example.de/impressum';
        $http = new MockHttpClient(new MockResponse(json_encode([
            'type'=>'message', 'model'=>$model, 'role'=>'assistant', 'stop_reason'=>'end_turn',
            'usage'=>['input_tokens'=>1000,'output_tokens'=>200,'server_tool_use'=>['web_fetch_requests'=>2]],
            'content'=>[
                ['type'=>'thinking','thinking'=>'Fixture'],
                ['type'=>'server_tool_use','id'=>'srvtoolu_fixture','name'=>'web_fetch','input'=>['url'=>$url]],
                ['type'=>'web_fetch_tool_result','tool_use_id'=>'srvtoolu_fixture','content'=>[
                    'type'=>'web_fetch_result','url'=>$url,'content'=>['type'=>'document','title'=>'Impressum',
                        'source'=>['type'=>'text','media_type'=>'text/plain','data'=>'Fixture GmbH security@fixture.example.de']],
                ]],
                ['type'=>'web_fetch_tool_result','tool_use_id'=>'srvtoolu_extra','content'=>[
                    'type'=>'web_fetch_tool_result_error','error_code'=>'max_uses_exceeded',
                ]],
                ['type'=>'text','text'=>'The legal notice lists a contact.','citations'=>[
                    ['type'=>'char_location','document_index'=>0,'start_char_index'=>0,'end_char_index'=>12,'cited_text'=>'Fixture GmbH'],
                ]],
                ['type'=>'text','text'=>"\x60\x60\x60json\n".json_encode(['pages'=>[['source'=>$url,'operator'=>'Fixture GmbH',
                    'email'=>'security@fixture.example.de','person'=>'','role'=>'','form'=>false]]], JSON_THROW_ON_ERROR)."\n\x60\x60\x60"],
            ],
        ], JSON_THROW_ON_ERROR)));
        $result = (new AnthropicWebContactProvider($http))->search('fixture.example.de', $model, 'fixture-key', 'Use only official sources.');
        self::assertSame('completed', $result['state']);
        self::assertSame([$url=>$url], $result['consulted']);
        self::assertSame($url, $result['candidates'][0]['source']);
        self::assertSame(['input'=>1000,'cached'=>0,'output'=>200,'searches'=>0], $result['usage']);
    }

    public function testAProposedPageWithoutASourceCannotBeUsed(): void
    {
        $model = AnthropicWebContactProvider::MODEL;
        $http = new MockHttpClient(new MockResponse(json_encode([
            'model'=>$model,'role'=>'assistant','stop_reason'=>'end_turn','content'=>[
                ['type'=>'web_search_tool_result','content'=>[]],
                ['type'=>'text','text'=>'{"pages":[{"source":"https://example.de/impressum","email":"guessed@example.de"}]}'],
            ],
        ], JSON_THROW_ON_ERROR)));
        $result = (new AnthropicWebContactProvider($http))->search('example.de', $model, 'fixture-key', 'Use only official sources.');
        self::assertSame('unknown', $result['state']);
        self::assertArrayNotHasKey('candidates', $result);
    }

    public function testACitedImprintThatSpellsOutItsAddressIsCorroboratedFromThePageItself(): void
    {
        $model = AnthropicWebContactProvider::MODEL;
        $target = 'https://example.de/index.php?id=12';
        $store = new AiConnectionStore(APP_TEST_ROOT.'/anthropic-web-'.Uuid::v7());
        $store->connect('anthropic', 'claude-fixture-key');
        self::getContainer()->get(\App\Service\SettingsService::class)->save([OpenAiWebContactProvider::SETTING=>'anthropic:'.$model]);
        $ai = new MockHttpClient(new MockResponse(json_encode(['type'=>'message','role'=>'assistant','model'=>$model,'stop_reason'=>'end_turn',
            'usage'=>['input_tokens'=>1000,'output_tokens'=>200,'server_tool_use'=>['web_search_requests'=>1]],
            'content'=>[
                ['type'=>'web_search_tool_result','content'=>[['type'=>'web_search_result','url'=>$target,'title'=>'Impressum']]],
                ['type'=>'text','text'=>json_encode(['pages'=>[['source'=>$target,'operator'=>'Fixture GmbH','email'=>'','form'=>false]]], JSON_THROW_ON_ERROR)],
            ]], JSON_THROW_ON_ERROR)));
        $pages = new MockHttpClient(new MockResponse('<h1>Impressum</h1><p>Fixture GmbH, E-Mail: info [at] example [dot] de</p><p>Webdesign: studio@agency.invalid</p>',
            ['response_headers'=>['Content-Type: text/html']]));
        $provider = new OpenAiWebContactProvider(new MockHttpClient(), new PublishedContactPage($pages), $store,
            db:$this->entityManager->getConnection(), anthropic:new AnthropicWebContactProvider($ai));
        $hit = $provider->discoverWithRevision('example.de', $provider->publicSettings()['revision']);
        // The cited page has no contact-like path; it was a search result of the site and its own text names the address.
        self::assertSame('not_found', $hit->status, 'An unclassified page offers no address the answer did not name.');

        $pages = new MockHttpClient(new MockResponse('<p>Fixture GmbH, E-Mail: info [at] example [dot] de</p><p>Webdesign: studio@agency.invalid</p>',
            ['response_headers'=>['Content-Type: text/html']]));
        $ai = new MockHttpClient(new MockResponse(json_encode(['type'=>'message','role'=>'assistant','model'=>$model,'stop_reason'=>'end_turn',
            'usage'=>['input_tokens'=>1000,'output_tokens'=>200,'server_tool_use'=>['web_search_requests'=>1]],
            'content'=>[
                ['type'=>'web_search_tool_result','content'=>[['type'=>'web_search_result','url'=>'https://example.de/impressum.php','title'=>'Impressum']]],
                ['type'=>'text','text'=>json_encode(['pages'=>[['source'=>'https://example.de/impressum.php','operator'=>'Fixture GmbH','email'=>'','form'=>false]]], JSON_THROW_ON_ERROR)],
            ]], JSON_THROW_ON_ERROR)));
        $provider = new OpenAiWebContactProvider(new MockHttpClient(), new PublishedContactPage($pages), $store,
            db:$this->entityManager->getConnection(), anthropic:new AnthropicWebContactProvider($ai));
        $hit = $provider->discoverWithRevision('example.de', $provider->publicSettings()['revision']);
        self::assertSame('found', $hit->status);
        self::assertSame(['info@example.de'], array_column($hit->contacts, 'value'), 'The credited agency stays out.');
        self::assertSame('imprint', $hit->contacts[0]['ai_web']['source_type']);
        self::assertTrue($hit->contacts[0]['ai_web']['page_read']);
        self::assertStringContainsString('info [at] example [dot] de', $hit->contacts[0]['ai_web']['quote']);
    }
}
