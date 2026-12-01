<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{AiConnectionStore, AiPlanQuota, CcusageDaily, CommandCodeAdapter, ReportRoundCatalog, SettingsService};
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};
use Symfony\Component\HttpFoundation\{Request, Session\Session, Session\Storage\MockArraySessionStorage};

final class AiUsageTest extends DatabaseTestCase
{
    public function testModelCoverageRequiresCurrentAccountAndKeepsOtherModelsMetered(): void
    {
        $accounts = self::getContainer()->get(AiConnectionStore::class);
        $accounts->connect('synthetic','synthetic-fixture-key',models:['one','two'],role:'writer');
        $row = $accounts->connections()['synthetic'];
        $accounts->setModelPlan('synthetic','one',true,$row['assignmentRevision'], confirmSubscription:true);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $profiles = $catalog->read()['profiles'];
        $id = AiConnectionStore::profileId('synthetic','one');
        self::assertSame(0,ReportRoundCatalog::estimate($profiles[$id]));
        self::assertSame('subscription',$profiles[$id]['connection']['billing']);
        self::assertNull(ReportRoundCatalog::estimate($profiles[AiConnectionStore::profileId('synthetic','two')]));
        $accounts->connect('synthetic','rotated-synthetic-fixture-key',generation:$row['generation']);
        self::assertNull(ReportRoundCatalog::estimate($catalog->read()['profiles'][$id]));
        $this->expectException(\DomainException::class);
        $accounts->setModelPlan('synthetic','one',true,$row['assignmentRevision'], confirmSubscription:true);
    }

    public function testQuotaRequestsAndIndependentWindowUnits(): void
    {
        $accounts = self::getContainer()->get(AiConnectionStore::class);
        $data = [
            'synthetic'=>['planWeeklyLimit'=>['percentRemaining'=>0], 'rollingFiveHourLimit'=>['max'=>20,'remaining'=>12]],
            'zaicoding'=>['success'=>true,'data'=>['limits'=>[['type'=>'CREDIT_LIMIT','unit'=>3,'number'=>5,'currentValue'=>6,'usage'=>12,'percentage'=>50]]]],
        ];
        foreach ($data as $id=>$body) {
            $accounts->connect($id,'quota-fixture-credential');
            $generation = $accounts->connections()[$id]['generation'];
            $http = new MockHttpClient(static function ($method,$url,$options) use ($id,$body) {
                self::assertSame('GET',$method);
                self::assertSame(AiPlanQuota::ENDPOINTS[$id],$url);
                self::assertSame(['Authorization: '.($id === 'synthetic'?'Bearer ':'').'quota-fixture-credential'],$options['normalized_headers']['authorization']);
                self::assertSame(0,$options['max_redirects']);
                return new MockResponse(json_encode($body,JSON_THROW_ON_ERROR));
            });
            $svc = new AiPlanQuota($accounts,$http,self::getContainer()->get(SettingsService::class));
            self::assertNull($svc->snapshot($id,$generation));
            $windows = $svc->refresh($id,$generation)['windows'];
            self::assertEquals($windows,$svc->snapshot($id,$generation)['windows']);
            self::assertSame($id === 'synthetic' ? 0 : 50,$windows[0]['percent']);
            if ($id === 'synthetic') self::assertSame(12,$windows[1]['left']);
            else self::assertNull($windows[0]['left']);
            self::assertSame(1,$http->getRequestsCount());
        }
    }

    public function testCommandCodeQuotaIncludesOnlyReturnedLimitsAndKeepsPartialResults(): void
    {
        $key = 'command-quota-fixture-key';
        $accounts = self::getContainer()->get(AiConnectionStore::class);
        $accounts->connect('commandcode', $key);
        $generation = $accounts->connections()['commandcode']['generation'];
        $identityStatus = 200;
        $billingStatus = 200;
        $http = new MockHttpClient(static function ($method, $url, $options) use ($key, &$identityStatus, &$billingStatus) {
            self::assertSame('GET', $method);
            self::assertContains('Authorization: Bearer '.$key, $options['headers']);
            self::assertSame(0, $options['max_redirects']);
            if ($url === CommandCodeAdapter::QUOTA_ENDPOINT) {
                return new MockResponse(ReportRoundCatalog::json(['org'=>['id'=>'test/a&b'], 'orgLimits'=>[
                    ['scope'=>'model', 'model'=>'lab/kimi', 'limit'=>5, 'spent'=>7, 'resetAt'=>'2026-11-28T00:00:00Z'],
                    ['scope'=>'organization', 'limit'=>20, 'spent'=>11],
                    ['scope'=>'model', 'limit'=>5, 'spent'=>1],
                ]]), ['http_code'=>$identityStatus]);
            }
            self::assertSame('https://api.commandcode.ai/alpha/billing/credits?orgId=test%2Fa%26b', $url);
            return new MockResponse('{"credits":{"monthlyCredits":2.5},"windowLimits":{"fiveHour":{"cap":5,"used":1}}}',
                ['http_code'=>$billingStatus]);
        });
        $quota = new AiPlanQuota($accounts, $http, self::getContainer()->get(SettingsService::class));
        $snapshot = $quota->refresh('commandcode', $generation);
        self::assertSame(['organization_model','organization','monthly_credits','five_hours'], array_column($snapshot['windows'], 'window'));
        self::assertSame([0,9,2.5,4], array_column($snapshot['windows'], 'left'));
        self::assertSame('lab/kimi', $snapshot['windows'][0]['model']);
        self::assertSame(strtotime('2026-11-28T00:00:00Z'), $snapshot['windows'][0]['reset']);

        $billingStatus = 401;
        $partial = $quota->refresh('commandcode', $generation);
        self::assertTrue($partial['partial']);
        self::assertSame(array_slice($snapshot['windows'], 0, 2), $partial['windows']);
        foreach ([401=>'commandcode_auth', 429=>'commandcode_rate_limit'] as $identityStatus=>$expected) {
            try {
                $quota->refresh('commandcode', $generation);
                self::fail('Quota refresh should fail when whoami rejects it.');
            } catch (\DomainException $error) {
                self::assertSame($expected, $error->getMessage());
            }
            self::assertSame($partial, $quota->snapshot('commandcode', $generation));
        }
        self::assertSame(6, $http->getRequestsCount());

        $accounts->connect('commandcode', 'new-command-quota-fixture-key', generation:$generation);
        $replacement = $accounts->connections()['commandcode']['generation'];
        self::assertNull($quota->snapshot('commandcode', $replacement));
    }

    public function testUsagePageBindsPlanSelectionToBrowserConsentAndAccountRevision(): void
    {
        $accounts = self::getContainer()->get(AiConnectionStore::class);
        $accounts->connect('stepfun','step-plan-fixture-key',models:['step-5-preview'],role:'writer',confirmSubscription:true);
        $accounts->setModelPlan('stepfun', 'step-5-preview', false, $accounts->connections()['stepfun']['assignmentRevision']);
        $session = new \Symfony\Component\HttpFoundation\Session\Session(new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage());
        $request = static function (array $form = []) use ($session) {
            $request = \Symfony\Component\HttpFoundation\Request::create('/ai/usage?provider=stepfun&model=step-5-preview', $form ? 'POST':'GET',$form);
            $request->setSession($session);
            $response = self::$kernel->handle($request);
            self::$kernel->terminate($request,$response);
            return $response;
        };
        $get = $request();
        self::assertSame(200,$get->getStatusCode());
        $doc = new \DOMDocument(); @$doc->loadHTML($get->getContent());
        $xpath = new \DOMXPath($doc);
        $plan = '//form[@data-model-plan]';
        self::assertSame(1, $xpath->query($plan.'//select[@name="model" and @required]')->length);
        self::assertSame(1, $xpath->query($plan.'//input[@name="confirmSubscription" and not(@checked)]')->length);
        self::assertSame(0, $xpath->query($plan.'[@novalidate] | '.$plan.'//button[@formnovalidate]')->length);
        $token = $xpath->evaluate('string(//input[@name="_token"]/@value)');
        self::assertNotSame('',$token);
        $form = ['_token'=>$token,'action'=>'plan','provider'=>'stepfun','model'=>'step-5-preview','mode'=>'included',
            'revision'=>$accounts->connections()['stepfun']['assignmentRevision']];
        self::assertSame(403,$request(array_replace($form,['_token'=>'wrong']))->getStatusCode());
        $unconfirmed = $request($form);
        self::assertSame(422,$unconfirmed->getStatusCode());
        self::assertStringContainsString('Bestätige die Abo-Abdeckung', $unconfirmed->getContent());
        self::assertFalse($accounts->connections()['stepfun']['planModels']['step-5-preview']);
        self::assertSame(303,$request($form+['confirmSubscription'=>'1'])->getStatusCode());
        self::assertSame(422,$request($form+['confirmSubscription'=>'1'])->getStatusCode());
        self::assertTrue($accounts->connections()['stepfun']['planModels']['step-5-preview']);
        $metered = array_replace($form, ['mode' => 'metered', 'revision' => $accounts->connections()['stepfun']['assignmentRevision']]);
        self::assertSame(303, $request($metered)->getStatusCode());
        self::assertFalse($accounts->connections()['stepfun']['planModels']['step-5-preview']);
    }

    public function testNanoGptQuotaUsesOnlyTheOptionalManagementToken(): void
    {
        $managementToken = 'sk-nano-mgmt-fixture-only';
        $apiKey = 'nano-inference-fixture';
        $accounts = self::getContainer()->get(AiConnectionStore::class);
        $accounts->connect('nanogpt', $apiKey);
        $generation = $accounts->connections()['nanogpt']['generation'];
        $status = 200;
        $body = ['active'=>true, 'state'=>'active', 'limits'=>['dailyInputTokens'=>1000,'weeklyInputTokens'=>6000,'dailyImages'=>10],
            'dailyInputTokens'=>['used'=>250,'remaining'=>750,'percentUsed'=>0.25,'resetAt'=>1795737600000],
            'weeklyInputTokens'=>['used'=>8000,'remaining'=>0,'percentUsed'=>1.3],
            'dailyImages'=>['used'=>null,'remaining'=>null,'percentUsed'=>null,'degraded'=>true],
            'usageUnits'=>'tokens','tokenLimits'=>['total'=>200], 'tokens'=>['used'=>0,'remaining'=>200,'percentUsed'=>0]];
        $http = new MockHttpClient(static function ($method, $url, $options) use ($managementToken, &$status, &$body) {
            self::assertSame('GET', $method);
            self::assertSame('https://nano-gpt.com/api/management/v1/subscription/usage', $url);
            self::assertSame(['Authorization: Bearer '.$managementToken], $options['normalized_headers']['authorization']);
            self::assertSame(0, $options['max_redirects']);
            return new MockResponse(ReportRoundCatalog::json($body), ['http_code'=>$status]);
        });
        $quota = new AiPlanQuota($accounts, $http, self::getContainer()->get(SettingsService::class));
        self::getContainer()->set(AiPlanQuota::class, $quota);
        $session = new Session(new MockArraySessionStorage());
        $request = static function (array $form = []) use ($session, $managementToken, $apiKey) {
            $request = Request::create('/ai/usage', $form ? 'POST' : 'GET', $form);
            $request->setSession($session);
            $response = self::$kernel->handle($request);
            self::$kernel->terminate($request, $response);
            self::assertStringNotContainsString($managementToken, $response->getContent());
            self::assertStringNotContainsString($apiKey, $response->getContent());
            return $response;
        };
        $get = $request();
        self::assertSame(200, $get->getStatusCode());
        self::assertStringContainsString('Hinterlege optional einen separaten Management-Token', $get->getContent());
        $doc = new \DOMDocument();
        @$doc->loadHTML($get->getContent());
        $csrf = (new \DOMXPath($doc))->evaluate('string(//input[@name="_token"]/@value)');
        $form = ['_token'=>$csrf, 'action'=>'quota', 'provider'=>'nanogpt'];
        $missing = $request($form + ['generation'=>$generation]);
        self::assertSame(303, $missing->getStatusCode());
        self::assertSame('/ai/usage?saved=quota-token', $missing->headers->get('Location'));
        self::assertSame(0, $http->getRequestsCount());

        $accounts->connect('nanogpt', '', generation:$generation, managementToken:$managementToken);
        $row = $accounts->connections()['nanogpt'];
        self::assertTrue($row['hasManagementToken']);
        self::assertArrayNotHasKey('managementToken', $row);
        self::assertTrue($accounts->containsKey($managementToken));
        self::assertNotSame($generation, $row['generation']);
        $form += ['generation'=>$row['generation']];
        self::assertSame(303, $request($form)->getStatusCode());
        $snapshot = $quota->snapshot('nanogpt', $row['generation']);
        self::assertSame('active', $snapshot['state']);
        self::assertSame(75, $snapshot['windows'][0]['percent']);
        self::assertSame(1795737600, $snapshot['windows'][0]['reset']);
        self::assertSame(0, $snapshot['windows'][1]['percent']);
        self::assertSame(0, $snapshot['windows'][1]['left']);
        self::assertTrue($snapshot['windows'][2]['unknown']);
        self::assertNull($snapshot['windows'][2]['left']);
        self::assertSame(200, $snapshot['windows'][3]['max']);
        $page = $request()->getContent();
        self::assertStringContainsString('750 Eingabe-Tokens', $page);
        self::assertStringContainsString('Kontingentstand unbekannt', $page);

        $status = 401;
        $result = $request($form);
        self::assertSame(422, $result->getStatusCode());
        self::assertStringContainsString('NanoGPT hat den Management-Token abgelehnt.', $result->getContent());
        $status = 429;
        $result = $request($form);
        self::assertSame(422, $result->getStatusCode());
        self::assertStringContainsString('NanoGPT hat das Anfragelimit erreicht.', $result->getContent());
        self::assertSame($snapshot, $quota->snapshot('nanogpt', $row['generation']));
        $status = 200;
        $body = ['active'=>false,'state'=>'inactive'];
        self::assertSame(303, $request($form)->getStatusCode());
        self::assertStringContainsString('NanoGPT-Abo inaktiv', $request()->getContent());

        $accounts->connect('nanogpt', '', generation:$row['generation'], managementToken:'');
        self::assertFalse($accounts->connections()['nanogpt']['hasManagementToken']);
        self::assertStringContainsString('Management-Token einrichten', $request()->getContent());
        self::assertSame(4, $http->getRequestsCount());
    }

    public function testDailyReportsReplaceMatchingSourceDateAtomically(): void
    {
        $usage = self::getContainer()->get(CcusageDaily::class);
        $row = ['date'=>'2026-11-23','totalTokens'=>100,'costUSD'=>2,'sessionId'=>'private-ignored'];
        foreach ([100,120] as $tokens) {
            $row['totalTokens']=$tokens;
            self::assertSame(1,$usage->import('codex',json_encode(['daily'=>[$row]])));
        }
        $claude = ['period'=>$row['date'], 'agent'=>'claude', 'totalTokens'=>50, 'totalCost'=>0,
            'modelBreakdowns'=>[['missingPricing'=>true]]];
        $usage->import('claude',json_encode(['daily'=>[$claude]]));
        $days = $usage->recent();
        self::assertCount(2,$days);
        self::assertSame(120,$days[0]['tokens']);
        self::assertNull($days[1]['comparisonUsd']);
        self::assertArrayNotHasKey('sessionId',$days[0]);
        try {
            $usage->import('codex',json_encode(['daily'=>[['date'=>'2026-11-24','totalTokens'=>10],['date'=>'2026-02-31','totalTokens'=>30]]]));
            self::fail('Invalid date accepted');
        } catch (\DomainException) { self::assertSame($days,$usage->recent()); }
    }
}
