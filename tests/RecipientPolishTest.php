<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\ContactOrigin;
use App\Service\EmailLint\EmailBlockLint;
use App\Service\EmailPreparationService;
use App\Service\EmailWritingBlocks;
use App\Service\EmailWritingProfileService;
use App\Service\PublishedContactPage;
use App\Service\WriterProse;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class RecipientPolishTest extends TestCase
{
    #[TestWith(['Shop', 'shop.falkenpfad.invalid', 'en', 'Dear shop.falkenpfad.invalid team,'])]
    #[TestWith(['Army Shop', 'falkenpfad.invalid', 'en', 'Dear falkenpfad.invalid team,'])]
    #[TestWith(['Nebelwald', 'nebelwald.falkenpfad.invalid', 'en', 'Dear nebelwald.falkenpfad.invalid team,'])]
    #[TestWith(['Nebelwald', 'falkenpfad.invalid', 'en', 'Dear falkenpfad.invalid team,', '/nebel-wald.html'])]
    #[TestWith(['Falkenpfad Sim', 'falkenpfad.invalid', 'en', 'Dear Falkenpfad Simklubb team,', '', 'Operator: Falkenpfad Simklubb'])]
    #[TestWith(['Falkenpfad Sim', 'falkenpfad.invalid', 'en', 'Dear falkenpfad.invalid team,', '', 'Operator: Falkenpfad Simklubb for questions'])]
    #[TestWith(['Falkenpfad Sim', 'falkenpfad.invalid', 'en', 'Dear Falkenpfad Sim team,', '', 'Operator: Falkenpfad Sim | Partner: Falkenpfad Simklubb'])]
    #[TestWith(['Silberpfad', 'silberpfad.example', 'en', 'Dear Silberpfad team,', '', 'Händler: Silberpfad Handel | Agentur: Silberpfad Medien'])]
    #[TestWith(['Deutsche Nebelwald Gesellschaft e.V.', 'falkenpfad.invalid', 'de', 'Guten Tag an das Team von falkenpfad.invalid,'])]
    #[TestWith(['Fiktive Gesellschaft e.V.', 'falkenpfad.invalid', 'de', 'Guten Tag an das Team von falkenpfad.invalid,'])]
    #[TestWith(['Nebelwald Gesellschaft e.V.', 'falkenpfad.invalid', 'de', 'Guten Tag an das Team der Nebelwald Gesellschaft e.V.,'])]
    #[TestWith(['Falkenpfad Versandhaus', 'falkenpfad.invalid', 'de', 'Guten Tag an das Team von falkenpfad.invalid,'])]
    #[TestWith(['KIESEL', 'falkenpfad.invalid', 'de', 'Guten Tag an das Team von KIESEL,'])]
    public function testSalutationGuardLeavesOperatorAvailableForOtherBlocks(string $name, string $host, string $language, string $salutation,
        string $path = '', string $quote = ''): void
    {
        $values = EmailWritingBlocks::values($name, $host, '', [EmailWritingBlocks::RECIPIENT_POLISH=>true, 'language'=>$language,
            'pagePath'=>$path, 'nameEvidence'=>$quote]);
        self::assertSame($salutation, $values['{salutation}']);
        self::assertSame($name, $values['{operator}']);
    }

    public function testPartnerTitleCannotBecomeTheApprovedSalutation(): void
    {
        $host = 'silberpfad.example';
        $values = EmailWritingBlocks::values($host, $host, '', [EmailWritingBlocks::RECIPIENT_POLISH=>true, 'language'=>'en',
            'recipient'=>'office@'.$host, 'source'=>'https://'.$host.'/impressum', 'pageTitle'=>'Silberpfad | Partner: Silberpfad Handel']);
        self::assertSame('Dear silberpfad.example team,', $values['{salutation}']);
        $draft = ['body'=>"Dear Silberpfad Handel team,\n\nThe form is affected."];
        $context = ['writerRules'=>true, 'languageDecision'=>[], 'expectedSalutation'=>$values['{salutation}'], 'expectedReason'=>'',
            'needsForwarding'=>false, 'caseMembers'=>[], 'bundleSections'=>[], 'technical'=>null, 'sharedBlocks'=>[]];
        self::assertContains('ANREDE', array_column((new EmailBlockLint())->inspect($draft, $context), 'rule'));
    }

    #[TestWith(['Site Name'])]
    #[TestWith(['Your Company GmbH'])]
    #[TestWith(['Copyright YourBrand'])]
    #[TestWith(['YourBrand'])]
    #[TestWith(['© 2026 Werkstatt'])]
    #[TestWith(['Lorem Ipsum GmbH'])]
    #[TestWith(['Adverteren Reviews Contact Kavel Maan B.V.'])]
    #[TestWith(['Home | Werkstatt | Contact'])]
    #[TestWith(['Platform Navigation'])]
    #[TestWith(['The New'])]
    #[TestWith(['N'])]
    #[TestWith(['Home'])]
    #[TestWith(['Contact'])]
    #[TestWith(['Reviews'])]
    #[TestWith(['Pension', 'de'])]
    #[TestWith(['Hotel', 'de'])]
    #[TestWith(['Shop', 'de'])]
    public function testSalutationRejectsLabelsEvenInOrganisationFields(string $name, string $language = 'en'): void
    {
        $host = 'www.example.com';
        $values = EmailWritingBlocks::values($host, $host, '', [EmailWritingBlocks::RECIPIENT_POLISH=>true, 'language'=>$language,
            'recipient'=>'office@example.com', 'origin'=>['url'=>'https://example.com/contact', 'type'=>'contact_page', 'operator'=>$name, 'siteName'=>$name]]);
        $expected = $language === 'de' ? 'Guten Tag an das Team von example.com,' : 'Dear example.com team,';
        self::assertSame($expected, $values['{salutation}']);
    }

    #[TestWith([['operator'=>'Kavel Maan B.V.'], 'en', 'Dear Kavel Maan B.V. team,'])]
    #[TestWith([['operator'=>'Kavel Maan B.V.'], 'de', 'Guten Tag an das Team von Kavel Maan B.V.,'])]
    #[TestWith([['legalName'=>'Werkstatt GmbH', 'operator'=>'Site Name'], 'de', 'Guten Tag an das Team der Werkstatt GmbH,'])]
    #[TestWith([['operator'=>'Nimbus Parcel Sweden AB'], 'en', 'Dear Nimbus Parcel Sweden AB team,'])]
    #[TestWith([['operator'=>'Nimbus Parcel Sweden AB'], 'de', 'Guten Tag an das Team von Nimbus Parcel Sweden AB,'])]
    #[TestWith([['operator'=>'Your Company', 'siteName'=>'KIESEL'], 'de', 'Guten Tag an das Team von KIESEL,'])]
    #[TestWith([['siteName'=>'7Q'], 'en', 'Dear 7Q team,'])]
    #[TestWith([['operator'=>'A & B GmbH'], 'de', 'Guten Tag an das Team der A & B GmbH,'])]
    #[TestWith([['operator'=>'Hotel Silberpfad'], 'en', 'Dear Hotel Silberpfad team,'])]
    #[TestWith([['operator'=>'Agenzia Hostess Lunavia S.L.'], 'de', 'Guten Tag an das Team von Agenzia Hostess Lunavia S.L.,'])]
    #[TestWith([['operator'=>'Lille Marketing SARL'], 'en', 'Dear Lille Marketing SARL team,'])]
    #[TestWith([['operator'=>'Nordlicht AS'], 'de', 'Guten Tag an das Team von Nordlicht AS,'])]
    #[TestWith([['operator'=>'Falkenpfad Oy'], 'de', 'Guten Tag an das Team von Falkenpfad Oy,'])]
    #[TestWith([['operator'=>'Deutsche Nebelwald Gesellschaft e.V.'], 'de', 'Guten Tag an das Team der Deutschen Nebelwald Gesellschaft e.V.,'])]
    #[TestWith([['operator'=>'Agentur Nordlicht Team'], 'de', 'Guten Tag an das Agentur Nordlicht Team,'])]
    #[TestWith([['operator'=>'The Workshop Ltd.'], 'en', 'Dear The Workshop Ltd. team,'])]
    public function testSalutationAcceptsPublishedNames(array $identity, string $language, string $expected): void
    {
        $host = 'example.com';
        $values = EmailWritingBlocks::values($host, $host, '', [EmailWritingBlocks::RECIPIENT_POLISH=>true, 'language'=>$language,
            'recipient'=>'office@'.$host, 'origin'=>$identity + ['url'=>'https://'.$host.'/impressum', 'type'=>'imprint']]);
        self::assertSame($expected, $values['{salutation}']);
    }

    #[TestWith(['yourbrand.example', 'en', ['operator'=>'YourBrand'], 'Dear YourBrand team,'])]
    #[TestWith(['yourbrand.example', 'en', ['operator'=>'Copyright YourBrand'], 'Dear yourbrand.example team,'])]
    #[TestWith(['www.nieuwwolkenwonenwolkendam.example', 'en', ['operator'=>'Nieuw Wolkenwonen Wolkendam'], 'Dear Nieuw Wolkenwonen Wolkendam team,'])]
    #[TestWith(['www.nieuwwolkenwonenwolkendam.example', 'en', ['operator'=>'Nieuw Wolkenwonen'], 'Dear nieuwwolkenwonenwolkendam.example team,'])]
    #[TestWith(['www.molnbysalpina.example', 'en', ['operator'=>'Molnbys Alpina Klubb'], 'Dear Molnbys Alpina Klubb team,'])]
    #[TestWith(['www.molnbysalpina.example', 'en', ['operator'=>'Molnby Alpina Klubb'], 'Dear molnbysalpina.example team,'])]
    #[TestWith(['www.akademie-wolkendorf.example', 'de', ['operator'=>'Katholische Akademie Wolkendorf'], 'Guten Tag an das Team der Katholischen Akademie Wolkendorf,'])]
    #[TestWith(['www.akademie-wolkendorf.example', 'de', ['operator'=>'Akademie Wolkendorf'], 'Guten Tag an das Team von akademie-wolkendorf.example,'])]
    #[TestWith(['www.kavelmaan.example', 'en', ['operator'=>'Kavel Maan B.V.'], 'Dear Kavel Maan B.V. team,'])]
    #[TestWith(['www.kavelmaan.example', 'en', ['operator'=>'Adverteren Reviews Contact Kavel Maan B.V.'], 'Dear kavelmaan.example team,'])]
    #[TestWith(['thelunaratelier.example', 'en', ['operator'=>'The Lunar Atelier'], 'Dear Lunar Atelier team,'])]
    #[TestWith(['thelunaratelier.example', 'en', ['operator'=>'The Lunar'], 'Dear thelunaratelier.example team,'])]
    #[TestWith(['maane-rejser.example', 'en', ['operator'=>'Måne Rejser ApS'], 'Dear Måne Rejser ApS team,'])]
    #[TestWith(['lunaviateam.example', 'en', ['operator'=>'Lunavia Team'], 'Dear Lunavia Team,'])]
    #[TestWith(['lunmodels.example', 'en', ['operator'=>'LuN Models'], 'Dear LuN Models team,'])]
    #[TestWith(['lunmodels.example', 'en', ['operator'=>'Agenzia Hostess Lunavia'], 'Dear lunmodels.example team,'])]
    #[TestWith(['luneduca.example', 'en', ['operator'=>'Luneduca'], 'Dear Luneduca team,'])]
    #[TestWith(['luneduca.example', 'en', ['operator'=>'Site Name'], 'Dear luneduca.example team,'])]
    #[TestWith(['wolken-pension.example', 'de', ['operator'=>'Pension'], 'Guten Tag an das Team von wolken-pension.example,'])]
    #[TestWith(['test.example', 'de', [], 'Guten Tag an das Team von test.example,'])]
    #[TestWith(['deltaworks.example', 'en', [], 'Dear Delta Works team,', 'Delta Works'])]
    #[TestWith(['test.example', 'en', ['legalName'=>'North & South Ltd.'], 'Dear North & South Ltd. team,'])]
    #[TestWith(['test.example', 'de', ['legalName'=>'Nordlicht Team'], 'Guten Tag an das Nordlicht Team,'])]
    public function testSalutationMatchesReviewCases(string $host, string $language, array $identity, string $expected, string $title = ''): void
    {
        foreach ([false, true] as $polish) {
            $values = EmailWritingBlocks::values($host, $host, '', ['language'=>$language, 'pageTitle'=>$title,
                'recipient'=>'office@'.preg_replace('/^www\./', '', $host), EmailWritingBlocks::RECIPIENT_POLISH=>$polish,
                'origin'=>$identity + ['url'=>'https://'.$host.'/contact', 'type'=>'contact_page']]);
            self::assertSame($expected, $values['{salutation}'], 'recipientPolish='.($polish ? 'true' : 'false'));
        }
    }

    public function testPublishedSiteNameCanUseAShorterSpellingThanTheHost(): void
    {
        $host = 'nieuwwolkenwonenwolkendam.example';
        $values = EmailWritingBlocks::values($host, $host, '', ['language'=>'en', EmailWritingBlocks::RECIPIENT_POLISH=>true,
            'origin'=>['url'=>'https://'.$host.'/contact', 'type'=>'contact_page', 'operator'=>'Nieuw Wolkenwonen', 'siteName'=>'Nieuw Wolkenwonen']]);
        self::assertSame('Dear Nieuw Wolkenwonen team,', $values['{salutation}']);
    }

    #[TestWith(['Lunavia Team', 'en', 'Dear Lunavia Team,'])]
    #[TestWith(['Lunavia Team', 'de', 'Guten Tag an das Lunavia Team,'])]
    #[TestWith(['Lunavia team', 'en', 'Dear Lunavia team,'])]
    #[TestWith(['Lunavia Teams', 'en', 'Dear Lunavia Teams,'])]
    #[TestWith(['Lunavia équipe', 'en', 'Dear Lunavia équipe,'])]
    #[TestWith(['Lunavia Equipo', 'en', 'Dear Lunavia Equipo,'])]
    #[TestWith(['Team der Werkstatt', 'de', 'Guten Tag an das Team der Werkstatt,'])]
    #[TestWith(['Steam', 'en', 'Dear Steam team,'])]
    public function testExistingTeamNameIsRenderedOnce(string $name, string $language, string $expected): void
    {
        foreach ([false, true] as $polish) {
            $values = EmailWritingBlocks::values($name, 'example.com', '', ['language'=>$language, EmailWritingBlocks::RECIPIENT_POLISH=>$polish]);
            self::assertSame($expected, $values['{salutation}']);
        }
    }

    #[TestWith(['Agenzia Hostess Lunavia', 'en', [], '', 'Dear example.com team,'])]
    #[TestWith(['Agenzia Hostess Lunavia', 'de', ['operator'=>'Agenzia Hostess Lunavia'], '', 'Guten Tag an das Team von example.com,'])]
    #[TestWith(['Akademie Wolkendorf', 'de', ['operator'=>'Akademie Wolkendorf'], 'Webdesign: Akademie Wolkendorf', 'Guten Tag an das Team von example.com,'])]
    #[TestWith(['Akademie Wolkendorf', 'de', [], 'Betreiber: Akademie Wolkendorf', 'Guten Tag an das Team der Akademie Wolkendorf,'])]
    #[TestWith(['Agenzia Hostess Lunavia', 'en', [], 'Operatore: Agenzia Hostess Lunavia', 'Dear Agenzia Hostess Lunavia team,'])]
    #[TestWith(['Agenzia Hostess Lunavia', 'de', ['legalName'=>'Agenzia Hostess Lunavia'], '', 'Guten Tag an das Team von Agenzia Hostess Lunavia,'])]
    public function testDescriptiveSiteNameRequiresOperatorEvidence(string $name, string $language, array $identity, string $quote, string $expected): void
    {
        foreach ([false, true] as $polish) {
            $values = EmailWritingBlocks::values('example.com', 'example.com', '', [EmailWritingBlocks::RECIPIENT_POLISH=>$polish,
                'language'=>$language, 'pageTitle'=>$name, 'nameEvidence'=>$quote,
                'origin'=>$identity + ['url'=>'https://example.com/impressum', 'type'=>'imprint', 'siteName'=>$name, 'brand'=>$name]]);
            self::assertSame($expected, $values['{salutation}']);
        }
    }

    public function testMarketingTitleThatSpellsTheHostStillRequiresOperatorEvidence(): void
    {
        $host = 'akademie-schwerte.example';
        foreach ([false, true] as $polish) {
            $values = EmailWritingBlocks::values($host, $host, '', [EmailWritingBlocks::RECIPIENT_POLISH=>$polish,
                'language'=>'de', 'pageTitle'=>'Akademie Wolkendorf | Seminare und Schulungen']);
            self::assertSame('Guten Tag an das Team von akademie-schwerte.example,', $values['{salutation}']);
        }
    }

    #[TestWith([[], [], 'Dear calalunavia.example team,'])]
    #[TestWith([[], ['siteName'=>'Cala Lunavia'], 'Dear Cala Lunavia team,'])]
    #[TestWith([['operator'=>'Example Travel B.V.'], [], 'Dear Example Travel B.V. team,'])]
    #[TestWith([['imprintProvider'=>['Colofon', 'Example Travel B.V., Register 12345678']], [], 'Dear Example Travel B.V. team,'])]
    #[TestWith([[], ['siteName'=>'Agenzia Hostess Lunavia'], 'Dear calalunavia.example team,'])]
    #[TestWith([['imprintProvider'=>['Impressum', 'Agenzia Hostess Lunavia']], ['siteName'=>'Agenzia Hostess Lunavia'], 'Dear Agenzia Hostess Lunavia team,'])]
    #[TestWith([['imprintProvider'=>['Impressum', 'Betreiber: Akademie Wolkendorf']], ['siteName'=>'Akademie Wolkendorf'], 'Dear Akademie Wolkendorf team,'])]
    public function testSalutationUsesPublishedSiteNameOrImprintInsteadOfHomeTitle(array $imprint, array $home, string $expected): void
    {
        $host = 'calalunavia.example';
        $source = 'https://'.$host.'/impressum';
        $recipient = 'office@'.$host;
        $origin = ContactOrigin::forFinding($this->createStub(Connection::class), 'fixture',
            static fn (string $url): array => $url === $source ? $imprint : $home + ['title'=>'Cala Lunavia'],
            ['source'=>$source, 'destination'=>$recipient, 'provenance'=>'{}'], selectedPublicationOnly: true);
        foreach ([false, true] as $guardJunkNames) {
            $values = EmailWritingBlocks::values($host, $host, '', [EmailWritingBlocks::RECIPIENT_POLISH=>true,
                EmailWritingBlocks::TEMPLATE_V3=>$guardJunkNames, 'language'=>'en', 'recipient'=>$recipient, 'origin'=>$origin, 'pageTitle'=>'Cala Lunavia']);
            self::assertSame($expected, $values['{salutation}']);
            self::assertArrayNotHasKey(EmailWritingBlocks::PERSON, $values);
        }
    }

    #[TestWith(['Cargo Workshop', 'Dear Cargo Workshop team,', 'Dear Cargo Workshop team,'])]
    #[TestWith(['Welcome', 'Dear Welcome team,', 'Dear cargoworkshop.example team,'])]
    public function testHandoffSalutationUsesStoredImprintOperator(string $operator, string $legacy, string $guarded): void
    {
        $host = 'cargoworkshop.example';
        $recipient = 'office@'.$host;
        $db = $this->createStub(Connection::class);
        $db->method('fetchAssociative')->willReturn(['source'=>'https://'.$host.'/impressum', 'destination'=>$recipient,
            'provenance'=>'{"provider":"page_read","attempt_id":"fixture"}']);
        $db->method('fetchOne')->willReturn(json_encode(['metadata'=>['operator'=>$operator]], JSON_THROW_ON_ERROR));
        $origin = ContactOrigin::forFinding($db, 'fixture', selectedPublicationOnly: true);
        self::assertSame($operator, $origin['operator']);

        $basis = ['language'=>'en', 'technical'=>'Affected website: '.$host, 'selected_findings'=>[], 'caseMembers'=>[],
            'contactDecision'=>['routes'=>[]], 'emailContact'=>['destination'=>$recipient, 'relation'=>'direct']];
        $service = (new \ReflectionClass(EmailPreparationService::class))->newInstanceWithoutConstructor();
        self::assertSame($legacy, $service->roundBlockValues($basis, null, $origin)['{salutation}']);
        self::assertSame($guarded, $service->roundBlockValues($basis, null, $origin, guardJunkNames: true)['{salutation}']);
    }

    #[TestWith(['Site Name', 'Organisation: Site Name', 'Dear agent.example.com team,'])]
    #[TestWith(['Example Studio', null, 'Dear example.com team,'])]
    #[TestWith(['Example Studio', 'Webdesign: Example Studio', 'Dear Example Studio team,'])]
    #[TestWith(['Lunavia Team', 'Webdesign: Lunavia Team', 'Dear Lunavia Team,'])]
    public function testForeignMailboxNameRequiresPublishedEvidence(string $name, ?string $evidence, string $expected): void
    {
        $host = 'werkstatt.example';
        $values = EmailWritingBlocks::values($host, $host, '', [EmailWritingBlocks::RECIPIENT_POLISH=>true, 'language'=>'en',
            'recipient'=>'office@agent.example.com', 'origin'=>['url'=>'https://'.$host.'/contact', 'type'=>'contact_page',
                'mailboxOrg'=>$name, 'mailboxEvidence'=>$evidence]]);
        self::assertSame($expected, $values['{salutation}']);
    }

    #[TestWith(['en', 'r2-office-fixture@mx.gmail.com', 'Dear mx.gmail.com team,', 'Dear shop.example.be team,'])]
    #[TestWith(['de', 'r2-office-fixture@skynet.be', 'Guten Tag an das Team von skynet.be,', 'Guten Tag an das Team von shop.example.be,'])]
    #[TestWith(['en', 'office@mx.agency.example', 'Dear mx.agency.example team,', 'Dear mx.agency.example team,'])]
    public function testForeignMailboxHostFallbackUsesSiteForFreeMail(string $language, string $recipient, string $legacy, string $expected): void
    {
        $host = 'www.shop.example.be';
        $case = [EmailWritingBlocks::RECIPIENT_POLISH=>true, 'language'=>$language, 'recipient'=>$recipient, 'relation'=>'third_party',
            'origin'=>['type'=>'contact_page', 'mailboxOrg'=>'Site Name', 'mailboxEvidence'=>'Organisation: Site Name']];
        self::assertSame($legacy, EmailWritingBlocks::values($host, $host, '', $case)['{salutation}']);
        $values = EmailWritingBlocks::values($host, $host, '', $case + [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SITE_SALUTATION]);
        self::assertSame($expected, $values['{salutation}']);
    }

    #[TestWith(['Telefon: 030 000000'])]
    #[TestWith(['Stand: 2026'])]
    #[TestWith(['Werkstraße 12'])]
    public function testPublishedContactQuoteExcludesNumericLinesBeforeTheName(string $precedingLine): void
    {
        $quote = $precedingLine."\nWerkstatt GmbH, office@werkstatt.invalid";
        self::assertSame('Werkstatt GmbH', PublishedContactPage::legalName($quote));
    }

    #[TestWith(['en', 'werkstatt.example', false, 'office@werkstatt.example', 'Your security.txt lists this address for security reports.'])]
    #[TestWith(['de', 'zentrale.example', false, 'office@zentrale.example', 'Die security.txt von zentrale.example nennt diese Adresse für Sicherheitsmeldungen.'])]
    #[TestWith(['en', 'security.zentrale.example', false, 'office@zentrale.example', 'The security.txt of security.zentrale.example lists this address for vulnerability reports.'])]
    #[TestWith(['en', 'werkstatt.invalid', false, 'office@werkstatt.example', 'The security.txt of werkstatt.invalid lists this address for vulnerability reports.'])]
    #[TestWith(['de', 'werkstatt.example', false, 'office@zentrale.example', 'Die security.txt von werkstatt.example nennt diese Adresse für Sicherheitsmeldungen.'])]
    #[TestWith(['en', 'werkstatt.example', false, 'office@werkstattbedarf.example', 'The security.txt of werkstatt.example lists this address for vulnerability reports.'])]
    #[TestWith(['de', 'werkstatt.example', false, 'office@werkstatt.invalid', 'Die security.txt von werkstatt.example nennt diese Adresse für Sicherheitsmeldungen.'])]
    #[TestWith(['de', 'zentrale.example', true, 'office@zentrale.example', 'Die security.txt von werkstatt.example verweist auf die security.txt von zentrale.example. Die dortige Datei nennt diese Adresse für Sicherheitsmeldungen.'])]
    #[TestWith(['en', 'zentrale.example', true, 'office@zentrale.example', 'The security.txt of werkstatt.example refers to the security.txt of zentrale.example, which lists this address for vulnerability reports.'])]
    public function testSecurityTxtNamesItsSource(string $language, string $sourceHost, bool $redirect, string $recipient, string $expected): void
    {
        $host = 'werkstatt.example';
        $path = '/.well-known/security.txt';
        $url = 'https://'.$sourceHost.$path;
        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(json_encode(['source'=>$url, 'contacts'=>[['value'=>$recipient]],
            'metadata'=>$redirect ? ['redirected_from'=>'https://'.$host.$path] : []], JSON_THROW_ON_ERROR));
        $origin = ContactOrigin::forFinding($db, 'fixture', selection: ['source'=>$url, 'destination'=>$recipient,
            'provenance'=>'{"provider":"security_txt","attempt_id":"fixture"}'], selectedPublicationOnly: true);
        $values = EmailWritingBlocks::values($host, $host, '', [EmailWritingBlocks::RECIPIENT_POLISH=>true, 'language'=>$language,
            'recipient'=>$recipient, 'origin'=>$origin, 'routes'=>[['source'=>$url, 'purpose'=>'security']]]);
        self::assertSame($expected, $values['{contact_reason}']);
    }

    #[TestWith(['kontakt.werkstatt.co.uk', 'office@mail.werkstatt.co.uk', 'Your contact page'])]
    #[TestWith(['kontakt.werkstattbedarf.co.uk', 'office@mail.werkstatt.co.uk', 'The contact page on kontakt.werkstattbedarf.co.uk'])]
    #[TestWith(['kontakt.werkstatt.co.uk', 'office@mail.werkstatt.example', 'The contact page on kontakt.werkstatt.co.uk'])]
    public function testContactPagePossessiveRequiresMatchingRegistrableDomains(string $sourceHost, string $recipient, string $expected): void
    {
        $host = 'www.werkstatt.co.uk';
        $source = 'https://'.$sourceHost.'/contact';
        $values = EmailWritingBlocks::values($host, $host, '', [EmailWritingBlocks::RECIPIENT_POLISH=>true, 'language'=>'en',
            'recipient'=>$recipient, 'source'=>$source, 'routes'=>[['source'=>$source, 'purpose'=>'security']]]);
        self::assertStringStartsWith($expected.' lists this address', $values['{contact_reason}']);
    }

    public function testTheBundleRetainsBothSourcesAndBothProofLines(): void
    {
        $host = 'falkenpfad.invalid';
        $component = ['label'=>'Cross-Site Scripting', 'certainty'=>'confirmed'];
        $service = (new \ReflectionClass(EmailPreparationService::class))->newInstanceWithoutConstructor();
        $technicalBlocks = new \ReflectionMethod($service, 'technicalBlocks');
        $proofs = ['https://'.$host.'/eins?q=%2B&q=a+b#First', 'https://'.$host.'/zwei?q=%2b&q=a+b#Second'];
        $cases = [];
        foreach ($proofs as $index => $proof) {
            $cases[] = ['reference'=>'case-'.($index + 1), 'host'=>$host, 'operator'=>'', 'components'=>[$component], 'parameters'=>[],
                'technicalBlocks'=>$technicalBlocks->invoke($service, $host, ['xss_confirmed'], $proof, 'en', [], false)];
        }
        $copy = EmailPreparationService::bundleText($cases, 'en', false, polish: true);
        $values = EmailWritingBlocks::values($host, $host, '', [EmailWritingBlocks::RECIPIENT_POLISH=>true, 'language'=>'en',
            'bundleSites'=>[$host], 'memberCount'=>2, 'routes'=>[
                ['source'=>'https://'.$host.'/kontakt', 'purpose'=>'press'],
                ['source'=>'https://'.$host.'/.well-known/security.txt', 'purpose'=>'security'],
            ]]);
        self::assertSame('Your contact page lists this address with the published role “press”. Your security.txt lists this address for security reports.', $values['{contact_reason}']);
        $body = EmailWritingBlocks::renderRevision([
            'language'=>'en', 'bundleSites'=>[$host], 'bundleExternal'=>false, 'caseMembers'=>$cases,
            'selected_findings'=>[$component], 'technical'=>$copy['technical'], 'bundleOutline'=>$copy['outline'],
            'bundleMemberCount'=>$copy['bundleMemberCount'],
        ], [], [EmailWritingBlocks::RECIPIENT_POLISH=>true, 'blockValues'=>$values], new EmailWritingProfileService($this->createStub(Connection::class)))['body'];
        self::assertStringContainsString('I found two cross-site scripting vulnerabilities on '.$host.' and would like to report them to you confidentially.', $body);
        self::assertStringContainsString($values['{contact_reason}'], $body);
        self::assertDoesNotMatchRegularExpression('/^Site:/m', $body);
        self::assertSame(1, substr_count($body, 'Opening each proof-of-concept URL below caused JavaScript to run in the browser'));
        self::assertStringNotContainsString('message box', $body);
        self::assertStringNotContainsString('confirmed.', $body);
        self::assertSame($proofs, array_values(array_filter(explode("\n", $body), static fn (string $line): bool => in_array($line, $proofs, true))));
    }

    #[TestWith(['en', 'Please review this note. Hello again.', 'Thank you.', 'writer_salutation'])]
    #[TestWith(['de', 'Ich möchte Ihnen einen Hinweis geben.', 'Vielen Dank. Sportliche Grüße,', 'writer_sign_off'])]
    #[TestWith(['en', 'The issue affects the parameter “danke”.', 'Thank you. Happy Holidays!', 'writer_sign_off'])]
    #[TestWith(['de', 'Ich möchte Ihnen einen Hinweis geben.', 'Vielen Dank. Please let me know if you have questions.', 'writer_language'])]
    #[TestWith(['en', 'The issue affects the parameter “danke”.', 'Merci pour votre réponse.', 'writer_language'])]
    #[TestWith(['en', 'The issue affects the parameter “danke”.', 'Thank you.', null])]
    #[TestWith(['en', 'As regards the contact form, I found an issue.', 'Thank you.', null])]
    #[TestWith(['en', 'I have one question, as regards the contact form.', 'Thank you.', null])]
    #[TestWith(['en', 'With regards to the contact form, I found an issue.', 'Thank you.', null])]
    #[TestWith(['en', 'I found an issue with regards to the contact form.', 'Thank you.', null])]
    #[TestWith(['en', 'I found an issue.', 'Thank you again and kind regards,', 'writer_sign_off'])]
    #[TestWith(['en', 'I found an issue.', 'Thanks and regards,', 'writer_sign_off'])]
    #[TestWith(['de', 'Bei der Prüfung ist mir etwas aufgefallen.', 'Vielen Dank und Gruß,', 'writer_sign_off'])]
    #[TestWith(['de', 'Bei der Prüfung ist mir etwas aufgefallen.', 'Looking forward to hearing back.', 'writer_language'])]
    #[TestWith(['en', 'I found an issue.', "Thank you.\nCheers,", 'writer_sign_off'])]
    #[TestWith(['en', 'I found an issue.', 'Herzlichen Dank.', 'writer_language'])]
    #[TestWith(['en', 'I found an issue.', 'Je reste disponible.', 'writer_language'])]
    #[TestWith(['de', 'Bei der Prüfung ist mir etwas aufgefallen.', 'Questions welcome.', 'writer_language'])]
    #[TestWith(['en', 'I found an issue.', 'Ik blijf beschikbaar.', 'writer_language'])]
    #[TestWith(['de', 'Bei der Prüfung ist mir etwas aufgefallen.', 'Frågor välkomna.', 'writer_language'])]
    #[TestWith(['de', 'Bei der Prüfung ist mir etwas aufgefallen.', 'Vorab herzlichen Dank.', null])]
    public function testProseChecksEverySentence(string $language, string $opening, string $closing, ?string $problem): void
    {
        self::assertSame($problem, WriterProse::problem(compact('opening', 'closing'), $language, false));
    }

    #[TestWith(['The page "/kontakt" at https://falkenpfad.invalid/kontakt lists this address.'])]
    #[TestWith(['On the page “https://falkenpfad.invalid/kontakt” this address is listed.'])]
    #[TestWith(['Auf der Seite „https://falkenpfad.invalid/kontakt“ steht diese Adresse.'])]
    public function testUrlLintAddsWarningsWithoutReplacingExistingChecks(string $reason): void
    {
        $hits = (new EmailBlockLint())->inspect(['subject'=>'', 'body'=>"Security observation on falkenpfad.invalid.\n\n$reason"]);
        self::assertSame(['S01', 'N01', 'N02'], array_column($hits, 'rule'));
        self::assertSame(['error', 'warning', 'warning'], array_column($hits, 'severity'));
        self::assertSame(['ROLLE', 'ROLLE'], array_column(array_slice($hits, 1), 'check_id'));
        self::assertSame(['code_core', 'code_core'], array_column(array_slice($hits, 1), 'source'));
    }

    public function testContactReasonLintUsesTheFinalBody(): void
    {
        $statement = 'I found an issue on falkenpfad.invalid.';
        $reason = 'The security.txt of falkenpfad.invalid lists this address for vulnerability reports.';
        $draft = ['body'=>"$statement\n\nYour security.txt lists this address for security reports."];
        $context = ['host'=>'falkenpfad.invalid', 'intro'=>compact('statement', 'reason'), 'writerRules'=>true, 'languageDecision'=>[],
            'expectedSalutation'=>'', 'expectedReason'=>$reason, 'needsForwarding'=>false, 'caseMembers'=>[], 'bundleSections'=>[],
            'technical'=>null, 'sharedBlocks'=>[]];
        $rules = array_column((new EmailBlockLint())->inspect($draft, $context), 'rule');
        self::assertContains('ROLLE', $rules);
        self::assertNotContains('K01', $rules);
    }
}
