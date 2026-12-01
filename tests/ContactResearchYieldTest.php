<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{AnthropicWebContactProvider, PublishedContactPage, SecurityTxtProvider};
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** More cases with a sourced email contact: page names, spelled-out addresses, linked pages and search tool sources. */
final class ContactResearchYieldTest extends TestCase
{
    private static function html(string $body, string $type = 'text/html; charset=utf-8'): MockResponse
    {
        return new MockResponse($body, ['response_headers'=>['Content-Type: '.$type]]);
    }

    public function testPageKindsAreRecognisedInsideLongerAndLocalisedPageNames(): void
    {
        foreach ([
            '/contact-met-ons-p1234-nl.html'=>'contact_page', '/impressum_001.php'=>'imprint', '/se/kontakter'=>'contact_page',
            '/cms/a-propos-contact'=>'contact_page', '/Contatto.php'=>'contact_page', '/datenschutzhinweise'=>'operator_page',
            '/vestiging/contact_en_informatie'=>'contact_page', '/over-ons/algemeen/contact.asp'=>'contact_page', '/impressumundagb'=>'imprint',
            '/fr/mentions-legales.html'=>'imprint', '/kontakta-oss'=>'contact_page',
        ] as $path => $type) self::assertSame($type, PublishedContactPage::sourceType('https://example.org'.$path), $path);
        foreach (['/produkte/leiter-38m', '/security-cameras', '/hitta-hit', '/'.'blog/2026/11'] as $path) {
            self::assertNull(PublishedContactPage::sourceType('https://example.org'.$path), $path);
        }
        self::assertSame('imprint', PublishedContactPage::linkType('https://example.org/index.php?id=7', ' Impressum '));
        self::assertSame('contact_page', PublishedContactPage::linkType('https://example.org/seite-12', 'Kontakta oss'));
        self::assertNull(PublishedContactPage::linkType('https://example.org/seite-12', 'Unsere Kontaktlinsen im Angebot'));
    }

    public function testAnySitePageCanBeASourceButNoOtherHostOrTraversal(): void
    {
        self::assertSame('https://www.example.org/index.php?id=7', PublishedContactPage::sitePage('https://www.example.org/index.php?id=7#top', 'example.org'));
        self::assertSame('https://example.org/se/kontakter', PublishedContactPage::sitePage('https://example.org/se/kontakter?utm_source=chatgpt.com', 'www.example.org'));
        self::assertSame('https://example.org/', PublishedContactPage::sitePage('https://example.org', 'example.org'));
        foreach (['http://example.org/kontakt', 'https://example.org.invalid/kontakt', 'https://other.example.org/kontakt',
            'https://example.org/%2e%2e/kontakt', 'https://example.org/a/../kontakt', 'https://example.org:8443/kontakt',
            'https://example.org/kontakt?<script>'] as $url) self::assertNull(PublishedContactPage::sitePage($url, 'example.org'), $url);
        // The strict check for cited contact pages stays as it was.
        self::assertNull(PublishedContactPage::url('https://example.org/index.php?id=7', 'example.org'));
    }

    public function testSpelledOutProtectedAndScriptWrittenAddressesAreReadWithTheirQuote(): void
    {
        $body = <<<'HTML'
            <html><body>
            <p>Schreiben Sie uns: info (at) example (dot) com</p>
            <p>Buchhaltung: buchhaltung[at]example.com</p>
            <p>Presse: <a href="/cdn-cgi/l/email-protection#e5959780969680a5809d8488958980cb868a88">[email&#160;protected]</a></p>
            <p>Support <span class="__cf_email__" data-cfemail="5a292f2a2a35282e1a3f223b372a363f74393537">[email&#160;protected]</span></p>
            <div>Mail ons <script>email_scrambled="shop"+"@"+"example-food.invalid";document.write(email_scrambled);</script></div>
            <a href="&#109;&#97;&#105;&#108;&#116;&#111;&#58;office&#64;example.com">Office</a>
            <a href="mailto:verkauf%40example.com?subject=Anfrage">Verkauf</a>
            <form><input placeholder="ihre@email.example"><textarea></textarea></form>
            <img src="logo@2x.png" alt="">Logo logo@2x.png, Muster: max.mustermann@example.com
            <p>Wir sind at home dot und lesen gerne.</p>
            <script>var decoy = "decoy@example.com";</script>
            </body></html>
            HTML;
        $page = (new PublishedContactPage(new MockHttpClient(self::html($body))))->read('https://example.com/kontakt');
        self::assertEqualsCanonicalizing(['info@example.com','buchhaltung@example.com','presse@example.com','support@example.com',
            'shop@example-food.invalid','office@example.com','verkauf@example.com'], array_keys($page['emails']));
        self::assertSame('obfuscated', $page['evidence']['info@example.com']['method']);
        self::assertStringContainsString('info (at) example (dot) com', $page['evidence']['info@example.com']['quote']);
        self::assertSame('cfemail', $page['evidence']['presse@example.com']['method']);
        self::assertStringContainsString('Presse', $page['evidence']['presse@example.com']['quote']);
        self::assertSame('script', $page['evidence']['shop@example-food.invalid']['method']);
        self::assertStringContainsString('"shop"+"@"+"example-food.invalid"', $page['evidence']['shop@example-food.invalid']['quote']);
        self::assertTrue($page['form']);
    }

    public function testALatinOnePageIsConvertedInsteadOfDropped(): void
    {
        $body = "<html><head><meta charset=\"iso-8859-1\"></head><body>Galerie M\xfcster, E-Mail: info@example.de</body></html>";
        $page = (new PublishedContactPage(new MockHttpClient(self::html($body, 'text/html'))))->read('https://example.de/impressum.php');
        self::assertSame(['info@example.de'], array_keys($page['emails']));
        self::assertStringContainsString('Galerie Müster', $page['text']);
        self::assertStringContainsString('E-Mail: info@example.de', $page['evidence']['info@example.de']['quote']);
    }

    public function testTheHomePageLinksLeadToTheImprintAndReadsStopAtTheFirstAddress(): void
    {
        $urls = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;
            return match ($url) {
                'https://www.example.de/' => self::html('<nav><a href="index.php?id=7">Impressum</a> <a href="/kontakt-und-anfahrt">Anfahrt</a>
                    <a href="https://elsewhere.invalid/impressum">Partner</a> <a href="http://www.example.de/datenschutz.html">Datenschutz</a>
                    <a href="/produkte">Produkte</a></nav> Footer: hallo@example.de'),
                'https://www.example.de/index.php?id=7' => self::html('<h1>Impressum</h1> Angaben gemäß § 5 TMG: Fixture GmbH, kontakt (at) example-holding (dot) de.
                    Webdesign: Agentur Fixture, studio@agency.invalid'),
                default => new MockResponse('', ['http_code'=>404]),
            };
        });
        $result = (new SecurityTxtProvider($client, new PublishedContactPage($client)))->discover('www.example.de');
        self::assertSame('found', $result->status);
        self::assertSame('https://www.example.de/index.php?id=7', $result->source);
        self::assertSame('imprint', $result->metadata['local_page']);
        self::assertSame('Fixture GmbH', $result->metadata['operator']);
        // The agency credited in the imprint is not offered; the operator's spelled-out mailbox is, with its quote.
        self::assertSame(['kontakt@example-holding.de'], array_column($result->contacts, 'value'));
        self::assertStringContainsString('kontakt (at) example-holding (dot) de', $result->contacts[0]['quote']);
        self::assertSame(['https://www.example.de/.well-known/security.txt','https://www.example.de/security.txt','https://www.example.de/',
            'https://www.example.de/index.php?id=7'], $urls);
    }

    public function testPrivacyPagesOfferOnlyTheSiteDomainAndTheHomePageComesLast(): void
    {
        $client = new MockHttpClient(static function (string $method, string $url): MockResponse {
            return match ($url) {
                'https://example.nl/' => self::html('<a href="/privacyverklaring">Privacy</a> <a href="/contact">Contact</a> Mail: winkel@example.nl'),
                'https://example.nl/contact' => self::html('<form><textarea name="m"></textarea></form>'),
                'https://example.nl/privacyverklaring' => self::html('Functionaris gegevensbescherming: dpo@privacy-office.invalid. Toezicht: info@authority.invalid'),
                default => new MockResponse('', ['http_code'=>404]),
            };
        });
        $result = (new SecurityTxtProvider($client, new PublishedContactPage($client)))->discover('example.nl');
        self::assertSame('https://example.nl/', $result->source);
        self::assertSame('operator_page', $result->metadata['local_page']);
        self::assertSame(['winkel@example.nl'], array_column($result->contacts, 'value'));

        $formOnly = new MockHttpClient(static fn (string $method, string $url): MockResponse => match ($url) {
            'https://example.se/' => self::html('<a href="/kontakta-oss">Kontakta oss</a>'),
            'https://example.se/kontakta-oss' => self::html('<form><textarea name="m"></textarea></form>'),
            default => new MockResponse('', ['http_code'=>404]),
        });
        $result = (new SecurityTxtProvider($formOnly, new PublishedContactPage($formOnly)))->discover('example.se');
        self::assertSame([['channel'=>'web','value'=>'https://example.se/kontakta-oss']], $result->contacts);
        self::assertSame('contact_page', $result->metadata['local_page']);
    }

    public function testSearchToolPagesOfTheSiteCountAsConsultedAndToolErrorsAreNamed(): void
    {
        $model = AnthropicWebContactProvider::MODEL;
        $answer = static fn (array $content): MockHttpClient => new MockHttpClient(new MockResponse(json_encode([
            'model'=>$model,'role'=>'assistant','stop_reason'=>'end_turn',
            'usage'=>['input_tokens'=>100,'output_tokens'=>20,'server_tool_use'=>['web_search_requests'=>1]], 'content'=>$content,
        ], JSON_THROW_ON_ERROR)));
        $found = (new AnthropicWebContactProvider($answer([
            ['type'=>'web_search_tool_result','content'=>[
                ['type'=>'web_search_result','url'=>'https://www.example.se/se/kontakter','title'=>'Kontakter'],
                ['type'=>'web_search_result','url'=>'https://www.example.se/index.php?page=adres','title'=>'Adres'],
                ['type'=>'web_search_result','url'=>'https://unrelated.invalid/kontakt','title'=>'Other'],
            ]],
            ['type'=>'text','text'=>'{"pages":[{"source":"https://www.example.se/index.php?page=adres","email":"","form":false}]}'],
        ])))->search('www.example.se', $model, 'fixture-key', 'Use only official sources.');
        self::assertSame('completed', $found['state']);
        self::assertSame(['https://www.example.se/se/kontakter','https://www.example.se/index.php?page=adres'], array_keys($found['consulted']));

        $failed = (new AnthropicWebContactProvider($answer([
            ['type'=>'web_fetch_tool_result','content'=>['type'=>'web_fetch_tool_result_error','error_code'=>'url_not_allowed']],
            ['type'=>'text','text'=>'{"pages":[]}'],
        ])))->search('example.se', $model, 'fixture-key', 'Use only official sources.');
        self::assertSame('unknown', $failed['state']);
        self::assertStringContainsString('web_fetch:url_not_allowed', $failed['diagnostic']);
    }
}
