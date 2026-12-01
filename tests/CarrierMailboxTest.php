<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\DisclosureCarrierPreviewCommand;
use App\Service\CarrierMailbox;
use App\Service\ContactSourceEvidence;
use App\Service\EmailWritingBlocks;
use App\Service\PublishedContactPage;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CarrierMailboxTest extends TestCase
{
    #[DataProvider('contacts')]
    public function testCarrierEvidence(string $host, string $path, string $type, string $address, string $html, ?string $name, string $result): void
    {
        $url = 'https://'.$host.$path;
        $page = $this->page($url, $html);
        $assessment = CarrierMailbox::assess($host, $address, $url, $type, $page['evidence'][$address]['quote'] ?? '', $page);
        if ($name === null) {
            self::assertSame($result, $assessment['exclusion']);
            self::assertArrayNotHasKey('origin', $assessment);
        } else {
            self::assertSame($name, $assessment['origin']['mailboxOrgName']);
            self::assertSame($result, $assessment['origin']['mailboxRelationship']);
            self::assertSame($result === 'owner' ? 'owner' : 'parent', $assessment['origin']['mailboxRole']);
            self::assertLessThanOrEqual(300, mb_strlen($assessment['origin']['mailboxEvidence']));
        }
    }

    public static function contacts(): iterable
    {
        yield 'foundation with domain label' => ['parcourswolkendam.example', '/contact', 'contact_page', 'info@maan.example',
            '<p>Parcours Wolkendam is onderdeel van Stichting MAAN.</p><p>info@maan.example</p>', 'Stichting MAAN', 'parent'];
        yield 'foundation with a domain link' => ['parcourswolkendam.example', '/contact', 'contact_page', 'info@maanonderwijs.example',
            '<p>Parcours Wolkendam maakt deel uit van <a href="https://maanonderwijs.example">Stichting MAAN</a>.</p><p>info@maanonderwijs.example</p>', 'Stichting MAAN', 'parent'];
        yield 'foundation named next to its mailbox' => ['parcourswolkendam.example', '/contact', 'contact_page', 'info@maanonderwijs.example',
            '<p>Parcours Wolkendam maakt deel uit van Stichting MAAN.</p><p>Stichting MAAN, info@maanonderwijs.example</p>', 'Stichting MAAN', 'parent'];
        yield 'explicit owner' => ['maanlak.example', '/contact', 'contact_page', 'info@matsvanvoorbeeld.example',
            '<p>Eigenaar: Mats van Voorbeeld</p><p>info@matsvanvoorbeeld.example</p>', 'Mats van Voorbeeld', 'owner'];
        yield 'imprint provider' => ['musterservice.example', '/impressum', 'imprint', 'info@musterberatung.example',
            '<h1>Impressum</h1><p>Muster Beratungsgesellschaft mbH<br>Beispielweg 1<br>E-Mail: info@musterberatung.example</p>', 'Muster Beratungsgesellschaft mbH', 'operator'];
        yield 'parking' => ['maanparkeren.example', '/contact', 'contact_page', 'parking@tuw.example',
            '<p>Operated by TUW.</p><p>Locatie: Technische Universiteit Wolkendam <a href="mailto:parking@tuw.example">E-mail</a></p>', null, 'contact_context'];
        yield 'partner heading' => ['school.example', '/contact', 'contact_page', 'info@example.org',
            '<p>School is onderdeel van Stichting Example.</p><section><h2>Partner</h2><div><p><a href="mailto:info@example.org">info@example.org</a></p></div></section>', null, 'contact_context'];
        yield 'customer quote' => ['school.example', '/contact', 'contact_page', 'info@example.org',
            '<p>School is onderdeel van Stichting Example.</p><p>Klant: info@example.org</p>', null, 'contact_context'];
        yield 'freemail' => ['school.example', '/contact', 'contact_page', 'r2-carrier-school-fixture@gmail.com',
            '<p>School is onderdeel van Stichting Gmail.</p><p>r2-carrier-school-fixture@gmail.com</p>', null, 'freemail'];
        yield 'mailbox without carrier evidence' => ['school.example', '/contact', 'contact_page', 'info@example.org',
            '<p>Our contact: info@example.org</p>', null, 'no_carrier_evidence'];
        yield 'unrelated domain named as carrier' => ['school.example', '/contact', 'contact_page', 'info@example.org',
            '<p>School is onderdeel van Stichting Other.</p><p>info@example.org</p>', null, 'no_carrier_evidence'];
        yield 'unrelated school named in evidence' => ['school.example', '/contact', 'contact_page', 'info@example.org',
            '<p>Another School is onderdeel van Stichting Example.</p><p>info@example.org</p>', null, 'no_carrier_evidence'];
        yield 'owner name without role' => ['maanlak.example', '/contact', 'contact_page', 'info@matsvanvoorbeeld.example',
            '<p>Motorspuiterij Mats van Voorbeeld</p><p>info@matsvanvoorbeeld.example</p>', null, 'no_carrier_evidence'];
        yield 'own page without contact or imprint type' => ['school.example', '/about', 'operator_page', 'info@example.org',
            '<p>School is onderdeel van Stichting Example.</p><p>info@example.org</p>', null, 'no_own_contact_page'];
    }

    public function testGermanAndEnglishOperatorBlocksForSchoolBoardAndOwner(): void
    {
        $html = '<title>Contact | Sint Maan Baptist</title><p>Schoolbestuur: Wolkenvest.</p><p>sintmaanbaptist@wolkenvest.example</p>';
        $owner = '<title>Contact | Wolkenautoschade</title><p>Eigenaar: Mats van Voorbeeld</p><p>info@matsvanvoorbeeld.example</p>';
        foreach ([
            [$html, 'sintmaanbaptist.example', 'sintmaanbaptist@wolkenvest.example', 'Guten Tag an das Team von Wolkenvest,', 'Dear Wolkenvest team,',
                'Ihre Adresse als Kontakt von Wolkenvest, dem Schulträger von Sint Maan Baptist, nennt.',
                'as the contact of Wolkenvest, the school board of Sint Maan Baptist.', false],
            [$owner, 'wolkenautoschade.example', 'info@matsvanvoorbeeld.example', 'Guten Tag Mats van Voorbeeld,', 'Dear Mats van Voorbeeld,',
                'Ihre Adresse als Kontakt von Mats van Voorbeeld, dem Inhaber von Wolkenautoschade, nennt.',
                'as the contact of Mats van Voorbeeld, the owner of Wolkenautoschade.', true],
        ] as [$body, $host, $address, $deGreeting, $enGreeting, $deReason, $enReason, $person]) {
            $url = 'https://'.$host.'/contact';
            $page = $this->page($url, $body);
            $origin = CarrierMailbox::assess($host, $address, $url, 'contact_page', $page['evidence'][$address]['quote'], $page)['origin'];
            foreach (['de'=>[$deGreeting, $deReason], 'en'=>[$enGreeting, $enReason]] as $language => [$greeting, $reason]) {
                $values = EmailWritingBlocks::values('Site Operator', $host, '', ['language'=>$language, 'recipient'=>$address, 'origin'=>$origin]);
                self::assertSame($greeting, $values['{salutation}']);
                self::assertStringContainsString($reason, $values['{contact_reason}']);
                self::assertArrayNotHasKey(EmailWritingBlocks::THIRD_PARTY, $values);
                self::assertSame($person, isset($values[EmailWritingBlocks::PERSON]));
            }
        }
    }

    #[TestWith(['<a href="mailto:office@example.net">E-Mail</a>'])]
    #[TestWith(['office@example.net'])]
    public function testAgencyHeadingIsSavedWhenTheShortQuoteOmitsIt(string $mailbox): void
    {
        $host = 'school.example';
        $address = 'office@example.net';
        $url = 'https://'.$host.'/contact';
        $page = $this->page($url, '<section><h2>Webdesign</h2><p>'.str_repeat('Studio Example ', 40).$mailbox.'</p></section>');
        $quote = $page['evidence'][$address]['quote'];
        self::assertStringNotContainsString('Webdesign', $quote);

        $contact = CarrierMailbox::fromPage($host, ['channel'=>'email', 'value'=>$address, 'quote'=>$quote, 'contact_block'=>true],
            $url, 'contact_page', $page);
        self::assertSame('agency_credit', $contact['carrier']['exclusion']);
        self::assertStringStartsWith('Webdesign', $contact['carrier']['evidence']);
        self::assertFalse(ContactSourceEvidence::ownForeignContactBlock($host, $address, $contact,
            ['source'=>$url, 'metadata'=>['local_page'=>'contact_page']], 'security_txt'));
    }

    public function testCarrierPreviewRereadsLegacyPageWithoutChangingTheDatabase(): void
    {
        $path = APP_TEST_ROOT.'/carrier-preview.sqlite';
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>$path]);
        $db->executeStatement('CREATE TABLE domain (id TEXT, hostname TEXT)');
        $db->executeStatement('CREATE TABLE finding (id TEXT, domain_id TEXT)');
        $db->executeStatement('CREATE TABLE disclosure_stage_run (id TEXT, finding_id TEXT, reason TEXT, details TEXT)');
        $db->executeStatement('CREATE TABLE contact_discovery (id TEXT, finding_id TEXT, provider TEXT, result TEXT, fetched_at TEXT)');
        $db->insert('domain', ['id'=>'d1', 'hostname'=>'school.example']);
        $db->insert('finding', ['id'=>'f1', 'domain_id'=>'d1']);
        $db->insert('disclosure_stage_run', ['id'=>'r1', 'finding_id'=>'f1', 'reason'=>'contact_decision',
            'details'=>'{"contactChoice":{"issue":"contact_choice_foreign"},"research":{"security_txt":"a1"}}']);
        $db->insert('contact_discovery', ['id'=>'a1', 'finding_id'=>'f1', 'provider'=>'security_txt', 'fetched_at'=>'2026-11-25',
            'result'=>'{"status":"found","source":"https://school.example/contact","metadata":{"local_page":"contact_page"},"contacts":[{"channel":"email","value":"school@maan.example"}]}']);
        $db->close();
        $before = hash_file('sha256', $path);
        $http = new MockHttpClient(new MockResponse('<p>School is onderdeel van Stichting MAAN.</p><p>school@maan.example</p>',
            ['response_headers'=>['Content-Type: text/html']]));
        $tester = new CommandTester(new DisclosureCarrierPreviewCommand(new PublishedContactPage($http)));
        self::assertSame(0, $tester->execute(['--database'=>$path, '--format'=>'json']));
        $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $report['runs']);
        self::assertSame(1, $report['usable']);
        self::assertSame(1, $report['usable_runs']);
        self::assertSame('Stichting MAAN', $report['mailboxes'][0]['carrier']);
        self::assertSame('School is onderdeel van Stichting MAAN.', $report['mailboxes'][0]['evidence']);
        self::assertNull($report['mailboxes'][0]['exclusion']);
        self::assertSame($before, hash_file('sha256', $path));
    }

    private function page(string $url, string $html): array
    {
        $http = new MockHttpClient(new MockResponse('<html>'.$html.'</html>', ['response_headers'=>['Content-Type: text/html']]));
        return (new PublishedContactPage($http))->read($url);
    }
}
