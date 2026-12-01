<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\ContactOrigin;
use App\Service\DisclosureGrouping;
use App\Service\DisclosureStageQueue;
use App\Service\EmailLint\EmailBlockLint;
use App\Service\EmailLint\EmailLintContext;
use App\Service\EmailPreparationService;
use App\Service\EmailWritingBlocks;
use App\Service\EmailWritingProfileService;
use App\Service\FunctionEvidence;
use App\Service\ReportRoundAdapter;
use App\Service\ReportRoundCatalog;
use App\Service\ReportRoundService;
use App\Service\WriterCaseLocation;
use App\Service\WriterContactDecision;
use App\Service\WriterRules;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WriterRulesV2Test extends TestCase
{
    private const COMPONENT = ['label'=>'Cross-Site Scripting', 'certainty'=>'confirmed'];
    private const HOST = 'atelier.invalid';

    #[DataProvider('locations')]
    public function testRecordedLocationAndTheActualRenderedSentence(string $language, ?string $endpoint, ?string $path,
        string $wrongOpening, string $rule, array $controls = []): void
    {
        $location = WriterCaseLocation::resolve($endpoint === null ? null : self::HOST.$endpoint, 'URL-Pfad', $controls);
        self::assertSame($path, $location['path']);
        $member = self::member(self::HOST, 'wahl', $location, '[BELEG-A]', $controls);
        $right = WriterCaseLocation::opening(['wahl'], $path, $language);
        [$draft, $context] = self::renderSingle($member, $right, $language);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));

        $draft['body'] = str_replace($right, $wrongOpening, $draft['body']);
        $hits = (new EmailBlockLint())->inspect($draft, $context);
        self::assertContains($rule, array_column($hits, 'check_id'));
        $hit = array_values(array_filter($hits, static fn (array $hit): bool => $hit['check_id'] === $rule))[0];
        self::assertSame('mitglied-a', $hit['member']);
        self::assertSame('', $hit['quote']);
    }

    public static function locations(): iterable
    {
        yield 'fixed file in archive' => ['de', '/Archiv/Liste.html', '/Archiv/Liste.html',
            'Betroffen ist der URL-Parameter „wahl“ unter „/Archiv“.', 'ORT'];
        yield 'extensionless section with a trailing slash' => ['de', '/suche/nach-ort/', '/suche/nach-ort/',
            'Betroffen ist der URL-Parameter „wahl“ unter „/suche/nach-ort“.', 'ORT'];
        yield 'fixed file with hyphen and version' => ['en', '/v2/Forms/show-list2.php', '/v2/Forms/show-list2.php',
            'The issue affects the URL parameter “wahl” under “/v2/forms/show-list2.php”.', 'ORT'];
        yield 'fixed form target in a product section' => ['en', '/products/search.php', '/products/search.php',
            'The issue affects the URL parameter “wahl” under “/products”.', 'ORT', ['action'=>'/products/search.php']];
        yield 'relative form target in a product section' => ['en', '/products/search.php', '/products/search.php',
            'The issue affects the URL parameter “wahl” under “/products”.', 'ORT', ['action'=>'search.php']];
        yield 'relative form target with parent directory' => ['en', '/products/search.php', '/products/search.php',
            'The issue affects the URL parameter “wahl” under “/products”.', 'ORT', ['action'=>'../products/search.php']];
        yield 'different relative form target' => ['en', '/products/search.php', '/products',
            'The issue affects the URL parameter “wahl” under “/products/search.php”.', 'SLUG', ['action'=>'detail/search.php']];
        yield 'numeric object identifier in a form action' => ['de', '/records/42', '/records',
            'Betroffen ist der URL-Parameter „wahl“ unter „/records/42“.', 'SLUG', ['action'=>'/records/42']];
        yield 'variable article category' => ['en', '/categories/flowers', '/categories',
            'The issue affects the URL parameter “wahl” under “/categories/flowers”.', 'SLUG'];
        yield 'numeric object' => ['de', '/katalog/objekt/23', '/katalog/objekt',
            'Betroffen ist der URL-Parameter „wahl“ unter „/katalog/objekt/23“.', 'SLUG'];
        yield 'root search is not a home page' => ['en', '/', '/',
            'The issue affects the URL parameter “wahl” on the home page.', 'WURZEL'];
        yield 'script entry point is not a home page' => ['de', '/index.php', '/index.php',
            'Betroffen ist der URL-Parameter „wahl“ auf der Startseite.', 'WURZEL'];
        yield 'vague location in English' => ['en', '/catalog', '/catalog',
            'The issue affects the URL parameter “wahl” on a content page.', 'VAGE'];
        yield 'stable location in German' => ['de', '/anmeldung', '/anmeldung',
            'Betroffen ist der URL-Parameter „wahl“ auf einer Inhaltsseite.', 'VAGE'];
        yield 'neutral German path with action words' => ['de', '/newsletter/anmeldung', '/newsletter/anmeldung',
            'Betroffen ist die Newsletter-Anmeldung unter „/newsletter/anmeldung“ mit dem URL-Parameter „wahl“.', 'BELEG'];
        yield 'neutral English path with action words' => ['en', '/newsletter/unsubscribe', '/newsletter/unsubscribe',
            'The issue affects newsletter unsubscribe under “/newsletter/unsubscribe” via the URL parameter “wahl”.', 'BELEG'];
        yield 'neutral path with pagination word' => ['en', '/pagination', '/pagination',
            'The issue affects pagination under “/pagination” via the URL parameter “wahl”.', 'BELEG'];
        yield 'other parameter in English' => ['en', '/archiv', '/archiv',
            'The issue affects the URL parameter “ansicht” under “/archiv”.', 'BELEG'];
        yield 'other parameter in German' => ['de', '/medien', '/medien',
            'Betroffen ist der URL-Parameter „ansicht“ unter „/medien“.', 'BELEG'];
        yield 'subscribe with an adjacent unsubscribe form' => ['en', '/newsletter', '/newsletter',
            'The issue affects newsletter unsubscribe under “/newsletter” via the URL parameter “wahl”.', 'FORMULAR',
            ['action'=>'/newsletter','action_kind'=>'subscribe']];
        yield 'unsubscribe with an adjacent subscribe form' => ['de', '/newsletter', '/newsletter',
            'Betroffen ist die Newsletter-Anmeldung unter „/newsletter“ mit dem URL-Parameter „wahl“.', 'FORMULAR',
            ['action'=>'/newsletter','action_kind'=>'unsubscribe']];
    }

    #[TestWith(['en', '/catalog.php', false, 'The issue affects the parameter “wahl”.', true])]
    #[TestWith(['en', null, false, "The issue affects the parameter 'wahl'.", true])]
    #[TestWith(['de', '/suche', false, 'Betroffen ist der URL-Parameter „wahl“.', true])]
    #[TestWith(['en', '/catalog.php', false, 'The issue affects the parameter “wahl”. See under “/catalog.php”.', true])]
    #[TestWith(['en', '/catalog.php', false, 'The issue affects the parameter “wahl” under “/catalog.php”.', false])]
    #[TestWith(['de', '/suche', false, 'Betroffen ist der URL-Parameter „wahl“ unter „/suche“.', false])]
    #[TestWith(['en', '/', true, 'The issue affects the parameter “wahl” on the home page.', false])]
    #[TestWith(['de', '/', true, 'Betroffen ist der URL-Parameter „wahl“ auf der Startseite.', false])]
    public function testAffectedParameterSentenceRequiresItsLocation(string $language, ?string $path, bool $home, string $opening, bool $blocked): void
    {
        $member = self::member(self::HOST, 'wahl', ['path'=>$path], '[BELEG-A]');
        $member['homePage'] = $home;
        [$draft, $context] = self::renderSingle($member, $opening, $language);
        $hits = (new EmailBlockLint())->inspect($draft, $context);
        self::assertSame($blocked ? ['BELEG'] : [], array_column($hits, 'rule'));
        self::assertSame($blocked ? ['affected_location'] : [], array_column($hits, 'block'));
        self::assertSame($blocked ? ['error'] : [], array_column($hits, 'severity'));
    }

    public function testRelativeActionUsesTheObservedPagePath(): void
    {
        $html = '<form action="search.php"><input name="wahl" aria-label="Search"><button>Search</button></form>';
        $evidence = FunctionEvidence::extract($html, 'wahl', requireBoundAction: true);
        self::assertSame('search.php', $evidence['wahl']['action']);
        $location = WriterCaseLocation::resolve(self::HOST.'/products/search.php', 'URL-Pfad', $evidence['wahl'], '/products/landing.php');
        self::assertSame(['path'=>'/products/search.php','source'=>'form_target'], $location);
        $location = WriterCaseLocation::resolve(self::HOST.'/products/search.php', 'URL-Pfad', $evidence['wahl'], '/help/landing.php');
        self::assertSame(['path'=>'/products','source'=>'route_prefix','discarded'=>'/products/search.php'], $location);
    }

    public function testFormWithoutActionUsesOnlyTheObservedPagePath(): void
    {
        $path = '/products/search.php';
        $html = '<form><input name="wahl" type="search"><button>Search</button></form>';
        $control = FunctionEvidence::extract($html, 'wahl', requireBoundAction: true)['wahl'];
        $location = WriterCaseLocation::resolve(self::HOST.$path, 'URL-Pfad', $control, $path);
        self::assertSame(['path'=>$path, 'source'=>'form_target'], $location);
        self::assertSame('/products', WriterCaseLocation::resolve(self::HOST.$path, 'URL-Pfad', $control, '/products/other.php')['path']);

        $standalone = FunctionEvidence::extract('<input name="wahl" type="search">', 'wahl', requireBoundAction: true)['wahl'];
        self::assertSame('/products', WriterCaseLocation::resolve(self::HOST.$path, 'URL-Pfad', $standalone, $path)['path']);
        $invalid = FunctionEvidence::extract(str_replace('<form>', '<form action="http:">', $html), 'wahl', requireBoundAction: true)['wahl'];
        self::assertSame('/products', WriterCaseLocation::resolve(self::HOST.$path, 'URL-Pfad', $invalid, $path)['path']);

        $member = self::member(self::HOST, 'wahl', $location, '[BELEG-A]', $control);
        [$draft, $context] = self::renderSingle($member, WriterCaseLocation::opening(['wahl'], $path, 'de'), 'de');
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
    }

    #[DataProvider('reorderedParameters')]
    public function testParameterNamesCanPrecedeTheirLabel(string $language, string $opening): void
    {
        $member = self::member(self::HOST, 'wahl', ['path'=>'/suche'], '[BELEG-A]');
        [$draft, $context] = self::renderSingle($member, $opening, $language);
        $lint = new EmailBlockLint();
        self::assertSame([], $lint->inspect($draft, $context));
        $wrong = str_replace('wahl', 'Wahl', $opening);
        $draft['body'] = str_replace($opening, $wrong, $draft['body']);
        $context['opening'] = $wrong;
        self::assertSame(['BELEG'], array_column($lint->inspect($draft, $context), 'rule'));
    }

    public static function reorderedParameters(): iterable
    {
        yield 'German' => ['de', 'Unter „/suche“ ist „wahl“ der betroffene URL-Parameter.'];
        yield 'English' => ['en', 'At “/suche”, “wahl” is the affected URL parameter.'];
    }

    public function testOnlyTheMatchingVisibleFieldAndItsOwnSubmitActionAreEvidence(): void
    {
        $subscribe = '<form action="/newsletter"><input name="wahl" aria-label="Adresse"><button>Newsletter anmelden</button></form>';
        $unsubscribe = '<form action="/newsletter"><input name="abgang" aria-label="Adresse"><button>Newsletter abmelden</button></form>';
        $html = $subscribe.$unsubscribe.'<form><input type="hidden" name="intern"><input name="suche" type="search" aria-label="Produktsuche"></form>';
        $evidence = FunctionEvidence::extract($html, ['wahl', 'abgang', 'intern', 'suche', 'wiedergabe'], requireBoundAction: true);
        self::assertSame('subscribe', $evidence['wahl']['action_kind']);
        self::assertSame('unsubscribe', $evidence['abgang']['action_kind']);
        self::assertSame('products', $evidence['suche']['scope']);
        self::assertArrayNotHasKey('intern', $evidence);
        self::assertArrayNotHasKey('wiedergabe', $evidence);
        $sameNames = str_replace('abgang', 'wahl', $html);
        self::assertSame(['wahl'=>['ambiguous'=>true]], FunctionEvidence::extract($sameNames, 'wahl', requireBoundAction: true));
    }

    public function testAFormCanSupplyNewsletterContextWhenTheButtonOnlyNamesTheAction(): void
    {
        $form = '<form action="/newsletter"><input name="wahl" aria-label="Adresse"><button>Anmelden</button></form>';
        $evidence = FunctionEvidence::extract($form, 'wahl', requireBoundAction: true)['wahl'];
        self::assertSame('subscribe', $evidence['action_kind']);
        $conflict = str_replace('/newsletter', '/newsletter/unsubscribe', $form);
        self::assertSame(['ambiguous'=>true], FunctionEvidence::extract($conflict, 'wahl', requireBoundAction: true)['wahl']);
    }

    public function testPaginationRequiresTheNumberToChangeInTheSameRoute(): void
    {
        $sameNumber = '<a href="?seite=2&amp;sprache=de">Weiter</a><a href="?seite=2&amp;sprache=en">Next</a>';
        $differentNumber = '<a href="?seite=2&amp;sprache=de">Weiter</a><a href="?seite=3&amp;sprache=de">3</a>';
        self::assertEmpty(FunctionEvidence::extract($sameNumber, 'seite', requireBoundAction: true)['seite']['pagination'] ?? false);
        self::assertTrue(FunctionEvidence::extract($differentNumber, 'seite', requireBoundAction: true)['seite']['pagination']);
        $pageSize = str_replace('seite=', 'anzahl=', $differentNumber);
        self::assertEmpty(FunctionEvidence::extract($pageSize, 'anzahl', requireBoundAction: true)['anzahl']['pagination'] ?? false);
    }

    #[DataProvider('searchScopes')]
    public function testDocumentedScopeAndNeutralPathBothPass(string $label, string $scope, string $opening): void
    {
        $controls = FunctionEvidence::extract('<form action="/suche"><input name="wahl" type="search" aria-label="'.$label.'"></form>',
            'wahl', requireBoundAction: true);
        self::assertSame($scope, $controls['wahl']['scope']);
        $member = self::member(self::HOST, 'wahl', ['path'=>'/suche'], '[BELEG-A]', $controls['wahl']);
        foreach ([$opening, WriterCaseLocation::opening(['wahl'], '/suche', 'de')] as $text) {
            [$draft, $context] = self::renderSingle($member, $text, 'de');
            self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
        }
    }

    public static function searchScopes(): iterable
    {
        yield 'products' => ['Produktsuche', 'products', 'Betroffen ist die Produktsuche unter „/suche“ mit dem URL-Parameter „wahl“.'];
        yield 'archive' => ['Archivsuche', 'archive', 'Betroffen ist die Archivsuche unter „/suche“ mit dem URL-Parameter „wahl“.'];
    }

    #[DataProvider('languages')]
    public function testLanguageFollowsTheSelectedRoute(array $routes, string $configured, string $expected, bool $conflict = false): void
    {
        $choice = WriterContactDecision::language($routes, $configured);
        self::assertSame($expected, $choice['language']);
        self::assertSame($conflict, $choice['conflict'] ?? false);
    }

    public static function languages(): iterable
    {
        yield 'security.txt lists only English' => [[['preferences'=>['EN-GB'], 'contactLanguage'=>'de']], 'de', 'en'];
        yield 'French appearance with only DE EN profiles' => [[['preferences'=>[], 'contactLanguage'=>'fr-CH']], 'de', 'en'];
        yield 'German operator on a different domain' => [[['preferences'=>[], 'contactLanguage'=>'de']], 'en', 'de'];
        yield 'supported operator language wins within preferences' => [[['preferences'=>['de', 'en'], 'contactLanguage'=>'en']], 'de', 'en'];
        yield 'unsupported explicit preference' => [[['preferences'=>['fr']]], 'en', 'en', true];
        yield 'incompatible bundle preferences' => [[['preferences'=>['de']], ['preferences'=>['en']]], 'en', 'en', true];
    }

    public function testOnlyTheChosenPublishedSourceSuppliesPreferences(): void
    {
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
        $db->executeStatement('CREATE TABLE finding_contact_route (finding_id, revision, destination, source, provenance, person)');
        $db->executeStatement('CREATE TABLE contact_discovery (id, finding_id, result, provider, fetched_at)');
        $address = 'meldung@atelier.invalid';
        $source = 'https://atelier.invalid/.well-known/security.txt';
        $db->insert('contact_discovery', ['id'=>'auswahl-a', 'finding_id'=>'mitglied-a', 'provider'=>'security_txt', 'fetched_at'=>1,
            'result'=>ReportRoundCatalog::json(['source'=>$source, 'contacts'=>[['channel'=>'email','value'=>$address]], 'languages'=>['en']])]);
        $db->insert('finding_contact_route', ['finding_id'=>'mitglied-a', 'revision'=>'auswahl-a', 'destination'=>$address,
            'source'=>$source, 'provenance'=>ReportRoundCatalog::json(['provider'=>'security_txt','attempt_id'=>'auswahl-a'])]);
        $route = ['destination'=>$address, 'revision'=>'auswahl-a'];
        $decision = WriterContactDecision::forRoute($db, 'mitglied-a', self::HOST, $route, 'de');
        self::assertSame(['en'], $decision['preferences']);
        $db->update('finding_contact_route', ['source'=>'https://atelier.invalid/kontakt'], ['finding_id'=>'mitglied-a']);
        $decision = WriterContactDecision::forRoute($db, 'mitglied-a', self::HOST, $route, 'de');
        self::assertSame([], $decision['preferences']);
    }

    #[DataProvider('identities')]
    public function testBoundSalutationRoleAndForwarding(array $origin, string $recipient, string $relation, string $salutation): void
    {
        $route = ['source'=>$origin['url'], 'purpose'=>$origin['role'] ?? ''];
        $values = EmailWritingBlocks::values(self::HOST, self::HOST, 'Befund', [
            'language'=>'de', 'recipient'=>$recipient, 'origin'=>$origin, 'relation'=>$relation, 'routes'=>[$route], 'components'=>[self::COMPONENT],
        ]);
        self::assertSame($salutation, $values['{salutation}']);
        $member = self::member(self::HOST, 'wahl', ['path'=>'/form'], '[BELEG-A]');
        [$draft, $context] = self::renderSingle($member, WriterCaseLocation::opening(['wahl'], '/form', 'de'), 'de', $values);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));

        $draft['body'] = str_replace($salutation, 'Guten Tag Team Falsch,', $draft['body']);
        self::assertContains('ANREDE', array_column((new EmailBlockLint())->inspect($draft, $context), 'rule'));
    }

    public static function identities(): iterable
    {
        $origin = ['url'=>'https://atelier.invalid/kontakt', 'type'=>'contact_page'];
        yield 'documented person' => [$origin + ['person'=>'Herr Beispiel'], 'meldung@atelier.invalid', 'direct', 'Guten Tag Herr Beispiel,'];
        yield 'published brand with digit' => [$origin + ['operator'=>'Musterwerk 7'], 'meldung@atelier.invalid', 'direct', 'Guten Tag an das Team von Musterwerk 7,'];
        yield 'published legal name with an ampersand' => [$origin + ['operator'=>'A & B GmbH', 'brand'=>'Musterwerk'], 'meldung@atelier.invalid',
            'direct', 'Guten Tag an das Team der A & B GmbH,'];
        yield 'third-party office keeps the same perspective' => [$origin + ['operator'=>'Musterwerk', 'mailboxOrg'=>'Geschäftsstelle', 'role'=>'örtliche Geschäftsstelle'],
            'meldung@traeger.invalid', 'third_party', 'Guten Tag an das Team von Geschäftsstelle,'];
    }

    public function testAnAgencyPublishedOnTheOperatorsPageOverridesADirectRoute(): void
    {
        $source = 'https://atelier.invalid/kontakt';
        [$role] = ContactOrigin::providerRole('Webdesign: Studio Nord', 'Studio Nord');
        $origin = ['url'=>$source, 'type'=>'contact_page', 'operator'=>'Musterwerk', 'mailboxOrg'=>'Studio Nord', 'mailboxRole'=>$role];
        $values = EmailWritingBlocks::values('Musterwerk', self::HOST, 'Befund', [
            'language'=>'de', 'recipient'=>'meldung@studionord.invalid', 'origin'=>$origin, 'relation'=>'direct',
            'routes'=>[['source'=>$source, 'purpose'=>'Webdesign']], 'components'=>[self::COMPONENT],
        ]);
        self::assertSame('Guten Tag an das Team von Studio Nord,', $values['{salutation}']);
        self::assertArrayHasKey(EmailWritingBlocks::THIRD_PARTY, $values);
        self::assertStringContainsString('auf der Website', $values['{statement}']);
        $member = self::member(self::HOST, 'wahl', ['path'=>'/form'], '[BELEG-A]');
        [$draft, $context] = self::renderSingle($member, WriterCaseLocation::opening(['wahl'], '/form', 'de'), 'de', $values);
        self::assertSame(1, $context['needsForwarding']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
    }

    public function testDirectEnglishSecurityTxtReasonPassesEnforceWithoutProfileBlocks(): void
    {
        $source = 'https://atelier.invalid/.well-known/security.txt';
        $values = EmailWritingBlocks::values('Atelier', self::HOST, 'Finding', [
            'language'=>'en', 'recipient'=>'security@atelier.invalid', 'source'=>$source, 'relation'=>'direct',
            'routes'=>[['source'=>$source, 'purpose'=>'security', 'publishedSecurityTxt'=>true]], 'components'=>[self::COMPONENT],
        ]);
        self::assertStringContainsString('"', $values['{contact_reason}']);
        $member = self::member(self::HOST, 'wahl', ['path'=>'/form'], '[BELEG-A]');
        [$draft, $context] = self::renderSingle($member, WriterCaseLocation::opening(['wahl'], '/form', 'en'), 'en', $values);
        self::assertStringContainsString('“/.well-known/security.txt”', $draft['body']);
        $draft['lintContext'] = $context;
        $queue = (new \ReflectionClass(DisclosureStageQueue::class))->newInstanceWithoutConstructor();
        $lint = new \ReflectionMethod($queue, 'lintDraft');
        $details = [];
        self::assertFalse($lint->invokeArgs($queue, [&$details, 'enforce', $draft, 'reviewed-hash']));
        $draft['body'] = str_replace('for security reports', 'for general inquiries', $draft['body']);
        self::assertTrue($lint->invokeArgs($queue, [&$details, 'enforce', $draft, 'reviewed-hash']));
        self::assertContains('ROLLE', array_column((new EmailBlockLint())->inspect($draft, $context), 'rule'));
    }

    #[DataProvider('standardSalutations')]
    public function testStandardSalutationPassesEnforceInItsSelectedLanguage(string $language, bool $person): void
    {
        $values = ['{salutation}'=>$language === 'de' ? 'Guten Tag,' : 'Hello,', '{statement}'=>'', '{contact_reason}'=>''];
        if ($person) $values[EmailWritingBlocks::PERSON] = '1';
        $request = $language === 'de' ? 'Bitte leiten Sie diesen Hinweis weiter.' : 'Could you forward this note?';
        $blocks = [];
        foreach (['de', 'en'] as $lang) {
            $teamText = $lang === 'de' ? 'Bitte leiten Sie diesen Hinweis weiter.' : 'Could you forward this note?';
            $blocks[] = ['name'=>'salutation_'.$lang, 'position'=>'start', 'text'=>"{salutation}\n\n".$teamText];
            $blocks[] = ['name'=>'salutation_person_'.$lang, 'position'=>'start', 'text'=>'{salutation}'];
        }
        $path = '/products/search.php';
        $controls = FunctionEvidence::extract('<form action="'.$path.'"><input name="wahl" aria-label="Search"><button>Search</button></form>',
            ['wahl'], requireBoundAction: true, scopeHost: self::HOST);
        $location = WriterCaseLocation::resolve(self::HOST.$path, null, $controls['wahl']);
        self::assertSame(['path'=>$path, 'source'=>'form_target'], $location);
        $member = self::member(self::HOST, 'wahl', $location, '[BELEG-A]', $controls['wahl']);
        [$draft, $context] = self::renderSingle($member, WriterCaseLocation::opening(['wahl'], $path, $language), $language, $values, $blocks);
        self::assertSame((int) !$person, $context['needsForwarding']);
        $draft['lintContext'] = $context;
        $queue = (new \ReflectionClass(DisclosureStageQueue::class))->newInstanceWithoutConstructor();
        $lint = new \ReflectionMethod($queue, 'lintDraft');
        $details = [];
        self::assertFalse($lint->invokeArgs($queue, [&$details, 'enforce', $draft, 'reviewed-hash']));

        $draft['body'] = $person ? $draft['body']."\n\n".$request : str_replace($request, '', $draft['body']);
        self::assertTrue($lint->invokeArgs($queue, [&$details, 'enforce', $draft, 'reviewed-hash']));
        self::assertContains('PERSPEKTIVE', array_column((new EmailBlockLint())->inspect($draft, $context), 'check_id'));
    }

    public static function standardSalutations(): iterable
    {
        yield 'German team' => ['de', false];
        yield 'German person' => ['de', true];
        yield 'English team' => ['en', false];
        yield 'English person' => ['en', true];
    }

    #[DataProvider('contactRoles')]
    public function testARequiredContactReasonNamesThePublicationAndTheRole(array $origin, string $recipient, string $relation, string $phrase): void
    {
        $route = ['source'=>$origin['url'], 'purpose'=>$origin['role']];
        $values = EmailWritingBlocks::values(self::HOST, self::HOST, 'Befund', [
            'language'=>'en', 'recipient'=>$recipient, 'origin'=>$origin, 'relation'=>$relation, 'routes'=>[$route], 'components'=>[self::COMPONENT],
        ]);
        self::assertStringContainsString($phrase, $values['{contact_reason}']);
        $member = self::member(self::HOST, 'wahl', ['path'=>'/form'], '[BELEG-A]');
        [$draft, $context] = self::renderSingle($member, WriterCaseLocation::opening(['wahl'], '/form', 'en'), 'en', $values);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
        $draft['body'] = str_replace($values['{contact_reason}'], '', $draft['body']);
        self::assertContains('ROLLE', array_column((new EmailBlockLint())->inspect($draft, $context), 'rule'));
        if ($relation === 'third_party') {
            $draft['body'] = str_replace('Please forward this report to the responsible team.', '', $draft['body']);
            self::assertContains('PERSPEKTIVE', array_column((new EmailBlockLint())->inspect($draft, $context), 'rule'));
        }
    }

    public static function contactRoles(): iterable
    {
        $page = ['url'=>'https://atelier.invalid/contact','type'=>'contact_page'];
        yield 'role mailbox with published abuse purpose' => [$page + ['role'=>'abuse'], 'abuse@atelier.invalid', 'direct', 'for abuse reports'];
        yield 'technical route published by a local office' => [$page + ['role'=>'technical contact', 'mailboxOrg'=>'Betriebsteam'],
            'technik@gruppe.invalid', 'third_party', 'Betriebsteam'];
        yield 'same operator on a different mailbox domain' => [$page + ['role'=>'operator', 'operator'=>'Musterwerk', 'mailboxRole'=>'provider',
            'mailboxOrg'=>'Musterwerk'], 'meldung@musterwerk.invalid', 'direct', 'Musterwerk'];
    }

    public function testDocumentedSeatIsSeparateFromPageLanguage(): void
    {
        self::assertSame('fr', WriterContactDecision::pageLanguage('<html lang="fr-CH"><title>Atelier Exemple</title></html>'));
        self::assertSame('CZ', ContactOrigin::seat('Musterwerk a.s., Praha, Česko', includeOtherCountries: true));
        self::assertNull(ContactOrigin::seat('Musterwerk | Österreich | Česko', includeOtherCountries: true));
    }

    #[DataProvider('seats')]
    public function testSecurityTxtLinkUsesTheOperatorSeat(string $country, string $language, string $badLink): void
    {
        $member = self::member(self::HOST, 'wahl', ['path'=>'/form'], '[BELEG-A]');
        [$draft, $context] = self::renderSingle($member, WriterCaseLocation::opening(['wahl'], '/form', $language), $language);
        $draft['body'] .= "\n\n".$badLink;
        self::assertContains('T02', array_column((new EmailBlockLint())->inspect($draft, ['operatorCountry'=>$country] + $context), 'rule'));
        self::assertNotContains('T02', array_column((new EmailBlockLint())->inspect($draft, $context), 'rule'));
        self::assertContains('T01', array_column((new EmailBlockLint())->inspect($draft, ['publishedSecurityTxt'=>true] + $context), 'rule'));
    }

    public static function seats(): iterable
    {
        yield 'Czech operator gets international guide in German' => ['CZ', 'de', EmailWritingBlocks::BSI_ORIGIN];
        yield 'German operator gets BSI guide in English' => ['DE', 'en', EmailWritingBlocks::INTERNATIONAL_SECURITY_TXT];
    }

    #[DataProvider('bundleCounts')]
    public function testEverySelectedMemberIsRenderedAndEvidenceStaysBound(string $thirdHost, int $hostCount): void
    {
        [$draft, $context] = self::renderBundle($thirdHost);
        self::assertCount($hostCount, $context['bundleSites']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));

        $missing = $draft;
        $missing['body'] = str_replace("[BELEG-B]\n\n", '', $missing['body']);
        $hits = (new EmailBlockLint())->inspect($missing, $context);
        self::assertContains('mitglied-b', array_column($hits, 'member'));
        self::assertStringNotContainsString('[BELEG-', ReportRoundCatalog::json($hits));

        $swapped = $draft;
        $swapped['body'] = strtr($swapped['body'], ['[BELEG-A]'=>'[BELEG-B]', '[BELEG-B]'=>'[BELEG-A]']);
        self::assertContains('ABDECKUNG', array_column((new EmailBlockLint())->inspect($swapped, $context), 'rule'));

        $duplicated = $draft;
        $duplicated['body'] = str_replace('Gemeinsame Erklärung.', "Gemeinsame Erklärung.\n\nGemeinsame Erklärung.", $draft['body']);
        self::assertContains('shared_blocks', array_column((new EmailBlockLint())->inspect($duplicated, $context), 'block'));
        self::assertSame($draft, self::renderBundle($thirdHost)[0]);

        $selected = ['members'=>['mitglied-b'=>'hash', 'mitglied-c'=>'hash']];
        self::assertTrue(DisclosureStageQueue::matchesWriterSelection($selected, 'mitglied-a', array_keys($context['caseMembers'])));
        $selected['members']['mitglied-d'] = 'hash';
        self::assertFalse(DisclosureStageQueue::matchesWriterSelection($selected, 'mitglied-a', array_keys($context['caseMembers'])));
    }

    public static function bundleCounts(): iterable
    {
        yield 'three cases at the same host' => [self::HOST, 1];
        yield 'three cases with two distinct hosts' => ['zweig.invalid', 2];
    }

    #[DataProvider('platformCases')]
    public function testEachPlatformMemberMustBeInTheConfirmedScope(array $hosts, ?string $platform, ?string $hold): void
    {
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
        $db->executeStatement('CREATE TABLE setting (id, value)');
        $db->executeStatement('CREATE TABLE domain (hostname)');
        $db->insert('setting', ['id'=>'stages.platform_domains', 'value'=>'plattform.invalid,handel.invalid']);
        $status = DisclosureGrouping::platformStatus($db, $hosts);
        self::assertSame($platform, $status['platform']);
        self::assertSame($hold, $status['hold']);
    }

    public static function platformCases(): iterable
    {
        yield 'two groups at one club platform' => [['nord.plattform.invalid','sued.plattform.invalid'], 'plattform.invalid', null];
        yield 'three tenants at their shop platform' => [['a.handel.invalid','b.handel.invalid','c.handel.invalid'], 'handel.invalid', null];
        yield 'one host outside the shared responsibility' => [['nord.plattform.invalid','fremd.invalid'], null, 'platform_mixed_group'];
    }

    public function testMatchingLegalNamesAcrossSitesNeedARegistryBinding(): void
    {
        $a = ['domain'=>'nord.invalid','name'=>'musterwerk','nameTokens'=>['musterwerk'], 'operator'=>null,'operatorBasis'=>null,'conflicting'=>false];
        $b = ['domain'=>'sued.invalid'] + $a;
        self::assertFalse(DisclosureGrouping::sameOperator($a, $b));
        self::assertTrue(DisclosureGrouping::sameOperator(['operator'=>'register-eintrag-a'] + $a, ['operator'=>'register-eintrag-a'] + $b));
    }

    public function testHistoricalContextRetainsItsFrozenRenderingAndInput(): void
    {
        $basis = ['selected_findings'=>[self::COMPONENT], 'language'=>'en', 'technical'=>'[BELEG-A]',
            'finding_analysis'=>['endpoint'=>'atelier.invalid/archiv', 'parameter'=>['wahl']]];
        $json = ReportRoundCatalog::json($basis);
        $round = ['basis'=>$json, 'basis_hash'=>hash('sha256', $json),
            'editorial_context'=>ReportRoundCatalog::json(['technical'=>"[BELEG-A]\n[BELEG-B]"])];
        $renderBasis = ReportRoundService::withEditorialTechnical($basis, $round);
        self::assertSame("[BELEG-A]\n[BELEG-B]", $renderBasis['technical']);
        self::assertSame($round['basis_hash'], hash('sha256', ReportRoundCatalog::json($basis)));
        $input = ReportRoundService::modelInput($basis);
        self::assertArrayNotHasKey('writer_rules', $input);
        self::assertSame('/archiv', $input['finding_analysis']['parameter_location']);
    }

    #[DataProvider('profiles')]
    public function testWriterRevisionManualPromptAndReviewUseTheSameContract(string $model, bool $good): void
    {
        $member = self::member(self::HOST, 'wahl', ['path'=>'/Archiv/Liste.html'], '[BELEG-A]');
        $input = ReportRoundService::modelInput(['writerRules'=>WriterRules::VERSION, 'language'=>'en',
            'caseMembers'=>['mitglied-a'=>$member], 'selected_findings'=>[self::COMPONENT]]);
        self::assertStringNotContainsString('[BELEG-A]', ReportRoundCatalog::json($input));
        $profile = ['id'=>$model, 'model'=>$model, 'output'=>512, 'context'=>8192, 'price'=>null,
            'connection'=>['enabled'=>true,'endpoint'=>'https://schreiber.invalid/chat/completions','protocol'=>'chat-completions'],
            'prompts'=>['writer'=>'Please keep the prose short.']];
        $opening = WriterCaseLocation::opening(['wahl'], $good ? '/Archiv/Liste.html' : '/Archiv', 'en');
        $result = ['subject'=>'Notice', 'opening'=>$opening, 'closing'=>'Thank you.'];
        $body = ['model'=>$model, 'choices'=>[['finish_reason'=>'stop', 'message'=>[
            'role'=>'assistant', 'content'=>ReportRoundCatalog::json($result),
        ]]]];
        $response = static fn (): MockResponse => new MockResponse(ReportRoundCatalog::json($body));
        $http = new MockHttpClient([$response(), $response()]);
        $adapter = new ReportRoundAdapter($http);

        foreach (['writer', 'revision'] as $kind) {
            $system = ReportRoundAdapter::withFindingAnalysis(ReportRoundAdapter::profileInstruction($profile, $kind), $kind, true, writerRules: true);
            self::assertStringContainsString(WriterRules::AFFECTED_SENTENCE, $system);
            self::assertLessThan(strpos($system, ReportRoundAdapter::STYLE_SEPARATOR), strpos($system, WriterRules::AFFECTED_SENTENCE));
            $outcome = $adapter->execute($profile, $kind, $system, $input);
            self::assertSame('done', $outcome['state']);
            self::assertSame($opening, $outcome['result']['opening']);
        }
        $manual = ReportRoundService::manualPrompt($input, [
            'instruction'=>ReportRoundAdapter::instruction('writer'), 'program'=>'fixture', 'model'=>$model, 'generation'=>'test', 'roleModel'=>$model,
        ]);
        self::assertStringContainsString(WriterRules::AFFECTED_SENTENCE, $manual['instruction']);
        self::assertStringContainsString(WriterRules::AFFECTED_SENTENCE, ReportRoundAdapter::disclosureReviewInstruction(writerRules: true));

        [$draft, $context] = self::renderSingle($member, $outcome['result']['opening'], 'en');
        $draft['lintContext'] = $context;
        $queue = (new \ReflectionClass(DisclosureStageQueue::class))->newInstanceWithoutConstructor();
        $lint = new \ReflectionMethod($queue, 'lintDraft');
        $details = [];
        self::assertFalse($lint->invokeArgs($queue, [&$details, 'dry_run', $draft, 'reviewed-hash']));
        self::assertSame($good ? [] : ['ORT'], array_column($details['lintDryRun'], 'rule'));
        self::assertSame(!$good, $lint->invokeArgs($queue, [&$details, 'enforce', $draft, 'reviewed-hash']));
        self::assertSame('reviewed-hash', $details['lintReviewHash']);
    }

    public static function profiles(): iterable
    {
        foreach (['sol', 'terra', 'glm', 'kimi'] as $model) {
            yield $model.' valid' => [$model, true];
            yield $model.' stale path' => [$model, false];
        }
    }

    private static function member(string $host, string $parameter, array $location, string $token, array $control = []): array
    {
        return ['host'=>$host, 'components'=>[self::COMPONENT], 'parameters'=>[$parameter], 'path'=>$location['path'],
            'locations'=>[$parameter=>$location], 'functionEvidence'=>$control ? [$parameter=>$control] : [],
            'proofSha256'=>hash('sha256', $token), 'requiresParameter'=>true, 'homePage'=>false];
    }

    private static function renderSingle(array $member, string $opening, string $language, array $values = [], array $blocks = []): array
    {
        $values += ['{salutation}'=>$language === 'de' ? 'Guten Tag,' : 'Hello,', '{contact_reason}'=>''];
        $heading = $language === 'de' ? 'Betroffene Website: ' : 'Affected website: ';
        $basis = ['language'=>$language, 'technical'=>$heading.$member['host']."\n\n[BELEG-A]",
            'contactDecision'=>['language'=>$language], 'caseMembers'=>['mitglied-a'=>$member], 'writerRules'=>WriterRules::VERSION,
            'selected_findings'=>$member['components'], 'emailContact'=>['relation'=>isset($values[EmailWritingBlocks::THIRD_PARTY]) ? 'third_party' : 'direct']];
        $draft = ['opening'=>$opening, 'closing'=>'Danke.'];
        $config = ['blockValues'=>$values, 'lintContactSource'=>'fixture'];
        $rendered = $blocks ? EmailWritingBlocks::render($draft, $basis['technical'], $blocks, $values, $language)
            : EmailWritingBlocks::renderRevision($basis, $draft, $config, self::profilesService());
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite','memory'=>true]);
        $db->executeStatement('CREATE TABLE contact_discovery (finding_id TEXT, provider TEXT, fetched_at INTEGER, result TEXT)');
        return [[
            'subject'=>EmailPreparationService::subject($member['components'], $member['host'], $language),
            'body'=>$rendered['body'], 'language'=>$language,
        ], EmailLintContext::fromRevision($db, 'mitglied-a', $basis, $config, $rendered)];
    }

    private static function renderBundle(string $thirdHost): array
    {
        $cases = $members = [];
        foreach (['a'=>self::HOST, 'b'=>self::HOST, 'c'=>$thirdHost] as $suffix=>$host) {
            $reference = 'mitglied-'.$suffix;
            $token = '[BELEG-'.strtoupper($suffix).']';
            $case = self::member($host, $suffix, ['path'=>'/Bereich/'.$suffix.'/'], $token);
            if ($suffix === 'c') $case['components'][] = ['label'=>'Error disclosure', 'certainty'=>'observed'];
            $members[$reference] = $case;
            $cases[] = $case + ['reference'=>$reference, 'operator'=>'', 'technicalBlocks'=>[
                ['text'=>'Heading'], ['text'=>$token],
                ['text'=>'Gemeinsame Erklärung.', 'shared'=>[['kind'=>'explanation','type'=>'gemeinsam','text'=>'Gemeinsame Erklärung.']]],
                ['text'=>'Abhilfe '.$suffix.'.', 'shared'=>[['kind'=>'remediation','type'=>'eigen','text'=>'Abhilfe '.$suffix.'.']]],
            ]];
        }
        $bundle = EmailPreparationService::bundleText($cases, 'de', false);
        $hosts = array_values(array_unique(array_column($cases, 'host')));
        $components = array_values(array_unique(array_merge(...array_column($cases, 'components')), SORT_REGULAR));
        $basis = ['language'=>'de', 'bundleSites'=>$hosts, 'bundleExternal'=>false, 'bundleOutline'=>$bundle['outline'],
            'technical'=>$bundle['technical'], 'writerRules'=>WriterRules::VERSION];
        $rendered = EmailWritingBlocks::renderRevision($basis, [], [], self::profilesService());
        return [[
            'subject'=>EmailPreparationService::bundleSubject($hosts, 'de', $components), 'body'=>$rendered['body'], 'language'=>'de',
        ], [
            'host'=>self::HOST, 'components'=>$components, 'writerRules'=>WriterRules::VERSION,
            'caseMembers'=>$members, 'bundleSections'=>$bundle['sections'], 'bundleSites'=>$hosts,
            'technical'=>$bundle['technical'], 'sharedBlocks'=>$rendered['sharedBlocks'],
            'languageDecision'=>['language'=>'de'], 'expectedSalutation'=>'Guten Tag,', 'expectedReason'=>'', 'needsForwarding'=>$rendered['expectedForwarding'],
            'requireOperatorForwarding'=>!empty($rendered['requireOperatorForwarding']),
        ]];
    }

    private static function profilesService(): EmailWritingProfileService
    {
        return new EmailWritingProfileService(DriverManager::getConnection(['driver'=>'pdo_sqlite','memory'=>true]));
    }
}
