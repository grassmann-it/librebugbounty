<?php
declare(strict_types=1);

namespace App\Tests;

use App\Service\PublishedContactPage;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PublishedContactPageTest extends TestCase
{
    public function testOnlyOfficialContactPagesAreEligibleForSourceChecks(): void
    {
        foreach ([
            '/de/impressum/index.html'=>'imprint','/nl/contactgegevens'=>'contact_page',
            '/policies/vulnerability-disclosure'=>'disclosure','/om-oss/'=>'operator_page','/'=>'operator_page',
        ] as $path => $type) {
            $canonical = PublishedContactPage::url('https://www.example.org'.$path.'?utm_source=chatgpt.com#contact', 'example.org');
            self::assertSame('https://www.example.org'.$path, $canonical);
            self::assertSame($type, PublishedContactPage::sourceType($canonical));
        }
        foreach ([
            'https://example.org/contact?id=1','https://example.org/contact/record.php',
            'https://example.org/../contact','https://elsewhere.org/contact','http://example.org/contact',
            'https://example.org:444/contact','https://bad.example.org/contact','https://example.org/%2e%2e/contact',
        ] as $url) self::assertNull(PublishedContactPage::url($url,'example.org'));
    }

    public function testRejectsAmbiguousRequestAddressesBeforeFetching(): void
    {
        $client = new MockHttpClient();
        $pages = new PublishedContactPage($client);

        self::assertNull($pages->read('https://example.org:0/contact'));
        self::assertNull($pages->read('https://www.example.org./contact'));
        self::assertSame([], iterator_to_array($pages->ownPages('example.org/contact')));
        self::assertSame(0, $client->getRequestsCount());
    }

    public function testOnlyVisibleContactsAndExplicitNameAndMailboxPairingsAreExtracted(): void
    {
        $html = <<<'HTML'
            <html><body>Director: Unrelated Person. Available at plain@example.org.
            <section itemscope itemtype="https://schema.org/Person">
                <span itemprop="name">Named Employee</span><span itemprop="jobTitle">Support Lead</span>
                <a itemprop="email" href="mailto:person@example.org">Email</a>
            </section>
            <p aria-hidden="true"><a href="mailto:hidden@example.org">Someone Else</a></p>
            <script>var decoy="fake@example.org";</script>
            <form><input type="email" name="newsletter"></form>
            </body></html>
            HTML;
        $client = new MockHttpClient(new MockResponse($html,['response_headers'=>['Content-Type: text/html']]));
        $page = (new PublishedContactPage($client))->read('https://example.org/contact');
        self::assertEqualsCanonicalizing(['plain@example.org','person@example.org'],array_keys($page['emails']));
        self::assertSame([['name'=>'Named Employee','role'=>'Support Lead']], $page['identities']['person@example.org']);
        self::assertArrayNotHasKey('plain@example.org',$page['identities']);
        self::assertFalse($page['form']);
        self::assertSame(1,$client->getRequestsCount());
    }

    #[TestWith(['<div style="content-visibility: hidden">%s</div>', false])]
    #[TestWith(['<table><tr style="visibility: collapse"><td>%s</td></tr></table>', false])]
    #[TestWith(['<p style="display: none; display: block">%s</p>', true])]
    #[TestWith(['<p style="display: none !important; display: block">%s</p>', false])]
    #[TestWith(['<p style="display: block !important; display: none">%s</p>', true])]
    #[TestWith(['<p style="visibility: hidden !important; visibility: visible !IMPORTANT">%s</p>', true])]
    #[TestWith(['<p style="content-visibility: hidden; content-visibility: visible">%s</p>', true])]
    public function testEffectiveInlineVisibilityAppliesToStoredAndFreshHtml(string $element, bool $visible): void
    {
        $address = 'security@fixture.example.org';
        $html = sprintf($element, '<a href="mailto:'.$address.'">'.$address.'</a>');
        $text = $visible ? $address : '';
        self::assertSame($text, PublishedContactPage::visibleText($html));

        $client = new MockHttpClient(new MockResponse($html, ['response_headers'=>['Content-Type: text/html']]));
        $page = (new PublishedContactPage($client))->read('https://fixture.example.org/contact');
        self::assertNotNull($page);
        self::assertSame($text, $page['text']);
        self::assertSame($visible ? [$address=>true] : [], $page['emails']);
    }

    #[TestWith(['info∂example.org', 'info@example.org'])]
    #[TestWith(['info ∂ example.org', 'info@example.org'])]
    #[TestWith(["o'brien∂example.org", "o'brien@example.org"])]
    #[TestWith(["o'brien.team+alerts-west∂example.org", "o'brien.team+alerts-west@example.org"])]
    public function testPartialDerivativeSignCountsAsAtSignOnlyOnAFreshPage(string $spelling, string $address): void
    {
        $quote = 'E-Mail: '.$spelling;
        $client = new MockHttpClient(new MockResponse('<p>'.$quote.'</p>', ['response_headers'=>['Content-Type: text/html']]));
        $page = (new PublishedContactPage($client))->read('https://example.org/impressum');
        self::assertSame([$address=>true], $page['emails']);
        self::assertSame($address, $page['evidence'][$address]['masked_quote_address']);
        self::assertTrue(PublishedContactPage::quoteContainsAddress($quote, $address, freshPage: true));
        self::assertFalse(PublishedContactPage::quoteContainsAddress($quote, 'brien@example.org', freshPage: true));
        self::assertFalse(PublishedContactPage::quoteContainsAddress($quote, $address));
    }

    #[TestWith(['', true])]
    #[TestWith([' ', true])]
    #[TestWith([':', true])]
    #[TestWith(['(', true])]
    #[TestWith(['<', true])]
    #[TestWith([',', true])]
    #[TestWith([')', false])]
    #[TestWith([';', false])]
    #[TestWith(['mü', false])]
    public function testMaskedMailboxRequiresAnAllowedLeftBoundary(string $prefix, bool $allowed): void
    {
        $quote = $prefix.'ller∂example.org';
        $address = 'ller@example.org';
        $client = new MockHttpClient(new MockResponse('<p>'.htmlspecialchars($quote).'</p>', ['response_headers'=>['Content-Type: text/html']]));
        $page = (new PublishedContactPage($client))->read('https://example.org/impressum');
        self::assertSame($allowed ? [$address=>true] : [], $page['emails']);
        self::assertSame($allowed, PublishedContactPage::quoteContainsAddress($quote, $address, freshPage: true));
    }

    #[TestWith(['info∂hotel.frühling.de', []])]
    #[TestWith(['info∂example.org.', ['info@example.org'=>true]])]
    #[TestWith(['info∂example.org-x', []])]
    public function testMaskedMailboxRequiresAnAllowedRightBoundary(string $quote, array $expected): void
    {
        $client = new MockHttpClient(new MockResponse('<p>'.htmlspecialchars($quote).'</p>', ['response_headers'=>['Content-Type: text/html']]));
        $page = (new PublishedContactPage($client))->read('https://example.org/impressum');
        self::assertSame($expected, $page['emails']);
    }
}
