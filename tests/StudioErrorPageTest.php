<?php

namespace App\Tests;

use App\Entity\{Domain, Finding};
use App\Service\ContactDiscoveryService;
use App\Service\SettingsService;
use App\Service\UiTranslator;
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

final class StudioErrorPageTest extends DatabaseTestCase
{
    protected function usesGermanCopy(): bool
    {
        return false;
    }

    public function testBrowserFailuresKeepStatusAndOfferTranslatedRecoveryInTheStudioShell(): void
    {
        self::getContainer()->get(SettingsService::class)->save(['ui.theme' => 'light']);
        foreach ([
            ['/findings?page=0', 400, '/findings', 'Ungültige Seite oder Seitengröße.', 'Invalid page or page size.', 'Filter zurücksetzen', 'Reset filters'],
            ['/statistics?period=decade', 400, '/statistics', 'Unbekannter Statistikzeitraum.', 'Unknown statistics period.', 'Statistikfilter zurücksetzen', 'Reset statistics filters'],
            ['/errors?kind=other', 400, '/errors', 'Ungültiger Fehlerfilter oder ungültige Seite.', 'Invalid error filter or page.', 'Filter zurücksetzen', 'Reset filters'],
            ['/export/download?profile=other', 400, '/export', 'Unbekannte Exportvorlage.', 'Unknown export preset.', 'Filter zurücksetzen', 'Reset filters'],
            ['/findings/not-a-case', 404, '/findings', 'Fall nicht gefunden.', 'Case not found.', 'Zum Bestand', 'Back to inventory'],
            ['/review/not-a-case/interactive', 404, '/review', 'Fall nicht gefunden.', 'Case not found.', 'Zur Review', 'Back to review'],
            ['/unknown-page', 404, '/findings', 'Für diese Adresse gibt es keine Seite.', 'There is no page at this address.', 'Zum Bestand', 'Back to inventory'],
            ['/review?trail=expired', 409, '/review', 'Dieser Review-Durchlauf ist abgelaufen. Bitte Review neu öffnen.', 'This review round has expired. Please reopen Review.', 'Zur Review', 'Back to review'],
        ] as [$path, $status, $back, $de, $en, $backDe, $backEn]) {
            foreach (['de' => [$de, $backDe], 'en' => [$en, $backEn]] as $locale => [$reason, $label]) {
                $response = $this->request($path, $locale);
                self::assertSame($status, $response->getStatusCode(), $path);
                self::assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
                self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
                $xpath = $this->xpath($response);
                self::assertSame($locale, $xpath->evaluate('string(/html/@lang)'));
                self::assertSame('light', $xpath->evaluate('string(/html/@data-theme)'));
                self::assertSame('width=device-width, initial-scale=1', $xpath->evaluate('string(//meta[@name="viewport"]/@content)'));
                self::assertSame(1, $xpath->query('//nav[@class="studio-workspace-nav"]/a[@href="/findings"]')->length);
                self::assertSame(2, $xpath->query('//nav[@data-language-switcher]/a')->length);
                self::assertSame($reason, $xpath->evaluate('string(//main/p)'));
                self::assertSame($label, $xpath->evaluate('string(//main/a[@href="'.$back.'"])'));
                self::assertSame('lbb-btn lbb-btn--primary', $xpath->evaluate('string(//main/a/@class)'));
                self::assertSame('HTTP '.$status, $xpath->evaluate('string(//main/header[@class="lbb-pagehead"]//p)'));
                self::assertSame(1, $xpath->query('//head/link[starts-with(@href, "/css/components.css?v=")]')->length);
            }
        }
    }

    public function testErrorOverviewLinksToStatusAndLegacyAboutRedirectsToCanonicalPage(): void
    {
        $xpath = $this->xpath($this->request('/errors', 'en'));
        self::assertSame('Status & health', $xpath->evaluate('string(//main//a[@href="/status"])'));
        self::assertSame(0, $xpath->query('//a[@href="/settings#health"]')->length);

        $about = $this->request('/about', 'en');
        self::assertSame(200, $about->getStatusCode());
        self::assertSame('About LibreBugBounty', $this->xpath($about)->evaluate('normalize-space(//main//h1)'));
        foreach (['', '?fragment=1'] as $query) {
            $alias = $this->request('/legacy/about'.$query, 'en');
            self::assertSame(308, $alias->getStatusCode());
            self::assertSame('/about'.$query, $alias->headers->get('Location'));
        }
    }

    public function testStaleHunterTabInvalidTokenAndDeletedCaseUseTheStudioErrorPage(): void
    {
        $this->lookupRecovery('hunter', 'hunter', 'unknown');
    }

    public function testExpiredWebLookupCanBeResolvedLocallyFromTheWizard(): void
    {
        $this->lookupRecovery('ai_web', 'web', 'pending');
    }

    private function lookupRecovery(string $provider, string $prefix, string $state): void
    {
        $db = $this->entityManager->getConnection();
        foreach (['20261022000000', '20261124000000', '20261124020000', '20261124030000', '20261124040000',
            '20261124060000', '20261124070000', '20261124100000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        }
        $domain = (new Domain())->setHostname('recovery.example');
        $finding = (new Finding())->setDomain($domain)->setType('fixture')->setTitle('Recovery fixture')->setUrl('https://recovery.example/');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);
        $this->entityManager->flush();
        $lookup = Uuid::v7()->toRfc4122();
        $ledger = ContactDiscoveryService::ledger($provider);
        $db->insert($ledger, ['id' => $lookup, 'domain' => 'recovery.example', 'state' => $state,
            'result' => '{}', 'reserved_credits' => 1, 'fetched_at' => '2020-01-01']);
        $base = '/findings/'.$finding->getId();
        $wizard = $base.'/contact-research?source='.$provider;
        $endpoint = $base.'/'.$prefix.'-recovery';
        $session = new Session(new MockArraySessionStorage());
        $token = function () use ($wizard, $endpoint, $session): string {
            $page = $this->request($wizard, 'en', session: $session);
            self::assertSame(200, $page->getStatusCode());
            return $this->xpath($page)->evaluate('string(//form[@action="'.$endpoint.'"]/input[@name="_token"]/@value)');
        };
        $firstToken = $token();
        $secondToken = $token();
        self::assertNotSame('', $firstToken);
        self::assertNotSame('', $secondToken);
        $fields = ['_token' => $firstToken, 'lookup_id' => $lookup, 'hostname' => 'recovery.example', 'return_to_wizard' => '1'];

        $invalid = $this->request($endpoint, 'en', ['_token' => 'wrong'] + $fields, $session);
        self::assertSame(403, $invalid->getStatusCode());
        self::assertSame('Back to contact research', $this->xpath($invalid)->evaluate('string(//main/a[@href="'.$wizard.'#lookup-results"])'));
        self::assertSame($state, $db->fetchOne('SELECT state FROM '.$ledger));

        $resolved = $this->request($endpoint, 'en', $fields, $session);
        self::assertSame(303, $resolved->getStatusCode());
        self::assertSame($wizard.'&'.$prefix.'_resolved=1#'.$prefix.'-recovery', $resolved->headers->get('Location'));
        self::assertSame('failed', $db->fetchOne('SELECT state FROM '.$ledger));
        self::assertSame(1, (int) $db->fetchOne('SELECT reserved_credits FROM '.$ledger));
        self::assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM contact_research_job'));

        $stale = $this->request($endpoint, 'en', ['_token' => $secondToken] + $fields, $session);
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $stale->headers->get('Content-Type'));
        self::assertSame('Back to contact research', $this->xpath($stale)->evaluate('string(//main/a[@href="'.$wizard.'#lookup-results"])'));
        self::assertSame(200, $this->request($wizard, 'en', session: $session)->getStatusCode());

        $db->delete('finding', ['id' => $finding->getId()]);
        $this->entityManager->clear();
        $missing = $this->request($endpoint, 'en', $fields, $session);
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame('Back to inventory', $this->xpath($missing)->evaluate('string(//main/a[@href="/findings"])'));
    }

    private function request(string $path, string $locale, ?array $fields = null, ?Session $session = null): Response
    {
        $request = Request::create($path, $fields === null ? 'GET' : 'POST', $fields ?? [], [UiTranslator::COOKIE_NAME => $locale]);
        $request->setSession($session ?? new Session(new MockArraySessionStorage()));
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);

        return $response;
    }

    private function xpath(Response $response): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());

        return new \DOMXPath($document);
    }
}
