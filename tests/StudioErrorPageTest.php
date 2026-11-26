<?php

namespace App\Tests;

use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class StudioErrorPageTest extends DatabaseTestCase
{
    protected function usesGermanCopy(): bool
    {
        return false;
    }

    public function testBrowserFailuresKeepStatusAndOfferTranslatedRecoveryInTheStudioShell(): void
    {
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
                self::assertSame('width=device-width, initial-scale=1', $xpath->evaluate('string(//meta[@name="viewport"]/@content)'));
                self::assertSame(1, $xpath->query('//nav[@class="studio-workspace-nav"]//a[@href="/findings"]')->length);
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

    private function request(string $path, string $locale): Response
    {
        $request = Request::create($path, 'GET', [], [UiTranslator::COOKIE_NAME => $locale]);
        $request->setSession(new Session(new MockArraySessionStorage()));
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
