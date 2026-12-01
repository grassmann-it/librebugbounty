<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\ContactOrigin;
use App\Service\EmailWritingBlocks;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ContactOriginTest extends TestCase
{
    public function testSelectedRouteCarriesItsCheckedPageRoleAndOperator(): void
    {
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
        $db->executeStatement('CREATE TABLE finding_contact_route (finding_id TEXT PRIMARY KEY, destination TEXT, source TEXT, provenance TEXT)');
        $db->executeStatement('CREATE TABLE contact_discovery (id TEXT PRIMARY KEY, finding_id TEXT, provider TEXT, result TEXT, fetched_at TEXT)');
        $db->insert('contact_discovery', ['id'=>'a1', 'finding_id'=>'f1', 'result'=>json_encode(['status'=>'found', 'source'=>'https://site.example/impressum',
            'contacts'=>[['channel'=>'email', 'value'=>'other@x.example'], ['channel'=>'email', 'value'=>'Web@Agency.example',
                'ai_web'=>['source'=>'https://site.example/impressum', 'operator'=>'Beispiel GmbH', 'role'=>'Webentwicklung', 'quote'=>'Beispiel GmbH · Web@Agency.example']]]])]);
        $db->insert('finding_contact_route', ['finding_id'=>'f1', 'destination'=>'web@agency.example', 'source'=>'https://site.example/impressum',
            'provenance'=>json_encode(['origin'=>'suggestion', 'provider'=>'ai_web', 'attempt_id'=>'a1'])]);
        self::assertSame(['url'=>'https://site.example/impressum', 'type'=>'imprint', 'provider'=>'ai_web', 'role'=>'Webentwicklung', 'operator'=>'Beispiel GmbH'],
            ContactOrigin::forFinding($db, 'f1'));

        $db->insert('contact_discovery', ['id'=>'a3', 'finding_id'=>'f3', 'provider'=>'ai_web', 'fetched_at'=>'2026-11-27 01:00:00',
            'result'=>json_encode(['status'=>'found', 'contacts'=>[], 'metadata'=>['operators'=>[['name'=>'The Cloud Loom', 'source'=>'https://shop.example/about']]]])]);
        $db->insert('contact_discovery', ['id'=>'a4', 'finding_id'=>'f3', 'provider'=>'security_txt', 'fetched_at'=>'2026-11-27 01:00:00',
            'result'=>json_encode(['status'=>'found', 'source'=>'https://shop.example/contact', 'contacts'=>[['channel'=>'email', 'value'=>'info@shop.example']], 'metadata'=>['local_page'=>'contact_page']])]);
        $db->insert('finding_contact_route', ['finding_id'=>'f3', 'destination'=>'info@shop.example', 'source'=>'https://shop.example/contact',
            'provenance'=>json_encode(['origin'=>'suggestion', 'provider'=>'published_page', 'attempt_id'=>'a4'])]);
        self::assertSame('The Cloud Loom', ContactOrigin::forFinding($db, 'f3')['operator'], 'The operator named by the web research carries over to a route from a page read.');

        $db->insert('finding_contact_route', ['finding_id'=>'f2', 'destination'=>'info@site.example', 'source'=>null, 'provenance'=>json_encode(['origin'=>'manual'])]);
        self::assertNull(ContactOrigin::forFinding($db, 'f2')['url'], 'A manual route without a source has no page to cite.');
        self::assertNull(ContactOrigin::forFinding($db, 'missing'));
    }

    #[TestWith(['Agenzia Hostess Lunavia · office@example.com', 'Dear example.com team,'])]
    #[TestWith(['Operatore: Agenzia Hostess Lunavia · office@example.com', 'Dear Agenzia Hostess Lunavia team,'])]
    public function testSelectedQuoteMustIdentifyADescriptiveNameAsTheOperator(string $quote, string $expected): void
    {
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
        $db->executeStatement('CREATE TABLE contact_discovery (id TEXT PRIMARY KEY, finding_id TEXT, result TEXT)');
        $source = 'https://example.com/contatti';
        $recipient = 'office@example.com';
        $db->insert('contact_discovery', ['id'=>'a1', 'finding_id'=>'f1', 'result'=>json_encode(['source'=>$source,
            'contacts'=>[['channel'=>'email', 'value'=>$recipient,
                'ai_web'=>['source'=>$source, 'operator'=>'Agenzia Hostess Lunavia', 'quote'=>$quote]]]])]);
        $origin = ContactOrigin::forFinding($db, 'f1', selection: ['destination'=>$recipient, 'source'=>$source,
            'provenance'=>json_encode(['provider'=>'ai_web', 'attempt_id'=>'a1'])], selectedPublicationOnly: true);

        $values = EmailWritingBlocks::values('example.com', 'example.com', '', ['language'=>'en', 'origin'=>$origin,
            'recipient'=>$recipient, EmailWritingBlocks::RECIPIENT_POLISH=>true]);
        self::assertSame($expected, $values['{salutation}']);
    }

    public function testProviderRoleTellsTheSitesProviderFromAnAgency(): void
    {
        self::assertSame(['provider', 'MAANWIEL webapplicaties'], ContactOrigin::providerRole('LUMEN Projectbeheer is een product van MAANWIEL webapplicaties uit Wolkendam.', 'MAANWIEL'));
        self::assertSame(['provider', 'Maanvink'], ContactOrigin::providerRole('Payroll a product of Maanvink.', 'Maanvink'));
        self::assertSame(['provider', 'MAANWIEL webapplicaties'], ContactOrigin::providerRole('een product van MAANWIEL webapplicaties Klantervaringen Contact', 'MAANWIEL'));
        self::assertSame(['provider', 'Muster Software'], ContactOrigin::providerRole('Das Portal wird betrieben von Muster Software aus Köln.', 'Muster'));
        self::assertSame(['provider', null], ContactOrigin::providerRole('Willkommen', 'Maanvink', ['Maanvink | Payrolling']));
        self::assertSame(['agency', null], ContactOrigin::providerRole('Webdesign by Cloudwig Digital Agency', 'Cloudwig'));
        self::assertSame(['agency', null], ContactOrigin::providerRole('Realisatie door Wolkenveer', 'Wolkenveer'));
        self::assertSame([null, null], ContactOrigin::providerRole('Contact info@agency.example', 'Agency'));
        self::assertSame(['parent', 'De Wolkense Zorgcentra'], ContactOrigin::providerRole('WolkenHof is onderdeel van De Wolkense Zorgcentra', 'De Wolkense Zorgcentra'));
        self::assertSame(['parent', 'Muster Holding'], ContactOrigin::providerRole('Ein Unternehmen der Muster Holding', 'Muster Holding'));
        self::assertSame(['parent', 'Example Group'], ContactOrigin::providerRole('This site is part of Example Group.', 'Example Group'));
        self::assertSame(['parent', 'De Wolkense Zorgcentra'], ContactOrigin::providerRole('Overzicht websites De Wolkense Zorgcentra', 'De Wolkense Zorgcentra'));
        self::assertSame(['provider', null], ContactOrigin::providerRole('© 2026 M-vakanties', 'M-vakanties'));
        self::assertSame(['provider', null], ContactOrigin::providerRole('M-vakanties KvK 00000000 Wolkenbos', 'M-vakanties'));
        self::assertSame(['provider', null], ContactOrigin::providerRole('', 'M-vakanties', ['Groepsaccommodaties Wolkenbos | M-vakanties']));
        self::assertSame(['agency', null], ContactOrigin::providerRole('Website door Maanveer IT. Webdesign: Maanveer IT', 'Maanveer IT'));
    }

    public function testFragmentFromAnImprintRereadCannotClearStoredNameAmbiguity(): void
    {
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
        $db->executeStatement('CREATE TABLE contact_discovery (id TEXT, finding_id TEXT, result TEXT)');
        $source = 'https://hotel.example/impressum';
        $recipient = 'post@hotel.example';
        $db->insert('contact_discovery', ['id'=>'a1', 'finding_id'=>'f1', 'result'=>json_encode([
            'source'=>$source, 'metadata'=>['site_names'=>['Hotel Beispiel']],
            'contacts'=>[['channel'=>'email', 'value'=>$recipient, 'quote'=>"Hotel Beispiel\nBetriebs GmbH"]],
        ], JSON_THROW_ON_ERROR)]);
        $selection = ['source'=>$source, 'destination'=>$recipient, 'provenance'=>'{"provider":"published_page","attempt_id":"a1"}'];
        $readPage = static fn (): array => ['salutationOperator'=>'Betriebs GmbH'];
        $origin = ContactOrigin::forFinding($db, 'f1', $readPage, selection: $selection,
            selectedPublicationOnly: true, guardOperatorNames: true);

        self::assertTrue($origin['operatorNameUnclear']);
        self::assertArrayNotHasKey('legalName', $origin);
    }
}
