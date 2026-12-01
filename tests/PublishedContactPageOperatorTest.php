<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{ContactOrigin, EmailWritingBlocks, PublishedContactPage};
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PublishedContactPageOperatorTest extends TestCase
{
    #[TestWith(['Betriebsanschrift'])]
    #[TestWith(['Betreiber'])]
    #[TestWith(['Betreiberin'])]
    #[TestWith(['Betreibergesellschaft'])]
    #[TestWith(['Operator'])]
    #[TestWith(['Operated by'])]
    public function testOperatorDeclarationsReadTheNameImmediatelyBelowTheHeading(string $heading): void
    {
        $name = 'WMM Hotel Betriebs GmbH';
        $address = 'Adolf-Scholz-Allee 8';
        self::assertSame([$name], PublishedContactPage::operatorDeclarations("$heading\n$name, $address"));
        self::assertSame([], PublishedContactPage::operatorDeclarations("$heading\n$address\n$name"));
        $client = new MockHttpClient(new MockResponse("<h1>Impressum</h1><h2>$heading</h2><p>$name<br>$address</p>",
            ['response_headers'=>['Content-Type: text/html']]));
        $page = (new PublishedContactPage($client))->read('https://hotel.example/impressum');
        self::assertSame($name, $page['operator']);
    }

    #[TestWith([' · info@example.org'])]
    #[TestWith([' | info@example.org'])]
    #[TestWith([' - info@example.org'])]
    #[TestWith([' info@example.org'])]
    #[TestWith([' E-Mail: info∂example.org'])]
    #[TestWith([' https://example.org'])]
    #[TestWith([' www.example.org'])]
    #[TestWith([', Musterstraße 8'])]
    #[TestWith([' Musterstraße 8'])]
    #[TestWith(['<br>Musterstraße 8'])]
    public function testOperatorContinuationKeepsTheNameBeforeContactOrAddress(string $suffix): void
    {
        $html = '<p>Betreiber: Acme GmbH<br>&amp; Co. KG'.$suffix.'<br>Other AG</p>';
        $client = new MockHttpClient(new MockResponse($html, ['response_headers'=>['Content-Type: text/html']]));
        $page = (new PublishedContactPage($client))->read('https://example.org/impressum');
        self::assertSame(['Acme GmbH & Co. KG'], array_column($page['operatorBlocks'], 'name'));
        self::assertSame('Acme GmbH & Co. KG', $page['imprintCompany']['name']);
    }

    public function testAStraySeparatorAfterTheImprintHeadingDoesNotHideTheCompany(): void
    {
        $html = "<h1>Impressum</h1>\n<h3>Angaben gemäß § 5 TMG:</h3>,\n<p>Muster Hotel Betriebs GmbH<br />Musterallee 8<br />12345 Musterstadt</p>";
        $client = new MockHttpClient(new MockResponse($html, ['response_headers'=>['Content-Type: text/html']]));
        $page = (new PublishedContactPage($client))->read('https://example.org/impressum');
        self::assertSame('Muster Hotel Betriebs GmbH', $page['imprintCompany']['name'] ?? null);
    }

    public function testTheProviderAfterTheImprintHeadingIsTakenAndNothingIsGuessed(): void
    {
        self::assertSame('Beispiel Lernen gGmbH', PublishedContactPage::operator('Kontakt Anbieter gemäß §5 TMG: Beispiel Lernen gGmbH zur Förderung von Bildung Musterstraße 1'));
        self::assertSame('Musterstadt gGmbH', PublishedContactPage::operator('Startseite Impressum: Musterstadt gGmbH Gesellschaft für Stadtentwicklung Sitz der Gesellschaft'));
        self::assertSame('Wohnservice Muster Ges.m.b.H.', PublishedContactPage::operator('Medieninhaber gemäß § 1 MedienG: Firmenwortlaut und Firmensitz: Wohnservice Muster Ges.m.b.H. Gasse 7'));
        self::assertSame('Magistrat der Stadt Musterhausen', PublishedContactPage::operator('Herausgeber: Magistrat der Stadt Musterhausen Rathausplatz 1'));
        self::assertNull(PublishedContactPage::operator('Für externe Inhalte sind wir nicht verantwortlich. Hosting: Beispielhost AG'),
            'A hoster outside the provider statement is not the operator.');
        self::assertNull(PublishedContactPage::operator('Impressum Haftungsausschluss Wir übernehmen keine Gewähr.'));
        self::assertNull(PublishedContactPage::operator('Inhaber und Betreiber: Muster Notendruck Beispielbogen 8 E-Mail: info@notendruck.example Technische und grafische Umsetzung: Musterweb GmbH Musterweg 4'),
            'The agency credited for the implementation is not the provider.');
    }

    public function testPagesAreReadLikeABrowserAndFollowOnlySameSiteRedirects(): void
    {
        $client = new MockHttpClient(static function ($method, $url, $options): MockResponse {
            self::assertStringContainsString('*/*', implode(' ', $options['headers']));
            return match ($url) {
                'https://example.org/impressum' => new MockResponse('', ['http_code'=>301, 'response_headers'=>['Location: /impressum/']]),
                'https://example.org/impressum/' => new MockResponse('<p>Angaben gemäß § 5 DDG: Beispiel GmbH, info@example.org</p>', ['response_headers'=>['Content-Type: text/html']]),
                'https://example.org/kontakt' => new MockResponse('', ['http_code'=>302, 'response_headers'=>['Location: https://example.org/']]),
                default => new MockResponse('', ['http_code'=>404]),
            };
        });
        $pages = new PublishedContactPage($client);
        $page = $pages->read('https://example.org/impressum');
        self::assertSame(['info@example.org'], array_keys($page['emails']));
        self::assertSame('Beispiel GmbH', $page['operator']);
        self::assertNull($pages->read('https://example.org/kontakt'), 'A redirect to another kind of page is not the cited page.');
    }

    public function testSiteNameComesFromOgSiteNameOrANameLikeHomeTitle(): void
    {
        self::assertSame('Molnby-Silverås Järnvägar', PublishedContactPage::siteName(['siteName'=>null, 'title'=>'Molnby-Silverås Järnvägar']));
        self::assertSame('Månteatern Silverdal Molnby', PublishedContactPage::siteName(['siteName'=>null, 'title'=>'Månteatern Silverdal Molnby | Teater för alla']));
        self::assertSame('Z 71', PublishedContactPage::siteName(['siteName'=>'Z 71', 'title'=>'Hem']));
        self::assertNull(PublishedContactPage::siteName(['siteName'=>null, 'title'=>'Hem']));
        self::assertSame('ZX Förbundet', PublishedContactPage::siteName(['siteName'=>null, 'title'=>'Välkommen till ZX Förbundet']));
        self::assertSame('SK MOLN', PublishedContactPage::siteName(['siteName'=>null, 'title'=>'Om SK MOLN']));
        self::assertNull(PublishedContactPage::siteName(['siteName'=>null, 'title'=>'wolkendorf']), 'A slug is no name.');
        self::assertNull(PublishedContactPage::legalName('Der aelteste Wolken-Bicycle-Club der Wolken e.V. Kontakt: info@example.org'), 'A name cut after a connector is unclear.');
        self::assertNull(PublishedContactPage::legalName('Nimbus Realestate & Co Ltd, Wolkendorf'));
        self::assertNull(PublishedContactPage::person(['title'=>'Lunaire Beroepengids', 'text'=>''], 'www.lunaireberoepengids.example'), 'An organisation title is no person.');
        self::assertSame('Hendrik Voorbeeld', PublishedContactPage::person(['title'=>'Hendrik Voorbeeld', 'text'=>''], 'www.hendrikvoorbeeld.example'));
        self::assertNull(PublishedContactPage::person(['title'=>'Sir Cloudwick', 'text'=>'', 'copyrightHolder'=>'Sir Cloudwick'], 'www.sircloudwick.example'), 'A title word makes it a brand.');
        self::assertNull(PublishedContactPage::person(['title'=>'Jachthaven Wolkenpier', 'text'=>''], 'www.jachthavenwolkenpier.example'));
        self::assertNull(PublishedContactPage::siteName(['siteName'=>null, 'title'=>'De lichtste wolken en vliegers']));
        self::assertNull(PublishedContactPage::siteName(['siteName'=>'De lichtste wolken en vliegers', 'title'=>'Vlaggenhandel']));
        self::assertNull(PublishedContactPage::person(['copyrightHolder'=>'Nimbus Parcel', 'title'=>'Välkommen till vår web shop!', 'text'=>'Nimbus Parcel Sweden AB Org. nr. 550000'], 'nimbusparcel.example'), 'Company evidence rules a person out.');
        self::assertSame('Hendrik Voorbeeld', PublishedContactPage::person(['title'=>'Hendrik Voorbeeld', 'text'=>'Producten Winkelwagen'], 'hendrikvoorbeeld.example'), 'An artist selling works is still a person.');
        foreach (['Molnby Sim'=>'www.molnbysim.example', 'Wolkenzijl Antiek'=>'www.wolkenzijlantiek.example', 'Moonbird Sound'=>'www.moonbirdsound.example',
            'La Lunallée'=>'www.lalunallee.example', 'Mercearia Lua'=>'www.mercearialua.example', 'Moonbeam Moments'=>'www.moonbeammoments.example',
            'Nuagi Commerces'=>'nuagi-commerces.example', 'Lunavia News'=>'www.lunavianews.example', 'Nimbus Forum'=>'nimbusforum.example', 'Info Lunapaz'=>'www.infolunapaz.example'] as $brand => $site) {
            self::assertNull(PublishedContactPage::person(['copyrightHolder'=>$brand, 'title'=>$brand, 'text'=>''], $site), $brand.' is a business name.');
        }
        self::assertSame('Emil Musterbühler', PublishedContactPage::person(['copyrightHolder'=>'Emil Musterbühler', 'title'=>'emb@home', 'text'=>'Artikel Archiv'], 'emilmusterbuehler.example'));
        self::assertNull(PublishedContactPage::siteName(['siteName'=>null, 'title'=>'Wolkenprenten kopen? Bekijk onze collectie']));
        self::assertNull(PublishedContactPage::siteName(null));
    }

    public function testBlocksKeepHeadingsApartFromNames(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('<p>LUMEN is een product van MAANWIEL webapplicaties</p><h2>Klantervaringen</h2><p>info@maanwiel.example</p>',
            ['response_headers'=>['Content-Type: text/html']]));
        $page = (new PublishedContactPage($client))->read('https://lumen.example/contact');
        self::assertContains('LUMEN is een product van MAANWIEL webapplicaties', $page['blocks']);
        self::assertContains('Klantervaringen', $page['blocks']);
        self::assertSame(['provider', 'MAANWIEL webapplicaties'], \App\Service\ContactOrigin::providerRole($page['blocks'][0], 'MAANWIEL'));
    }

    public function testLegalNameNextToTheMailboxIsTaken(): void
    {
        self::assertSame('Nimbus Parcel Sweden AB', PublishedContactPage::legalName('Kontakt Nimbus Parcel Sweden AB Org. nr. 556000-0000 info@nimbusparcel.example'));
        self::assertSame('Mondarchiv Medien GmbH', PublishedContactPage::legalName('Mondarchiv Medien GmbH Musterstraße 1 info@threadmoon.example'));
        self::assertNull(PublishedContactPage::legalName('Schreib uns an info@example.org'));
        self::assertNotSame('Muster GmbH', PublishedContactPage::legalName("Betreiber\nGebrüder\nMuster GmbH", true),
            'A name wrapped across lines is never shortened to its last line.');
        self::assertSame('Gebrüder Muster GmbH', PublishedContactPage::legalName("Betreiber\nGebrüder Muster GmbH", true));
        self::assertNotSame('Parcel Northern Europe Service Group AB',
            PublishedContactPage::legalName("Nimbus Parcel Northern Europe Service Group AB\ninfo@nimbusparcel.example", true),
            'The word limit never cuts the start of a long legal name.');
    }

    #[TestWith(['Muster GmbH &Co KG'])]
    #[TestWith(['Muster GmbH & Co. KG'])]
    #[TestWith(['Muster GmbH &Co. KG'])]
    public function testSingleSiteOperatorExtractionKeepsCompoundLegalForms(string $name): void
    {
        $quote = "Herausgeber: $name, Wolkenallee 7";
        self::assertSame($name, PublishedContactPage::operator($quote, true));
        self::assertSame($name, PublishedContactPage::legalName($quote, true));
        $html = '<h1>Impressum</h1><h2>Betreiber</h2><p>'
            .str_replace(' &amp;', '<br>&amp;', htmlspecialchars($name)).'<br>Wolkenallee 7</p>';
        $page = $this->readSingleSiteOperatorPage($html);
        self::assertSame($name, $page['salutationOperator']);
    }

    #[TestWith(['Muster GmbH &'])]
    #[TestWith(['Muster GmbH &Co'])]
    #[TestWith(['Muster GmbH & Co. K'])]
    public function testSingleSiteOperatorExtractionRejectsIncompleteCompoundLegalForms(string $name): void
    {
        $quote = "Anbieter: $name, Wolkenallee 7";
        self::assertNull(PublishedContactPage::operator($quote, true));
        self::assertNull(PublishedContactPage::legalName($quote, true));
        $page = $this->readSingleSiteOperatorPage('<h1>Impressum</h1><h2>Betreiber</h2><p>'
            .str_replace(' &amp;', '<br>&amp;', htmlspecialchars($name)).'<br>Wolkenallee 7</p>');
        self::assertNull($page['salutationOperator']);
    }

    #[TestWith(['Herausgeber', 'Rheinische Beispielwerke GmbH'])]
    #[TestWith(['Hotel Beispiel betrieben von', 'Gebrüder Muster GmbH'])]
    public function testSingleSiteOperatorExtractionKeepsTheCompanySeparate(string $label, string $company): void
    {
        self::assertSame($company, PublishedContactPage::legalName("$label $company, Wolkenallee 7", true));
        $page = $this->readSingleSiteOperatorPage("<h1>Impressum</h1><p>$label $company<br>Wolkenallee 7</p>");
        self::assertSame($company, $page['salutationOperator']);
    }

    #[TestWith(['deinbeispiel.example', 'DeinBeispiel.example', '<h2>Anbieter</h2><p>Rheinische Beispielwerke GmbH</p>', 'der Rheinischen Beispielwerke GmbH'])]
    #[TestWith(['hotel-beispiel.example', 'Hotel Beispiel', '<p>Hotel Beispiel</p><h2>Betreiber</h2><p>Gebrüder Muster GmbH</p>', 'der Gebrüder Muster GmbH'])]
    #[TestWith(['hotel-beispiel.example', 'Hotel Beispiel', '<h2>Betreiber</h2><p>Hotel Beispiel</p><p>Gebrüder Muster GmbH</p>', 'der Gebrüder Muster GmbH'])]
    #[TestWith(['hotel-beispiel.example', 'Hotel Beispiel', '<h2>Betreiber</h2><p>Hotel Beispiel<br>Gebrüder Muster GmbH</p>', 'der Gebrüder Muster GmbH'])]
    #[TestWith(['hotel-beispiel.example', 'Hotel Beispiel', '<h2>Betreiber</h2><p>Gebrüder<br>Muster GmbH</p>', 'der Gebrüder Muster GmbH'])]
    #[TestWith(['hotel-beispiel.example', 'Hotel Beispiel', '<h2>Betreiber</h2><p>Gebrüder</p><p>Muster GmbH</p>', 'der Gebrüder Muster GmbH'])]
    #[TestWith(['hotel-beispiel.example', 'Hotel Beispiel', '<h2>Betreiber</h2><p>Muster Hotel<br>Betriebs GmbH</p>', 'der Muster Hotel Betriebs GmbH'])]
    #[TestWith(['hotel-beispiel.example', 'Hotel Beispiel', '<h2>Betreiber</h2><p>Muster Hotel</p><p>Betriebs GmbH</p>', 'der Muster Hotel Betriebs GmbH'])]
    #[TestWith(['hotel-beispiel.example', 'Hotel Beispiel', '<p>Betreiber<br>Muster Hotel<br>Betriebs GmbH<br>Wolkenallee 7</p>', 'der Muster Hotel Betriebs GmbH'])]
    #[TestWith(['hotel-beispiel.example', 'Hotel Beispiel', '<h2>Betreiber</h2>Muster Hotel<br>Betriebs GmbH', 'der Muster Hotel Betriebs GmbH'])]
    #[TestWith(['wolkenhafen.example', 'Wolkenhafen', '<h2>Betreiber</h2><p>Muster GmbH<br>&amp;Co KG</p>', 'der Muster GmbH &Co KG'])]
    #[TestWith(['wolkenhafen.example', 'Wolkenhafen', '<h2>Betreiber</h2><p>Muster GmbH<br>&amp;Co</p>', 'von wolkenhafen.example'])]
    #[TestWith(['wolkenhafen.example', 'Wolkenhafen', '<p>Herausgeber: Der Oberbürgermeister<br>Stadt Wolkenhafen</p>', 'der Stadt Wolkenhafen'])]
    public function testSelectedImprintEvidenceReachesTheSingleSiteSalutation(string $host, string $brand, string $imprint, string $addressee): void
    {
        $source = "https://$host/impressum";
        $recipient = 'post@'.$host;
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
        $selection = ['source'=>$source, 'destination'=>$recipient, 'provenance'=>'{}'];
        $client = new MockHttpClient(static fn ($method, $url): MockResponse => new MockResponse(
            $url === $source ? "<h1>Impressum</h1>$imprint<p>$recipient</p>" : '<meta property="og:site_name" content="'.$brand.'">',
            ['response_headers'=>['Content-Type: text/html']]));
        $origin = ContactOrigin::forFinding($db, 'fixture', new PublishedContactPage($client), selection: $selection,
            selectedPublicationOnly: true, guardOperatorNames: true);
        $values = EmailWritingBlocks::values($brand, $host, '', [
            'origin'=>$origin, 'recipient'=>$recipient, 'pageTitle'=>$brand,
            EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE, EmailWritingBlocks::SINGLE_SITE_SALUTATION_GUARDS=>true,
        ]);
        self::assertSame("Guten Tag an das Team $addressee,", $values['{anrede}']);
    }

    #[TestWith(['Betriebsanschrift '])]
    #[TestWith(['Betreiber:'])]
    #[TestWith(['Herausgeber '])]
    #[TestWith(['Anbieter '])]
    #[TestWith(['Medieninhaber '])]
    #[TestWith(['Impressum: Betriebsanschrift '])]
    #[TestWith(['Angaben gemäß § 5 DDG: Anbieter '])]
    #[TestWith(['Kontakt Info Betriebsanschrift '])]
    #[TestWith(["Hotel Beispiel\nBetriebsanschrift "])]
    public function testStoredImprintQuoteStripsHeadingsFromTheLegalName(string $heading): void
    {
        $quote = $heading.'WMM Hotel Betriebs GmbH, post@wolkenhafen.example';
        self::assertSame('Guten Tag an das Team der WMM Hotel Betriebs GmbH,', $this->storedQuoteSalutation($quote));
    }

    #[TestWith(['Muster GmbH &Co KG', 'der Muster GmbH &Co KG'])]
    #[TestWith(["Muster GmbH\n&Co KG", 'der Muster GmbH &Co KG'])]
    #[TestWith(['Muster GmbH &Co', 'von wolkenhafen.example'])]
    public function testSelectedQuoteCanResolveOrRejectAnOlderShortCarrierName(string $quotedName, string $addressee): void
    {
        $recipient = 'post@muster-werk.example';
        $quote = "$quotedName, $recipient";
        $carrier = ['mailboxOrgName'=>'Muster GmbH', 'mailboxOrg'=>'Muster GmbH', 'mailboxRole'=>'parent',
            'mailboxRelationship'=>'operator', 'mailboxEvidence'=>$quote];
        self::assertSame("Guten Tag an das Team $addressee,", $this->storedQuoteSalutation($quote, $recipient, $carrier));
    }

    #[TestWith(['Betriebs GmbH'])]
    #[TestWith(['Verwaltungs Holding Service Group GmbH & Co. KG'])]
    #[TestWith(['Sweden AB'])]
    #[TestWith(['Northern Europe Management AB'])]
    #[TestWith(['& Co. KG'])]
    #[TestWith(['GmbH'])]
    public function testLegalNameFragmentsAreRejectedByEverySalutationSource(string $fragment): void
    {
        self::assertSame('Guten Tag an das Team von wolkenhafen.example,', $this->storedQuoteSalutation($fragment));
        self::assertNull($this->readSingleSiteOperatorPage('<h2>Betreiber</h2><p>'.htmlspecialchars($fragment).'</p>')['salutationOperator']);

        $values = EmailWritingBlocks::values('wolkenhafen.example', 'wolkenhafen.example', '', [
            'legalName'=>$fragment,
            EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE,
            EmailWritingBlocks::SINGLE_SITE_SALUTATION_GUARDS=>true,
        ]);
        self::assertSame('Guten Tag an das Team von wolkenhafen.example,', $values['{anrede}']);
    }

    private function storedQuoteSalutation(string $quote, string $recipient = 'post@wolkenhafen.example', array $carrier = []): string
    {
        $host = 'wolkenhafen.example';
        $source = "https://$host/impressum";
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
        $db->executeStatement('CREATE TABLE contact_discovery (id TEXT, finding_id TEXT, result TEXT)');
        $contact = ['channel'=>'email', 'value'=>$recipient, 'quote'=>$quote];
        if ($carrier !== []) $contact['carrier'] = ['origin'=>$carrier];
        $db->insert('contact_discovery', ['id'=>'fixture', 'finding_id'=>'site', 'result'=>json_encode(['source'=>$source,
            'contacts'=>[$contact]], JSON_THROW_ON_ERROR)]);
        $selection = ['source'=>$source, 'destination'=>$recipient, 'provenance'=>'{"provider":"published_page","attempt_id":"fixture"}'];
        $config = [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE, EmailWritingBlocks::SINGLE_SITE_SALUTATION_GUARDS=>true];
        $origin = ContactOrigin::forFinding($db, 'site', selection: $selection, selectedPublicationOnly: true,
            guardOperatorNames: EmailWritingBlocks::usesSingleSiteSalutationGuards($config));
        return EmailWritingBlocks::values($host, $host, '', $config + ['origin'=>$origin, 'recipient'=>$recipient])['{anrede}'];
    }

    private function readSingleSiteOperatorPage(string $html): array
    {
        $client = new MockHttpClient(new MockResponse($html, ['response_headers'=>['Content-Type: text/html']]));
        return (new PublishedContactPage($client))->read('https://wolkenhafen.example/impressum', includeSalutationOperator: true);
    }
}
