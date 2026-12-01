<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{NanoGptAdapter, PublishedContactPage, RecipientEvidence, WorkflowCostLedger, WorkflowCosts};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};
use Symfony\Component\HttpFoundation\{Request, Response, Session\Session, Session\Storage\MockArraySessionStorage};

final class BackendRestpunkteTest extends DatabaseTestCase
{
    private const IMPORT_PREVIEW = 'ai.writing_profile_import_preview';

    #[TestWith([false])]
    #[TestWith(['true'])]
    #[TestWith([null])]
    public function testNanoGptRequiresAnActiveSubscription(mixed $active): void
    {
        $transport = new MockHttpClient(function (string $method, string $url) use ($active): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame(NanoGptAdapter::SUBSCRIPTION_USAGE_ENDPOINT, $url);
            return new MockResponse(json_encode([
                'active'=>$active, 'routing'=>['paidSpendPolicyAllowsBalance'=>false],
            ], JSON_THROW_ON_ERROR));
        });

        $this->expectExceptionMessage('nanogpt_response');
        NanoGptAdapter::allowsPaidBalance($transport, 'fixture-credential');
    }

    public function testNanoGptFetchesTheCatalogWithAnInactiveSubscriptionAndPaidBalance(): void
    {
        $key = 'fixture-balance-key';
        $transport = new MockHttpClient(static function (string $method, string $url, array $options) use ($key): MockResponse {
            self::assertSame('GET', $method);
            self::assertContains('Authorization: Bearer '.$key, $options['headers']);
            $payload = match ($url) {
                NanoGptAdapter::SUBSCRIPTION_USAGE_ENDPOINT => ['active'=>false, 'routing'=>['paidSpendPolicyAllowsBalance'=>true]],
                NanoGptAdapter::BASE.'/models?detailed=true' => ['data'=>[['id'=>'lab/paid-model']]],
                'https://api.nano-gpt.com/api/subscription/v1/models?detailed=true' => ['data'=>[]],
            };
            return new MockResponse(json_encode($payload, JSON_THROW_ON_ERROR));
        });

        self::assertSame(['models'=>['lab/paid-model'], 'included'=>[], 'rates'=>[]], NanoGptAdapter::fetchCatalog($transport, $key));
        self::assertSame(3, $transport->getRequestsCount());
    }

    public function testWorkflowCostsRenderWithoutFindingStatusAndWithPartialContactDiscovery(): void
    {
        $db = $this->entityManager->getConnection();
        $db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
        $db->executeStatement('DROP TABLE disclosure_stage_run');
        $this->migrate('20261022000000', '20261124030000', '20261124040000', '20261124060000', '20261124070000',
            '20261124080000', '20261124100000', '20261126160200');
        $db->executeStatement('CREATE TEMP TABLE finding (id TEXT, domain_id TEXT, type TEXT)');
        $db->executeStatement('CREATE TEMP TABLE contact_discovery (id TEXT)');
        $db->insert('disclosure_spend', ['id'=>'unassigned', 'provider'=>'anthropic', 'reserved'=>50000,
            'charged'=>50000, 'contact_choice'=>0, 'finding_analysis'=>0]);

        self::assertSame(50000, self::getContainer()->get(WorkflowCosts::class)->report()['periods']['all']['totals']['charged']);
        $response = $this->request('/ai/costs', new Session(new MockArraySessionStorage()));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('id="costs-summary"', $response->getContent());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testWorkflowCostHunterSchemaIsCheckedOncePerLedger(bool $hasDiscovery): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::exactly(2))->method('fetchFirstColumn')->willReturnMap([
            ['SELECT name FROM pragma_table_info(?)', ['contact_research_job'], [], ['id', 'state']],
            ['SELECT name FROM pragma_table_info(?)', ['contact_discovery'], [], $hasDiscovery ? ['id', 'result'] : []],
        ]);
        $db->expects(self::exactly($hasDiscovery ? 2 : 0))->method('fetchAssociative')->willReturnOnConsecutiveCalls(
            ['state'=>'done', 'result'=>'{"metadata":{"credits_used":0.5}}'],
            ['state'=>'done', 'result'=>'{"metadata":{"credits_used":1}}'],
        );
        $ledger = new WorkflowCostLedger($db);

        self::assertSame($hasDiscovery ? ['used'=>0.5, 'unknown'=>false] : null, $ledger->hunterCredits('first'));
        self::assertSame($hasDiscovery ? ['used'=>1.0, 'unknown'=>false] : null, $ledger->hunterCredits('second'));
    }

    #[TestWith(['expired'])]
    #[TestWith(['legacy'])]
    #[TestWith(['future'])]
    #[TestWith(['post_cancel'])]
    #[TestWith(['get_cancel'])]
    public function testImportConfirmationRequiresAFreshUncancelledPreview(string $case): void
    {
        $this->migrate('20261124010000', '20261124090000', '20261124110000', '20261125120808');
        $session = new Session(new MockArraySessionStorage());
        $settings = $this->request('/settings/ai', $session);
        $token = self::xpath($settings)->evaluate('string(//form[input[@value="import_preview"]]/input[@name="_token"]/@value)');
        self::assertNotSame('', $token);
        $bundle = '{"name":"Preview fixture","instructions":"Use plain language.","examples":[]}';
        $response = $this->request('/settings/ai', $session, ['_token'=>$token, 'action'=>'import_preview', 'import_json'=>$bundle]);
        self::assertSame(200, $response->getStatusCode());
        $hash = self::xpath($response)->evaluate('string(//input[@name="preview_hash"]/@value)');
        $preview = $session->get(self::IMPORT_PREVIEW);
        self::assertSame(hash('sha256', $bundle), $hash);
        self::assertIsInt($preview['created_at']);

        switch ($case) {
            case 'post_cancel':
                $cancel = $this->request('/settings/ai', $session, ['_token'=>$token, 'action'=>'import_cancel']);
                self::assertSame(303, $cancel->getStatusCode());
                self::assertSame('/settings/ai', $cancel->headers->get('Location'));
                self::assertFalse($session->has(self::IMPORT_PREVIEW));
                break;
            case 'get_cancel':
                self::assertSame(200, $this->request('/settings/ai', $session)->getStatusCode());
                self::assertFalse($session->has(self::IMPORT_PREVIEW));
                break;
            default:
                $preview['created_at'] = match ($case) {'expired' => time() - 1800, 'future' => time() + 3600, 'legacy' => null};
                $session->set(self::IMPORT_PREVIEW, $case === 'legacy' ? array_diff_key($preview, ['created_at'=>true]) : $preview);
        }

        $confirm = $this->request('/settings/ai', $session, ['_token'=>$token, 'action'=>'import_confirm', 'preview_hash'=>$hash]);
        self::assertSame(409, $confirm->getStatusCode());
        self::assertStringContainsString('Prüfe die Vorschau erneut', $confirm->getContent());
        self::assertFalse($session->has(self::IMPORT_PREVIEW));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM email_writing_import'));
    }

    public function testRecipientQuoteKeepsCompleteEntitiesAtBothEdgesAndNormalizesWhitespace(): void
    {
        $address = 'info@platform.example';
        $prefix = str_repeat('ä', 95);
        $suffix = str_repeat('ö', 95);
        $text = str_repeat('z', 120).' &#x2022; '.$prefix."\n\t ".$address.' '.$suffix.' &copy; '.str_repeat('z', 120);

        self::assertSame($prefix.' '.$address.' '.$suffix, RecipientEvidence::excerpt($text, $address, stored: false));
        self::assertSame('E: '.$address, PublishedContactPage::literalAddressExcerpt(" \n E: \t".$address."\r\n", $address));
    }

    public function testPublishedMailtoQuoteCutsBeforeAnEntityAndRetainsItsProof(): void
    {
        $address = 'info@platform.example';
        $prefix = str_repeat('ä', 207);
        $html = '<p>'.$prefix." \n\t &amp;copy; Company <a href=\"mailto:{$address}\">{$address}</a></p>";
        $page = self::publishedPage($html)->read('https://platform.example/contact');

        self::assertSame($prefix.' (mailto:'.$address.')', $page['evidence'][$address]['quote']);
    }

    public function testPublishedPlainAddressQuoteKeepsTheEntityAtTheRightEdgeWithAMultibyteLeftEdge(): void
    {
        $address = 'info@platform.example';
        $prefix = '€'.str_repeat('l', 97).' ';
        $suffix = ' '.str_repeat('r', 93).'&copy;';
        $html = '<p>Before '.$prefix.$address.htmlspecialchars($suffix).' after</p>';
        $page = self::publishedPage($html)->read('https://platform.example/contact');

        self::assertSame(['quote'=>$prefix.$address.$suffix, 'method'=>'text'], $page['evidence'][$address]);
    }

    public function testPublishedObfuscatedAddressQuoteCutsOutsideEntitiesAtBothEdges(): void
    {
        $spelling = 'info (at) platform (dot) example';
        $prefix = str_repeat('l', 95).' ';
        $suffix = ' '.str_repeat('r', 96);
        $html = '<p>Before &amp;copy; '.$prefix.$spelling.$suffix.'&amp;copy; after</p>';
        $page = self::publishedPage($html)->read('https://platform.example/contact');

        self::assertSame(['quote'=>$prefix.$spelling.$suffix, 'method'=>'obfuscated'], $page['evidence']['info@platform.example']);
    }

    private static function publishedPage(string $html): PublishedContactPage
    {
        return new PublishedContactPage(new MockHttpClient(new MockResponse($html, ['response_headers'=>['content-type: text/html; charset=utf-8']])));
    }

    private function migrate(string ...$versions): void
    {
        $db = $this->entityManager->getConnection();
        foreach ($versions as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        }
    }

    private function request(string $path, Session $session, array $input = []): Response
    {
        $request = Request::create($path, $input === [] ? 'GET' : 'POST', $input, ['lbb_locale'=>'de']);
        $request->setSession($session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }

    private static function xpath(Response $response): \DOMXPath
    {
        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        return new \DOMXPath($document);
    }
}
