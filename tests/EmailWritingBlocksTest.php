<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\SetEmailWritingProfileSlotCommand;
use App\Service\{ContactOrigin, DisclosureStageQueue, EmailPreparationService, EmailWritingBlocks, EmailWritingProfileImport, EmailWritingProfileService, LegacyEmailTemplateSentences, PublishedContactPage, ReportRoundService, ReportWritingStyle, WriterCaseLocation};
use App\Service\EmailLint\{EmailBlockLint, EmailDraftCorrections, EmailLintContext};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\{DataProvider, TestWith};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

final class EmailWritingBlocksTest extends TestCase
{
    private const XSS = [['label'=>'Cross-Site Scripting', 'certainty'=>'confirmed']];
    private const MIXED_TWO_HOSTS = [
        ['www.example.com', '/catalog', 'id', ['sqli_suspected'], null],
        ['shop.example.com', '/products', 'filter', ['sqli_suspected', 'xss_confirmed'], 'XSS FIXTURE'],
    ];

    #[DataProvider('postWriterForwardingCases')]
    public function testPostWriterForwardingCorrection(string $language, bool $thirdParty, string $sentence, bool $present, bool $private): void
    {
        $greeting = $language === 'de' ? 'Guten Tag,' : 'Dear team,';
        [$basis, $config, $writer, $db] = $this->postWriterFixture($greeting, $sentence, $language, $thirdParty);
        $profiles = new EmailWritingProfileService($db);
        $rendered = EmailWritingBlocks::renderRevision($basis, $writer, $config, $profiles);
        if (!$thirdParty) $rendered['intro']['statement'] .= ' '.$sentence;
        $complete = $rendered;
        if (!$present) {
            // Model a missing sentence while retaining the rendered contract that requires it.
            $rendered['body'] = str_replace(' '.$sentence, '', $rendered['body']);
            $rendered['sharedBlocks'][0] = str_replace(' '.$sentence, '', $rendered['sharedBlocks'][0]);
            self::assertSame('PERSPEKTIVE', EmailBlockLint::forwarding($rendered['body'], $rendered['technical'], 1)['rule']);
        }
        if ($private) $config['blockValues'][EmailWritingBlocks::PERSON] = '1';
        self::assertSame($rendered, EmailDraftCorrections::apply($rendered, $basis, $config));
        $config[EmailDraftCorrections::MANAGED_FORWARDING] = true;
        $corrected = EmailDraftCorrections::apply($rendered, $basis, $config);
        self::assertSame($private ? $rendered : $complete, $corrected);
        self::assertSame((int) !$private, substr_count($corrected['body'], $sentence));
        self::assertSame($corrected, EmailDraftCorrections::apply($corrected, $basis, $config));
        if (!$private) $this->assertPostWriterLintPasses($corrected, $basis, $config, $db);

        $values = $config['blockValues'];
        $line = implode(' ', array_filter([$values['{statement}'], $values['{contact_reason}'], $private ? '' : $sentence]));
        self::assertSame("$greeting\n\n$line\n\nI can share more details.\n\nFixture technical text.\n\n"
            ."Thank you for confirming receipt.\n\nVoluntary rewards are welcome.\n\nKind regards,\nExample Reporter", $corrected['body']);
    }

    public static function postWriterForwardingCases(): iterable
    {
        $direct = 'If a different team handles site maintenance, could you send them this notice?';
        $thirdParty = 'Please forward this report to the responsible team.';
        yield 'missing direct English' => ['en', false, $direct, false, false];
        yield 'missing third-party English' => ['en', true, $thirdParty, false, false];
        yield 'missing direct German' => ['de', false, 'Bitte geben Sie diesen Bericht an das Team oder den Dienstleister weiter, der Ihre Website betreut.', false, false];
        yield 'missing third-party German' => ['de', true, 'Bitte leiten Sie diesen Hinweis intern an das zuständige Team weiter.', false, false];
        yield 'present' => ['en', false, $direct, true, false];
        yield 'private person' => ['en', false, $direct, false, true];
    }

    #[TestWith(['de', 'Geben Sie den Hinweis bitte an die Website-Betreuung.'])]
    #[TestWith(['en', 'Kindly route this notice to your web operations team.'])]
    public function testOperatorForwardingProfileSlotInSingleAndBundleDrafts(string $language, string $sentence): void
    {
        $greeting = $language === 'de' ? 'Guten Tag,' : 'Dear team,';
        [$basis, $config, $writer] = $this->postWriterFixture($greeting, '', $language, false);
        $profile = ['technicalSlots'=>[$language=>[EmailWritingBlocks::OPERATOR_FORWARDING_SLOT=>$sentence]]];
        $neutral = EmailWritingBlocks::managedForwarding(false, $language);
        [$db, $style] = $this->writingProfileFixture($profile + ['blocks'=>[
            ['name'=>'salutation', 'position'=>'start', 'text'=>"{salutation}\n\n{statement} {contact_reason} $neutral"],
        ]]);
        $config['writingStyle'] = $style;
        $config[EmailDraftCorrections::MANAGED_FORWARDING] = true;
        $config[EmailWritingBlocks::TEMPLATE_COPY_V2] = true;

        $rendered = EmailWritingBlocks::renderRevision($basis, $writer, $config, new EmailWritingProfileService($db));
        self::assertSame(1, substr_count($rendered['body'], $sentence));
        self::assertStringNotContainsString($neutral, $rendered['body']);
        self::assertSame($rendered, EmailDraftCorrections::apply($rendered, $basis, $config));
        $this->assertPostWriterLintPasses($rendered, $basis, $config, $db);
        $edited = $rendered;
        $edited['body'] = str_replace($sentence, $neutral, $rendered['body']);
        $edited['sharedBlocks'] = str_replace($sentence, $neutral, $rendered['sharedBlocks']);
        $context = EmailLintContext::fromRevision($db, 'fixture', $basis, $config, $rendered);
        $lint = new EmailBlockLint();
        self::assertContains('forwarding', array_column($lint->inspect($edited + ['language'=>$language], $context), 'block'));
        self::assertSame($rendered, EmailDraftCorrections::apply($edited, $basis, $config));

        $fixtures = [
            ['www.example.com', '/search', 'q', ['xss_confirmed'], null],
            ['shop.example.com', '/preview', 'title', ['xss_confirmed'], null],
        ];
        [$bundle, $context] = $this->renderMultiFindingEmail($language, $fixtures, config: [
            EmailWritingBlocks::TEMPLATE_COPY_V2=>true,
            EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_BUNDLE_FOLLOWUP,
        ], profile: $profile + ['blocks'=>[['name'=>'forwarding', 'position'=>'opening', 'text'=>$neutral]]]);
        self::assertSame(1, substr_count($bundle['body'], $sentence));
        self::assertStringNotContainsString(EmailWritingBlocks::managedForwarding(false, $language), $bundle['body']);
        self::assertSame([], $lint->inspect($bundle, $context));
        foreach (['', $neutral, "$sentence $sentence", "$sentence $neutral"] as $editedSentence) {
            $edited = ['body'=>str_replace($sentence, $editedSentence, $bundle['body'])] + $bundle;
            self::assertContains('forwarding', array_column($lint->inspect($edited, $context), 'block'));
        }
    }

    public function testLegacyTemplateFileRejectsMissingAndUnverifiedCopy(): void
    {
        $path = APP_TEST_ROOT.'/legacy-template-sentences-fixture.json';
        $legacy = new LegacyEmailTemplateSentences($path);
        $sentence = 'Synthetic archival forwarding sentence.';
        $slot = EmailWritingBlocks::OPERATOR_FORWARDING_SLOT;
        $fixture = new LegacyEmailTemplateSentences($path, ['en'=>[$slot=>hash('sha256', $sentence)]]);
        $fixtures = [
            ['www.example.com', '/search', 'q', ['xss_confirmed'], null],
            ['shop.example.com', '/search', 'q', ['xss_confirmed'], null],
        ];
        try {
            self::assertSame([], $fixture->load('en'));
            [$missing] = $this->renderMultiFindingEmail('en', $fixtures, legacyTemplate: $legacy);
            self::assertStringContainsString(EmailWritingBlocks::managedForwarding(false, 'en'), $missing['body']);
            file_put_contents($path, json_encode([$slot=>['en'=>$sentence, 'de'=>'A different language.']], JSON_THROW_ON_ERROR));
            self::assertSame([$slot=>$sentence], $fixture->load('en'));
            self::assertSame([], $fixture->load('de'));
            [$unverified] = $this->renderMultiFindingEmail('en', $fixtures, legacyTemplate: $legacy);
            self::assertSame($missing, $unverified);
            file_put_contents($path, '{"invalid":');
            self::assertSame([], $fixture->load('en'));
        } finally {
            if (is_file($path)) unlink($path);
        }
    }

    // Frozen body hashes from the previous renderer with synthetic path copy and generic forwarding.
    #[TestWith(['de', 'Synthetische Ursache für beide betroffenen Pfade.', 'cdfd2a1446e9809d01c530b45482f4f4b2b93ce5bc7019a6f015549e8a9842e0'])]
    #[TestWith(['en', 'Synthetic cause for both affected paths.', '53f215a4d874d86e01bc8b904602c64094357ecf0145fea4fbfbf306fdd736cb'])]
    public function testStoredTwoPathFindingBundleKeepsItsBodyBytes(string $language, string $sentence, string $bodyHash): void
    {
        $path = APP_TEST_ROOT.'/legacy-plural-path-'.$language.'.json';
        $id = LegacyEmailTemplateSentences::PLURAL_PATH_CAUSE;
        $legacy = new LegacyEmailTemplateSentences($path, [$language=>[$id=>hash('sha256', $sentence)]]);
        $fixtures = [
            ['www.example.com', '/catalog/path-fixture', null, ['xss_confirmed'], null],
            ['www.example.com', '/items/path-fixture', null, ['xss_confirmed'], null],
        ];
        $storedConfig = [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE];
        [$missing] = $this->renderMultiFindingEmail($language, $fixtures, config: $storedConfig, legacyTemplate: $legacy);
        $neutral = EmailPreparationService::xssPathCause($language);
        $plural = EmailPreparationService::xssPathCause($language, multiple: true);
        self::assertStringContainsString("\n\n$neutral\n\n", $missing['body']);

        file_put_contents($path, json_encode([$id=>[$language=>$sentence]], JSON_THROW_ON_ERROR));
        [$stored] = $this->renderMultiFindingEmail($language, $fixtures, config: $storedConfig, legacyTemplate: $legacy);
        self::assertSame($bodyHash, hash('sha256', $stored['body']));
        self::assertSame(str_replace($neutral, $sentence, $missing['body']), $stored['body']);

        $newConfig = $storedConfig + [EmailWritingBlocks::TEMPLATE_COPY_V2=>true];
        [$updated] = $this->renderMultiFindingEmail($language, $fixtures, config: $newConfig, legacyTemplate: $legacy);
        self::assertSame(str_replace($neutral, $plural, $missing['body']), $updated['body']);

        file_put_contents($path, json_encode([$id=>[$language=>$sentence.' ']], JSON_THROW_ON_ERROR));
        [$unverified] = $this->renderMultiFindingEmail($language, $fixtures, config: $storedConfig, legacyTemplate: $legacy);
        self::assertSame($missing, $unverified);
    }

    public function testOperatorForwardingSlotCanBeImportedSavedAndSetFromAFile(): void
    {
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'memory'=>true]);
        foreach (['20261124010000','20261124090000','20261124110000','20261125120808'] as $version) {
            require_once __DIR__.'/../migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        }
        $profiles = new EmailWritingProfileService($db);
        $import = new EmailWritingProfileImport($db, $profiles);
        $slot = EmailWritingBlocks::OPERATOR_FORWARDING_SLOT;
        $english = 'Kindly share this notice with your website team.';
        $german = 'Geben Sie den Hinweis bitte an die Website-Betreuung.';
        [$profile] = $import->import(json_encode(['name'=>'Fixture profile', 'technicalSlots'=>['en'=>[$slot=>$english]]], JSON_THROW_ON_ERROR));
        $id = $profile['id'];
        $saved = $profiles->save(['action'=>'update', 'profileId'=>$id, 'revision'=>$profile['revision'],
            'name'=>$profile['name'], 'technicalSlots'=>['de'=>[$slot=>$german]]]);
        self::assertSame(['en'=>[$slot=>$english], 'de'=>[$slot=>$german]], $saved['technicalSlots']);
        self::assertSame($saved['technicalSlots'], json_decode($import->export($id), true, flags: JSON_THROW_ON_ERROR)['technicalSlots']);
        self::assertSame(['en'=>[$slot=>$english]], $profiles->history($id)[1]['technicalSlots']);

        $path = APP_TEST_ROOT.'/forwarding-slot-fixture.txt';
        try {
            $edited = 'Kindly send this notice to your web operations team.';
            file_put_contents($path, $edited."\n");
            $command = new CommandTester(new SetEmailWritingProfileSlotCommand($profiles));
            self::assertSame(0, $command->execute(['--profile-id'=>$id, '--slot'=>$slot, '--lang'=>'en', '--file'=>$path, '--yes'=>true]));
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', trim($command->getDisplay()));
            self::assertSame(['en'=>[$slot=>$edited], 'de'=>[$slot=>$german]], $profiles->get($id)['technicalSlots']);
        } finally {
            if (is_file($path)) unlink($path);
        }
    }

    #[TestWith(['de'])]
    #[TestWith(['en'])]
    public function testProfilePathCauseWinsInSingleAndBundleDrafts(string $language): void
    {
        $cause = 'Synthetic custom path cause.';
        $profile = ['technicalSlots'=>[$language=>['xss_cause_path'=>$cause]]];
        [$db, $style] = $this->writingProfileFixture($profile);
        $basis = [
            'language'=>$language, 'selected_findings'=>self::XSS,
            'caseMembers'=>[['inputLocation'=>['type'=>'path_segment', 'position'=>2, 'prefix'=>'/catalog/']]],
            'technical'=>implode("\n\n", ['Synthetic evidence.', ...EmailPreparationService::xssRemediationSlots($language, false),
                EmailPreparationService::OWASP_XSS]),
        ];
        $writer = ['opening'=>'Synthetic opening.', 'closing'=>'Synthetic closing.'];
        $config = [EmailWritingBlocks::TEMPLATE_COPY_V2=>true];
        $profiles = new EmailWritingProfileService($db);
        $fallback = EmailWritingBlocks::renderRevision($basis, $writer, $config, $profiles);
        self::assertStringContainsString(EmailPreparationService::xssPathCause($language), $fallback['body']);
        $single = EmailWritingBlocks::renderRevision($basis, $writer, $config + ['writingStyle'=>$style], $profiles);
        self::assertStringContainsString("\n\n$cause\n\n", $single['body']);
        self::assertSame('profile', $single['slot_check']['slots']['xss_cause_path']['variant']);

        foreach (['shop.example.com', 'www.example.com'] as $secondHost) {
            $multiple = $secondHost === 'www.example.com';
            $revision = $multiple ? EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE : EmailWritingBlocks::TEMPLATE_V4_BUNDLE_FOLLOWUP;
            $fixtures = [
                ['www.example.com', '/catalog/path-fixture', null, ['xss_confirmed'], null],
                [$secondHost, '/items/path-fixture', null, ['xss_confirmed'], null],
            ];
            $bundleConfig = $config + [EmailWritingBlocks::TEMPLATE_V4=>$revision];
            [$generic] = $this->renderMultiFindingEmail($language, $fixtures, config: $bundleConfig);
            $default = EmailPreparationService::xssPathCause($language, multiple: $multiple);
            self::assertStringContainsString($default, $generic['body']);
            [$bundle] = $this->renderMultiFindingEmail($language, $fixtures, config: $bundleConfig, profile: $profile);
            self::assertSame(1, substr_count($bundle['body'], $cause));
            self::assertStringNotContainsString($default, $bundle['body']);
            self::assertSame('profile', $bundle['slot_check']['slots']['xss_cause_path']['variant']);
            self::assertTrue($bundle['slot_check']['slots']['xss_cause_path']['present']);
        }
    }

    private function postWriterFixture(string $greeting, string $forwarding, string $language, bool $thirdParty, array $extraBlocks = []): array
    {
        $host = 'www.workshop.example';
        $components = [['label'=>'Error disclosure', 'certainty'=>'observed']];
        $source = 'https://workshop.example/contact';
        $contact = ['relation'=>$thirdParty ? 'third_party' : 'direct', 'destination'=>$thirdParty ? 'support@receiver.example' : 'support@workshop.example'];
        $basis = ['language'=>$language, 'technical'=>($language === 'de' ? 'Betroffene Website: ' : 'Affected website: ').$host."\n\nFixture technical text.",
            'selected_findings'=>$components, 'writerRules'=>'fixture', 'emailContact'=>$contact,
            'contactDecision'=>['language'=>$language, 'routes'=>[['source'=>$source, 'purpose'=>'']]],
            'caseMembers'=>['case-1'=>['host'=>$host, 'proofSha256'=>hash('sha256', 'Fixture technical text.'), 'parameters'=>[], 'requiresParameter'=>false]]];
        $statement = $language === 'de' ? 'Ich möchte Ihnen vertraulich einen Befund melden.' : 'I would like to report an issue confidentially.';
        $reason = $thirdParty ? ($language === 'de' ? 'Die Kontaktseite nennt diese Adresse.' : 'The contact page lists this address.') : '';
        $values = ['{salutation}'=>$greeting, '{statement}'=>$statement, '{contact_reason}'=>$reason];
        if ($thirdParty) $values[EmailWritingBlocks::THIRD_PARTY] = '1';
        $intro = "{salutation}\n\n{statement} {contact_reason}".($forwarding === '' ? '' : ' '.$forwarding);
        [$db, $style] = $this->writingProfileFixture(['blocks'=>[
            ['name'=>'salutation', 'position'=>'start', 'text'=>$intro],
            ...$extraBlocks,
            ['name'=>'pwyw', 'position'=>'closing', 'text'=>'Voluntary rewards are welcome.'],
            ['name'=>'signature', 'position'=>'closing', 'text'=>"Kind regards,\nExample Reporter"],
        ]]);
        $config = ['blockValues'=>$values, 'lintContactSource'=>$source, 'writingStyle'=>$style];
        return [$basis, $config, ['opening'=>'I can share more details.', 'closing'=>'Thank you for confirming receipt.'], $db];
    }

    private function writingProfileFixture(array $profile): array
    {
        $content = json_encode($profile + ['examples'=>[]], JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $content);
        $db = $this->createStub(Connection::class);
        $db->method('fetchAssociative')->willReturn(['payload_json'=>$content, 'payload_sha256'=>$hash, 'profile_id'=>'fixture',
            'revision'=>1, 'archived'=>false, 'created_at'=>'2026-11-30']);
        return [$db, ['mode'=>EmailWritingProfileService::STRUCTURE_ONLY, 'id'=>'fixture', 'revision'=>1, 'hash'=>$hash, 'owner'=>'fixture']];
    }

    private function assertPostWriterLintPasses(array $rendered, array $basis, array $config, Connection $db): void
    {
        $context = EmailLintContext::fromRevision($db, 'fixture', $basis, $config, $rendered);
        $draft = ['subject'=>EmailPreparationService::roundSubject($basis, $context['host']), 'body'=>$rendered['body'], 'language'=>$basis['language']];
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
    }

    #[TestWith(['de', 'DE', true])]
    #[TestWith(['en', 'AT', true])]
    #[TestWith(['en', 'CH', true])]
    #[TestWith(['de', 'CZ', false])]
    #[TestWith(['de', null, false])]
    public function testNewWriterSecurityLinkFollowsTheOperatorSeat(string $language, ?string $country, bool $dach): void
    {
        $bsi = EmailWritingBlocks::BSI_ORIGIN.'guide.html';
        $acs = 'https://www.allianz-fuer-cybersicherheit.de/guide';
        $neutral = EmailWritingBlocks::INTERNATIONAL_SECURITY_TXT;
        $agency = 'Informationen von BSI und Allianz für Cyber-Sicherheit:';
        $securityBlocks = [
            ['name'=>'securitytxt_de', 'position'=>'closing', 'text'=>"Ich empfehle eine security.txt.\n\n$agency\n\n$bsi\n\n$acs"],
            ['name'=>'securitytxt_en', 'position'=>'closing', 'text'=>"I recommend publishing a security.txt.\n\n$neutral"],
        ];
        $greeting = $language === 'de' ? 'Guten Tag,' : 'Dear team,';
        [$basis, $config, $writer, $db] = $this->postWriterFixture($greeting, '', $language, false, $securityBlocks);
        $source = $basis['contactDecision']['routes'][0]['source'];
        $basis['contactDecision']['routes'][0]['country'] = $country;
        $case = ['language'=>$language, 'recipient'=>$basis['emailContact']['destination'], 'origin'=>ContactOrigin::from($source) + ['seat'=>$country],
            'routes'=>$basis['contactDecision']['routes'], 'relation'=>'direct'];
        $config[EmailWritingBlocks::TEMPLATE_V2] = true;
        $config['blockValues'] = EmailWritingBlocks::values('Workshop', 'www.workshop.example', 'Finding', $case);
        $rendered = EmailWritingBlocks::renderRevision($basis, $writer, $config, new EmailWritingProfileService($db));
        $body = $rendered['body'];
        if ($dach) {
            self::assertStringContainsString($bsi, $body);
            self::assertStringNotContainsString($neutral, $body);
        } else {
            self::assertSame(1, substr_count($body, $neutral));
            self::assertStringNotContainsString($bsi, $body);
            self::assertStringNotContainsString($acs, $body);
            self::assertStringContainsString("Ich empfehle eine security.txt.\n\nWeitere Informationen finden Sie hier:\n\n$neutral", $body);
            self::assertStringNotContainsString($agency, $body);
        }
        self::assertStringEndsWith("Voluntary rewards are welcome.\n\nKind regards,\nExample Reporter", $body);
        $this->assertPostWriterLintPasses($rendered, $basis, $config, $db);
    }

    #[DataProvider('singleSiteSecurityAdviceCases')]
    public function testNewSingleSiteRevisionRendersCompleteSecurityAdvice(string $language, ?string $country, string $text, string $expected): void
    {
        $greeting = $language === 'de' ? 'Guten Tag,' : 'Dear team,';
        [$basis, $config, $writer, $db] = $this->postWriterFixture($greeting, '', $language, false, [
            ['name'=>'securitytxt_'.$language, 'position'=>'closing', 'text'=>$text],
        ]);
        $basis['contactDecision']['routes'][0]['country'] = $country;
        $config['blockValues'] += match ($country) {
            'AT' => [EmailWritingBlocks::DACH=>'1'],
            'FR' => [EmailWritingBlocks::NON_DACH=>'1'],
            default => [],
        };
        $config['defaultWritingProfileRevision'] = ReportWritingStyle::renderedRevision($config['writingStyle']);
        $config[EmailWritingBlocks::TEMPLATE_V2] = true;
        $config[EmailWritingBlocks::TEMPLATE_V4] = EmailWritingBlocks::templateRevision($basis);
        self::assertSame(EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE, $config[EmailWritingBlocks::TEMPLATE_V4]);

        $rendered = EmailWritingBlocks::renderRevision($basis, $writer, $config, new EmailWritingProfileService($db));
        self::assertContains($expected, $rendered['sharedBlocks']);
        self::assertStringContainsString("\n\n$expected\n\n", $rendered['body']);
        $this->assertPostWriterLintPasses($rendered, $basis, $config, $db);
    }

    public static function singleSiteSecurityAdviceCases(): iterable
    {
        $bsi = EmailWritingBlocks::BSI_ORIGIN.'guide.html';
        $neutral = EmailWritingBlocks::INTERNATIONAL_SECURITY_TXT;
        $germanAdvice = 'Ich empfehle, eine security.txt zu veröffentlichen. So erreichen Meldungen das richtige Team.';
        $englishAdvice = 'I recommend publishing a security.txt';
        yield 'non-DACH with earlier sentences on the same line' => ['de', 'FR',
            "$germanAdvice BSI und Allianz für Cyber-Sicherheit stellen dazu weitere Informationen bereit: $bsi",
            "$germanAdvice Weitere Informationen finden Sie hier: $neutral"];
        yield 'unknown seat with agency clause after a semicolon' => ['en', null,
            "$englishAdvice; see the German Federal Office for Information Security for details:\n$bsi",
            "$englishAdvice; More information is available here:\n$neutral"];
        $germanParagraphs = "Ich empfehle, eine security.txt zu veröffentlichen.\n\nSo erreichen Meldungen das richtige Team.";
        yield 'German recommendation, explanation and guide in separate paragraphs' => ['de', 'FR',
            "$germanParagraphs\n\nInformationen dazu finden Sie beim BSI: $bsi",
            "$germanParagraphs\n\nWeitere Informationen finden Sie hier: $neutral"];
        $englishParagraphs = "$englishAdvice.\n\nThis helps reports reach the right team.";
        yield 'English recommendation, explanation and guide in separate paragraphs' => ['en', 'FR',
            "$englishParagraphs\n\nInformation is available from the BSI: $bsi",
            "$englishParagraphs\n\nMore information is available here: $neutral"];
        yield 'unknown seat with only an agency guide' => ['de', null,
            "Informationen dazu finden Sie beim BSI:\n\n$bsi",
            "Ich empfehle, eine security.txt unter /.well-known/security.txt zu veröffentlichen, damit Sicherheitsforschende das zuständige Team erreichen.\n\n"
                ."Weitere Informationen finden Sie hier:\n\n$neutral"];
        yield 'only one fallback recommendation for two guide paragraphs' => ['en', 'FR',
            "Information is available from the BSI: $bsi\n\nSee the BSI for details:\n$bsi",
            "I recommend publishing a security.txt at /.well-known/security.txt so researchers can reach the right team.\n\n"
                ."More information is available here: $neutral\n\nMore information is available here:\n$neutral"];
        yield 'DACH keeps the BSI guide' => ['de', 'AT',
            "$germanAdvice Informationen dazu finden Sie beim BSI: $bsi",
            "$germanAdvice Informationen dazu finden Sie beim BSI: $bsi"];
        yield 'DACH preserves advice before the English generator lead' => ['en', 'AT',
            "$englishAdvice. A generator is available here: $neutral",
            "$englishAdvice. Information on this is available from the German Federal Office for Information Security (BSI) and the Alliance for Cyber Security: "
                .EmailWritingBlocks::BSI_ORIGIN];
    }

    public function testStoredSingleSiteRevisionThreeKeepsItsBodyBytesAndStillFailsT03(): void
    {
        $bsi = EmailWritingBlocks::BSI_ORIGIN.'guide.html';
        [$basis, $config, $writer, $db] = $this->postWriterFixture('Dear team,', '', 'en', false, [
            ['name'=>'securitytxt_en', 'position'=>'closing',
                'text'=>"I recommend publishing a security.txt. Information is available from the BSI: $bsi"],
        ]);
        $config[EmailWritingBlocks::TEMPLATE_V2] = true;
        $config[EmailWritingBlocks::TEMPLATE_V4] = EmailWritingBlocks::TEMPLATE_V4_SITE_SALUTATION;

        $rendered = EmailWritingBlocks::renderRevision($basis, $writer, $config, new EmailWritingProfileService($db));
        $expected = "Dear team,\n\nI would like to report an issue confidentially.\n\nI can share more details.\n\nFixture technical text.\n\n"
            ."Thank you for confirming receipt.\n\nMore information is available here: ".EmailWritingBlocks::INTERNATIONAL_SECURITY_TXT
            ."\n\nVoluntary rewards are welcome.\n\nKind regards,\nExample Reporter";
        self::assertSame($expected, $rendered['body']);
        $context = EmailLintContext::fromRevision($db, 'fixture', $basis, $config, $rendered);
        $draft = ['subject'=>EmailPreparationService::roundSubject($basis, $context['host']), 'body'=>$rendered['body'], 'language'=>'en'];
        self::assertSame(['T03'], array_column((new EmailBlockLint())->inspect($draft, $context), 'rule'));
    }

    #[TestWith([null])]
    #[TestWith(['FR'])]
    public function testStoredGermanSameHostBundleKeepsItsOriginalSecurityTxtWording(?string $seat): void
    {
        $host = 'workshop.example.de';
        $fixtures = [
            [$host, '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
            [$host, '/preview', 'title', ['xss_confirmed'], 'FIXTURE'],
        ];
        $recommendation = 'Wenn noch keine security.txt vorhanden ist, empfehle ich, eine solche Datei zu veröffentlichen.';
        $agency = 'BSI und Allianz für Cyber-Sicherheit stellen dazu weitere Informationen bereit:';
        $bsi = EmailWritingBlocks::BSI_ORIGIN.'guide.html';
        $profile = ['blocks'=>[
            ['name'=>'help_offer', 'position'=>'closing', 'text'=>'Ich stehe gern für ein Gespräch zur Verfügung.'],
            ['name'=>'securitytxt_de', 'position'=>'closing', 'text'=>"$recommendation $agency $bsi"],
        ]];
        $config = [EmailWritingBlocks::TEMPLATE_V2=>true, EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SITE_SALUTATION,
            'blockValues'=>EmailWritingBlocks::values($host, $host, '', ['language'=>'de', 'origin'=>['seat'=>$seat], 'routes'=>[]])];
        [$draft, $context] = $this->renderMultiFindingEmail('de', $fixtures, config: $config, profile: $profile);
        $guide = 'Weitere Informationen finden Sie hier: '.EmailWritingBlocks::INTERNATIONAL_SECURITY_TXT;
        self::assertStringEndsWith("Ich stehe gern für ein Gespräch zur Verfügung.\n\n$guide", $draft['body']);
        self::assertContains('T03', array_column((new EmailBlockLint())->inspect($draft, $context), 'rule'));
    }

    #[DataProvider('multiFindingEmails')]
    public function testMultiFindingEmailSnapshot(string $snapshot, string $language, array $fixtures): void
    {
        [$draft, $context] = $this->renderMultiFindingEmail($language, $fixtures);
        $lint = new EmailBlockLint();
        self::assertSame([], $lint->inspect($draft, $context));
        $edited = array_replace($draft, ['body'=>str_replace('=sample-1', '=altered', $draft['body'])]);
        self::assertContains('ABDECKUNG', array_column($lint->inspect($edited, $context), 'rule'));
        self::assertStringEqualsFile(__DIR__.'/fixtures/multi-finding-email/'.$snapshot.'.txt',
            $draft['subject']."\n\n".$draft['body']."\n");
    }

    public function testLintRejectsUnassignedXssProofInStoredTwoHostMixedEmail(): void
    {
        [$draft, $context] = $this->renderMultiFindingEmail('de', self::MIXED_TWO_HOSTS);
        $legacyOpenings = [
            'Der Verdacht auf SQL-Injection betrifft den Parameter „id“ auf „/catalog“.',
            'Der Verdacht auf SQL-Injection betrifft den Parameter „filter“ auf „/products“.',
        ];
        $labels = ['Betroffener Aufruf:', 'XSS-PoC-URL:'];
        foreach ($context['bundleSections'] as $index => &$section) {
            $currentHeader = $section['heading']."\n".$labels[$index]."\n";
            $legacyHeading = ($index + 1).'. '.$legacyOpenings[$index];
            $legacyHeader = $legacyHeading."\n";
            $legacyTextLength = $section['length'] - strlen($labels[$index]."\n");
            $legacyText = substr(strstr($context['technical'], $currentHeader), strlen($currentHeader), $legacyTextLength);
            $draft['body'] = str_replace($currentHeader, $legacyHeader, $draft['body']);
            $context['technical'] = str_replace($currentHeader, $legacyHeader, $context['technical']);
            $section = array_replace($section, [
                'heading'=>$legacyHeading, 'opening'=>$legacyOpenings[$index],
                'sha256'=>hash('sha256', $legacyText), 'length'=>$legacyTextLength,
            ]);
        }
        unset($section);

        $hits = (new EmailBlockLint())->inspect($draft, $context);
        self::assertSame(['XSS-POC'], array_column($hits, 'rule'));
        self::assertSame('case-2', $hits[0]['member']);
        self::assertSame('error', $hits[0]['severity']);
    }

    public function testMultiFindingLintRejectsXssProofUnderTheWrongNumberedFinding(): void
    {
        [$draft, $context] = $this->renderMultiFindingEmail('de', self::MIXED_TWO_HOSTS);
        $sqlProof = 'https://www.example.com/catalog?id=sample-1';
        $xssProof = 'https://shop.example.com/products?filter=sample-2';
        $draft['body'] = strtr($draft['body'], [$sqlProof=>$xssProof, $xssProof=>$sqlProof]);

        $hits = array_column((new EmailBlockLint())->inspect($draft, $context), null, 'rule');
        self::assertSame('case-2', $hits['XSS-POC']['member']);
        self::assertSame('error', $hits['XSS-POC']['severity']);
    }

    #[DataProvider('platformBundleSnapshots')]
    public function testPlatformBundleSnapshot(string $snapshot, string $lastParameter): void
    {
        $fixtures = [];
        for ($i = 1; $i <= 9; ++$i) {
            $fixtures[] = ["estate-$i.example", '/search', $i === 9 ? $lastParameter : 'q', ['xss_confirmed'], 'FIXTURE'];
        }
        [$draft, $context] = $this->renderMultiFindingEmail('en', $fixtures, platform: true);
        $lint = new EmailBlockLint();
        self::assertSame([], $lint->inspect($draft, $context));
        self::assertStringEqualsFile(__DIR__.'/fixtures/multi-finding-email/'.$snapshot.'.txt', $draft['subject']."\n\n".$draft['body']."\n");
        [$stored] = $this->renderMultiFindingEmail('en', $fixtures, platform: true,
            config: [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SITE_SALUTATION]);
        self::assertSame($draft, $stored);
        self::assertSame(9, preg_match_all('/^- estate-\d+\.example /m', $draft['body']));
        if ($lastParameter === 'q') {
            self::assertStringContainsString('Shared finding: XSS – parameter “q” on “/search”.', $draft['body']);
        } else {
            self::assertStringNotContainsString('Shared finding:', $draft['body']);
            self::assertStringNotContainsString('the finding below affects all', $draft['body']);
            self::assertSame(9, preg_match_all('/^- estate-\d+\.example \(XSS – parameter “(?:q|query)” on “\/search”\) — /m', $draft['body']));
        }

        $missingAttribution = str_replace($context['platformStatement']."\n\n", '', $draft['body']);
        $extraFinding = str_replace('Affected installations:', "Finding 9 · XSS\n\nAffected installations:", $draft['body']);
        $heading = explode("\n\n", $context['platformTechnical'], 2)[0];
        foreach ([$missingAttribution, $extraFinding, $draft['body']."\n\n".$heading, $draft['body']."\n\n".$context['platformTechnical']] as $invalid) {
            $hits = $lint->inspect(['body'=>$invalid] + $draft, $context);
            self::assertContains('PLATTFORM', array_column(array_filter($hits, static fn (array $hit): bool => $hit['severity'] === 'error'), 'rule'));
        }
        $changedProof = str_replace('=sample-9', '=altered', $draft['body']);
        self::assertContains('ABDECKUNG', array_column($lint->inspect(['body'=>$changedProof] + $draft, $context), 'rule'));
    }

    public static function platformBundleSnapshots(): iterable
    {
        yield 'shared parameter' => ['platform-nine-en', 'q'];
        yield 'deviating parameter' => ['platform-nine-parameter-variant-en', 'query'];
    }

    #[TestWith(['en', true])]
    #[TestWith(['de', true])]
    #[TestWith(['en', false])]
    #[TestWith(['de', false])]
    public function testCurrentThreeSiteBundleUsesTheSelectedOperatorMailbox(string $language, bool $platform): void
    {
        $fixtures = [
            ['hotel-one.example', '/search', 'q', ['xss_confirmed'], 'REPORT MARKER'],
            ['hotel-two.example', '/search', 'q', ['xss_confirmed'], 'REPORT MARKER'],
            ['hotel-three.example', '/find', 'query', ['xss_confirmed'], 'REPORT MARKER'],
        ];
        $source = 'https://operator.example/impressum';
        $mailbox = ['domain'=>'operator.example', 'operator'=>'Cloud Hotel GmbH & Co. KG', 'source'=>$source,
            'destination'=>'contact@operator.example', 'revision'=>'chosen-mailbox', 'relation'=>'direct', 'purpose'=>''];
        $config = [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_BUNDLE_FOLLOWUP];
        [$draft, $context] = $this->renderMultiFindingEmail($language, $fixtures, platform: $platform, config: $config, bundleMailbox: $mailbox);
        $de = $language === 'de';
        $body = $draft['body'];
        $greeting = $de ? 'Guten Tag an das Team der Cloud Hotel GmbH & Co. KG,' : 'Dear Cloud Hotel GmbH & Co. KG team,';
        $opening = $de ? 'ich möchte Ihnen vertraulich Cross-Site-Scripting-Lücken auf den unten aufgeführten Websites melden.'
            : 'I would like to report security findings on the websites listed below to you confidentially.';
        $forward = EmailWritingBlocks::managedForwarding(false, $language);
        self::assertStringStartsWith("$greeting\n\n$opening $forward", $body);
        self::assertSame(1, substr_count($body, $forward));
        self::assertStringContainsString($de ? 'Die Befunde betreffen die URL-Parameter „q“ und „query“ unter „/search“ und „/find“ auf den unten aufgeführten Websites.'
            : 'The issues affect the URL parameters “q” and “query” under “/search” and “/find” on the websites listed below.', $body);
        self::assertStringContainsString($de ? 'und zeigt eine Messagebox mit dem Text „REPORT MARKER“' : 'and show a message box containing “REPORT MARKER”', $body);
        self::assertStringContainsString($de ? 'Parameter „query“ unter „/find“' : 'parameter “query” under “/find”', $body);
        self::assertStringContainsString($de ? "Das Impressum des Betreibers unter $source nennt diese Adresse."
            : "The operator’s imprint at $source lists this address.", $body);
        if ($platform) {
            self::assertStringContainsString($de ? 'Alle aufgeführten Websites verwenden dieselbe Software, sodass eine Korrektur im gemeinsamen Code'
                : 'All the listed websites run the same software, so a fix in the shared code', $body);
        }
        foreach ($fixtures as $index => [$host, $path, $parameter]) {
            $proof = "https://$host$path?$parameter=sample-".($index + 1);
            self::assertSame(1, substr_count($body, $proof));
        }
        self::assertStringNotContainsString('Sitemap', $body);
        self::assertStringNotContainsString('parameter and path per installation below', $body);
        self::assertStringNotContainsString('Parameter und Pfad je Installation unten aufgeführt', $body);
        self::assertSame($source, $context['contactSource']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
    }

    #[TestWith(['en', 'US'])]
    #[TestWith(['de', 'FR'])]
    #[TestWith(['en', 'CH'])]
    #[TestWith(['de', 'AT'])]
    #[TestWith(['de', null])]
    #[TestWith(['en', null])]
    #[TestWith(['de', null, true])]
    #[TestWith(['en', null, true])]
    public function testBundleSecurityTxtAdviceUsesTheProfilePositionAndExplainsTheFile(string $language, ?string $country, bool $guideOnly = false): void
    {
        $de = $language === 'de';
        $bsi = 'https://www.bsi.bund.de/guide.html';
        $offer = $de ? 'Ich stehe gern für ein Gespräch zur Verfügung.' : 'I am happy to discuss this in a meeting.';
        $signoff = $de ? 'Mit freundlichen Grüßen' : 'Kind regards';
        $germanAdvice = $guideOnly ? "Weitere Informationen finden Sie hier: $bsi" : "Ich empfehle eine security.txt. Informationen vom BSI:\n\n$bsi";
        $englishAdvice = ($guideOnly ? '' : "More information is available here:\n\n").EmailWritingBlocks::INTERNATIONAL_SECURITY_TXT;
        $profile = ['blocks'=>[
            ['name'=>'offer', 'position'=>'closing', 'text'=>$offer],
            ['name'=>'securitytxt_de', 'position'=>'closing', 'text'=>$germanAdvice],
            ['name'=>'securitytxt_en', 'position'=>'closing', 'text'=>$englishAdvice],
            ['name'=>'signature', 'position'=>'closing', 'text'=>$signoff],
        ]];
        $mailbox = ['source'=>'https://operator.example/impressum', 'destination'=>'contact@operator.example', 'revision'=>'chosen',
            'relation'=>'direct', 'purpose'=>'', 'country'=>$country];
        $config = [EmailWritingBlocks::TEMPLATE_V2=>true, EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_BUNDLE_FOLLOWUP];
        [$draft, $context] = $this->renderMultiFindingEmail($language, self::MIXED_TWO_HOSTS, config: $config, profile: $profile, bundleMailbox: $mailbox);
        $advice = $de
            ? 'Ich empfehle, eine security.txt zu veröffentlichen. In dieser Textdatei können Sie angeben, wohin Sicherheitsmeldungen geschickt werden sollen, damit sie das zuständige Team erreichen. Eine Anleitung finden Sie unter '
            : 'I recommend publishing a security.txt. This text file tells researchers where to report vulnerabilities so their reports reach the right team. A guide is available at ';
        $guide = in_array($country, ['AT', 'CH'], true) ? $bsi : EmailWritingBlocks::INTERNATIONAL_SECURITY_TXT;
        $neutral = $de
            ? 'Ich empfehle, eine security.txt unter /.well-known/security.txt zu veröffentlichen, damit Sicherheitsforschende das zuständige Team erreichen.'
            : 'I recommend publishing a security.txt at /.well-known/security.txt so researchers can reach the right team.';
        $expectedAdvice = match (true) {
            $country !== null => $advice.$guide,
            !$de => "$neutral\n\n$englishAdvice",
            $guideOnly => "$neutral\n\n$germanAdvice",
            default => $germanAdvice,
        };
        self::assertStringEndsWith("$offer\n\n$expectedAdvice\n\n$signoff", $draft['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
    }

    public function testStoredPlatformBundleKeepsItsFrozenContentHash(): void
    {
        $config = [EmailWritingBlocks::TEMPLATE_V2=>true, EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_BUNDLE];
        $profile = ['blocks'=>[
            ['name'=>'securitytxt_de', 'position'=>'closing',
                'text'=>"Ich empfehle eine security.txt. Informationen vom BSI:\n\nhttps://www.bsi.bund.de/guide.html"],
        ]];
        [$draft] = $this->renderMultiFindingEmail('de', self::MIXED_TWO_HOSTS, platform: true, config: $config, profile: $profile);
        self::assertSame('Sicherheitsmeldung: XSS und Verdacht auf SQL-Injection auf 2 Websites mit Molnkontoret', $draft['subject']);
        self::assertStringEndsWith("Weitere Informationen finden Sie hier:\n\n".EmailWritingBlocks::INTERNATIONAL_SECURITY_TXT, $draft['body']);
        // Revision 4 with the public fallback copy.
        self::assertSame('2ea30df7f0c75bb44ed0b1445589aa6a34b972a3ff89c8f6ecaafe6d0004d61e',
            DisclosureStageQueue::gmailContentHash($draft + ['recipient'=>'security@example.com']));
        [$withSequence] = $this->renderMultiFindingEmail('de', self::MIXED_TWO_HOSTS, platform: true, config: $config, profile: $profile,
            bundleSequence: ['part'=>2, 'parts'=>3, 'totalSites'=>8]);
        self::assertSame($draft, $withSequence);
    }

    #[TestWith(['en'])]
    #[TestWith(['de'])]
    public function testPlatformInstallationListsEachFindingUnderItsHost(string $language): void
    {
        $fixtures = [
            ['www.example.com', '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
            ['www.example.com', '/preview', 'title', ['xss_confirmed'], 'FIXTURE'],
            ['shop.example.com', '/catalog', 'id', ['sqli_suspected'], null],
            ['shop.example.com', '/products', 'filter', ['sqli_suspected'], null],
            ['help.example.com', '/support', 'key', ['xss_confirmed'], 'FIXTURE'],
        ];
        $config = [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_BUNDLE_FOLLOWUP];
        [$draft, $context] = $this->renderMultiFindingEmail($language, $fixtures, platform: true, config: $config);
        $body = $draft['body'];
        foreach (array_slice($fixtures, 0, 4) as $index => [$host, $path, $parameter]) {
            $row = preg_quote("https://$host$path?$parameter=sample-".($index + 1), '~');
            self::assertMatchesRegularExpression('~^  - [^\r\n]+ — '.$row.'$~m', $body);
        }
        foreach (['www.example.com', 'shop.example.com'] as $host) {
            self::assertSame(1, substr_count($body, "\n- $host\n  - "));
        }
        self::assertSame(4, substr_count($body, "\n  - "));
        $excerpt = $language === 'de' ? '„Fixture: database query failed.“' : '“Fixture: database query failed.”';
        self::assertStringContainsString("\n    ".$excerpt, $body);
        self::assertMatchesRegularExpression('~^- help\.example\.com .*https://help\.example\.com/support\?key=sample-5$~m', $body);
        self::assertStringNotContainsString(' | ', $body);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));

        $signoff = $language === 'de' ? 'Teilen Sie mir bitte mit, sobald die Schwachstelle behoben wurde.'
            : 'Please tell me when the issue has been resolved.';
        $pluralSignoff = $language === 'de' ? 'Teilen Sie mir bitte mit, sobald die Schwachstellen behoben wurden.'
            : 'Please tell me when the issues have been resolved.';
        $profile = ['blocks'=>[['name'=>'retest', 'position'=>'closing', 'text'=>$signoff]]];
        [$singleSite, $context] = $this->renderMultiFindingEmail($language, array_slice($fixtures, 0, 2), platform: true, config: $config, profile: $profile);
        self::assertSame(2, substr_count($singleSite['body'], "\n  - "));
        self::assertStringEndsWith($pluralSignoff, $singleSite['body']);
        self::assertStringNotContainsString($signoff, $singleSite['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($singleSite, $context));

        $config[EmailWritingBlocks::TEMPLATE_V4] = EmailWritingBlocks::TEMPLATE_V4_BUNDLE;
        [$frozen, $context] = $this->renderMultiFindingEmail($language, $fixtures, platform: true, config: $config);
        self::assertMatchesRegularExpression('~^- www\.example\.com .*https://www\.example\.com/search\?q=sample-1 \| .*https://www\.example\.com/preview\?title=sample-2$~m', $frozen['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($frozen, $context));
    }

    #[TestWith(['en', false])]
    #[TestWith(['de', false])]
    #[TestWith(['en', true])]
    #[TestWith(['de', true])]
    public function testBundlePartNumberAppearsInTheOpeningAndSubject(string $language, bool $platform): void
    {
        $config = [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_BUNDLE_FOLLOWUP];
        $sequence = ['part'=>2, 'parts'=>3, 'totalSites'=>8];
        [$draft, $context] = $this->renderMultiFindingEmail($language, self::MIXED_TWO_HOSTS, platform: $platform, config: $config, bundleSequence: $sequence);
        $label = $language === 'de' ? 'Teil 2 von 3 (insgesamt 8 Websites)' : 'Part 2 of 3 (8 websites in total)';
        self::assertStringEndsWith(' · '.$label, $draft['subject']);
        self::assertStringContainsString("\n\n$label.\n\n", $context['opening']);
        self::assertStringContainsString($language === 'de'
            ? 'Alle 8 in den Teilen dieser Meldung aufgeführten Websites verwenden dieselbe Software, sodass Korrekturen im gemeinsamen Code auf allen Websites greifen können.'
            : 'All 8 websites covered across the parts of this report run the same software, so fixes in the shared code can address these issues across all of them.', $context['opening']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));

        [$onePart] = $this->renderMultiFindingEmail($language, self::MIXED_TWO_HOSTS, platform: $platform, config: $config,
            bundleSequence: ['part'=>1, 'parts'=>1, 'totalSites'=>2]);
        [$unnumbered] = $this->renderMultiFindingEmail($language, self::MIXED_TWO_HOSTS, platform: $platform, config: $config);
        self::assertSame($unnumbered, $onePart);

        $config[EmailWritingBlocks::TEMPLATE_V4] = EmailWritingBlocks::TEMPLATE_V4_BUNDLE;
        [$frozen] = $this->renderMultiFindingEmail($language, self::MIXED_TWO_HOSTS, platform: $platform, config: $config);
        [$frozenWithSequence] = $this->renderMultiFindingEmail($language, self::MIXED_TWO_HOSTS, platform: $platform, config: $config, bundleSequence: $sequence);
        self::assertSame($frozen, $frozenWithSequence);
    }

    public function testPlatformBundleComparesFullNormalizedPocPaths(): void
    {
        $lead = ['estate-1.example', '/shop/123/search', 'q', ['xss_confirmed'], 'FIXTURE'];
        $different = ['estate-2.example', '/shop/456/contact', 'q', ['xss_confirmed'], 'FIXTURE'];
        $equivalent = ['estate-2.example', '/shop/123/./%73earch', 'q', ['xss_confirmed'], 'FIXTURE'];
        [$draft, $context] = $this->renderMultiFindingEmail('en', [$lead, $different], platform: true);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
        self::assertStringNotContainsString('Shared finding:', $draft['body']);
        self::assertStringContainsString('- estate-1.example (XSS – parameter “q” on “/shop/123/search”) — https://estate-1.example/shop/123/search?q=sample-1', $draft['body']);
        self::assertStringContainsString('- estate-2.example (XSS – parameter “q” on “/shop/456/contact”) — https://estate-2.example/shop/456/contact?q=sample-2', $draft['body']);

        [$draft, $context] = $this->renderMultiFindingEmail('en', [$lead, $equivalent], platform: true);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
        self::assertStringContainsString('Shared finding: XSS – parameter “q” on “/shop/123/search”.', $draft['body']);
        self::assertStringContainsString('- estate-2.example — https://estate-2.example/shop/123/./%73earch?q=sample-2', $draft['body']);

        [$draft, $context] = $this->renderMultiFindingEmail('en', [
            ['estate-1.example', '/shop/123/search;limit=1', 'q', ['xss_confirmed'], 'FIXTURE'],
            ['estate-2.example', '/shop/123/search%3blimit=1', 'q', ['xss_confirmed'], 'FIXTURE'],
        ], platform: true);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
        self::assertStringNotContainsString('Shared finding:', $draft['body']);
        self::assertStringContainsString('on “/shop/123/search%3Blimit=1”', $draft['body']);
    }

    public function testPlatformFinalLintAllowsFileReferencesAndRejectsAdditionalInstallationsAndUrls(): void
    {
        [$draft, $context] = $this->renderMultiFindingEmail('en', [
            ['estate-1.example', '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
            ['estate-2.example', '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
            ['estate-2.example', '/archive', 'q', ['xss_confirmed'], 'FIXTURE'],
        ], platform: true);
        $lint = new EmailBlockLint();
        self::assertSame([], $lint->inspect($draft, $context));
        self::assertStringContainsString('Finding: XSS (parameter and path per installation below)', $draft['body']);
        self::assertStringContainsString('- estate-1.example (XSS – parameter “q” on “/search”) — ', $draft['body']);
        self::assertStringContainsString(' | (XSS – parameter “q” on “/archive”) — ', $draft['body']);
        self::assertSame([], $lint->inspect(['body'=>$draft['body']."\n\nThank you for checking estate-2.example."] + $draft, $context));
        self::assertSame([], $lint->inspect(['body'=>$draft['body']."\n\nContact technical.support@estate-2.example."] + $draft, $context));
        foreach (['Bitte prüfen Sie die Datei search.ts.', 'Bitte prüfen Sie die Datei composer.lock.',
            'Bitte prüfen Sie die Datei /catalog.php.', 'See catalog.php and bundle.JS.',
            'See /cache/releases.com/assets.', 'See composer.lock/metadata.', 'See composer.lock.example.'] as $addition) {
            self::assertSame([], $lint->inspect(['body'=>$draft['body']."\n\n".$addition] + $draft, $context), $addition);
        }

        foreach ([
            '- outsider.example — https://outsider.example/',
            '- outsider.com',
            'outsider.co — another installation',
            'Site: outsider.de',
            'See https://outsider.example/ for another installation.',
            'See https://outsider.php/ for another installation.',
            'See https://outsider.ts/ for another installation.',
            'See outsider.org/catalog for another installation.',
            'See www.outsider.example for another installation.',
            'See ftp://outsider.lock for another installation.',
            'See //192.0.2.1/catalog for another installation.',
            'See //bücher。example/catalog for another installation.',
            'Weitere betroffene Installation: outsider.site',
            'Other sites include sub.OUTSIDER.NET.',
            'Other sites include bücher。de.',
            'Contact contact@outsider.example.org.',
            'Weitere betroffene Installation: molnkontoret.example.org',
            'See https://estate-2.example/elsewhere for another installation.',
            'See this again: https://estate-2.example/search?q=sample-2',
        ] as $addition) {
            $edited = ['body'=>$draft['body']."\n\n".$addition] + $draft;
            $hits = $lint->inspect($edited, $context);
            self::assertContains('platform_installations', array_column($hits, 'block'), $addition);
        }
        foreach (['outsider.com', 'https://outsider.example/'] as $addition) {
            $hits = $lint->inspect(['subject'=>$draft['subject'].' and '.$addition] + $draft, $context);
            self::assertContains('platform_installations', array_column($hits, 'block'));
        }
    }

    #[TestWith(['en', 'Security report: XSS on 1 website using molnkontoret.example', 'Dear team,',
        'The page https://molnkontoret.example/contact lists this address.', 'I am contacting you because the finding below affects the website listed below.'])]
    #[TestWith(['de', 'Sicherheitsmeldung: XSS auf 1 Website mit molnkontoret.example', 'Guten Tag,',
        'Die Seite https://molnkontoret.example/contact nennt diese Adresse.', 'Ich wende mich an Sie, weil der folgende Befund die unten aufgeführte Website betrifft.'])]
    public function testPlatformBundleWithoutTenantEvidenceUsesPublishedContactPage(string $language, string $subject, string $greeting,
        string $reason, string $statement): void
    {
        [$draft, $context] = $this->renderMultiFindingEmail($language, [
            ['estate-1.example', '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
        ], platform: true, withPlatformEvidence: false);
        self::assertSame($subject, $draft['subject']);
        self::assertStringStartsWith("$greeting\n\n$reason\n\n$statement", $draft['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
    }

    public function testPlatformBundleNamesChangedPathAndTypeAndKeepsResponseExcerptInGerman(): void
    {
        [$draft, $context] = $this->renderMultiFindingEmail('de', [
            ['estate-1.example', '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
            ['estate-2.example', '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
            ['estate-3.example', '/catalog', 'id', ['sqli_suspected'], null],
            ['estate-3.example', '/archive', 'q', ['xss_confirmed'], 'FIXTURE'],
        ], platform: true);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
        self::assertSame('Sicherheitsmeldung: XSS und Verdacht auf SQL-Injection auf 3 Websites mit Molnkontoret', $draft['subject']);
        self::assertStringStartsWith("Guten Tag an das Team von Molnkontoret,\n\nIn der Fußzeile von https://estate-1.example/ steht: „Hemsidan tillhandahålls av Molnkontoret.example“. "
            ."Ich melde Sicherheitsbefunde auf den unten aufgeführten Websites.\n\nDie Seite https://molnkontoret.example/contact nennt diese Adresse.", $draft['body']);
        self::assertStringContainsString('Befunde: XSS und Verdacht auf SQL-Injection (Parameter und Pfad je Installation unten aufgeführt)', $draft['body']);
        self::assertStringContainsString('- estate-1.example (XSS – Parameter „q“ auf „/search“) — ', $draft['body']);
        self::assertStringContainsString("- estate-3.example (Verdacht auf SQL-Injection – Parameter „id“ auf „/catalog“) — https://estate-3.example/catalog?id=sample-3\n"
            ."  Die Antwort deutet auf eine mögliche SQL-Injection hin. Einen Datenzugriff konnte ich nicht nachweisen.\n"
            ."  Auszug aus der Antwort:\n  „Fixture: database query failed.“\n"
            .'  (XSS – Parameter „q“ auf „/archive“) — https://estate-3.example/archive?q=sample-4', $draft['body']);
        self::assertSame(1, substr_count($draft['body'], 'Fixture: database query failed.'));
        self::assertSame(3, preg_match_all('/^- estate-\d+\.example /m', $draft['body']));
        $body = str_replace('  (XSS – Parameter „q“ auf „/archive“) — ', '  ', $draft['body']);
        $hits = (new EmailBlockLint())->inspect(['body'=>$body] + $draft, $context);
        self::assertContains('platform_findings', array_column($hits, 'block'));
    }

    public function testFrozenPlatformContactWithLegacyLayoutStillPassesLint(): void
    {
        [$draft, $context] = $this->renderMultiFindingEmail('en', [
            ['estate-1.example', '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
            ['estate-2.example', '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
        ], legacyPlatform: true);
        self::assertArrayNotHasKey('platformBundle', $context);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBundledSqlPathPayloadRendersItsOwnLocation(bool $platform): void
    {
        [$draft, $context] = $this->renderMultiFindingEmail('en', [
            ['estate-1.example', '/catalog/path-fixture', null, ['sqli_suspected'], null],
            ['estate-2.example', '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
        ], platform: $platform);
        self::assertStringContainsString('the path segment after “/catalog/” in the URL', $draft['body']);
        self::assertStringContainsString('parameter “q” on “/search”', $draft['body']);
        self::assertSame(1, substr_count($draft['body'], 'path-fixture'));
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testBundledXssPathCauseMatchesMemberLocations(bool $platform, bool $mixed): void
    {
        [$draft, $context] = $this->renderMultiFindingEmail('en', [
            ['estate-1.example', '/catalog/path-fixture', null, ['xss_confirmed'], null],
            ['estate-2.example', $mixed ? '/search' : '/catalog/path-fixture', $mixed ? 'q' : null, ['xss_confirmed'], null],
        ], platform: $platform);
        self::assertSame(1, substr_count($draft['body'], EmailPreparationService::xssPathCause('en')));
        self::assertSame((int) $mixed, substr_count($draft['body'], EmailPreparationService::xssRemediationSlots('en', false)['xss_cause']));
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
    }

    #[TestWith(['en', 'All the listed websites run the same software',
        'On each installation listed below, the affected input is the path segment after “/catalog/” in the URL.'])]
    #[TestWith(['de', 'Alle aufgeführten Websites verwenden dieselbe Software',
        'Auf jeder unten aufgeführten Installation ist das Pfadsegment nach „/catalog/“ in der URL betroffen.'])]
    public function testCurrentPlatformBundleNamesTheSharedAffectedPathSegment(string $language, string $software, string $location): void
    {
        [$draft, $context] = $this->renderMultiFindingEmail($language, [
            ['estate-1.example', '/catalog/path-fixture', null, ['xss_confirmed'], null],
            ['estate-2.example', '/catalog/path-fixture', null, ['xss_confirmed'], null],
        ], platform: true, config: [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_BUNDLE]);

        self::assertStringContainsString($software, $draft['body']);
        self::assertStringContainsString($location, $draft['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
    }

    #[TestWith(['en', 'I found a cross-site scripting vulnerability on your website www.workshop.example and would like to report it to you confidentially.',
        'The issue affects the URL parameter “q” on “/search”.', ['q'], 'ac2942424197c833652289666e4c07442555b60a92d1c62e6f18c41f5a29d65e'])]
    #[TestWith(['de', 'ich habe auf Ihrer Website www.workshop.example eine Cross-Site-Scripting-Lücke festgestellt und möchte sie Ihnen vertraulich melden.',
        'Betroffen ist der URL-Parameter „q“ unter „/search“.', ['q'], '2eee5199372ec347efd122b5b24034a2bf514240337e59bfa592d2f914a52d57'])]
    #[TestWith(['en', 'I found multiple cross-site scripting vulnerabilities on your website www.workshop.example and would like to report them to you confidentially.',
        'The issues affect the URL parameters “q”, “title” under “/search”.', ['q', 'title'], 'bd954e8c512ea936037db8388c8c2da33e5266d500bc30bdda8ea8336fb5f10d'])]
    #[TestWith(['de', 'ich habe auf Ihrer Website www.workshop.example mehrere Cross-Site-Scripting-Lücken festgestellt und möchte sie Ihnen vertraulich melden.',
        'Betroffen sind die URL-Parameter „q“, „title“ unter „/search“.', ['q', 'title'], 'bc3de46dec28ba4c9478b454994c3bb13bbb7570f491e4b9709d0157550875a4'])]
    public function testUnbundledFindingWording(string $language, string $statement, string $opening, array $parameters, string $frozenBodyHash): void
    {
        $host = 'www.workshop.example';
        [$basis, $config, $writer, $db] = $this->postWriterFixture('Team,', '', $language, false);
        $basis['caseMembers']['case-1'] += ['components'=>self::XSS, 'path'=>'/search', 'functionEvidence'=>[]];
        $basis['caseMembers']['case-1']['parameters'] = $parameters;
        $basis['selected_findings'] = self::XSS;
        $cause = EmailPreparationService::xssRemediationSlots($language, false);
        $basis['technical'] .= "\n\n".implode("\n\n", [...$cause, EmailPreparationService::OWASP_XSS]);
        $config['blockValues'] = EmailWritingBlocks::values($host, $host, 'XSS', ['language'=>$language, 'components'=>self::XSS]);
        $writer['opening'] = WriterCaseLocation::opening($parameters, '/search', $language);
        if ($language === 'en') $writer['opening'] = str_replace(' under ', ' on ', $writer['opening']);
        $profiles = new EmailWritingProfileService($db);
        $config[EmailWritingBlocks::TEMPLATE_V2] = true;
        $frozen = EmailWritingBlocks::renderRevision($basis, $writer, $config, $profiles);
        // The baseline body locks the rendering before the V4 gates apply.
        self::assertSame($frozenBodyHash, hash('sha256', $frozen['body']));
        self::assertSame($writer['opening'], $frozen['opening']);
        self::assertStringContainsString($cause['xss_cause'], $frozen['body']);
        $updated = EmailWritingBlocks::renderRevision($basis, $writer, $config + [EmailWritingBlocks::TEMPLATE_V4=>true], $profiles);
        $revised = EmailWritingBlocks::renderRevision($basis, $writer, $config + [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_REVISION], $profiles);
        self::assertSame($statement, $updated['intro']['statement']);
        self::assertSame($opening, $updated['opening']);
        if (count($parameters) === 1) {
            self::assertSame($frozen, $updated);
            self::assertSame($frozen, $revised);
        } else {
            self::assertStringContainsString($language === 'en' ? 'parameter values' : 'Parameterwerte', $updated['body']);
            self::assertSame(str_replace($language === 'en' ? '”, “' : '“, „', $language === 'en' ? '” and “' : '“ und „', $opening), $revised['opening']);
        }
    }

    #[TestWith(['en', 'The issues affect the URL parameters “q”, “title” under “/search”.',
        'Trace the parameter values to the points where the page renders them. Those outputs may be missing encoding for their respective contexts.'])]
    #[TestWith(['de', 'Betroffen sind die URL-Parameter „q“, „title“ unter „/search“.',
        'Bitte prüfen Sie im Code, an welchen Stellen die Anwendung die Parameterwerte in die Seite einfügt. Möglicherweise fehlt die passende Kodierung für den jeweiligen Ausgabekontext.'])]
    public function testDistinctParametersOnTheSamePathUsePluralWording(string $language, string $opening, string $cause): void
    {
        $fixtures = [
            ['www.example.com', '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
            ['www.example.com', '/search', 'title', ['xss_confirmed'], 'FIXTURE'],
        ];
        $config = [EmailWritingBlocks::TEMPLATE_V2=>true];
        [$frozen] = $this->renderMultiFindingEmail($language, $fixtures, config: $config);
        [$updated, $context] = $this->renderMultiFindingEmail($language, $fixtures, config: $config + [EmailWritingBlocks::TEMPLATE_V4=>true]);
        self::assertStringNotContainsString($opening, $frozen['body']);
        self::assertStringContainsString(EmailPreparationService::xssRemediationSlots($language, false)['xss_cause'], $frozen['body']);
        self::assertStringContainsString($opening, $updated['body']);
        self::assertStringContainsString($cause, $updated['body']);
        $hits = (new EmailBlockLint())->inspect($updated, $context);
        self::assertSame($language === 'de' ? ['finding_wording'] : [], array_column($hits, 'block'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testV4FindingWordingSkipsRenderedResponseExcerpts(bool $platform): void
    {
        $phrase = 'The parameter value is invalid';
        [$draft, $context] = $this->renderMultiFindingEmail('en', [
            ['www.example.com', '/catalog', 'id', ['sqli_suspected'], null],
            ['www.example.com', '/search', 'q', ['xss_confirmed'], $phrase],
        ], platform: $platform, config: [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_REVISION],
            excerpts: ['sqli_suspected'=>$phrase]);

        $lint = new EmailBlockLint();
        $indent = $platform ? '  ' : '';
        $excerpt = "{$indent}Excerpt from the response:\n{$indent}“{$phrase}”";
        self::assertStringContainsString($excerpt, $draft['body']);
        self::assertStringContainsString('message box containing “'.$phrase.'”', $draft['body']);
        self::assertSame([], $lint->inspect($draft, $context));

        $edited = ['body'=>$draft['body']."\n\n$phrase."] + $draft;
        $hits = $lint->inspect($edited, $context);
        self::assertSame(['finding_wording'], array_column($hits, 'block'));
        self::assertSame('error', $hits[0]['severity']);

        $alteredExcerpt = str_replace($phrase, 'The response changed.', $excerpt);
        $alteredEvidence = ['body'=>str_replace($excerpt, $alteredExcerpt, $draft['body'])] + $draft;
        self::assertContains('ABDECKUNG', array_column($lint->inspect($alteredEvidence, $context), 'rule'));
    }

    #[DataProvider('revisedMultiFindingCopy')]
    public function testRevisedV4RendersPluralFixedBlocksAndProofLabels(string $language, array $copy): void
    {
        $host = 'www.example.com';
        $fixtures = array_map(static fn (string $parameter): array => [$host, '/search', $parameter, ['xss_confirmed'], 'FIXTURE'], $copy['parameters']);
        $profile = [
            'blocks'=>[
                ['name'=>'acknowledgement', 'position'=>'closing', 'text'=>$copy['singularAcknowledgement']],
                ['name'=>'help_offer', 'position'=>'closing', 'text'=>$copy['singularHelp']],
            ],
            'technicalSlots'=>[$language=>[
                'xss_cause'=>$copy['singularCause'],
                'xss_remediation'=>$copy['singularRemediation'],
                'xss_owasp_intro'=>$copy['referenceIntro'],
            ]],
        ];
        [$legacy, $legacyContext] = $this->renderMultiFindingEmail($language, $fixtures, config: [EmailWritingBlocks::TEMPLATE_V4=>true], profile: $profile);
        $config = [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_REVISION];
        [$draft, $context] = $this->renderMultiFindingEmail($language, $fixtures, config: $config, profile: $profile);
        foreach (['Cause', 'Remediation', 'Acknowledgement', 'Help'] as $block) {
            self::assertStringContainsString($copy['singular'.$block], $legacy['body']);
            self::assertStringNotContainsString($copy['singular'.$block], $draft['body']);
            self::assertStringContainsString($copy['plural'.$block], $draft['body']);
        }
        self::assertStringContainsString($copy['referenceIntro'], $draft['body']);
        self::assertStringContainsString($copy['site'], $draft['body']);
        self::assertStringContainsString($copy['location'], $draft['body']);
        foreach ($copy['parameters'] as $index => $parameter) {
            $proof = "https://$host/search?$parameter=sample-".($index + 1);
            self::assertStringContainsString($copy['oldLabel']."\n".$proof, $legacy['body']);
            self::assertStringContainsString($copy['label']."\n".$proof, $draft['body']);
        }
        self::assertStringNotContainsString($copy['oldLabel'], $draft['body']);
        self::assertContains('finding_wording', array_column((new EmailBlockLint())->inspect($legacy, $legacyContext), 'block'));
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));

        $edited = ['body'=>str_replace($copy['label']."\n", $copy['oldLabel']."\n", $draft['body'])] + $draft;
        self::assertContains('XSS-POC', array_column((new EmailBlockLint())->inspect($edited, $context), 'rule'));

        [$single] = $this->renderMultiFindingEmail($language, [$fixtures[0]], profile: $profile);
        [$singleV4] = $this->renderMultiFindingEmail($language, [$fixtures[0]], config: $config, profile: $profile);
        self::assertSame($single, $singleV4);
    }

    public static function revisedMultiFindingCopy(): iterable
    {
        yield 'English, two parameters' => ['en', [
            'parameters'=>['q', 'title'],
            'site'=>'on your website www.example.com',
            'location'=>'The issues affect the URL parameters “q” and “title” under “/search”.',
            'oldLabel'=>'XSS proof-of-concept URL:',
            'label'=>'Proof-of-concept URL:',
            'singularCause'=>'The parameter value is rendered without encoding.',
            'pluralCause'=>'Trace the parameter values to the points where the page renders them. Those outputs may be missing encoding for their respective contexts.',
            'singularRemediation'=>'Apply output encoding where the value is rendered.',
            'pluralRemediation'=>'Encode each value for its context at every point where it is rendered. Use safe browser APIs such as textContent for values displayed as plain text.',
            'singularAcknowledgement'=>'Please confirm receipt and tell me when the issue has been resolved.',
            'pluralAcknowledgement'=>'Please confirm receipt and tell me when the issues have been resolved.',
            'singularHelp'=>'I can help you prevent this issue and similar vulnerabilities.',
            'pluralHelp'=>'I can help you prevent these issues and similar vulnerabilities.',
            'referenceIntro'=>'See the OWASP reference:',
        ]];
        yield 'German, three parameters' => ['de', [
            'parameters'=>['q', 'title', 'sort'],
            'site'=>'auf Ihrer Website www.example.com',
            'location'=>'Betroffen sind die URL-Parameter „q“, „title“ und „sort“ unter „/search“.',
            'oldLabel'=>'XSS-PoC-URL:',
            'label'=>'PoC-URL:',
            'singularCause'=>'Dieses Verhalten deutet darauf hin, dass der Parameterwert nicht passend zum Ausgabekontext kodiert wird.',
            'pluralCause'=>'Dieses Verhalten deutet darauf hin, dass die Parameterwerte nicht passend zu ihrem Ausgabekontext kodiert werden.',
            'singularRemediation'=>'Wählen Sie die Kodierung für die Stelle, an der der Wert ausgegeben wird.',
            'pluralRemediation'=>'Kodieren Sie die Werte an jeder Ausgabestelle passend zum jeweiligen Kontext, um die Schwachstellen zu beheben. Wenn Sie die Werte im Browser einfügen, verwenden Sie sichere Textoperationen, damit der Browser sie als Text behandelt.',
            'singularAcknowledgement'=>'Bitte bestätigen Sie den Eingang und teilen Sie mir mit, sobald die Schwachstelle behoben wurde.',
            'pluralAcknowledgement'=>'Bitte bestätigen Sie den Eingang und teilen Sie mir mit, sobald die Schwachstellen behoben wurden.',
            'singularHelp'=>'Ich helfe Ihnen gerne, diese Schwachstelle und ähnliche Schwachstellen zu vermeiden.',
            'pluralHelp'=>'Ich helfe Ihnen gerne, diese Schwachstellen und ähnliche Schwachstellen zu vermeiden.',
            'referenceIntro'=>'Siehe OWASP-Referenz:',
        ]];
    }

    #[TestWith(['security@mail.example.co.uk', false])]
    #[TestWith(['security@example.com', true])]
    public function testV4SameHostBundleUsesRegistrableDomainForContactReason(string $recipient, bool $foreign): void
    {
        $host = 'www.example.co.uk';
        $source = 'https://www.example.co.uk/contact';
        $fixtures = [
            [$host, '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
            [$host, '/search', 'title', ['xss_confirmed'], 'FIXTURE'],
        ];
        $case = ['language'=>'en', 'recipient'=>$recipient, 'source'=>$source, 'components'=>self::XSS,
            'routes'=>[['source'=>$source, 'purpose'=>'security']]];
        $v4 = [EmailWritingBlocks::TEMPLATE_V4=>true];
        $storedValues = EmailWritingBlocks::values($host, $host, 'XSS', $case);
        $newValues = EmailWritingBlocks::values($host, $host, 'XSS', $case + $v4 + ['multiFinding'=>true]);
        self::assertNotSame('', $storedValues['{contact_reason}']);
        self::assertSame($foreign, $newValues['{contact_reason}'] !== '');
        self::assertSame($newValues['{contact_reason}'], $newValues['{kontaktgrund}']);

        $config = [EmailWritingBlocks::TEMPLATE_V2=>true, 'blockValues'=>$foreign ? $newValues : $storedValues];
        [$frozen] = $this->renderMultiFindingEmail('en', $fixtures,
            config: array_replace($config, ['blockValues'=>$storedValues]), recipient: $recipient);
        self::assertSame('77151ae0ab63b3f9a3de13ba58092caf4687119ea8fd0133e8b56a48b426894c', hash('sha256', $frozen['body']));
        self::assertStringContainsString($storedValues['{contact_reason}'], $frozen['body']);
        self::assertStringContainsString('1. XSS – parameter “q” on “/search”.', $frozen['body']);

        [$draft, $context] = $this->renderMultiFindingEmail('en', $fixtures, config: $config + $v4, recipient: $recipient);
        self::assertStringContainsString('I found two cross-site scripting vulnerabilities', $draft['body']);
        self::assertStringContainsString('The issues affect the URL parameters “q”, “title” under “/search”.', $draft['body']);
        self::assertStringContainsString('1. XSS – parameter “q” under “/search”.', $draft['body']);
        self::assertStringContainsString('2. XSS – parameter “title” under “/search”.', $draft['body']);
        self::assertSame($foreign, str_contains($draft['body'], $config['blockValues']['{contact_reason}']));
        self::assertStringNotContainsString("\n\n\n", $draft['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
    }

    public function testV4RemovesAnEmptyContactReasonSlotFromProfileBlocks(): void
    {
        [$basis, $config, $writer, $db] = $this->postWriterFixture('Dear team,', '', 'en', false, [
            ['name'=>'contact_reason_only', 'position'=>'opening', 'text'=>'{Kontaktgrund}.'],
            ['name'=>'contact_reason_inline', 'position'=>'opening', 'text'=>"First paragraph.\n\n{contact_reason}.\n\nLast paragraph."],
        ]);
        $basis['caseMembers']['case-1']['path'] = '/search';
        $basis['caseMembers']['case-1']['parameters'] = ['q', 'title'];
        $config['blockValues']['{contact_reason}'] = $config['blockValues']['{Kontaktgrund}'] = 'The contact page lists this address.';
        $rendered = EmailWritingBlocks::renderRevision($basis, $writer, $config + [EmailWritingBlocks::TEMPLATE_V4=>true], new EmailWritingProfileService($db));
        self::assertStringNotContainsString('The contact page lists this address.', $rendered['body']);
        self::assertStringNotContainsString("\n\n.\n\n", $rendered['body']);
        self::assertStringNotContainsString("\n\n\n", $rendered['body']);
        self::assertStringContainsString("First paragraph.\n\nLast paragraph.", $rendered['body']);
    }

    #[TestWith([false, '3c3274b0e757c76f3a8661fa8259bbbddca67f63cf19d7d63dbf59ebc931b5b3'])]
    #[TestWith([true, '8c0804a6d36a84abd5f23c8528b23e1923818429e27d6ae15d3a44c94f92a4a6'])]
    public function testDistinctPathsUseUnderInTheLocationSentence(bool $platform, string $frozenBodyHash): void
    {
        $fixtures = [
            ['www.example.com', '/search', 'q', ['xss_confirmed'], 'FIXTURE'],
            ['www.example.com', '/preview', 'q', ['xss_confirmed'], 'FIXTURE'],
        ];
        $config = [EmailWritingBlocks::TEMPLATE_V2=>true];
        [$frozen] = $this->renderMultiFindingEmail('en', $fixtures, platform: $platform, config: $config);
        self::assertSame($frozenBodyHash, hash('sha256', $frozen['body']));
        $config[EmailWritingBlocks::TEMPLATE_V3] = true;
        [$beforeMultiFinding] = $this->renderMultiFindingEmail('en', $fixtures, platform: $platform, config: $config);
        self::assertSame($frozen, $beforeMultiFinding);
        [$draft, $context] = $this->renderMultiFindingEmail('en', $fixtures, platform: $platform,
            config: $config + [EmailWritingBlocks::TEMPLATE_V4=>true]);
        self::assertStringContainsString('The issues occur under “/search” and “/preview”.', $draft['body']);
        self::assertStringContainsString('XSS – parameter “q” under “/search”', $draft['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($draft, $context));
        [$revised, $revisedContext] = $this->renderMultiFindingEmail('en', $fixtures, platform: $platform,
            config: $config + [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_REVISION]);
        self::assertStringContainsString(($platform ? 'on the website ' : 'on your website ').'www.example.com', $revised['body']);
        self::assertSame([], (new EmailBlockLint())->inspect($revised, $revisedContext));
    }

    public function testDuplicateLocationKeepsItsTemplateBytes(): void
    {
        $finding = ['www.example.com', '/search', 'q', ['xss_confirmed'], 'FIXTURE'];
        $reason = 'Your contact page lists this address for security reports.';
        $config = [EmailWritingBlocks::TEMPLATE_V2=>true, 'blockValues'=>['{contact_reason}'=>$reason]];
        $recipient = 'security@example.com';
        [$frozen] = $this->renderMultiFindingEmail('en', [$finding, $finding], config: $config, recipient: $recipient);
        [$updated] = $this->renderMultiFindingEmail('en', [$finding, $finding], config: $config + [EmailWritingBlocks::TEMPLATE_V4=>true], recipient: $recipient);
        [$revised] = $this->renderMultiFindingEmail('en', [$finding, $finding],
            config: $config + [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_REVISION], recipient: $recipient);
        self::assertStringContainsString($reason, $frozen['body']);
        self::assertSame($frozen, $updated);
        self::assertSame($frozen, $revised);
    }

    private function renderMultiFindingEmail(string $language, array $fixtures, bool $platform = false, bool $legacyPlatform = false,
        bool $withPlatformEvidence = true, array $config = [], ?string $recipient = null, array $profile = [],
        array $excerpts = ['sqli_suspected'=>'Fixture: database query failed.'], ?array $bundleMailbox = null, ?array $bundleSequence = null,
        ?LegacyEmailTemplateSentences $legacyTemplate = null): array
    {
        $service = (new \ReflectionClass(EmailPreparationService::class))->newInstanceWithoutConstructor();
        $technicalBlocks = new \ReflectionMethod($service, 'technicalBlocks');
        $members = $cases = [];
        foreach ($fixtures as $index => [$host, $path, $parameter, $codes, $box]) {
            $reference = 'case-'.($index + 1);
            $proof = 'https://'.$host.$path.($parameter === null ? '' : '?'.$parameter.'=sample-'.($index + 1));
            $components = EmailPreparationService::selectedFindings($codes);
            $blocks = $technicalBlocks->invoke($service, $host, $codes, $proof, $language, $excerpts, false);
            foreach ($blocks as &$block) {
                // Keep the fixture URLs inert while exercising the shared message box wording.
                if (array_key_exists('messageBox', $block)) $block['messageBox'] = $box;
            }
            unset($block);
            $members[$reference] = [
                'host'=>$host, 'components'=>$components, 'parameters'=>$parameter === null ? [] : [$parameter],
                'path'=>$parameter === null ? null : ($platform ? WriterCaseLocation::resolve($path, null, [])['path'] : $path),
                'requiresParameter'=>true, 'proofSha256'=>hash('sha256', $proof), 'functionEvidence'=>[], 'homePage'=>false,
            ];
            if ($parameter === null) $members[$reference]['inputLocation'] = WriterCaseLocation::pathInput($proof, 'path-fixture', null, []);
            $cases[] = $members[$reference] + ['reference'=>$reference, 'operator'=>'', 'technicalBlocks'=>$blocks];
        }
        $hosts = array_values(array_unique(array_column($cases, 'host')));
        $bundle = $platform ? EmailPreparationService::platformBundleText($cases, $language)
            : EmailPreparationService::bundleText($cases, $language, false, natural: true);
        $basis = [
            'language'=>$language, 'selected_findings'=>array_values(array_unique(array_merge(...array_column($cases, 'components')), SORT_REGULAR)),
            'bundleSites'=>$hosts, 'bundleExternal'=>false, 'writerRules'=>'fixture', 'caseMembers'=>$members,
            'technical'=>$bundle['technical'], 'bundleOutline'=>$bundle['outline'],
            'emailContact'=>['relation'=>'direct', 'destination'=>'security@example.com'],
        ];
        if ($bundleSequence !== null) $basis['bundleSequence'] = $bundleSequence;
        if ($recipient !== null) {
            $basis['emailContact']['destination'] = $recipient;
            $basis['contactDecision'] = ['language'=>$language, 'routes'=>[['source'=>'https://'.$hosts[0].'/contact', 'purpose'=>'security']]];
        }
        if ($legacyPlatform) {
            $basis['platformContact'] = ['domain'=>'platform.example', 'operator'=>'Example Platform', 'source'=>'https://platform.example/contact',
                'destination'=>'contact@platform.example'];
        }
        if ($platform) {
            $basis['platformContact'] = ['domain'=>'molnkontoret.example', 'operator'=>'Example Platform', 'source'=>'https://molnkontoret.example/contact',
                'destination'=>'contact@molnkontoret.example'];
            $basis['platformBundle'] = ['evidence'=>$withPlatformEvidence ? [$hosts[0]=>['source'=>'https://'.$hosts[0].'/',
                'quote'=>'Information om cookies | Sitemap | RSS Hemsidan tillhandahålls av Molnkontoret.example', 'footer'=>true]] : [],
                'recipientQuote'=>'Platform operator: contact@molnkontoret.example', 'contactSourceType'=>'contact_page', 'perInstallation'=>$bundle['perInstallation']];
        } else {
            $basis['bundleSections'] = $bundle['sections'];
            $basis += array_intersect_key($bundle, ['bundleMemberCount'=>true]);
        }
        if ($bundleMailbox !== null) {
            $basis['emailContact'] = array_intersect_key($bundleMailbox, array_flip(['destination', 'revision', 'relation']));
            $basis['contactDecision'] = ['language'=>$language, 'routes'=>[
                'case-1'=>$bundleMailbox,
                'case-2'=>['source'=>'https://'.$hosts[1].'/contact', 'revision'=>'member-mailbox'] + $bundleMailbox,
            ]];
            if ($platform) {
                $basis['platformContact'] = $bundleMailbox;
                $basis['platformBundle']['contactSourceType'] = 'imprint';
                $basis['platformBundle']['evidence'][$hosts[0]]['quote'] = 'Information om cookies | Sitemap | RSS Hemsidan tillhandahålls av '.$bundleMailbox['domain'];
            }
        }
        $db = $this->createStub(Connection::class);
        if ($profile) {
            [$db, $style] = $this->writingProfileFixture($profile);
            $config['writingStyle'] = $style;
        }
        $rendered = EmailWritingBlocks::renderRevision($basis, [], $config, new EmailWritingProfileService($db, legacyTemplate: $legacyTemplate));
        $draft = ['subject'=>EmailPreparationService::roundSubject($basis, $hosts[0], $config), 'body'=>$rendered['body'], 'language'=>$language]
            + array_intersect_key($rendered, ['slot_check'=>true]);
        $context = EmailLintContext::fromRevision($db, 'fixture', $basis, $config, $rendered);
        return [$draft, $context];
    }

    public static function multiFindingEmails(): iterable
    {
        $host = 'www.example.com';
        $search = [$host, '/search', 'q', ['xss_confirmed'], 'OPENBUGBOUNTY'];
        $preview = [$host, '/preview', 'title', ['xss_confirmed'], 'OPENBUGBOUNTY'];
        $catalog = [$host, '/catalog', 'id', ['sqli_suspected'], null];
        $otherHost = [
            ['shop.example.com', '/products', 'filter', ['xss_confirmed'], 'SECOND FIXTURE'],
            ['shop.example.com', '/help', 'topic', ['xss_confirmed'], null],
        ];
        yield 'XSS English' => ['xss-en', 'en', [$search, $preview]];
        yield 'XSS German' => ['xss-de', 'de', [$search, $preview]];
        yield 'Mixed English' => ['mixed-en', 'en', [$catalog, $search]];
        yield 'Mixed German' => ['mixed-de', 'de', [$catalog, $search]];
        yield 'Two hosts English' => ['two-hosts-en', 'en', [$search, ...$otherHost, $preview]];
        yield 'Two hosts German' => ['two-hosts-de', 'de', [$search, ...$otherHost, $preview]];
        yield 'Two hosts with SQL suspicions and one XSS English' => ['mixed-two-hosts-en', 'en', self::MIXED_TWO_HOSTS];
        yield 'Two hosts with SQL suspicions and one XSS German' => ['mixed-two-hosts-de', 'de', self::MIXED_TWO_HOSTS];
    }

    public function testLanguageBlocksStartPositionAndCaseStatementAreAssembledLocally(): void
    {
        $blocks = [
            ['name'=>'anrede_de', 'position'=>'start', 'text'=>"Guten Tag an das Team von {betreiber},\n\n{meldung} {kontaktgrund} Bitte leiten Sie die Meldung weiter."],
            ['name'=>'salutation_en', 'position'=>'start', 'text'=>"Dear {operator} team,\n\n{statement} {contact_reason} Please forward this report."],
            ['name'=>'gruss_de', 'position'=>'closing', 'text'=>'Mit freundlichen Grüßen'],
            ['name'=>'note', 'position'=>'opening', 'text'=>'Shared note.'],
        ];
        $draft = ['opening'=>'Betroffen ist die Suche.', 'closing'=>'Rückfragen beantworte ich gern.'];

        $own = EmailWritingBlocks::values('Beispiel GmbH', 'example.de', 'Cross-Site Scripting',
            ['language'=>'de', 'components'=>self::XSS, 'recipient'=>'info@example.de']);
        self::assertSame("Guten Tag an das Team von Beispiel GmbH,\n\nich habe auf Ihrer Website example.de eine Cross-Site-Scripting-Lücke festgestellt "
            ."und möchte sie Ihnen vertraulich melden. Bitte leiten Sie die Meldung weiter.\n\nBetroffen ist die Suche.\n\nShared note.\n\nTECH\n\n"
            ."Rückfragen beantworte ich gern.\n\nMit freundlichen Grüßen", EmailWritingBlocks::body($draft, 'TECH', $blocks, $own, 'de'));

        $foreign = EmailWritingBlocks::values('example.org', 'example.org', 'SQL injection',
            ['language'=>'en', 'components'=>[['label'=>'SQL injection', 'certainty'=>'suspected']], 'recipient'=>'privacy@agency.test']);
        $english = EmailWritingBlocks::body($draft, 'TECH', $blocks, $foreign, 'en');
        self::assertStringStartsWith("Dear example.org team,\n\nI would like to report a security finding on the website example.org to you confidentially: "
            ."SQL injection. Please forward this report.", $english, 'Without a checked source page there is no contact reason, not a circular one.');
        self::assertSame('Dear agency.test team,', $foreign['{salutation}'], 'A third party is addressed by its own domain, never with a bare greeting.');
        self::assertSame('Guten Tag an das Team der Beispiel GmbH,', $own['{anrede}']);
        self::assertStringNotContainsString('Guten Tag', $english);
        self::assertStringNotContainsString('found a', $english, 'A suspicion is not stated as a found vulnerability.');
        self::assertCount(4, EmailWritingBlocks::forLanguage($blocks, null));

        $withAdvice = [...$blocks, ['name'=>'securitytxt_de', 'position'=>'closing', 'text'=>'Ich empfehle eine security.txt.']];
        $technical = "Betroffene Website: example.de\n\nErklärung.";
        $body = EmailWritingBlocks::body($draft, $technical, $withAdvice, $own, 'de');
        self::assertStringNotContainsString('Betroffene Website:', $body, 'The salutation block already names the website.');
        self::assertStringContainsString('Ich empfehle eine security.txt.', $body);
        self::assertStringNotContainsString('security.txt', EmailWritingBlocks::body($draft, $technical, $withAdvice,
            $own + [EmailWritingBlocks::OMIT_SECURITY_TXT=>'1'], 'de'));
        self::assertStringStartsWith('Betroffene Website:', explode("\n\n", EmailWritingBlocks::body($draft, $technical, [], [], 'de'))[1]);
        self::assertTrue(EmailWritingBlocks::isSecurityTxt('https://example.de/.well-known/security.txt'));
        self::assertFalse(EmailWritingBlocks::isSecurityTxt('https://example.de/impressum'));
    }

    public function testSlugFallsBackToFullHostOrUsesPublishedBrand(): void
    {
        $host = 'www.example-workshop.test';
        $origin = ['operator' => 'workshop', 'brand' => 'Example Workshop'];
        $german = EmailWritingBlocks::values('workshop', $host, '', ['origin' => $origin]);
        self::assertSame('Guten Tag an das Team von Example Workshop,', $german['{salutation}']);
        self::assertSame('Guten Tag an das Team von example-workshop.test,',
            EmailWritingBlocks::values('workshop', $host, '')['{salutation}']);
        self::assertSame('Dear example-workshop.test team,',
            EmailWritingBlocks::values($host, $host, '', ['language' => 'en', 'origin' => ['operator' => 'workshop']])['{salutation}']);
    }

    public function testLegalOperatorNameIsRetainedOutsideTheTeamGreeting(): void
    {
        $values = EmailWritingBlocks::values('Example Workshop e.K.', 'example-workshop.test', '');
        self::assertSame('Example Workshop e.K.', $values['{operator}']);
        self::assertSame('Guten Tag an das Team von Example Workshop,', $values['{salutation}']);
    }

    public function testContactReasonNamesThePublishingPageAndNeverRestatesTheChoice(): void
    {
        $reason = static fn (array $case, string $language = 'de', string $host = 'stadtprojekt.example'): string => EmailWritingBlocks::values($host, $host, 'Cross-Site Scripting',
            ['language'=>$language, 'components'=>self::XSS, 'recipient'=>'planung@stadt.example'] + $case)['{kontaktgrund}'];

        self::assertSame('Ich wende mich an Sie, weil das Impressum Ihre Adresse als Kontakt des Anbieters nennt.',
            $reason(['origin'=>ContactOrigin::from('https://stadtprojekt.example/impressum', 'security_txt')]));
        self::assertSame('Ich wende mich an Sie, weil das Impressum Ihre Adresse als Kontakt des Anbieters nennt.',
            $reason(['source'=>'https://www.stadtprojekt.example/impressum']), 'A bare source URL from an older caller still names the page.');
        self::assertSame('I am writing to you because the contact page lists your address as a contact.',
            $reason(['origin'=>ContactOrigin::from('https://stadtprojekt.example/kontakt')], 'en'));
        self::assertSame('Ich wende mich an Sie, weil die Datenschutzerklärung unter https://verlag.example/datenschutz Ihre Adresse als Kontakt für diese Website nennt.',
            $reason(['origin'=>ContactOrigin::from('https://verlag.example/datenschutz?d=stadtprojekt.example')]));
        self::assertSame('Die security.txt der Website nennt Ihre Adresse für Sicherheitsmeldungen.',
            $reason(['origin'=>ContactOrigin::from('https://stadtprojekt.example/.well-known/security.txt')]));
        self::assertSame('The site’s security.txt refers to the security.txt of agency.example, which lists your address for vulnerability reports.',
            $reason(['origin'=>ContactOrigin::from('https://agency.example/.well-known/security.txt')], 'en'));

        $web = ContactOrigin::from('', 'ai_web', ['channel'=>'email', 'value'=>'planung@stadt.example',
            'ai_web'=>['source'=>'https://stadtprojekt.example/impressum', 'source_type'=>'imprint', 'operator'=>'Mondarchiv Service GmbH', 'role'=>'Webredaktion']]);
        self::assertSame('Ich wende mich an Sie, weil das Impressum Ihre Adresse als Kontakt der Mondarchiv Service GmbH nennt.',
            $reason(['origin'=>$web]), 'An imprint contact is the provider, also on another domain.');
        self::assertSame('I am writing to you because the legal notice (imprint) lists your address as the contact of Mondarchiv Service GmbH.',
            $reason(['origin'=>$web], 'en'));
        foreach (['Wolkenbildung.example gGmbH'=>'der', 'Musterstadt gGmbH'=>'der', 'Muster Wohnservice Ges.m.b.H.'=>'der', 'Freunde des Hauses e. V.'=>'des',
            'Muster Verein'=>'des', 'Beispiel Software AG'=>'der', 'Musterladen'=>'von'] as $name => $article) {
            self::assertSame("Guten Tag an das Team von Nimbus's Music Shop,", EmailWritingBlocks::values("Nimbus's Music Shop e.U.", 'x.at', 'XSS', ['language'=>'de'])['{anrede}']);
            $origin = ['operator'=>$name] + $web;
            $case = ['language'=>'de', 'components'=>self::XSS, 'recipient'=>'info@other.example', 'origin'=>$origin];
            $values = EmailWritingBlocks::values('stadtprojekt.example', 'stadtprojekt.example', 'XSS', $case);
            self::assertSame("Guten Tag an das Team $article $name,", $values['{anrede}']);
            self::assertSame("Ich wende mich an Sie, weil das Impressum Ihre Adresse als Kontakt $article $name nennt.", $values['{kontaktgrund}']);
            $english = EmailWritingBlocks::values('stadtprojekt.example', 'stadtprojekt.example', 'XSS', ['language'=>'en'] + $case);
            self::assertSame("Dear $name team,", $english['{salutation}']);
            self::assertSame(rtrim("I am writing to you because the legal notice (imprint) lists your address as the contact of $name", '.').'.', $english['{contact_reason}']);
        }
        $imprint = EmailWritingBlocks::values('stadtprojekt.example', 'stadtprojekt.example', 'XSS', ['language'=>'de', 'components'=>self::XSS,
            'recipient'=>'planung@stadt.example', 'origin'=>$web]);
        self::assertSame('Guten Tag an das Team der Mondarchiv Service GmbH,', $imprint['{anrede}']);
        foreach (['Beispiel e. V.'=>'des Beispiel e. V.', 'beispiel.example'=>'von beispiel.example', 'Wohnservice Muster Ges.m.b.H.'=>'der Wohnservice Muster Ges.m.b.H.',
            'Magistrat der Stadt Muster'=>'des Magistrat der Stadt Muster', 'Stadt Muster'=>'der Stadt Muster'] as $name => $expected) {
            self::assertSame('Guten Tag an das Team '.$expected.',', EmailWritingBlocks::values($name, 'x.de', 'XSS', ['language'=>'de'])['{anrede}']);
        }
        self::assertStringContainsString('auf Ihrer Website stadtprojekt.example', $imprint['{meldung}']);
        self::assertArrayNotHasKey(EmailWritingBlocks::THIRD_PARTY, $imprint, 'The operator gets the operator blocks.');
        $agency = ['url'=>'https://stadtprojekt.example/contact', 'type'=>'contact_page', 'role'=>'', 'operator'=>'LUMEN Projectbeheer', 'provider'=>'', 'mailboxOrg'=>'MAANWIEL'];
        self::assertSame('I am writing to you because the contact page lists your address as the contact of MAANWIEL for the website LUMEN Projectbeheer.',
            $reason(['origin'=>$agency], 'en'));
        self::assertSame('Ich wende mich an Sie, weil die Kontaktseite Ihre Adresse als Kontakt von MAANWIEL für die Website LUMEN Projectbeheer nennt.',
            $reason(['origin'=>$agency]));
        self::assertFalse(EmailWritingBlocks::foreignMailbox('info@threadmoon.example', 'threadmoon.test'), 'The same name under another ending is the same company.');
        self::assertFalse(EmailWritingBlocks::foreignMailbox('info@wolkenpad.example', 'www.hetwolkenpad.example'));
        self::assertTrue(EmailWritingBlocks::foreignMailbox('info@maanwiel.example', 'www.lumen-projectbeheer.example'));
        self::assertSame('Threadmoon', EmailWritingBlocks::brand('© Threadmoon 2026', 'threadmoon.test'));
        $plainAgency = ['operator'=>''] + $agency;
        self::assertSame('I am writing to you because the contact page lists your address as the contact of MAANWIEL for this website.',
            $reason(['origin'=>$plainAgency], 'en'), 'The host is not repeated.');
        $agencyValues = EmailWritingBlocks::values('stadtprojekt.example', 'stadtprojekt.example', 'XSS', ['language'=>'en', 'recipient'=>'info@maanwiel.example', 'origin'=>$agency]);
        self::assertSame('Dear MAANWIEL team,', $agencyValues['{salutation}']);
        self::assertArrayHasKey(EmailWritingBlocks::THIRD_PARTY, $agencyValues, 'The agency gets the third-party blocks.');
        $provider = ['mailboxRole'=>'provider', 'mailboxOrgName'=>'MAANWIEL webapplicaties', 'operator'=>''] + $agency;
        $providerValues = EmailWritingBlocks::values('stadtprojekt.example', 'stadtprojekt.example', 'XSS', ['language'=>'en', 'recipient'=>'info@maanwiel.example',
            'origin'=>$provider, 'pageTitle'=>'LUMEN Projectbeheer']);
        self::assertSame('Dear MAANWIEL webapplicaties team,', $providerValues['{salutation}']);
        self::assertArrayNotHasKey(EmailWritingBlocks::THIRD_PARTY, $providerValues, 'The provider gets the operator blocks.');
        self::assertStringContainsString('your website stadtprojekt.example', $providerValues['{statement}']);
        self::assertSame('I am writing to you because the contact page lists your address as the contact of MAANWIEL webapplicaties.',
            $providerValues['{contact_reason}']);
        $deProvider = EmailWritingBlocks::values('stadtprojekt.example', 'stadtprojekt.example', 'XSS', ['language'=>'de', 'recipient'=>'info@maanwiel.example',
            'origin'=>['operator'=>'LUMEN Projectbeheer'] + $provider]);
        self::assertSame('Ich wende mich an Sie, weil die Kontaktseite Ihre Adresse als Kontakt von MAANWIEL webapplicaties nennt, die LUMEN Projectbeheer anbietet.',
            $deProvider['{kontaktgrund}']);
        $parent = ['mailboxRole'=>'parent', 'mailboxOrgName'=>'De Wolkense Zorgcentra', 'mailboxOrg'=>'De Wolkense Zorgcentra', 'operator'=>''] + $agency;
        $parentValues = EmailWritingBlocks::values('stadtprojekt.example', 'stadtprojekt.example', 'XSS', ['language'=>'en', 'recipient'=>'wolkenhof@zorg.example',
            'origin'=>$parent, 'pageTitle'=>'WolkenHof']);
        self::assertSame('Dear De Wolkense Zorgcentra team,', $parentValues['{salutation}']);
        self::assertArrayNotHasKey(EmailWritingBlocks::THIRD_PARTY, $parentValues);
        $parentDe = EmailWritingBlocks::values('stadtprojekt.example', 'stadtprojekt.example', 'XSS', ['language'=>'de', 'recipient'=>'wolkenhof@zorg.example',
            'origin'=>['operator'=>'WolkenHof'] + $parent]);
        self::assertSame('Ich wende mich an Sie, weil die Kontaktseite Ihre Adresse als Kontakt von De Wolkense Zorgcentra nennt, zu der WolkenHof gehört.', $parentDe['{kontaktgrund}']);
        $parentEn = EmailWritingBlocks::values('stadtprojekt.example', 'stadtprojekt.example', 'XSS', ['language'=>'en', 'recipient'=>'wolkenhof@zorg.example',
            'origin'=>['operator'=>'WolkenHof'] + $parent]);
        self::assertSame('I am writing to you because the contact page lists your address as the contact of De Wolkense Zorgcentra, of which WolkenHof is part.', $parentEn['{contact_reason}']);
        $own = EmailWritingBlocks::values('Holterman Wapeningsstaal B.V.', 'holterman.example.nl', 'XSS', ['language'=>'en', 'recipient'=>'info@holtermanstaal.example',
            'origin'=>['url'=>'https://holterman.example.nl/contact', 'type'=>'contact_page', 'role'=>'', 'operator'=>'', 'provider'=>'']]);
        self::assertSame('I am writing to you because the contact page lists your address as the contact of Holterman Wapeningsstaal B.V.', $own['{contact_reason}']);
        $privacy = ContactOrigin::from('https://verlag.example/datenschutz');
        self::assertSame('Ich wende mich an Sie, weil die Datenschutzerklärung unter https://verlag.example/datenschutz Ihre Adresse als Kontakt für diese Website nennt.',
            $reason(['origin'=>$privacy]));
        $salutation = static fn (array $origin): string => EmailWritingBlocks::values('stadtprojekt.example', 'stadtprojekt.example', 'XSS',
            ['language'=>'de', 'recipient'=>'planung@stadt.example', 'origin'=>$origin])['{anrede}'];
        self::assertSame('Guten Tag an das Datenschutzteam,', $salutation($privacy));
        self::assertSame('Guten Tag an das für Sicherheitsmeldungen zuständige Team,', $salutation(ContactOrigin::from('https://stadtprojekt.example/.well-known/security.txt')));
        self::assertSame('Guten Tag an das Team von stadt.example,', $salutation(ContactOrigin::from('https://stadtprojekt.example/ueber-uns')));

        foreach ([[], ['source'=>null], ['origin'=>ContactOrigin::from('https://stadtprojekt.example/impressum', 'hunter')]] as $case) {
            self::assertSame('', $reason($case), 'Without a checked page there is no reason sentence.');
        }
        foreach (['de', 'en'] as $language) {
            foreach ([[], ['source'=>'https://stadtprojekt.example/impressum']] as $case) {
                self::assertDoesNotMatchRegularExpression('/ermittelt|identified|determined/u', $reason($case, $language));
            }
        }
        self::assertSame('', EmailWritingBlocks::values('x.de', 'x.de', 'XSS', ['recipient'=>'info@x.de', 'source'=>'https://x.de/impressum'])['{kontaktgrund}'],
            'The site\'s own mailbox needs no reason.');

        self::assertSame('privacy', ContactOrigin::type('https://a.example/datenschutzerklaerung'));
        self::assertSame('imprint', ContactOrigin::type('https://a.example/impressum'));
        self::assertSame('operator_page', ContactOrigin::type('https://a.example/'));
        self::assertSame('Ich wende mich an Sie, weil die Startseite Ihre Adresse als Kontakt nennt.',
            $reason(['origin'=>ContactOrigin::from('https://stadtprojekt.example/')]));
    }

    public function testGeneratedClosingIsLeftOutWhenFixedParagraphsAskForAcknowledgement(): void
    {
        $draft = ['opening'=>'Betroffen ist die Suche.', 'closing'=>'Rückfragen beantworte ich gern.'];
        $blocks = [['name'=>'eingang_de', 'position'=>'closing', 'text'=>'Können Sie den Eingang meiner Nachricht bestätigen?'],
            ['name'=>'gruss_de', 'position'=>'closing', 'text'=>'Mit freundlichen Grüßen']];
        self::assertSame("Betroffen ist die Suche.\n\nTECH\n\nKönnen Sie den Eingang meiner Nachricht bestätigen?\n\nMit freundlichen Grüßen",
            EmailWritingBlocks::body($draft, 'TECH', $blocks, [], 'de'));
    }

    public function testEndpointPatternAndPageTitleDescribeThePageNotTheRecord(): void
    {
        self::assertSame('/topic/meinung_verorten/thought/{id}', ReportRoundService::endpointPattern('stadt.example/topic/meinung_verorten/thought/5937'));
        self::assertSame('/blog/{datum}/{slug}', ReportRoundService::endpointPattern('/blog/2026-11/mein-langer-beitrag-zum-thema'));
        self::assertNull(ReportRoundService::endpointPattern('stadt.example/suche'));
        self::assertSame('/coaching', ReportRoundService::parameterLocation('www.maan-coaching.example/coaching'));
        self::assertSame('/index.php', ReportRoundService::parameterLocation('example.invalid/index.php'));
        self::assertSame('/coaching', ReportRoundService::parameterLocation('www.maan-coaching.example/coaching/id8/coaching.html'));
        self::assertSame('/campers', ReportRoundService::parameterLocation('www.wolkenkamper.example/campers/Wolkenwagen'));
        self::assertSame('', ReportRoundService::parameterLocation('www.maanplanten.example/maanstruik-zilverblad-wolkenhaag'), 'A product slug is no generic path.');
        self::assertSame('/onze-events', ReportRoundService::parameterLocation('www.maanevents.example/onze-events'));
        self::assertSame('/assortiment/', ReportRoundService::parameterLocation('www.maanassortiment.example/assortiment/'), 'The published trailing slash stays.');
        self::assertSame('/campers', ReportRoundService::parameterLocation('www.wolkenkamper.example/campers/Wolkenwagen/'), 'A cut path ends without slash.');
        self::assertSame('/kennis-en-scholing', ReportRoundService::parameterLocation('www.maankring.example/kennis-en-scholing'));
        self::assertSame('/product-categorie/lasdampafzuiging', ReportRoundService::parameterLocation('www.voorbeeldbv.example/product-categorie/lasdampafzuiging'));
        self::assertSame('product', ReportRoundService::pageKind('<script type="application/ld+json">{"@type": "Product"}</script>'));
        self::assertSame('product', ReportRoundService::pageKind('<button class="add-to-cart">In winkelwagen</button>'));
        self::assertSame('content', ReportRoundService::pageKind('<h1>Over ons</h1><p>Tekst</p>'));
        self::assertSame('/', ReportRoundService::parameterLocation('www.example.nl/'));
        self::assertSame('/reisen.php', ReportRoundService::parameterLocation('example.de/reisen.php'));
        self::assertSame('/topic/meinung_verorten/thought', ReportRoundService::parameterLocation('stadt.example/topic/meinung_verorten/thought/5937'));
        self::assertSame('/blog', ReportRoundService::parameterLocation('/blog/2026-11/mein-langer-beitrag-zum-thema'));
        self::assertSame('search', ReportRoundService::functionHint(['q']));
        self::assertNull(ReportRoundService::functionHint(['page']), 'Pagination is not claimed from the name alone.');
        self::assertSame('DE', ContactOrigin::seat('Relaxdays GmbH Barbarastr. 23 06110 Halle (Saale) Deutschland USt-IdNr.: DE 123456789'));
        self::assertSame('CH', ContactOrigin::seat('Infinity Media AG, CH-4051 Basel'));
        self::assertSame('CH', ContactOrigin::seat('Belgium | USD Deutschland (Deutsch) | EUR Schweiz (Deutsch) Mondarchiv Medien GmbH Musterbogenstrasse 7 9999 Wolkendorf Switzerland E-mail'), 'The address outranks a country switcher.');
        self::assertNull(ContactOrigin::seat('Shop BV, Amsterdam, Nederland'));
        self::assertNull(ContactOrigin::seat('Kontakt: info@example.nl'));
        $blocks = [['name'=>'securitytxt_de','language'=>'de','position'=>'closing','text'=>'Siehe https://www.bsi.bund.de/guide.html'],
            ['name'=>'securitytxt_en','language'=>'en','position'=>'closing','text'=>'See https://securitytxt.org/']];
        $draft = ['subject'=>'s','opening'=>'o','closing'=>'c'];
        self::assertStringContainsString('https://www.bsi.bund.de/guide.html', EmailWritingBlocks::body($draft, 't', $blocks, [EmailWritingBlocks::DACH=>'1'], 'en'));
        self::assertStringContainsString('https://securitytxt.org/', EmailWritingBlocks::body($draft, 't', $blocks, [], 'en'));
        $enBlocks = [$blocks[0], ['name'=>'securitytxt_en','language'=>'en','position'=>'closing','text'=>'See this generator for a starter file:

https://securitytxt.org/']];
        $dachBody = EmailWritingBlocks::body($draft, 't', $enBlocks, [EmailWritingBlocks::DACH=>'1'], 'en');
        self::assertStringContainsString('German Federal Office for Information Security (BSI)', $dachBody);
        self::assertStringNotContainsString('generator', $dachBody);
        $abuse = EmailWritingBlocks::values('Molnpost AB', 'molnpost.test', 'x', ['language'=>'en', 'recipient'=>'abuse@molnpost.example',
            'origin'=>ContactOrigin::from('https://molnpost.test/kontakt.php')]);
        self::assertSame('Your contact page lists this address for abuse reports.', $abuse['{contact_reason}']);
        $hyphenated = EmailWritingBlocks::values('moln-teknik.example', 'moln-teknik.example', 'x', ['language'=>'en', 'pageTitle'=>'Molnteknik', 'recipient'=>'info@moln-teknik.example']);
        self::assertSame('Dear moln-teknik.example team,', $hyphenated['{salutation}'], 'A title that runs the hyphenated host together is no proven spelling.');
        $bv = EmailWritingBlocks::values('www.voorbeeldbv.example', 'www.voorbeeldbv.example', 'x', ['language'=>'en', 'pageTitle'=>'Laswinkel M. Voorbeeld BV', 'recipient'=>'info@voorbeeldbv.example']);
        self::assertSame('Dear voorbeeldbv.example team,', $bv['{salutation}'], 'A legal name from a page title is not proven.');
        $careSite = EmailWritingBlocks::values('www.mpz-xyz.example', 'www.mpz-xyz.example', 'x', ['language'=>'de', 'pageTitle'=>'Tagespflege, Kurzzeit, Beratung, MPZ-XYZ', 'recipient'=>'info@mpz-xyz.example']);
        self::assertSame('Guten Tag an das Team von MPZ-XYZ,', $careSite['{anrede}']);
        $group = ContactOrigin::from('https://www.wolkenzorg.example/.well-known/security.txt') + ['mailboxOrg'=>'Wolkenbrug', 'mailboxRole'=>'parent'];
        $groupSite = EmailWritingBlocks::values('www.wolkenzorg.example', 'www.wolkenzorg.example', 'x', ['language'=>'en', 'recipient'=>'security@wolkenbrug.example', 'origin'=>$group]);
        self::assertSame('Dear Wolkenbrug security team,', $groupSite['{salutation}']);
        self::assertSame('The site’s security.txt lists the Wolkenbrug group security team for vulnerability reports.', $groupSite['{contact_reason}']);
        self::assertArrayNotHasKey(EmailWritingBlocks::THIRD_PARTY, $groupSite, 'The group runs the site: operator variant.');
        $agency = EmailWritingBlocks::values('www.mondarchiv.example', 'www.mondarchiv.example', 'x', ['language'=>'en', 'recipient'=>'ict@moonfish-agency.test',
            'origin'=>ContactOrigin::from('https://www.mondarchiv.example/.well-known/security.txt')]);
        self::assertArrayHasKey(EmailWritingBlocks::THIRD_PARTY, $agency, 'An agency stays a third party.');
        $w = \App\Service\DisclosureStageQueue::writerText(...);
        self::assertSame($w(['subject'=>'S','opening'=>'Der Katalogfilter verwendet den Parameter „category“.','closing'=>'Danke.']),
            $w(['subject'=>'S','opening'=>'Der Katalogfilter verwendet den  Parameter "category".','closing'=>'Danke.']), 'Spacing and quote style do not count as a change.');
        self::assertNotSame($w(['opening'=>'Das Filterfeld heißt „category“.']), $w(['opening'=>'Das Filterfeld unter „/catalog“ heißt „category“.']));
        self::assertSame('Maanvink Remblokken Nederland', ContactOrigin::registeredName('Maanvink Remblokken Nederland Voorbeeldstraat 11-13 9999ZZ Wolkendam Nederland E: info@maanvink-remblokken.example KVKnr:00000000'));
        self::assertNull(ContactOrigin::registeredName('Wolkenpier 12 9999 ZZ Wolkendam info@example.nl'));
        $club = EmailWritingBlocks::values('Wolkenauer Bicycle-Club von 1869/80', 'wolkenauer-bicycle-club.example', 'x', ['language'=>'de']);
        self::assertSame('Guten Tag an das Team des Wolkenauer Bicycle-Clubs von 1869/80,', $club['{anrede}']);
        $t = static fn (string $body, string $to = 'info@shop.example', string $subject = 'Security report: XSS on shop.example')
            => \App\Service\DisclosureStageQueue::secondReviewTriggers(['body'=>$body, 'recipient'=>$to, 'subject'=>$subject], 'shop.example');
        self::assertSame([], $t("Dear Shop team,\n\nThe issue affects the URL parameter “q” under “/zoeken”."));
        self::assertSame([], $t("Dear Shop team,\n\nThe issue affects site search when the query uses “term” as its URL parameter."));
        self::assertSame(['function'], $t("Dear Shop team,\n\nThe issue affects the CV detail page via the URL parameter “origin”."));
        self::assertSame(['foreign_mailbox'], $t("Dear security team,\n\nThe issue affects the URL parameter “q” on the home page.", 'tech@agency.example'));
        self::assertSame(['person'], $t("Dear Max Mustermann,\n\nThe issue affects the URL parameter “q” on the home page."));
        self::assertSame(['combined'], $t("Dear Shop team,\n\nThe issue affects the URL parameter “q” on the home page.", 'info@shop.example', 'Security report: XSS and SQL errors on shop.example'));
        $form = ['address'=>'https://site.example/contact', 'channel'=>'web', 'usable'=>true];
        $mail = ['address'=>'info@carrier.example', 'channel'=>'email', 'usable'=>true];
        self::assertSame([1=>$mail], \App\Service\ContactSelection::emailFirst([$form, $mail]), 'Email first.');
        self::assertSame([$form], \App\Service\ContactSelection::emailFirst([$form]), 'The form stands in without a mailbox.');
        $golf = [$form, ['address'=>'horeca@wolkenwaardsegolfclub.example','channel'=>'email','usable'=>true],
            ['address'=>'golfschool@wolkenwaardsegolfclub.example','channel'=>'email','usable'=>true],
            ['address'=>'vertrouwenscontactpersoon@wolkenwaardsegolfclub.example','channel'=>'email','usable'=>true]];
        self::assertSame($golf, \App\Service\ContactSelection::emailFirst($golf), 'Trade mailboxes do not replace the form.');
        self::assertFalse(\App\Service\ContactSelection::roleMailbox('info@shop.example'));
        self::assertFalse(\App\Service\ContactSelection::roleMailbox('security@shop.example'));
        self::assertTrue(\App\Service\ContactSelection::roleMailbox('vacatures@shop.example'));
        $branch = ['address'=>'pilvila@edu.example.org','channel'=>'email','usable'=>true,'scoped'=>true];
        $info = ['address'=>'info@example.fi','channel'=>'email','usable'=>true,'scoped'=>false];
        self::assertSame([1=>$info], \App\Service\ContactSelection::withoutScoped([$branch, $info]), 'A branch mailbox gives way to the general one.');
        self::assertNull(\App\Service\ContactSelection::withoutScoped([$branch]), 'Only a branch mailbox: a person decides.');
        self::assertSame(1, preg_match(\App\Service\ContactSelection::SCOPED_CONTEXT, 'PILVILÄN TOIMIPAIKKA Osoite: Mallitie 7'));
        self::assertSame(1, preg_match(\App\Service\ContactSelection::SCOPED_CONTEXT, 'Spørgsmål vedr. forsendelse / ordreinformation: Kontakt webshop@'));
        self::assertSame(0, preg_match(\App\Service\ContactSelection::SCOPED_CONTEXT, 'Kontakt: info@example.dk'));
        self::assertSame([$form, ['channel'=>'email','usable'=>false]], \App\Service\ContactSelection::emailFirst([$form, ['channel'=>'email','usable'=>false]]));
        self::assertStringContainsString('function_not_record_path: Use the path form by default',
            \App\Service\ReportRoundAdapter::disclosureReviewInstruction());
        $mixed = EmailWritingBlocks::values('Shop GmbH', 'shop.example', 'x', ['language'=>'de', 'components'=>[
            ['label'=>'Cross-Site Scripting', 'certainty'=>'confirmed'], ['label'=>'Error disclosure', 'certainty'=>'observed'],
            ['label'=>'Internal information disclosure', 'certainty'=>'observed']]]);
        self::assertSame('ich habe auf Ihrer Website shop.example eine Cross-Site-Scripting-Lücke festgestellt; außerdem gibt die Website interne Fehlermeldungen mit technischen Informationen preis. Ich möchte Ihnen beides vertraulich melden.', $mixed['{meldung}']);
        $en = EmailWritingBlocks::values('Shop Ltd', 'shop.example', 'x', ['language'=>'en', 'components'=>[
            ['label'=>'Cross-Site Scripting', 'certainty'=>'confirmed'], ['label'=>'SQL injection', 'certainty'=>'suspected'], ['label'=>'Error disclosure', 'certainty'=>'observed']]]);
        self::assertSame('I found a cross-site scripting vulnerability on your website shop.example; there are signs of possible SQL injection and the site discloses internal error messages. I would like to report these findings to you confidentially.', $en['{statement}']);
        self::assertSame('Idee: Fahrradmobilität - Bad Projekt 2030', ReportRoundService::titleOf("<html><title>\n  Idee: Fahrradmobilität\n - Bad Projekt 2030 </title>"));
        self::assertSame('Suche nach', ReportRoundService::titleOf('<title>Suche nach --&gt;\'"&gt;</title><img src=0 onerror=alert(\'OPENBUGBOUNTY\')>'),
            'Reflected markup ends the usable title.');
        self::assertNull(ReportRoundService::titleOf('<title> | </title>'));
        self::assertNull(ReportRoundService::titleOf('<p>no title</p>'));
        $input = ReportRoundService::modelInput(['language'=>'de', 'selected_findings'=>[],
            'technical'=>"Betroffene Website: a.example\n\nhttps://a.example/index.php?s=articles&month=%27%3E%3Cimg%3E&id=55",
            'finding_analysis'=>['feature'=>null, 'endpoint'=>'a.example/index.php', 'parameter'=>['s', 'month', 'id']]]);
        self::assertSame(['month'], $input['finding_analysis']['parameter']);
        self::assertSame(['s=articles'], $input['finding_analysis']['query_context'], 'Plain companion values name the function; IDs and markup stay out.');
        $shop = ReportRoundService::modelInput(['language'=>'de', 'selected_findings'=>[],
            'technical'=>"Betroffene Website: a.example\n\nhttps://a.example/?suche=&kat=sub_produktsuche&wh=%27%3E",
            'finding_analysis'=>['feature'=>null, 'endpoint'=>'a.example/', 'parameter'=>['wh']]]);
        self::assertSame(['suche', 'kat=sub_produktsuche'], $shop['finding_analysis']['query_context']);
    }

    public function testExternalBlockVariantsReplaceTheirNamesakeOnlyForAThirdPartyMailbox(): void
    {
        $draft = ['opening'=>'Betroffen ist die Suche.', 'closing'=>'Danke.'];
        $blocks = [['name'=>'eingang_de', 'position'=>'closing', 'text'=>'Nach Ihrer Freigabe prüfe ich erneut.'],
            ['name'=>'eingang_extern_de', 'position'=>'closing', 'text'=>'Nach Freigabe durch die Verantwortlichen prüfe ich erneut.'],
            ['name'=>'gruss_de', 'position'=>'closing', 'text'=>'Mit freundlichen Grüßen']];
        $own = EmailWritingBlocks::values('x.de', 'x.de', 'XSS', ['language'=>'de', 'recipient'=>'info@x.de']);
        $foreign = EmailWritingBlocks::values('x.de', 'x.de', 'XSS', ['language'=>'de', 'recipient'=>'web@agentur.example']);
        self::assertSame("Betroffen ist die Suche.\n\nT\n\nDanke.\n\nNach Ihrer Freigabe prüfe ich erneut.\n\nMit freundlichen Grüßen",
            EmailWritingBlocks::body($draft, 'T', $blocks, $own, 'de'));
        self::assertSame("Betroffen ist die Suche.\n\nT\n\nDanke.\n\nNach Freigabe durch die Verantwortlichen prüfe ich erneut.\n\nMit freundlichen Grüßen",
            EmailWritingBlocks::body($draft, 'T', $blocks, $foreign, 'de'));
        self::assertSame('OPENBUGBOUNTY', EmailPreparationService::messageBox("https://x.de/?q=%27%3E%3Cimg%20src=0%20onerror=alert(%27OPENBUGBOUNTY%27)%3E"));
        self::assertSame('OPENBUGBOUNTY', EmailPreparationService::messageBox('https://x.de/?q=%2527%2529alert%2528%2527OPENBUGBOUNTY%2527%2529'));
        self::assertNull(EmailPreparationService::messageBox('https://x.de/?q=%3Cscript%3Eprint()%3C/script%3E'));
    }

    public function testSalutationFallsBackToTheBrandInThePageTitleThenTheBareHost(): void
    {
        $salutation = static fn (string $host, string $title): string => EmailWritingBlocks::values($host, $host, 'XSS',
            ['language'=>'en', 'recipient'=>'info@'.preg_replace('/^www\./', '', $host), 'pageTitle'=>$title])['{salutation}'];
        self::assertSame('Dear Moonframes team,', $salutation('www.moonframes.example', 'Wolkenprenten kopen? | Moonframes wanddecoratie'));
        self::assertSame('Dear Cloud Loom team,', $salutation('www.cloudloom.example', 'Cloud Loom leren jassen heren'));
        self::assertSame('Dear Cloud Loom team,', EmailWritingBlocks::values('The Cloud Loom', 'x.nl', 'XSS', ['language'=>'en'])['{salutation}']);
        self::assertSame('Dear shop-example.nl team,', $salutation('www.shop-example.nl', 'Startseite'));
        self::assertSame('Dear Molnby-Silverås Järnvägar team,', EmailWritingBlocks::values('msj.example', 'msj.example', 'XSS',
            ['language'=>'en', 'recipient'=>'webmaster@msj.example', 'origin'=>['url'=>'https://msj.example/', 'type'=>'operator_page', 'role'=>'', 'operator'=>'', 'provider'=>'', 'brand'=>'Molnby-Silverås Järnvägar']])['{salutation}']);
        self::assertNull(EmailWritingBlocks::brand('Home', 'ab.de'));
        self::assertNull(EmailWritingBlocks::brand('index wolkendorf e1', 'wolkendorf-nord.example'), 'A lowercase slug is no brand.');
        self::assertSame('LunArche Immobilier', EmailWritingBlocks::brand('Kontakt LunArche Immobilier & Partner', 'lunarcheimmobilier.example'));
        $body = EmailWritingBlocks::body(['opening'=>'The issue affects the search via the URL parameter "q".', 'closing'=>'Thanks.'], 'T', [], [], 'en');
        self::assertStringStartsWith('The issue affects the search via the URL parameter “q”.', $body);
    }

    #[TestWith(['GmbH'])]
    #[TestWith(['AG'])]
    #[TestWith(['e.V.'])]
    #[TestWith(['Oy'])]
    #[TestWith(['ry'])]
    #[TestWith(['AB'])]
    #[TestWith(['BV'])]
    #[TestWith(['B.V.'])]
    #[TestWith(['SRL'])]
    #[TestWith(['Ltd'])]
    #[TestWith(['Copyright Workshop'])]
    #[TestWith(['Workshop COPYRIGHT 2026'])]
    #[TestWith(['© Workshop'])]
    #[TestWith(['Workshop (c)'])]
    #[TestWith(['12345'])]
    #[TestWith(['DE-12345'])]
    #[TestWith(['123 45'])]
    #[TestWith(['1234 AB'])]
    #[TestWith(['Willkommen'])]
    #[TestWith(['Welcome'])]
    #[TestWith(['Bienvenue'])]
    #[TestWith(['Welkom'])]
    #[TestWith(['Home'])]
    #[TestWith(['Startseite'])]
    #[TestWith(['News'])]
    #[TestWith(['Nyheter'])]
    #[TestWith(['Senaste Nytt'])]
    #[TestWith(['Aktuelles'])]
    #[TestWith(['Impressum'])]
    #[TestWith(['Imprint'])]
    #[TestWith(['Kontakt'])]
    #[TestWith(['Contact'])]
    public function testNewTemplateUsesHostForJunkNames(string $name): void
    {
        $host = 'www.workshop.example';
        $guarded = ['language'=>'en', EmailWritingBlocks::TEMPLATE_V3=>true];
        $polished = $guarded + [EmailWritingBlocks::RECIPIENT_POLISH=>true, 'origin'=>['type'=>'imprint', 'legalName'=>$name]];
        foreach ([EmailWritingBlocks::values($name, $host, '', $guarded), EmailWritingBlocks::values($host, $host, '', $polished)] as $values) {
            foreach (['{salutation}', '{Salutation}', '{anrede}', '{Anrede}'] as $slot) {
                self::assertSame('Dear workshop.example team,', $values[$slot]);
            }
        }
    }

    #[TestWith([['origin'=>['brand'=>'© Workshop']]])]
    #[TestWith([['origin'=>['operator'=>'Welcome', 'type'=>'imprint']]])]
    #[TestWith([['origin'=>['person'=>'News']]])]
    #[TestWith([['origin'=>['type'=>'security_txt', 'mailboxRole'=>'parent', 'mailboxOrg'=>'AG']]])]
    public function testJunkNamesAreGuardedInTheOtherGreetingPaths(array $case): void
    {
        $values = EmailWritingBlocks::values('www.workshop.example', 'www.workshop.example', '', $case + [
            'language'=>'de', 'recipient'=>'info@workshop.example', EmailWritingBlocks::TEMPLATE_V3=>true,
        ]);
        self::assertSame('Guten Tag an das Team von workshop.example,', $values['{anrede}']);
        self::assertArrayNotHasKey(EmailWritingBlocks::PERSON, $values);
    }

    public function testTemplateRevisionKeepsItsStoredSalutation(): void
    {
        [$basis, $config, $writer, $db] = $this->postWriterFixture('Dear News team,', '', 'en', false);
        $profiles = new EmailWritingProfileService($db);
        $frozen = $config + [EmailWritingBlocks::TEMPLATE_V2=>true];
        $updated = $frozen + [EmailWritingBlocks::TEMPLATE_V3=>true];
        $case = ['language'=>'en', 'components'=>$basis['selected_findings']];
        self::assertSame('Dear News team,', EmailWritingBlocks::values('News', 'www.workshop.example', '', $case)['{salutation}']);
        $updated['blockValues'] = EmailWritingBlocks::values('News', 'www.workshop.example', '', $case + [EmailWritingBlocks::TEMPLATE_V3=>true]);

        $rendered = EmailWritingBlocks::renderRevision($basis, $writer, $updated, $profiles);
        self::assertStringStartsWith("Dear workshop.example team,\n\n", $rendered['body']);
        $this->assertPostWriterLintPasses($rendered, $basis, $updated, $db);
        self::assertStringStartsWith("Dear News team,\n\n", EmailWritingBlocks::renderRevision($basis, $writer, $frozen, $profiles)['body']);
    }

    #[TestWith(['Herausgeber'])]
    #[TestWith(['Medieninhaber'])]
    #[TestWith(['Anbieter'])]
    #[TestWith(['Verantwortlich'])]
    #[TestWith(['Kontakt'])]
    #[TestWith(['Impressum'])]
    #[TestWith(['Der Oberbürgermeister'])]
    #[TestWith(['Die Bürgermeisterin'])]
    #[TestWith(['Der Vorstand'])]
    #[TestWith(['Muster GmbH &'])]
    #[TestWith(['Muster GmbH &Co. K'])]
    public function testSingleSiteOperatorGuardsRejectLabelsAndIncompleteNames(string $name): void
    {
        $host = 'wolkenhafen.example';
        foreach ([
            ['operator'=>$name],
            ['person'=>$name],
            ['legalName'=>$name, 'operator'=>$name, 'siteName'=>'Wolkenhafen'],
        ] as $identity) {
            $values = EmailWritingBlocks::values($host, $host, '', [
                'recipient'=>'kontakt@'.$host, 'origin'=>$identity + ContactOrigin::from('https://'.$host.'/impressum'),
                EmailWritingBlocks::TEMPLATE_V3=>true, EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE,
                EmailWritingBlocks::SINGLE_SITE_SALUTATION_GUARDS=>true,
            ]);
            self::assertSame('Guten Tag an das Team von wolkenhafen.example,', $values['{anrede}']);
            self::assertArrayNotHasKey(EmailWritingBlocks::PERSON, $values);
        }
    }

    #[TestWith(['Muster GmbH &Co KG'])]
    #[TestWith(['Muster GmbH & Co. KG'])]
    public function testSingleSiteOperatorGuardsKeepTheFullPublishedLegalForm(string $company): void
    {
        $host = 'wolkenhafen.example';
        $values = EmailWritingBlocks::values($host, $host, '', [
            'origin'=>['operator'=>$company, 'legalName'=>$company] + ContactOrigin::from('https://'.$host.'/impressum'),
            EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE, EmailWritingBlocks::SINGLE_SITE_SALUTATION_GUARDS=>true,
        ]);
        self::assertSame("Guten Tag an das Team der $company,", $values['{anrede}']);
        self::assertSame($company, $values['{operator}']);
    }

    #[TestWith(['wolkenreisen.example', 'und Herausgeber Wolken Touristik GmbH', null, 'Wolken Touristik GmbH'])]
    #[TestWith(['wolkenreisen.example', 'Medieninhaber und Herausgeber: Wolken Touristik GmbH', null, 'Wolken Touristik GmbH'])]
    #[TestWith(['hotel-wolkenhof.example', 'WOLKENHOF Mountain Refugio Gebrüder Muster GmbH', null, 'Gebrüder Muster GmbH'])]
    #[TestWith(['bergblick.example', 'Bergblick Alpin Resort Gebrüder Muster GmbH', 'Bergblick Alpin Resort', 'Gebrüder Muster GmbH'])]
    #[TestWith(['wolkenhafen.example', 'Müller und Söhne GmbH', null, 'Müller und Söhne GmbH'])]
    #[TestWith(['mueller.example', 'Müller und Söhne GmbH', 'Müller', 'Müller und Söhne GmbH'])]
    #[TestWith(['wolken.example', 'Wolken Touristik GmbH', 'Wolken', 'Wolken Touristik GmbH'])]
    #[TestWith(['rotwolke.example', 'Rot Wolke Media House GmbH', 'Rot Wolke', 'Rot Wolke Media House GmbH'])]
    #[TestWith(['contact-beispiel.example', 'CONTACT Beispiel GmbH', null, 'CONTACT Beispiel GmbH'])]
    #[TestWith(['wolkenreisen.example', 'Herausgeber: Wolken Touristik GmbH', null, 'Wolken Touristik GmbH'])]
    #[TestWith(['alp.example', 'Alp Gebrüder Muster GmbH', null, 'Gebrüder Muster GmbH'])]
    #[TestWith(['berg.example', 'Heidelberg Gebrüder Müller GmbH', null, 'Heidelberg Gebrüder Müller GmbH'])]
    public function testSingleSiteOperatorGuardsDropHeadingsAndBrandBeforeTheLegalName(string $host, string $legalName, ?string $siteName, string $expected): void
    {
        $values = EmailWritingBlocks::values($host, $host, '', [
            'origin'=>['operator'=>$legalName, 'legalName'=>$legalName] + ($siteName === null ? [] : ['siteName'=>$siteName])
                + ContactOrigin::from('https://'.$host.'/impressum'),
            EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE, EmailWritingBlocks::SINGLE_SITE_SALUTATION_GUARDS=>true,
        ]);
        self::assertStringContainsString($expected.',', $values['{anrede}']);
        self::assertStringNotContainsString('Herausgeber', $values['{anrede}']);
        self::assertStringNotContainsString('Refugio', $values['{anrede}']);
        self::assertStringNotContainsString('Resort', $values['{anrede}']);
    }

    public function testSingleSiteOperatorGuardsDoNotUseAShorterNameWhenTheLegalFormIsIncomplete(): void
    {
        $host = 'wolkenhafen.example';
        $values = EmailWritingBlocks::values('Muster GmbH', $host, '', [
            'origin'=>['operator'=>'Muster GmbH', 'legalName'=>'Muster GmbH &'] + ContactOrigin::from('https://'.$host.'/impressum'),
            EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE, EmailWritingBlocks::SINGLE_SITE_SALUTATION_GUARDS=>true,
        ]);
        self::assertSame('Guten Tag an das Team von wolkenhafen.example,', $values['{anrede}']);
        self::assertSame($host, $values['{operator}']);
    }

    #[TestWith(['deinbeispiel.example', 'DeinBeispiel', 'Rheinische Beispielwerke GmbH', 'Rheinischen Beispielwerke GmbH'])]
    #[TestWith(['hotel-beispiel.example', 'Hotel Beispiel', 'Gebrüder Muster GmbH', 'Gebrüder Muster GmbH'])]
    public function testSingleSiteOperatorGuardsPreferThePublishedCompanyOverTheSiteBrand(string $host, string $brand, string $company, string $genitive): void
    {
        $case = [
            'components'=>self::XSS, 'recipient'=>'kontakt@'.$host, 'pageTitle'=>$brand,
            'origin'=>['operator'=>$brand, 'siteName'=>$brand, 'legalName'=>$company] + ContactOrigin::from('https://'.$host.'/impressum'),
            EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE,
        ];
        $legacy = EmailWritingBlocks::values($brand, $host, '', $case);
        $guarded = EmailWritingBlocks::values($brand, $host, '', $case + [EmailWritingBlocks::SINGLE_SITE_SALUTATION_GUARDS=>true]);
        self::assertSame("Guten Tag an das Team von $brand,", $legacy['{anrede}']);
        self::assertSame("Guten Tag an das Team der $genitive,", $guarded['{anrede}']);
        self::assertSame($company, $guarded['{operator}']);
        self::assertSame($legacy['{meldung}'], $guarded['{meldung}']);
    }

    public function testStoredSingleSiteRevisionSixKeepsItsGreetingBytes(): void
    {
        $greeting = 'Dear Der Vorstand team,';
        [$basis, $config, $writer, $db] = $this->postWriterFixture($greeting, '', 'en', true);
        $config += [EmailWritingBlocks::TEMPLATE_V2=>true, EmailWritingBlocks::TEMPLATE_V3=>true,
            EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE];
        $values = EmailWritingBlocks::values('Der Vorstand', 'wolkenhafen.example', '', $config + ['language'=>'en']);
        self::assertSame($greeting, $values['{salutation}']);
        $rendered = EmailWritingBlocks::renderRevision($basis, $writer, $config, new EmailWritingProfileService($db));
        self::assertSame("$greeting\n\nI would like to report an issue confidentially. The contact page lists this address.\n\n"
            ."I can share more details.\n\nFixture technical text.\n\nThank you for confirming receipt.\n\nVoluntary rewards are welcome.\n\nKind regards,\nExample Reporter",
            $rendered['body']);
    }

    #[TestWith(['en', 'r2-office-fixture@gmail.com', 'Dear gmail.com team,', 'Dear example.be team,'])]
    #[TestWith(['de', 'r2-office-fixture@gmail.com', 'Guten Tag an das Team von gmail.com,', 'Guten Tag an das Team von example.be,'])]
    #[TestWith(['en', 'r2-office-fixture@skynet.be', 'Dear skynet.be team,', 'Dear example.be team,'])]
    #[TestWith(['de', 'r2-office-fixture@skynet.be', 'Guten Tag an das Team von skynet.be,', 'Guten Tag an das Team von example.be,'])]
    #[TestWith(['en', 'r2-office-fixture@mx.GMAIL.COM', 'Dear gmail.com team,', 'Dear example.be team,'])]
    #[TestWith(['en', 'office@mail.agency.example', 'Dear agency.example team,', 'Dear agency.example team,'])]
    public function testThirdPartyMailboxSalutationUsesSiteForFreeMail(string $language, string $recipient, string $legacy, string $expected): void
    {
        $host = 'www.example.be';
        $case = ['language'=>$language, 'recipient'=>$recipient, 'relation'=>'third_party', 'source'=>'https://example.be/contact'];
        foreach ([null, true, EmailWritingBlocks::TEMPLATE_V4_REVISION] as $version) {
            self::assertSame($legacy, EmailWritingBlocks::values($host, $host, '', $case + [EmailWritingBlocks::TEMPLATE_V4=>$version])['{salutation}']);
        }
        $values = EmailWritingBlocks::values($host, $host, '', $case + [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_SITE_SALUTATION]);
        self::assertSame($expected, $values['{salutation}']);
        self::assertArrayHasKey(EmailWritingBlocks::THIRD_PARTY, $values);
    }

    public function testStoredV2FreeMailSalutationKeepsItsBodyBytes(): void
    {
        [$basis, $config, $writer, $db] = $this->postWriterFixture('Dear gmail.com team,', '', 'en', true);
        $basis['emailContact']['destination'] = 'r2-office-fixture@gmail.com';
        $profiles = new EmailWritingProfileService($db);
        $config[EmailWritingBlocks::TEMPLATE_V2] = true;

        $expected = "Dear gmail.com team,\n\nI would like to report an issue confidentially. The contact page lists this address.\n\n"
            ."I can share more details.\n\nFixture technical text.\n\nThank you for confirming receipt.\n\nVoluntary rewards are welcome.\n\nKind regards,\nExample Reporter";
        $rendered = EmailWritingBlocks::renderRevision($basis, $writer, $config, $profiles);
        self::assertSame($expected, $rendered['body']);
    }

    #[TestWith(['Workshop News'])]
    #[TestWith(['Nimbus Parcel Sweden AB'])]
    #[TestWith(['2000 Works'])]
    public function testJunkNameGuardMatchesTheWholeName(string $name): void
    {
        $values = EmailWritingBlocks::values($name, 'workshop.example', '', ['language'=>'en', EmailWritingBlocks::TEMPLATE_V3=>true]);
        self::assertSame("Dear $name team,", $values['{salutation}']);
    }

    public function testPrivatePersonSitesAreAddressedByNameWithTheirOwnBlocks(): void
    {
        $origin = ['url'=>'https://emilmusterbuehler.example/.well-known/security.txt', 'type'=>'security_txt', 'role'=>'', 'operator'=>'', 'provider'=>'', 'person'=>'Emil Musterbühler'];
        $values = EmailWritingBlocks::values('emilmusterbuehler.example', 'emilmusterbuehler.example', 'XSS', ['language'=>'de', 'recipient'=>'security@emilmusterbuehler.example', 'origin'=>$origin]);
        self::assertSame('Guten Tag Emil Musterbühler,', $values['{anrede}']);
        $blocks = [['name'=>'anrede_de', 'position'=>'start', 'text'=>"{anrede}\n\n{meldung} Bitte leiten Sie die Meldung weiter."],
            ['name'=>'anrede_person_de', 'position'=>'start', 'text'=>"{anrede}\n\n{meldung}"]];
        $body = EmailWritingBlocks::body(['opening'=>'Betroffen ist die Suche.', 'closing'=>'Danke.'], 'T', $blocks, $values, 'de');
        self::assertStringNotContainsString('leiten Sie', $body);
        $technical = 'Das OWASP XSS Prevention Cheat Sheet enthält Hinweise für Ihr Entwicklungsteam:';
        $body = EmailWritingBlocks::body(['opening'=>'Betroffen ist x.', 'closing'=>'Danke.'], $technical, $blocks, $values, 'de');
        self::assertStringNotContainsString('Ihr Entwicklungsteam', $body);
        self::assertStringContainsString('OWASP XSS Prevention Cheat Sheet', $body);
        self::assertSame('Emil Musterbühler', PublishedContactPage::person(['copyrightHolder'=>'Emil Musterbühler'], 'emilmusterbuehler.example'));
        self::assertNull(PublishedContactPage::person(['copyrightHolder'=>'Max Muster'], 'beispiel-shop.de'), 'Only when the domain spells the name.');
        self::assertNull(PublishedContactPage::person(['copyrightHolder'=>'Muster GmbH'], 'muster.de'));
        self::assertSame('Dear Emil Musterbühler,', EmailWritingBlocks::values('emilmusterbuehler.example', 'emilmusterbuehler.example', 'XSS',
            ['language'=>'en', 'recipient'=>'security@emilmusterbuehler.example', 'origin'=>$origin])['{salutation}']);
        foreach ([false, true] as $polish) {
            $case = ['language'=>'en', 'recipient'=>'security@emilmusterbuehler.example', 'origin'=>$origin, EmailWritingBlocks::RECIPIENT_POLISH=>$polish];
            self::assertSame(EmailWritingBlocks::values('emilmusterbuehler.example', 'emilmusterbuehler.example', 'XSS', $case),
                EmailWritingBlocks::values('emilmusterbuehler.example', 'emilmusterbuehler.example', 'XSS', $case + [EmailWritingBlocks::TEMPLATE_V3=>true]));
        }
    }

    public function testSubjectNamesTypeCertaintyAndHost(): void
    {
        self::assertSame('Sicherheitsmeldung: XSS auf example.de', EmailPreparationService::subject(self::XSS, 'example.de', 'de'));
        self::assertSame('Security report: XSS and suspected SQL injection on example.nl', EmailPreparationService::subject(
            [...self::XSS, ['label'=>'SQL injection', 'certainty'=>'suspected']], 'example.nl', 'en'));
        self::assertSame('Sicherheitsmeldung: Verdacht auf SQL-Injection auf example.at', EmailPreparationService::subject(
            [['label'=>'SQL injection', 'certainty'=>'suspected']], 'example.at', 'de'));
        $sql = EmailPreparationService::selectedFindings(['sql_error_observation', 'xss_confirmed']);
        self::assertSame('Sicherheitsmeldung: XSS und SQL-Fehler auf example.de', EmailPreparationService::subject($sql, 'example.de', 'de'));
        self::assertSame('Security report: XSS and SQL errors on example.de', EmailPreparationService::subject($sql, 'example.de', 'en'));
        $disclosure = EmailPreparationService::selectedFindings(['error_disclosure', 'information_disclosure']);
        self::assertSame('Sicherheitsmeldung: Offenlegung technischer Informationen auf example.de', EmailPreparationService::subject($disclosure, 'example.de', 'de'));
        self::assertSame('Security report: disclosure of technical information on example.de', EmailPreparationService::subject($disclosure, 'example.de', 'en'));
        self::assertSame('Security report: XSS on example.de', EmailPreparationService::subject(self::XSS, 'example.de', 'en'));
    }
}
