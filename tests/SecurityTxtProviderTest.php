<?php
namespace App\Tests;

use App\Service\{PublishedContactPage, SecurityTxtProvider};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SecurityTxtProviderTest extends TestCase
{
    private const SOURCE = 'https://example.org/.well-known/security.txt';
    private const VALID = "Contact: mailto:security@example.org\nContact: https://example.org/report\nExpires: 2099-10-10T12:00:00Z\nPolicy: https://example.org/disclosure\nPreferred-Languages: de, en-US\n";

    public function testParsedContactsAreSourcedWithoutFollowingAnyContactUrl(): void
    {
        $client = new MockHttpClient(static function ($method, $url, $options): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame(self::SOURCE, $url);
            self::assertSame(0, $options['max_redirects']);
            self::assertSame(6.0, $options['max_duration']);
            return new MockResponse(self::VALID, ['http_code' => 200, 'response_headers' => ['Content-Type: text/plain; charset=utf-8']]);
        });
        $result = (new SecurityTxtProvider($client))->discover('example.org');
        self::assertSame('found', $result->status);
        self::assertSame(self::SOURCE, $result->source);
        self::assertSame(['email', 'web'], array_column($result->contacts, 'channel'));
        self::assertSame(['de', 'en-US'], $result->languages);
        self::assertSame(['https://example.org/disclosure'], $result->policies);
        self::assertSame(1, $client->getRequestsCount());
    }

    public function testAnInvalidSecurityTxtIsNotReplacedByAPageRead(): void
    {
        $client = new MockHttpClient(static fn ($method, $url): MockResponse => match ($url) {
            'https://example.org/.well-known/security.txt' => new MockResponse("Contact: mailto:a@example.org\n", ['response_headers'=>['Content-Type: text/plain']]),
            'https://example.org/impressum' => new MockResponse('<a href="mailto:info@example.org">x</a>', ['response_headers'=>['Content-Type: text/html']]),
            default => new MockResponse('', ['http_code'=>404]),
        });
        $result = (new SecurityTxtProvider($client, new PublishedContactPage($client)))->discover('example.org');
        self::assertSame('invalid', $result->status, 'The missing Expires makes the file invalid; the imprint must not stand in for it.');
        $signed = (new SecurityTxtProvider(new MockHttpClient()))->parse("-----BEGIN PGP SIGNED MESSAGE-----\nHash: SHA256\n\n".self::VALID
            ."-----BEGIN PGP SIGNATURE-----\n\nabc\n-----END PGP SIGNATURE-----\n", self::SOURCE, new \DateTimeImmutable('2026-11-27'));
        self::assertContains('Signierte security.txt; Signatur nicht geprüft.', $signed->warnings);
    }

    public function testRedirectsAreFollowedOnlyWithinTheSameSite(): void
    {
        $urls = [];
        $client = new MockHttpClient(static function ($method, $url) use (&$urls): MockResponse {
            $urls[] = $url;
            return match ($url) {
                'https://example.org/.well-known/security.txt' => new MockResponse('', ['http_code'=>301, 'response_headers'=>['Location: https://www.example.org/.well-known/security.txt']]),
                'https://www.example.org/.well-known/security.txt' => new MockResponse(self::VALID, ['response_headers'=>['Content-Type: text/plain']]),
                default => new MockResponse('', ['http_code'=>404]),
            };
        });
        $result = (new SecurityTxtProvider($client))->discover('example.org');
        self::assertSame('found', $result->status);
        self::assertSame('https://www.example.org/.well-known/security.txt', $result->source);
        self::assertSame(['https://example.org/.well-known/security.txt', 'https://www.example.org/.well-known/security.txt'], $urls);

        self::assertNull(SecurityTxtProvider::sameSiteRedirect(self::SOURCE, 'https://outside.invalid/.well-known/security.txt', 'example.org'));
        self::assertNull(SecurityTxtProvider::sameSiteRedirect(self::SOURCE, 'http://www.example.org/.well-known/security.txt', 'example.org'));
        self::assertNull(SecurityTxtProvider::sameSiteRedirect(self::SOURCE, 'https://www.example.org/', 'example.org'), 'A redirect to the home page is no security.txt.');
        self::assertSame('https://example.org/security.txt', SecurityTxtProvider::sameSiteRedirect(self::SOURCE, '/security.txt', 'example.org'));

        $client = new MockHttpClient(static fn ($method, $url): MockResponse => str_ends_with($url, 'security.txt')
            ? new MockResponse('', ['http_code'=>302, 'response_headers'=>['Location: /404/']]) : new MockResponse('', ['http_code'=>404]));
        $missing = (new SecurityTxtProvider($client))->discover('example.org');
        self::assertSame('not_found', $missing->status, 'A redirect to the site\'s error page means there is no file.');
        self::assertStringContainsString('Weiterleitung', $missing->warnings[0]);
    }

    public function testLocalImprintFollowsOnlyTheFixedHostPathsAfterSecurityTxtMisses(): void
    {
        $urls = [];
        $client = new MockHttpClient(static function ($method, $url, $options) use (&$urls): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame(0, $options['max_redirects']);
            $urls[] = $url;
            return match ($url) {
                'https://example.org/impressum' => new MockResponse('', ['http_code'=>302,'response_headers'=>['Location: https://outside.invalid/impressum']]),
                'https://example.org/kontakt' => new MockResponse('<a href="mailto:security@example.org">Security</a>', ['response_headers'=>['Content-Type: text/html']]),
                default => new MockResponse('', ['http_code'=>404]),
            };
        });
        $result = (new SecurityTxtProvider($client, new PublishedContactPage($client)))->discover('example.org');
        // The home page links no imprint or contact page, so the fixed paths follow; the first page with an address ends the reads.
        self::assertSame([self::SOURCE,'https://example.org/security.txt','https://example.org/','https://example.org/impressum','https://example.org/imprint',
            'https://example.org/legal-notice','https://example.org/kontakt'], $urls);
        self::assertSame('found', $result->status);
        self::assertSame('https://example.org/kontakt', $result->source);
        self::assertSame(['channel'=>'email','value'=>'security@example.org'], array_intersect_key($result->contacts[0], ['channel'=>1,'value'=>1]));
        self::assertStringContainsString('mailto:security@example.org', $result->contacts[0]['quote']);
    }

    public function testRegularContactDiscoveryKeepsItsFaqAndTermsSourceRules(): void
    {
        $urls = [];
        $client = new MockHttpClient(static function ($method, $url) use (&$urls): MockResponse {
            $urls[] = $url;
            $body = match ($url) {
                'https://example.org/' => '<a href="/vanliga-fragor">Vanliga frågor</a><a href="/terms">Terms</a>',
                'https://example.org/vanliga-fragor' => '<p>Kontakta faq@example.org.</p>',
                'https://example.org/terms' => '<p>Write to office@example.org.</p>',
                default => null,
            };
            return $body === null ? new MockResponse('', ['http_code'=>404])
                : new MockResponse($body, ['response_headers'=>['Content-Type: text/html']]);
        });
        $result = (new SecurityTxtProvider($client, new PublishedContactPage($client)))->discover('example.org');

        self::assertNotContains('https://example.org/vanliga-fragor', $urls);
        self::assertSame('https://example.org/terms', $result->source);
        self::assertSame('operator_page', $result->metadata['local_page']);
        self::assertSame(['office@example.org'], array_column($result->contacts, 'value'));
    }

    #[DataProvider('documents')]
    public function testDocumentValidation(string $body, string $status): void
    {
        $provider = new SecurityTxtProvider(new MockHttpClient());
        self::assertSame($status, $provider->parse($body, self::SOURCE, new \DateTimeImmutable('2026-10-10T00:00:00Z'))->status);
    }
    public static function documents(): iterable
    {
        yield [self::VALID, 'found'];
        yield [self::VALID.'Canonical: '.self::SOURCE, 'found'];
        yield [self::VALID.'Canonical: https://elsewhere.invalid/security.txt', 'invalid'];
        yield ["Contact: mailto:security@example.org\nExpires: 2020-01-01T00:00:00Z", 'expired'];
        yield ["Contact: mailto:security@example.org\nExpires: 2099-02-30T00:00:00Z", 'invalid'];
        yield [self::VALID."Expires: 2099-11-10T12:00:00Z\n", 'invalid'];
        yield ["Expires: 2099-11-10T12:00:00Z\nContact: javascript:alert(1)", 'invalid'];
        yield ["Contact: mailto:security@example.org", 'invalid'];
        yield [self::VALID."\xff", 'invalid'];
        yield [self::VALID."\0", 'invalid'];
        yield [str_repeat('a', 65537), 'invalid'];
        yield ["-----BEGIN PGP SIGNED MESSAGE-----\n".self::VALID, 'invalid'];
        yield ["-----BEGIN PGP SIGNED MESSAGE-----\nHash: SHA256\n\n".self::VALID."-----BEGIN PGP SIGNATURE-----\n\nabc\n-----END PGP SIGNATURE-----\n", 'found'];
        yield [self::VALID.'Canonical: https://www.example.org/.well-known/security.txt', 'found'];
    }

    public function testOnlyMissingFileUsesLegacyFallback(): void
    {
        $urls = [];
        $client = new MockHttpClient(static function ($method, $url) use (&$urls): MockResponse {
            $urls[] = $url;
            return count($urls) === 1 ? new MockResponse('', ['http_code' => 404])
                : new MockResponse(self::VALID, ['response_headers' => ['content-type: text/plain']]);
        });
        self::assertSame('found', (new SecurityTxtProvider($client))->discover('example.org')->status);
        self::assertSame([self::SOURCE, 'https://example.org/security.txt'], $urls);
        $client = new MockHttpClient([new MockResponse('', ['http_code' => 410]), new MockResponse('', ['http_code' => 404])]);
        self::assertSame('not_found', (new SecurityTxtProvider($client))->discover('example.org')->status);
        self::assertSame(2, $client->getRequestsCount());
    }

    public function testOneRedirectToTheSecurityTxtOfAnotherDomainIsFollowed(): void
    {
        $urls = [];
        $client = new MockHttpClient(static function ($method, $url) use (&$urls): MockResponse {
            $urls[] = $url;
            return match ($url) {
                'https://school.example.org/.well-known/security.txt' => new MockResponse('', ['http_code'=>301, 'response_headers'=>['Location: https://agency.example.net/.well-known/security.txt']]),
                'https://agency.example.net/.well-known/security.txt' => new MockResponse("Contact: https://agency.example.net/contact\nExpires: 2099-10-10T12:00:00Z\nCanonical: https://agency.example.net/.well-known/security.txt\n",
                    ['response_headers'=>['Content-Type: text/plain']]),
                default => new MockResponse('', ['http_code'=>404]),
            };
        });
        $result = (new SecurityTxtProvider($client))->discover('school.example.org');
        self::assertSame('found', $result->status, 'The canonical line of the referred file matches its own location.');
        self::assertSame('https://agency.example.net/.well-known/security.txt', $result->source);
        self::assertSame('https://school.example.org/.well-known/security.txt', $result->metadata['redirected_from']);
        self::assertSame([['channel'=>'web', 'value'=>'https://agency.example.net/contact']], $result->contacts, 'A form contact stays a form, no mail goes to the school.');
        self::assertCount(2, $urls);

        self::assertNull(SecurityTxtProvider::crossSiteSecurityTxt('https://agency.example.net/security.txt', 'school.example.org'), 'Only the well-known path.');
        self::assertNull(SecurityTxtProvider::crossSiteSecurityTxt('https://agency.example.net/.well-known/security.txt?x=1', 'school.example.org'));
        self::assertNull(SecurityTxtProvider::crossSiteSecurityTxt('http://agency.example.net/.well-known/security.txt', 'school.example.org'));
    }

    public function testImprintRecordsTheFinalPageAfterAHostAndPathRedirect(): void
    {
        $client = new MockHttpClient(static fn (string $method, string $url): MockResponse => match ($url) {
            'https://example.org/' => new MockResponse('<a href="/impressum">Impressum</a>', ['response_headers'=>['Content-Type: text/html']]),
            'https://example.org/impressum' => new MockResponse('', ['http_code'=>301, 'response_headers'=>['Location: https://www.example.org/impressum/']]),
            'https://www.example.org/impressum/' => new MockResponse('<h1>Impressum</h1><p>Kontakt: <a href="mailto:security@example.org">security@example.org</a></p>',
                ['response_headers'=>['Content-Type: text/html']]),
            default => new MockResponse('', ['http_code'=>404]),
        });
        $result = (new SecurityTxtProvider($client, new PublishedContactPage($client)))->discover('example.org');
        self::assertSame('found', $result->status);
        self::assertSame('https://www.example.org/impressum/', $result->source);
    }

    #[DataProvider('failedResponses')]
    public function testRedirectsFailuresAndOversizedResponsesDoNotTriggerMoreRequests(int $code, string $body, string $mime, string $status): void
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $code, 'response_headers' => ['Content-Type: '.$mime, 'Location: https://elsewhere.invalid/security.txt']]));
        self::assertSame($status, (new SecurityTxtProvider($client))->discover('example.org')->status);
        self::assertSame(1, $client->getRequestsCount());
    }
    public static function failedResponses(): iterable
    {
        yield [302, '', 'text/plain', 'error'];
        yield [500, '', 'text/plain', 'error'];
        yield [200, str_repeat('a', 65537), 'text/plain', 'error'];
    }
    public function testAnHtmlAnswerIsNoSecurityTxt(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('<html>not security.txt</html>', ['response_headers' => ['Content-Type: text/html']]));
        $result = (new SecurityTxtProvider($client))->discover('example.org');
        self::assertSame('not_found', $result->status, 'A site answering every path with its page publishes no file.');
        self::assertStringContainsString('HTML-Seite', $result->warnings[0]);
    }
    public function testTimeoutDoesNotTriggerFallback(): void
    {
        $client = new MockHttpClient(new MockResponse((static function () { yield ''; })(), ['response_headers' => ['content-type: text/plain']]));
        self::assertSame('error', (new SecurityTxtProvider($client))->discover('example.org')->status);
        self::assertSame(1, $client->getRequestsCount());
    }
    public function testPublicNetworkWrapperRejectsPrivateDnsAndChangedPeerWithoutRealDns(): void
    {
        foreach (['127.0.0.1', '10.0.0.1', '169.254.169.254', '::1', 'fc00::1'] as $ip) {
            $transport = new MockHttpClient(static function () { self::fail('Private destination reached transport'); });
            $client = (new \Symfony\Component\HttpClient\NoPrivateNetworkHttpClient($transport))
                ->withOptions(['resolve' => ['example.org' => $ip]]);
            self::assertSame('error', (new SecurityTxtProvider($client))->discover('example.org')->status);
            self::assertSame(0, $transport->getRequestsCount());
        }
        $transport = new MockHttpClient(new MockResponse(self::VALID, ['primary_ip' => '10.0.0.1', 'response_headers' => ['content-type: text/plain']]));
        $client = (new \Symfony\Component\HttpClient\NoPrivateNetworkHttpClient($transport))
            ->withOptions(['resolve' => ['example.org' => '93.184.216.34']]);
        self::assertSame('error', (new SecurityTxtProvider($client))->discover('example.org')->status);
    }

    public function testPrivateAndMalformedHostnamesNeverReachTransport(): void
    {
        $client = new MockHttpClient(static function () { self::fail('Must not send a request'); });
        foreach (['127.0.0.1', '[::1]', 'localhost', 'a.local', 'a.internal', 'a.invalid', 'a.test', 'https://example.org', 'a.org/path', 'a.org:443', 'user@a.org', "a.org\r\nX: bad"] as $host) {
            self::assertSame('error', (new SecurityTxtProvider($client))->discover($host)->status, $host);
        }
        self::assertSame(0, $client->getRequestsCount());
    }
}
