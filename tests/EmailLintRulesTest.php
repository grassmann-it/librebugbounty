<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\EmailLint\EmailBlockLint;
use App\Service\EmailWritingBlocks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailLintRulesTest extends TestCase
{
    private const HOST = 'workshop.example.test';
    private const SUBJECT = 'Security report: XSS on '.self::HOST;
    private const OPENING = 'The issue affects the URL parameter “term” under “/catalog”.';
    private const ORIGINAL = 'https://'.self::HOST.'/catalog?term=sample%20value';
    private const ADVICE = 'I recommend publishing a security.txt file if you do not already have one.';
    private const BSI = 'https://www.bsi.bund.de/example';
    private const INTERNATIONAL = 'https://securitytxt.org/';

    #[DataProvider('lintExamples')]
    public function testLintRule(string $rule, bool $expectHit, array $draft = [], array $context = []): void
    {
        $draft += ['body' => "Dear Example Workshop team,\n\n".self::OPENING."\n\n".self::ORIGINAL, 'subject' => self::SUBJECT, 'language' => 'en'];
        $context += ['host' => self::HOST];
        $hits = (new EmailBlockLint())->inspect($draft, $context);
        $byRule = array_column($hits, null, 'rule');
        if ($expectHit) {
            self::assertArrayHasKey($rule, $byRule);
            self::assertSame($rule === 'K01' ? 'warning' : 'error', $byRule[$rule]['severity']);
            self::assertNotSame('', $byRule[$rule]['block']);
            self::assertNotSame('', $byRule[$rule]['summary']);
        } else {
            self::assertArrayNotHasKey($rule, $byRule);
        }
    }

    #[DataProvider('findingNumberPhrases')]
    public function testFindingNumberLintRequiresV4AndDistinctLocationsOnOneHost(string $language, string $phrase, bool $singular): void
    {
        $draft = ['subject'=>self::SUBJECT, 'body'=>"Fixture.\n\n$phrase.", 'language'=>$language];
        $first = ['host'=>self::HOST, 'path'=>'/catalog', 'parameters'=>['term']];
        $second = array_replace($first, ['path'=>'/search']);
        $otherHost = array_replace($second, ['host'=>'other.example.test']);
        $v4 = [EmailWritingBlocks::TEMPLATE_V4=>true];
        $inspect = static fn (array $context): array => array_values(array_filter((new EmailBlockLint())->inspect($draft, $context),
            static fn (array $hit): bool => $hit['block'] === 'finding_wording'));

        $hits = $inspect($v4 + ['caseMembers'=>[$first, $second]]);
        self::assertCount((int) $singular, $hits);
        if ($singular) {
            self::assertSame($phrase, $hits[0]['quote']);
            self::assertSame('error', $hits[0]['severity']);
        }
        self::assertSame([], $inspect(['caseMembers'=>[$first, $second]]));
        self::assertSame([], $inspect($v4 + ['caseMembers'=>[$first, $first]]));
        self::assertSame([], $inspect($v4 + ['caseMembers'=>[$first, $otherHost]]));
        $twoParameters = array_replace($first, ['parameters'=>['term', 'sort']]);
        self::assertCount((int) $singular, $inspect($v4 + ['caseMembers'=>[$twoParameters]]));
    }

    public static function findingNumberPhrases(): iterable
    {
        yield ['en', 'the issue has', true];
        yield ['en', 'The parameter value is', true];
        yield ['en', 'where the value is', true];
        yield ['en', 'this issue and similar', true];
        yield ['de', 'die Schwachstelle behoben', true];
        yield ['de', 'der Parameterwert wird', true];
        yield ['de', 'an der der Wert', true];
        yield ['de', 'diese Schwachstelle und ähnliche', true];
        yield ['en', 'the issues have been addressed and the parameter values are encoded where the values are rendered', false];
        yield ['de', 'die Schwachstellen behoben und diese Schwachstellen und ähnliche Schwachstellen vermieden', false];
    }

    public static function lintExamples(): iterable
    {
        yield 'X00 missing final text' => ['X00', true, ['body' => null]];
        yield 'X00 readable revision' => ['X00', false];
        yield 'S01 generated XSS subject' => ['S01', false, [], ['components' => [['label' => 'Cross-Site Scripting', 'certainty' => 'confirmed']]]];
        yield 'S01 wrong case class' => ['S01', true, ['subject' => 'Security report: SQL injection on '.self::HOST],
            ['components' => [['label' => 'Cross-Site Scripting', 'certainty' => 'confirmed']]]];
        yield 'S01 urgency' => ['S01', true, ['subject' => 'Security report: urgent XSS on '.self::HOST]];
        yield 'S01 multiline' => ['S01', true, ['subject' => "Security report: XSS\non ".self::HOST]];
        yield 'S01 missing host' => ['S01', true, ['subject' => 'Security report: XSS on other.example.test']];

        yield 'A01 English slug' => ['A01', true, ['body' => 'Dear workshop-catalog team,']];
        yield 'A01 German slug' => ['A01', true, ['body' => 'Guten Tag an das Team von werkstatt,']];
        yield 'A01 full host' => ['A01', false, ['body' => 'Guten Tag an das Team von '.self::HOST.',']];
        yield 'A01 security role' => ['A01', false, ['body' => 'Dear security team,']];
        yield 'A01 published mixed case name' => ['A01', false, ['body' => 'Dear Workshop team,']];
        yield 'A02 navigation' => ['A02', true, ['body' => 'Dear Homepagina team,']];
        yield 'A02 title separator' => ['A02', true, ['body' => 'Dear – Example Workshop team,']];
        yield 'A02 brand with hyphen' => ['A02', false, ['body' => 'Dear Example-Workshop team,']];
        yield 'A03 ampersand' => ['A03', true, ['body' => 'Dear Koan & Flint team,']];
        yield 'A03 registered trademark' => ['A03', true, ['body' => 'Dear Example® team,']];
        yield 'A03 copyright' => ['A03', true, ['body' => 'Dear Example © team,']];
        yield 'A03 ordinary name' => ['A03', false, ['body' => 'Dear Koan and Flint team,']];
        yield 'A04 sole-trader suffix' => ['A04', true, ['body' => 'Guten Tag an das Team von Beispiel Werkstatt e.K.,']];
        yield 'A04 ordinary legal form' => ['A04', false, ['body' => 'Guten Tag an das Team der Beispiel Werkstatt GmbH,']];

        $statement = 'I found a security issue on your website '.self::HOST.'.';
        $repeat = ' The contact page of '.self::HOST.' lists your address.';
        yield 'K01 immediately repeated host' => ['K01', true, ['body' => "$statement$repeat"]];
        yield 'K01 explicit source URL' => ['K01', false, ['body' => "$statement The source is https://".self::HOST.'/contact.']];
        yield 'K01 recipient subdomain' => ['K01', false, ['body' => "$statement The source is support.".self::HOST.'.']];
        yield 'K01 multi-host case' => ['K01', false, ['body' => "$statement$repeat"], ['multiHost' => true]];
        yield 'K01 unrelated block' => ['K01', false, ['body' => "$statement\n\nMore about ".self::HOST.'.']];

        yield 'F01 page slug' => ['F01', true, ['body' => 'The issue affects the page “catalog-view”.']];
        yield 'F01 generic path' => ['F01', false, ['body' => self::OPENING]];
        yield 'F02 script as page' => ['F02', true, ['body' => 'The issue affects the page at “/catalog.php” via the URL parameter “term”.']];
        yield 'F02 script after parameter' => ['F02', false, ['body' => 'The issue affects the URL parameter “term” under “/catalog.php”.']];
        yield 'F03 allowed generic location and sorted set' => ['F03', false, ['body' => 'The issue affects the URL parameters “term”, “id” and “sort” under “/catalog”.'],
            ['parameters' => ['sort', 'term', 'id'], 'parameterLocation' => '/catalog']];
        yield 'F03 missing key' => ['F03', true, [], ['parameters' => ['term', 'sort']]];
        yield 'F03 extra key' => ['F03', true, ['body' => 'The issue affects the URL parameters “term” and “order”.'], ['parameters' => ['term']]];
        yield 'F03 quote style' => ['F03', true, ['body' => 'The issue affects the URL parameter "term".'], ['parameters' => ['term']]];
        yield 'F03 complete URL' => ['F03', true, ['body' => 'The issue affects the URL parameter “term” under “https://other.example.test/catalog”.']];
        yield 'F03 record ID' => ['F03', true, ['body' => 'The issue affects the URL parameter “term” under “/catalog/1234”.']];
        yield 'F03 affected host' => ['F03', true, ['body' => 'The issue affects the URL parameter “term” on '.self::HOST.'.']];
        yield 'parameter alone is allowed without an approved path' => ['BELEG', false, ['body' => "The issue affects the parameter 'linia'."]];
        yield 'BELEG parameter with path without case context' => ['BELEG', false];
        yield 'BELEG parameter on home page without case context' => ['BELEG', false, ['body' => 'The issue affects the parameter “term” on the home page.']];

        yield 'P01 exact original' => ['P01', false, [], ['originals' => [self::ORIGINAL]]];
        yield 'P01 changed encoding' => ['P01', true, ['body' => str_replace('%20', '+', self::ORIGINAL)], ['originals' => [self::ORIGINAL]]];
        yield 'P01 prefixed original' => ['P01', true, ['body' => 'Original: '.self::ORIGINAL], ['originals' => [self::ORIGINAL]]];
        yield 'P01 duplicate original' => ['P01', true, ['body' => self::ORIGINAL."\n".self::ORIGINAL], ['originals' => [self::ORIGINAL]]];
        $second = 'https://second.example.test/catalog?item=marker';
        yield 'P01 both member originals' => ['P01', false, ['body' => self::ORIGINAL."\r\n\r\n".$second], ['originals' => [self::ORIGINAL, $second]]];
        yield 'P01 one member missing' => ['P01', true, ['body' => self::ORIGINAL], ['originals' => [self::ORIGINAL, $second]]];

        $retest = 'I can retest the calendar once those responsible approve.';
        yield 'R01 direct operator' => ['R01', true, ['body' => "$statement\n\n$retest"]];
        yield 'R01 third party' => ['R01', false, ['body' => "$statement\n\n$retest"], ['thirdParty' => true]];
        yield 'R01 direct permission' => ['R01', false, ['body' => "$statement\n\nWith your permission, I can retest."]];
        yield 'R01 German permission from a separate party' => ['R01', true,
            ['body' => 'Sobald die Verantwortlichen zustimmen, kann ich den Terminfilter erneut testen.'], ['thirdParty' => false]];

        yield 'T01 contact from security.txt' => ['T01', true, ['body' => self::ADVICE], ['contactSource' => 'https://'.self::HOST.'/.well-known/security.txt']];
        yield 'T01 already published' => ['T01', true, ['body' => self::ADVICE], ['publishedSecurityTxt' => true]];
        yield 'T01 no advice' => ['T01', false, [], ['publishedSecurityTxt' => true]];
        yield 'T01 source is a contact page' => ['T01', false, ['body' => self::ADVICE], ['contactSource' => 'https://'.self::HOST.'/contact']];
        yield 'T02 Austrian operator German link' => ['T02', false, ['body' => self::ADVICE."\n\n".self::BSI], ['operatorCountry' => 'AT']];
        yield 'T02 Swiss operator international link' => ['T02', true, ['body' => self::ADVICE."\n\n".self::INTERNATIONAL], ['operatorCountry' => 'CH']];
        yield 'T02 Belgian operator German link' => ['T02', true, ['body' => self::ADVICE."\n\n".self::BSI], ['operatorCountry' => 'BE']];
        yield 'T02 unknown seat' => ['T02', false, ['body' => self::ADVICE."\n\n".self::BSI]];
        $germanLead = 'Weitere Informationen finden Sie hier:';
        $englishLead = 'More information is available here:';
        yield 'T03 orphan German link after a help offer' => ['T03', true,
            ['body' => "Ich stehe gern für ein Gespräch zur Verfügung.\n\n$germanLead ".self::INTERNATIONAL, 'language' => 'de']];
        yield 'T03 orphan BSI link on a new line' => ['T03', true, ['body' => "$englishLead\r\n".self::BSI]];
        yield 'T03 orphan link in the next paragraph' => ['T03', true, ['body' => "$englishLead\n\n".self::INTERNATIONAL]];
        yield 'T03 recommendation in the same paragraph' => ['T03', false, ['body' => self::ADVICE." $englishLead ".self::INTERNATIONAL]];
        yield 'T03 recommendation in the preceding paragraph' => ['T03', false, ['body' => self::ADVICE."\n\n$englishLead ".self::INTERNATIONAL]];
        $guide = "$englishLead ".self::INTERNATIONAL;
        $securityBlock = self::ADVICE."\n\nThe file directs reports to the right team.\n\n$guide";
        yield 'T03 revision 6 guide outside the recommended block' => ['T03', true,
            ['body' => "$securityBlock\n\nI can help with the retest.\n\n$guide"],
            [EmailWritingBlocks::TEMPLATE_V4 => EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE, 'sharedBlocks' => [$securityBlock]]];
        yield 'T03 unrelated help link' => ['T03', false, ['body' => "$englishLead https://example.test/guide"]];
    }

    public function testRetiredEnglishSentenceHashFlagsNormalizedDraftText(): void
    {
        $hashes = new \ReflectionProperty(EmailBlockLint::class, 'retiredEnglishSentenceHashes');
        $original = $hashes->getValue();
        $hashes->setValue(null, [hash('sha256', 'the workshop keeps an "archive" copy.')]);
        try {
            $sentence = "“THE workshop\tkeeps an\r\n“archive” COPY.”";
            $draft = ['body' => "The workshop is open. $sentence Please contact the team."];
            $hits = array_column((new EmailBlockLint())->inspect($draft), null, 'rule');
            self::assertSame('error', $hits['WEICH']['severity']);
            self::assertSame($sentence, $hits['WEICH']['quote']);

            $draft['body'] = 'The workshop is open. Please contact the team.';
            self::assertNotContains('WEICH', array_column((new EmailBlockLint())->inspect($draft), 'rule'));
        } finally {
            $hashes->setValue(null, $original);
        }
    }

    public function testPageTitleFragmentsInProseAreBlocked(): void
    {
        self::assertSame('Impressum •', \App\Service\EmailLint\EmailBlockLint::retiredPhrase("Guten Tag,\n\nDas Impressum nennt diese Adresse als Kontakt von Mondstein Verlag GmbH, dem Betreiber von Impressum • Mondstein Lieferverzeichnis.\n"));
        self::assertNull(\App\Service\EmailLint\EmailBlockLint::retiredPhrase("Guten Tag,\n\nDas Impressum nennt diese Adresse als Kontakt von Mondstein Verlag GmbH, dem Betreiber der Website.\nhttps://example.test/?q=Home|x\n"));
    }
}
