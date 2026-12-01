<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\{Domain, Finding};
use App\Service\{EmailWritingProfileImport, EmailWritingProfileService};
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\{Request, Response, Session\Session, Session\Storage\MockArraySessionStorage};

final class UxUiFixesTest extends DatabaseTestCase
{
    protected function usesGermanCopy(): bool
    {
        return false;
    }

    public function testReusedImportPreviewKeepsTheBundleAndStyleOutOfTheResponse(): void
    {
        $db = $this->entityManager->getConnection();
        foreach (['20261124010000', '20261124090000', '20261124110000', '20261125120808'] as $version) {
            require_once __DIR__.'/../migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        }

        $imports = self::getContainer()->get(EmailWritingProfileImport::class);
        $profiles = self::getContainer()->get(EmailWritingProfileService::class);
        $marker = 'SYNTHETIC_PRIVATE_WRITING_STYLE';
        $bundle = json_encode(['name'=>'Stored profile', 'instructions'=>$marker, 'examples'=>[]], JSON_THROW_ON_ERROR);
        $stored = $imports->import($bundle)[0];
        $profiles->setDefault($stored['id'], $stored['revision'], $profiles->defaultSelection()['revision']);
        $session = new Session(new MockArraySessionStorage());
        $page = $this->xpath($this->request('/settings/ai', $session));
        $token = $page->evaluate('string(//form[input[@value="import_preview"]]/input[@name="_token"]/@value)');

        $preview = $this->request('/settings/ai', $session, ['_token'=>$token, 'action'=>'import_preview', 'import_json'=>$bundle]);
        self::assertSame(200, $preview->getStatusCode());
        self::assertStringNotContainsString($marker, $preview->getContent());
        self::assertStringNotContainsString(base64_encode($bundle), $preview->getContent());
        $html = $this->xpath($preview);
        self::assertSame(0, $html->query('//input[@name="import_bundle" or @name="preview_hash"]')->length);
        self::assertSame('/settings/ai?profile='.$stored['id'],
            $html->evaluate('string(//section[@aria-labelledby="ai-import-title"]//a[contains(., "Schreibprofil öffnen")]/@href)'));

        $newBundle = '{"name":"New profile","instructions":"A new style","examples":[]}';
        $preview = $this->request('/settings/ai', $session, ['_token'=>$token, 'action'=>'import_preview', 'import_json'=>$newBundle]);
        $html = $this->xpath($preview);
        $confirm = ['_token'=>$token, 'action'=>'import_confirm'];
        $hash = $html->evaluate('string(//input[@name="preview_hash"]/@value)');
        self::assertSame(hash('sha256', $newBundle), $hash);
        self::assertSame(0, $html->query('//input[@name="import_bundle"]')->length);
        self::assertSame(409, $this->request('/settings/ai', $session, $confirm)->getStatusCode());
        self::assertSame(409, $this->request('/settings/ai', $session, $confirm + ['preview_hash'=>hash('sha256', $bundle)])->getStatusCode());

        $saved = $this->request('/settings/ai', $session, $confirm + ['preview_hash'=>$hash]);
        self::assertSame(303, $saved->getStatusCode());
        parse_str(parse_url($saved->headers->get('Location'), PHP_URL_QUERY), $query);
        self::assertSame('New profile', $profiles->get($query['profile'])['name']);
        self::assertSame(409, $this->request('/settings/ai', $session, $confirm + ['preview_hash'=>$hash])->getStatusCode());
    }

    #[TestWith(['/settings', 'de', 'Zum Hauptinhalt'])]
    #[TestWith(['/findings?density=compact', 'en', 'Skip to main content'])]
    public function testStudioProvidesTheSkipTargetAndOneStatusLink(string $path, string $locale, string $skipLabel): void
    {
        if (str_starts_with($path, '/findings')) {
            $this->finding();
        }
        $page = $this->xpath($this->request($path, new Session(new MockArraySessionStorage()), locale: $locale));
        self::assertSame(1, $page->query('/html/body/*[1][self::a and @href="#main" and @class="lbb-skip-link"]')->length);
        self::assertSame($skipLabel, $page->evaluate('normalize-space(/html/body/*[1])'));
        self::assertSame(1, $page->query('//main[@id="main" and @tabindex="-1"]')->length);
        $services = '//header[@data-studio-header]//a[@href="/status" and @data-utility-open="status"]';
        self::assertSame(1, $page->query($services)->length);
        self::assertSame($locale === 'de' ? 'Warnung' : 'Warning', $page->evaluate('normalize-space('.$services.'//*[@data-utility-warning-dot])'));

        foreach ($page->query('//link[starts-with(@href, "/css/")]/@href | //script[starts-with(@src, "/js/")]/@src') as $asset) {
            [$assetPath, $version] = explode('?v=', $asset->nodeValue, 2);
            self::assertSame(substr(hash_file('sha256', __DIR__.'/../public'.$assetPath), 0, 16), $version);
        }
        if (str_starts_with($path, '/findings')) {
            $links = $page->query('//nav[contains(@class, "studio-list-density")]/a/@href');
            self::assertSame(2, $links->length);
            foreach ($links as $link) {
                self::assertSame(1, substr_count($link->nodeValue, 'density='));
            }
        }
    }

    #[TestWith(['prepare-email'])]
    #[TestWith(['report-rounds'])]
    public function testCasePagesOnlyAcceptReturnLinksToTheWorkflow(string $page): void
    {
        $finding = $this->finding();
        $session = new Session(new MockArraySessionStorage());
        $path = '/findings/'.$finding->getId().'/'.$page.'?return=';
        $workflow = '/ai/workflow?stage=draft&page=2';
        $valid = $this->xpath($this->request($path.rawurlencode($workflow), $session));
        self::assertSame($workflow, $valid->evaluate('string(//main//a[contains(., "Zum Ablauf")]/@href)'));
        self::assertSame('/ai/workflow', $valid->evaluate('string(//*[@data-workspace-tabs]//a[@aria-current="page"]/@href)'));

        foreach (['https://example.test/ai/workflow', '//example.test/ai/workflow', '/ai/workflow/other', '/ai/workflow%2Fother', '/ai/models'] as $bad) {
            $invalid = $this->xpath($this->request($path.rawurlencode($bad), $session));
            self::assertSame(0, $invalid->query('//main//a[contains(., "Zum Ablauf")]')->length, $bad);
            self::assertSame('/ai?filter=open#ai-rounds-heading', $invalid->evaluate('string(//*[@data-workspace-tabs]//a[@aria-current="page"]/@href)'));
        }
    }

    private function finding(): Finding
    {
        $domain = (new Domain())->setHostname('example.test')->setScheme('https');
        $finding = (new Finding())->setDomain($domain)->setTitle('Fixture')->setType('unclassified')
            ->setUrl('https://example.test/')->setMethod('GET')->setStatus('new');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();
        return $finding;
    }

    private function request(string $path, Session $session, array $input = [], string $locale = 'de'): Response
    {
        $request = Request::create($path, $input ? 'POST' : 'GET', $input, ['lbb_locale'=>$locale]);
        $request->setSession($session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }

    private function xpath(Response $response): \DOMXPath
    {
        self::assertSame(200, $response->getStatusCode());
        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        return new \DOMXPath($document);
    }
}
