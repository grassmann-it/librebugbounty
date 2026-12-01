<?php

namespace App\Tests;

use App\Command\DisclosureLintCommand;
use App\Cribrum\CribrumClassifier;
use App\Cribrum\ObservationInput;
use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Pipeline\Operator\OperatorDirectory;
use App\Service\ContactRouteService;
use App\Service\EmailLint\EmailBlockLint;
use App\Service\CribrumClaimService;
use App\Service\CribrumObservationStore;
use App\Service\CribrumProcessingService;
use App\Service\EmailDraftClientInterface;
use App\Service\EmailPreparationException;
use App\Service\EmailPreparationService;
use App\Service\EmailWritingBlocks;
use App\Service\EmailWritingProfileService;
use App\Service\FindingService;
use App\Service\FollowUpService;
use App\Service\ReportProjectionService;
use App\Service\ReportRoundCatalog;
use App\Service\ReportRoundService;
use App\Service\ReportRoundWorker;
use App\Service\WorkerProofResolver;
use App\Tests\Pipeline\A3\OperatorFixture;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Uid\Uuid;

final class EmailPreparationServiceTest extends DatabaseTestCase
{
    private ReportProjectionService $reports;
    private ContactRouteService $contacts;
    private EmailPreparationTestClient $client;
    private EmailPreparationService $preparation;
    private Session $session;
    private const POC = 'https://email.fixture.invalid/?q=%22%3E%3Cscript%3Ealert(OPENBUG)%3C%2Fscript%3E&same=a+b&same=%2b#ExactCASE';

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__).'/migrations/Version20261022000000.php';
        $db = $this->entityManager->getConnection();
        $migration = new \DoctrineMigrations\Version20261022000000($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        $this->reports = self::getContainer()->get(ReportProjectionService::class);
        $this->contacts = self::getContainer()->get(ContactRouteService::class);
        $this->client = new EmailPreparationTestClient();
        $this->preparation = new EmailPreparationService($db, $this->reports, $this->contacts, $this->client, new EmailWritingProfileService($db));
        $this->session = new Session(new MockArraySessionStorage());
    }

    public function testPreviewIsLocalAndPayloadContainsOnlyTheExplicitRecipientFactAllowlist(): void
    {
        $finding = $this->finding(); $before = $this->facts();
        $preview = $this->preparation->preview($finding, 'de');
        self::assertSame(0, $this->client->calls);
        self::assertSame($before, $this->facts());
        self::assertSame('de', $preview['language']);
        self::assertSame('gpt-6.2-sol', $preview['model']);
        self::assertSame('security@example.org', $preview['contact']['destination']);
        self::assertSame('email', $preview['contact']['channel']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $preview['fingerprint']);
        self::assertFalse($preview['request']['store']);
        self::assertSame('json_schema', $preview['request']['text']['format']['type']);
        self::assertTrue($preview['request']['text']['format']['strict']);
        $payload = json_encode($preview['request'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach ([self::POC, 'security@example.org', 'CONTACT_PRIVATE_NOTE', 'CONTACT_PRIVATE_PERSON', 'PRIVATE_DIALOG_EVIDENCE', $finding->getId(), 'sourceInstanceId', 'basisRevision', 'evidenceRefs'] as $private) {
            self::assertStringNotContainsString($private, $payload);
        }
        self::assertStringContainsString('email.fixture.invalid', $payload);
    }

    public function testGenerationPreservesOriginalPocAndDoesNotChangeAnySourceState(): void
    {
        $finding = $this->finding(); $preview = $this->preparation->preview($finding, 'en'); $before = $this->facts();
        $draft = $this->preparation->generate($finding, 'en', $preview['fingerprint']);
        self::assertSame(1, $this->client->calls);
        self::assertSame($preview['request'], $this->client->requests[0]);
        self::assertSame(1, substr_count($draft['body'], self::POC));
        self::assertStringNotContainsString('is confirmed.', strtolower($draft['body']));
        self::assertStringContainsString('JavaScript', $draft['body']);
        self::assertSame('security@example.org', $draft['recipient']);
        self::assertSame('email', $draft['channel']);
        self::assertSame($before, $this->facts());
    }

    #[TestWith(['en', '353991d17144c1dbf1495e1aa8d500e427f674938157d0b276511f1c08887eb4'])]
    #[TestWith(['de', '0823557829c0b6454d1b95c9e428c37d9570b99b154c40faeaf455403a78ea01'])]
    public function testGenericXssBodySnapshot(string $language, string $expectedHash): void
    {
        $finding = $this->finding('https://slots.fixture.invalid/notice?q=OPENBUG');
        $builtin = $this->preparation->preview($finding, $language)['manualDraft']['body'];
        self::assertSame($expectedHash, hash('sha256', $builtin));
        $profile = $this->writingProfiles()->save($this->profileInput());
        self::assertSame($builtin, $this->preparation->preview($finding, $language, $profile['id'])['manualDraft']['body']);
    }

    #[TestWith(['en'])]
    #[TestWith(['de'])]
    public function testSingleXssDraftUsesTechnicalSlotsVerbatim(string $language): void
    {
        $link = EmailPreparationService::OWASP_XSS;
        $proof = 'https://slots.fixture.invalid/notice?q=OPENBUG';
        $finding = $this->finding($proof);
        $profiles = $this->writingProfiles();
        $id = $profiles->save($this->profileInput())['id'];
        $impact = "  SYNTHETIC_IMPACT_$language ä  ";
        $cause = "SYNTHETIC_CAUSE_$language {operator}\r\nSecond line.";
        $remediation = "SYNTHETIC_REMEDIATION_$language\n\nSecond paragraph.";
        $intro = "SYNTHETIC_OWASP_INTRO_$language.";
        $otherLanguage = $language === 'en' ? 'de' : 'en';
        $profiles->setTechnicalSlot($id, 'xss_cause', $otherLanguage, 'SYNTHETIC_OTHER_LANGUAGE', false);
        $profiles->setTechnicalSlot($id, 'xss_cause', $language, $cause, false);
        $partial = $this->preparation->preview($finding, $language, $id)['manualDraft'];
        $fallback = $partial['slot_check']['slots'];
        self::assertSame('profile', $fallback['xss_cause']['variant']);
        self::assertSame('generic', $fallback['xss_remediation']['variant']);
        self::assertTrue($fallback['xss_remediation']['present']);
        self::assertTrue($fallback['xss_remediation']['required']);
        self::assertFalse($fallback['xss_impact']['required']);

        $hash = null;
        foreach (['xss_impact'=>$impact, 'xss_cause'=>$cause, 'xss_remediation'=>$remediation, 'xss_owasp_intro'=>$intro] as $slot => $text) {
            $hash = $profiles->setTechnicalSlot($id, $slot, $language, $text, false);
        }
        $preview = $this->preparation->preview($finding, $language, $id);
        self::assertFalse($this->preparation->draftBasisCurrent($finding, $language, $partial['fingerprint'], $id));
        $draft = $this->preparation->generate($finding, $language, $preview['fingerprint'], $id);
        foreach ([$draft, $preview['manualDraft']] as $rendered) {
            $body = $rendered['body'];
            self::assertStringContainsString(implode("\n\n", [$proof, $cause, $remediation, $intro, $link]), $body);
            self::assertLessThan(strpos($body, $proof), strpos($body, $impact));
            self::assertStringNotContainsString('SYNTHETIC_OTHER_LANGUAGE', $body);
            foreach ([$impact, $cause, $remediation, $intro, $link] as $text) self::assertSame(1, substr_count($body, $text));
            $check = $rendered['slot_check'];
            self::assertSame($language, $check['language']);
            self::assertSame($hash, $check['profile_revision']['hash']);
            self::assertTrue($check['matches_active_revision']);
            self::assertSame([true, true, true, true], array_column($check['slots'], 'present'));
            self::assertSame(['profile', 'profile', 'profile', 'profile'], array_column($check['slots'], 'variant'));
        }
        self::assertStringNotContainsString('SYNTHETIC_', ReportRoundCatalog::json($this->client->requests[0]));
        self::assertStringNotContainsString('SYNTHETIC_', ReportRoundCatalog::json($draft['slot_check']));

        $lint = new EmailBlockLint();
        $missing = str_replace($cause."\n\n", '', $draft['body']);
        foreach ([[$missing, 0, 'missing'], [$missing."\n\n".$cause, 1, 'expected position'],
            [$draft['body']."\n\n".$cause, 2, 'more than once'],
            [$draft['body']."\r\n\r\n".$cause, 2, 'more than once'],
            [$draft['body']."\r\r".str_replace("\r\n", "\r", $cause), 2, 'more than once']] as [$body, $count, $summary]) {
            $check = EmailWritingBlocks::checkTechnicalSlots($draft['slot_check'], $body)['slots'];
            self::assertSame($count, $check['xss_cause']['expected'][0]['count']);
            self::assertFalse($check['xss_cause']['present']);
            self::assertTrue($check['xss_remediation']['present']);
            $hits = array_values(array_filter($lint->inspect(['body'=>$body] + $draft), static fn (array $hit): bool => $hit['rule'] === 'SLOT'));
            self::assertSame(['xss_cause'], array_column($hits, 'block'));
            self::assertSame([''], array_column($hits, 'quote'));
            self::assertStringContainsString($summary, $hits[0]['summary']);
        }
        $reordered = str_replace($cause."\n\n".$remediation, $remediation."\n\n".$cause, $draft['body']);
        self::assertFalse(EmailWritingBlocks::checkTechnicalSlots($draft['slot_check'], $reordered)['slots']['xss_cause']['present']);
        $lf = str_replace("\r\n", "\n", $draft['body']);
        foreach (["\n", "\r\n", "\r"] as $lineEnding) {
            $check = EmailWritingBlocks::checkTechnicalSlots($draft['slot_check'], str_replace("\n", $lineEnding, $lf));
            self::assertSame([true, true, true, true], array_column($check['slots'], 'present'));
        }
    }

    public function testJsonlLintRechecksExpectedSlotsWithoutOpeningTheDatabase(): void
    {
        $finding = $this->finding('https://slots.fixture.invalid/notice?q=OPENBUG');
        $profiles = $this->writingProfiles();
        $id = $profiles->save($this->profileInput())['id'];
        $cause = 'Synthetic JSONL cause paragraph.';
        $profiles->setTechnicalSlot($id, 'xss_cause', 'en', $cause, false);
        $draft = $this->preparation->preview($finding, 'en', $id)['manualDraft'];
        $entry = ['host'=>'slots.fixture.invalid', 'status'=>'gmail_ready'] + $draft;
        $edited = ['body'=>str_replace($cause."\n\n", '', $draft['body']), 'status'=>'gmail_draft'] + $entry;
        // The exported check still reports present=true. The command must recompute it against the edited body.
        $path = APP_TEST_ROOT.'/slot-audit.jsonl';
        file_put_contents($path, ReportRoundCatalog::json($entry)."\n".ReportRoundCatalog::json($edited)."\n");
        $command = new CommandTester(new DisclosureLintCommand(
            static fn () => throw new \LogicException('An offline lint must not open the database.'), new EmailBlockLint(),
        ));
        self::assertSame(0, $command->execute(['--from-jsonl'=>$path, '--format'=>'json']));
        $output = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['ready'=>0, 'drafted'=>1, 'all'=>1], $output['rules']['SLOT']);
        $hits = array_filter(array_column($output['issues'], 'hits', 'status')['drafted'], static fn (array $hit): bool => $hit['rule'] === 'SLOT');
        self::assertSame(['xss_cause'], array_column($hits, 'block'));
        self::assertSame([''], array_column($hits, 'quote'));
    }

    public function testSourceChangeBeforeGenerationCannotUseAnOldPreview(): void
    {
        $finding = $this->finding(); $preview = $this->preparation->preview($finding, 'de');
        $this->entityManager->getConnection()->executeStatement('UPDATE finding SET payload=? WHERE id=?', ['new payload', $finding->getId()]);
        try { $this->preparation->generate($finding, 'de', $preview['fingerprint']); self::fail('Stale preview accepted.'); }
        catch (EmailPreparationException) { self::assertSame(0, $this->client->calls); }
    }

    public function testContactChangeBeforeGenerationCannotUseAnOldPreview(): void
    {
        $finding = $this->finding(); $preview = $this->preparation->preview($finding, 'de');
        $this->saveContact($finding, 'new-contact@example.org');
        try { $this->preparation->generate($finding, 'de', $preview['fingerprint']); self::fail('Stale contact accepted.'); }
        catch (EmailPreparationException) { self::assertSame(0, $this->client->calls); }
    }

    #[DataProvider('previewMismatches')]
    public function testLanguageAndFingerprintChangesRequireANewPreview(string $language, string $fingerprint): void
    {
        $finding = $this->finding(); $preview = $this->preparation->preview($finding, 'de');
        try { $this->preparation->generate($finding, $language, $fingerprint === 'original' ? $preview['fingerprint'] : $fingerprint); self::fail('Changed preview accepted.'); }
        catch (EmailPreparationException) { self::assertSame(0, $this->client->calls); }
    }

    public static function previewMismatches(): iterable
    {
        yield 'changed language' => ['en', 'original'];
        yield 'invalid language' => ['fr', 'original'];
        yield 'missing fingerprint' => ['de', ''];
        yield 'wrong fingerprint' => ['de', str_repeat('a', 64)];
    }

    public function testSourceChangeDuringGenerationDiscardsTheReturnedDraft(): void
    {
        $finding = $this->finding(); $preview = $this->preparation->preview($finding, 'de');
        $this->client->duringGenerate = function () use ($finding): void {
            $this->entityManager->getConnection()->executeStatement('UPDATE finding SET expected_evidence=? WHERE id=?', ['changed marker', $finding->getId()]);
        };
        try { $this->preparation->generate($finding, 'de', $preview['fingerprint']); self::fail('Draft from stale facts accepted.'); }
        catch (EmailPreparationException) { self::assertSame(1, $this->client->calls); }
    }

    public function testContactChangeDuringGenerationDiscardsTheReturnedDraft(): void
    {
        $finding = $this->finding(); $preview = $this->preparation->preview($finding, 'de');
        $this->client->duringGenerate = fn () => $this->saveContact($finding, 'new-contact@example.org');
        try { $this->preparation->generate($finding, 'de', $preview['fingerprint']); self::fail('Draft for stale contact accepted.'); }
        catch (EmailPreparationException) { self::assertSame(1, $this->client->calls); }
    }

    public function testMixedSelectedFindingsKeepConfirmedXssAndSuspectedSqlInjectionDistinct(): void
    {
        $poc = 'https://mixed-email.fixture.invalid/?id=OPENBUG&same=a+b&same=%2b#ExactCASE';
        $finding = $this->finding($poc);
        $raw = "<pre>Microsoft JET Database Engine error: Syntax error (missing operator) in query expression 'id = OPENBUG'.</pre><!-- PRIVATE_SQL_SNIPPET -->";
        $processor = new CribrumProcessingService($this->entityManager,
            new CribrumClassifier('/nonexistent-private-packs', dirname(__DIR__).'/resources/cribrum/candidates', 'active'),
            self::getContainer()->get(CribrumObservationStore::class), new CribrumClaimService($this->entityManager), new NullLogger(), $this->reports);
        $processor->process($finding, ['schema' => 1, 'contentType' => 'text/html', 'httpStatus' => 500,
            'finalUrl' => $poc, 'rawHtml' => $raw, 'rawHtmlBytes' => strlen($raw), 'rawHtmlTruncated' => false,
            'domText' => null, 'domTextBytes' => null, 'domTextTruncated' => false, 'redirectChain' => [], 'headers' => []],
            requestContextSha256: WorkerProofResolver::requestContextSha256($finding));
        $snapshot = $this->reports->current($finding);
        self::assertSame('eligible', $snapshot['gate']);
        self::assertContains('xss_confirmed', array_column($snapshot['components'], 'code'));
        self::assertContains('sqli_suspected', array_column($snapshot['components'], 'code'));
        $preview = $this->preparation->preview($finding, 'en');
        $outbound = json_decode($preview['request']['input'][1]['content'], true, 512, JSON_THROW_ON_ERROR);
        $certainty = array_column($outbound['selected_findings'], 'certainty', 'label');
        self::assertSame('confirmed', $certainty['Cross-Site Scripting']);
        self::assertSame('suspected', $certainty['SQL injection']);
        $requestJson = json_encode($preview['request'], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('PRIVATE_SQL_SNIPPET', $requestJson);
        self::assertStringNotContainsString('Microsoft JET', $requestJson);
        $before = $this->facts();
        $draft = $this->preparation->generate($finding, 'en', $preview['fingerprint']);
        self::assertStringContainsString('The request below caused the browser to run JavaScript', $draft['body']);
        self::assertStringContainsString('The response indicates that the input may change how the database interprets the query.', $draft['body']);
        self::assertStringContainsString('SQL injection and access to data remain unverified.', $draft['body']);
        self::assertStringNotContainsString('confirmed SQL injection', $draft['body']);
        self::assertStringContainsString('The response exposed a database error.', $draft['body']);
        self::assertStringContainsString('Syntax error (missing operator) in query expression', $draft['body']);
        self::assertStringContainsString('SQL_Injection_Prevention_Cheat_Sheet.html', $draft['body']);
        self::assertStringContainsString('Error_Handling_Cheat_Sheet.html', $draft['body']);
        self::assertSame(1, substr_count($draft['body'], $poc));
        self::assertSame($before, $this->facts());
    }

    public function testResponseExcerptNormalisesWhitespaceAndStopsAtAWholeWordInNewDrafts(): void
    {
        $finding = $this->finding();
        $prefix = 'Technical error context: '.str_repeat('Datei ', 30).'details';
        $raw = "<pre>Technical\n\t error&nbsp;   context: ".str_repeat('Datei ', 30)."details unvollständiges Ende</pre>";
        $observation = self::getContainer()->get(CribrumObservationStore::class)->store($finding, [
            'schema'=>1, 'httpStatus'=>500, 'finalUrl'=>$finding->getPocUrl(), 'contentType'=>'text/html',
            'redirectChain'=>[], 'headers'=>[], 'rawHtml'=>$raw, 'rawHtmlBytes'=>strlen($raw), 'rawHtmlTruncated'=>false,
            'domText'=>null, 'domTextBytes'=>null, 'domTextTruncated'=>false,
        ], requestContextSha256: WorkerProofResolver::requestContextSha256($finding));
        self::getContainer()->get(CribrumClaimService::class)->apply($finding, 'error_disclosure', 'observed', true, 'manual',
            observationId: $observation->getId(), evidenceSpan: ['representation'=>'html', 'startByte'=>0, 'endByte'=>strlen($raw),
                'artifactSha256'=>$observation->getArtifactSha256()]);
        $this->reports->refresh($finding);

        $preview = $this->preparation->preview($finding, 'en');
        self::assertStringContainsString('“'.$prefix.'…”', $preview['manualDraft']['body']);
        self::assertStringNotContainsString($prefix, ReportRoundCatalog::json($preview['request']));
        self::assertStringContainsString('“Technical”', $this->preparation->roundBasis($finding, 'en')['technical']);

        $db = $this->entityManager->getConnection();
        foreach (['20261124030000', '20261124040000', '20261127110000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        }
        $rounds = self::getContainer()->get(ReportRoundService::class);
        $source = $rounds->basis($finding, 'en', true);
        $catalogHash = hash('sha256', ReportRoundCatalog::json(self::getContainer()->get(ReportRoundCatalog::class)->read()));
        $id = $rounds->start($finding, (string) Uuid::v7(), 'en', $source['hash'], ['dry-run'], null, false, false, $catalogHash, true);
        self::assertSame('done', self::getContainer()->get(ReportRoundWorker::class)->once()['state']);
        $job = $db->fetchOne('SELECT id FROM ai_text_job WHERE round_id=?', [$id]);
        $draft = self::getContainer()->get(\App\Service\CaseEmailQueue::class)->draft($finding, $id, $job);
        self::assertStringContainsString('“'.$prefix.'…”', $draft['body']);
        self::assertSame($source, $rounds->basis($finding, 'en', true));
    }

    #[DataProvider('manualReportCases')]
    public function testManualReportSelectionsAddEvidenceToTheWorkerProof(string $host, array $selected, array $codes): void
    {
        $poc = 'https://'.$host.'/index.php?q=fixture%27value';
        $finding = $this->finding($poc);
        $claims = self::getContainer()->get(CribrumClaimService::class);
        $warning = 'mysqli_num_rows() expects parameter 1 to be mysqli_result, bool given';
        $notice = 'Notice: Undefined index: q in /www/htdocs/fixture/_mobile/index.php on line 8';
        $sql = 'Database query failed for parameter q: "fixture\'value"';
        $raw = '<b>Warning</b>: '.$warning.' in <b>/www/htdocs/fixture/CustomDatabase.php</b> on line <b>42</b><br>'
            .'<p>'.$notice.'</p><p>'.$sql.'</p>';
        $observation = self::getContainer()->get(CribrumObservationStore::class)->store($finding, [
            'schema' => 1, 'contentType' => 'text/html', 'httpStatus' => 200, 'finalUrl' => $poc,
            'rawHtml' => $raw, 'rawHtmlBytes' => strlen($raw), 'rawHtmlTruncated' => false,
            'domText' => null, 'domTextBytes' => null, 'domTextTruncated' => false, 'redirectChain' => [], 'headers' => [],
        ], requestContextSha256: WorkerProofResolver::requestContextSha256($finding));
        $result = (new CribrumClassifier('/nonexistent'))->classify(ObservationInput::fromArray(['url' => $poc, 'rawHtml' => $raw]));
        $claims->attachClassification($observation, $result->toArray());
        $xssOnly = $this->reports->refresh($finding);
        $claims->apply($finding, 'xss', 'observed', false, 'classifier', observationId: $observation->getId());
        $before = $this->reports->refresh($finding);
        self::assertSame($xssOnly['components'], $before['components']);
        self::assertSame($xssOnly['caseSummary'], $before['caseSummary']);
        self::assertSame(['xss_confirmed'], array_column($before['components'], 'code'));
        self::assertSame($before, $this->reports->refresh($finding));

        foreach ($selected as $claim => $state) $claims->apply($finding, $claim, $state, true, 'manual', observationId: $observation->getId());
        $snapshot = $this->reports->refresh($finding);
        self::assertSame('eligible', $snapshot['gate']);
        self::assertSame([], $snapshot['selection']);
        self::assertSame($codes, array_column($snapshot['components'], 'code'));
        self::assertSame($snapshot, $this->reports->current($finding));
        foreach (['de', 'en'] as $language) {
            $preview = $this->preparation->preview($finding, $language);
            $body = $preview['manualDraft']['body'];
            $types = isset($selected['sql_injection'])
                ? ['de' => 'XSS und Verdacht auf SQL-Injection und Offenlegung technischer Informationen', 'en' => 'XSS and suspected SQL injection and disclosure of technical information']
                : ['de' => 'XSS und Offenlegung technischer Informationen', 'en' => 'XSS and disclosure of technical information'];
            $subject = $language === 'de' ? 'Sicherheitsmeldung: '.$types['de'].' auf '.$host : 'Security report: '.$types['en'].' on '.$host;
            self::assertSame($subject, $preview['manualDraft']['subject']);
            self::assertStringContainsString($warning, $body);
            self::assertStringContainsString('display_errors', $body);
            self::assertStringContainsString('Error_Handling_Cheat_Sheet.html', $body);
            self::assertStringContainsString('SQL_Injection_Prevention_Cheat_Sheet.html', $body);
            self::assertSame(1, substr_count($body, $poc));
            $xss = stripos($body, 'Cross-site');
            self::assertNotFalse($xss);
            self::assertGreaterThan($xss, strpos($body, $warning));
            self::assertStringNotContainsString($warning, json_encode($preview['request'], JSON_THROW_ON_ERROR));
            if (isset($selected['information_disclosure'])) {
                self::assertStringContainsString('/www/htdocs/fixture/_mobile/index.php', $body);
            } else {
                $suspected = $language === 'de' ? 'Verdacht auf SQL-Injection'
                    : 'The response indicates that the input may change how the database interprets the query.';
                self::assertStringContainsString($suspected, $body);
                self::assertStringContainsString($sql, $body);
                self::assertLessThan($xss, strpos($body, $suspected));
            }
        }

        $claims->apply($finding, 'xss', 'rejected', false, 'manual', observationId: $observation->getId());
        $rejected = $this->reports->refresh($finding);
        self::assertSame('eligible', $rejected['gate']);
        self::assertSame(array_values(array_diff($codes, ['xss_confirmed'])), array_column($rejected['components'], 'code'));
    }

    public static function manualReportCases(): iterable
    {
        yield 'auto-raab' => ['auto-raab.fixture.invalid', ['error_disclosure' => 'observed', 'information_disclosure' => 'observed'],
            ['error_disclosure', 'information_disclosure', 'xss_confirmed']];
        yield 'holterman' => ['holterman.fixture.invalid', ['error_disclosure' => 'observed', 'sql_injection' => 'suspected'],
            ['error_disclosure', 'sqli_suspected', 'xss_confirmed']];
    }

    public function testContactRestrictionAddedDuringGenerationDiscardsTheReturnedDraft(): void
    {
        $finding = $this->finding(); $preview = $this->preparation->preview($finding, 'de');
        $followUp = self::getContainer()->get(FollowUpService::class);
        $this->client->duringGenerate = function () use ($finding, $followUp): void {
            $followUp->save($finding, ['scope' => 'case', 'pursuit' => 'active', 'contact_blocked' => '1',
                'checks_blocked' => '0', 'revision' => $followUp->state($finding)['revisions']['case']]);
        };
        try { $this->preparation->generate($finding, 'de', $preview['fingerprint']); self::fail('Draft returned after contact was blocked.'); }
        catch (EmailPreparationException $error) {
            self::assertSame('stale_preview', $error->errorCode);
            self::assertSame(409, $error->httpStatus);
            self::assertTrue($followUp->state($finding)['contactBlocked']);
            self::assertSame(1, $this->client->calls);
        }
    }

    public function testContactSourceExpiryChangedDuringGenerationDiscardsTheReturnedDraft(): void
    {
        $finding = $this->finding(); $db = $this->entityManager->getConnection();
        $future = ['origin' => 'suggestion', 'expires' => '2099-01-01T00:00:00Z'];
        $db->update('finding_contact_route', ['provenance' => json_encode($future, JSON_THROW_ON_ERROR)], ['finding_id' => $finding->getId()]);
        $preview = $this->preparation->preview($finding, 'en');
        $this->client->duringGenerate = static function () use ($finding, $db, $future): void {
            $db->update('finding_contact_route', ['provenance' => json_encode(array_replace($future, ['expires' => '2000-01-01T00:00:00Z']), JSON_THROW_ON_ERROR)], ['finding_id' => $finding->getId()]);
        };
        try { $this->preparation->generate($finding, 'en', $preview['fingerprint']); self::fail('Draft returned after selected contact source expired.'); }
        catch (EmailPreparationException $error) {
            self::assertSame('stale_preview', $error->errorCode);
            self::assertSame(409, $error->httpStatus);
            self::assertSame(1, $this->client->calls);
        }
    }

    public function testUnqualifiedCaseCannotBeUsedToInventAnEmailFinding(): void
    {
        $finding = self::getContainer()->get(FindingService::class)->createFinding('https://unqualified.fixture.invalid/?q=original', type: 'reflected_xss');
        $this->reports->refresh($finding); $this->saveContact($finding); $before = $this->facts();
        self::assertFalse($this->preparation->initialState($finding, 'de')['eligible']);
        try { $this->preparation->preview($finding, 'de'); self::fail('Unqualified case accepted.'); }
        catch (EmailPreparationException) { self::assertSame(0, $this->client->calls); self::assertSame($before, $this->facts()); }
    }

    public function testFormRouteProducesSubmissionTextWithoutInventingAnEmailRecipient(): void
    {
        $finding = $this->finding(); $this->saveContact($finding, 'https://example.org/report', 'web');
        $preview = $this->preparation->preview($finding, 'en');
        $draft = $this->preparation->generate($finding, 'en', $preview['fingerprint']);
        self::assertSame('web', $draft['channel']);
        self::assertSame('https://example.org/report', $draft['recipient']);
    }

    public function testPreviewRemainsAvailableWithoutAnApiKey(): void
    {
        $finding = $this->finding(); $this->client->ready = false;
        self::assertFalse($this->preparation->initialState($finding, 'de')['configured']);
        $preview = $this->preparation->preview($finding, 'de');
        self::assertSame('gpt-6.2-sol', $preview['model']);
        self::assertSame(1, substr_count($preview['manualDraft']['body'], self::POC));
        self::assertFalse($preview['manualDraft']['reviewed']);
        self::assertSame($preview['fingerprint'], $preview['manualDraft']['fingerprint']);
        self::assertSame(0, $this->client->calls);
    }

    public function testOnlySelectedWritingProfileExamplesLeaveTheApplicationAndBuiltinBindingStaysCompatible(): void
    {
        $finding = $this->finding(); $legacy = $this->preparation->preview($finding, 'en');
        $profiles = $this->writingProfiles();
        $excerpt = 'Please reply when this reaches the appropriate contact.';
        $selected = $profiles->save($this->profileInput(['name' => 'Selected style', 'example_texts' => ["$excerpt\nPRIVATE_SELECTED_CASE: We confirmed SQL injection at other.example.org."]]));
        $other = $profiles->save($this->profileInput(['name' => 'Other style', 'example_texts' => ['PRIVATE_UNSELECTED_STYLE']]));
        $builtin = $this->preparation->preview($finding, 'en', 'builtin');
        self::assertSame($legacy['request'], $builtin['request']);
        self::assertSame($legacy['fingerprint'], $builtin['fingerprint']);
        $preview = $this->preparation->preview($finding, 'en', $selected['id']);
        $wire = json_encode($preview['request'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString($excerpt, $wire);
        self::assertStringNotContainsString('PRIVATE_SELECTED_CASE', $wire);
        self::assertStringNotContainsString('PRIVATE_UNSELECTED_STYLE', $wire);
        self::assertStringNotContainsString(self::POC, $wire);
        $originalFacts = json_decode($builtin['request']['input'][1]['content'], true, 512, JSON_THROW_ON_ERROR)['selected_findings'];
        $selectedFacts = json_decode($preview['request']['input'][1]['content'], true, 512, JSON_THROW_ON_ERROR)['selected_findings'];
        self::assertSame($originalFacts, $selectedFacts, 'A style example cannot add technical findings to this case.');
        $profiles->setDefault($other['id'], $other['revision'], $profiles->defaultSelection()['revision']);
        self::assertSame($preview['fingerprint'], $this->preparation->preview($finding, 'en', $selected['id'])['fingerprint']);
        self::assertSame($builtin['fingerprint'], $this->preparation->preview($finding, 'en')['fingerprint'], 'An omitted profile ID retains the historic built-in binding.');
        $draft = $this->preparation->generate($finding, 'en', $preview['fingerprint'], $selected['id']);
        self::assertSame(1, $this->client->calls);
        self::assertStringNotContainsString($excerpt, $draft['body']);
        self::assertStringNotContainsString('SQL injection', $draft['body']);
        self::assertSame(1, substr_count($draft['body'], self::POC));
    }

    public function testWritingProfileChangesBeforeAndDuringGenerationInvalidateThePreview(): void
    {
        $finding = $this->finding(); $profiles = $this->writingProfiles();
        $profile = $profiles->save($this->profileInput());
        $preview = $this->preparation->preview($finding, 'en', $profile['id']);
        $current = $profiles->save($this->profileInput(['action' => 'update', 'profileId' => $profile['id'], 'revision' => $profile['revision'], 'instructions' => 'Updated writing preferences.']));
        try { $this->preparation->generate($finding, 'en', $preview['fingerprint'], $profile['id']); self::fail('Old writing profile revision accepted.'); }
        catch (EmailPreparationException $error) { self::assertSame(409, $error->httpStatus); self::assertSame(0, $this->client->calls); }
        $preview = $this->preparation->preview($finding, 'en', $profile['id']);
        $this->client->duringGenerate = static fn () => $profiles->archive($current['id'], $current['revision']);
        try { $this->preparation->generate($finding, 'en', $preview['fingerprint'], $profile['id']); self::fail('Archived writing profile accepted after generation.'); }
        catch (EmailPreparationException $error) { self::assertSame(409, $error->httpStatus); self::assertSame(1, $this->client->calls); }
    }

    public function testStructureOnlyProfilesAssembleVerbatimBlocksOnlyInGeneratedDrafts(): void
    {
        $finding = $this->finding();
        $host = parse_url(self::POC, PHP_URL_HOST);
        $signature = "  Editorial contact\r\nhttps://example.org/security.txt\r\nteam@example.org  ";
        $profile = $this->writingProfiles()->save($this->profileInput([
            'mode'=>'structure', 'compactContext'=>true, 'example_texts'=>['This example should stay local to the profile.'],
            'blocks'=>[
                ['name'=>'intro', 'text'=>'A note for {domain} about {fund}.'],
                ['name'=>'signature', 'text'=>$signature],
            ],
        ]));
        $preview = $this->preparation->preview($finding, 'en', $profile['id']);
        $wire = json_decode($preview['request']['input'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('website_host', $wire);
        self::assertArrayNotHasKey('selected_findings', $wire);
        self::assertArrayNotHasKey('style_excerpts', $wire['writing_style']);
        self::assertSame(['[[block:intro]]', '[[block:signature]]'], array_column($wire['writing_style']['block_slots'], 'slot'));
        self::assertStringNotContainsString('team@example.org', $preview['request']['input'][1]['content']);
        $draft = $this->preparation->generate($finding, 'en', $preview['fingerprint'], $profile['id']);
        $intro = 'A note for '.$host.' about Cross-Site Scripting.';
        self::assertStringNotContainsString($intro, $preview['manualDraft']['body']);
        self::assertStringNotContainsString($signature, $preview['manualDraft']['body']);
        self::assertStringContainsString($intro, $draft['body']);
        self::assertStringEndsWith($signature, $draft['body']);
        foreach ([$preview['manualDraft'], $draft] as $assembled) {
            self::assertSame(1, substr_count($assembled['body'], self::POC));
        }
    }

    public function testGeneratedSecondGreetingIsInvalidOutput(): void
    {
        $finding = $this->finding();
        $preview = $this->preparation->preview($finding, 'en');
        $this->client->opening = "Hello, I would like to bring a finding to your attention.\n\nDear team,";
        try {
            $this->preparation->generate($finding, 'en', $preview['fingerprint']);
            self::fail('A second greeting was accepted.');
        } catch (EmailPreparationException $error) {
            self::assertSame('invalid_output', $error->errorCode);
            self::assertSame('writer_salutation', $error->outputReason);
        }
    }

    public function testPolishedSalutationReadsDirectoryWithoutAnOperatorBlock(): void
    {
        $db = $this->entityManager->getConnection();
        OperatorFixture::migrate($db);
        $fixture = new OperatorFixture();
        $fixture->now = new \DateTimeImmutable('-1 day');
        $host = 'werkstatt.example';
        $fixture->operator(new OperatorDirectory($db), 'Werkstatt', $host);

        $values = $this->preparation->roundBlockValues([
            'technical'=>'Website: '.$host,
            'language'=>'en',
            'selected_findings'=>[],
            'contactDecision'=>['routes'=>[['source'=>'https://'.$host.'/contact', 'purpose'=>'']]],
            'caseMembers'=>[],
            'emailContact'=>['relation'=>'direct', 'destination'=>'office@'.$host],
            'finding_analysis'=>['page_title'=>'Site Name'],
        ], null, polish: true);
        self::assertSame('Dear Company Werkstatt team,', $values['{salutation}']);
        self::assertSame($host, $values['{operator}']);
    }

    public function testDirectEmailSelectsCasePhrasingAndHidesProfileTextFromBrowserPreview(): void
    {
        $finding = $this->finding();
        $profiles = $this->writingProfiles();
        $phrase = ['field'=>'opening', 'language'=>'en', 'type'=>'xss', 'contact'=>'third_party', 'domains'=>'single'];
        $closing = 'SYNTHETIC_PRIVATE_CLOSING_BLOCK';
        $profile = $profiles->save($this->profileInput([
            'mode'=>'examples', 'compactContext'=>true, 'instructions'=>'SYNTHETIC_EDITORIAL_GUIDANCE',
            'example_texts'=>['Please put the decision in the first paragraph.'],
            'blocks'=>[['name'=>'signature', 'position'=>'closing', 'text'=>$closing]],
            'phrasing'=>[
                ['contact'=>'direct', 'text'=>'UNSELECTED_DIRECT_PHRASING'] + $phrase,
                ['language'=>'de', 'text'=>'UNSELECTED_LANGUAGE'] + $phrase,
                ['type'=>'sql', 'text'=>'UNSELECTED_FINDING_TYPE'] + $phrase,
                ['text'=>'SELECTED_PHRASING_ONE'] + $phrase,
                ['text'=>'SELECTED_PHRASING_TWO'] + $phrase,
                ['text'=>'SELECTED_PHRASING_THREE'] + $phrase,
            ],
        ]));
        self::getContainer()->set(EmailPreparationService::class, $this->preparation);
        $path = '/findings/'.$finding->getId().'/prepare-email';
        $page = $this->request($path);
        $config = $this->pageConfig($page);
        $summary = array_column($config['initialState']['profiles'], null, 'id')[$profile['id']];
        self::assertEqualsCanonicalizing(['id', 'name', 'revision', 'archived', 'exampleCount', 'isDefault'], array_keys($summary));
        foreach (['SYNTHETIC_EDITORIAL_GUIDANCE', 'Please put the decision', 'SELECTED_PHRASING_ONE'] as $marker) {
            self::assertStringNotContainsString($marker, $page->getContent());
        }

        $input = ['_token'=>$config['csrfToken'], 'language'=>'en', 'profileId'=>$profile['id']];
        $response = $this->request($path.'/preview', 'POST', $input);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString($closing, $response->getContent());
        $preview = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertNotEmpty($preview['manualDraft']['body']);
        self::assertSame($preview['fingerprint'], $preview['manualDraft']['fingerprint']);
        $publicRequest = json_decode($preview['request']['input'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['language'=>'en'], $publicRequest);
        self::assertSame(0, $this->client->calls);

        $generated = $this->request($path.'/generate', 'POST', $input + ['fingerprint'=>$preview['fingerprint']]);
        self::assertSame(200, $generated->getStatusCode());
        self::assertStringEndsWith($closing, json_decode($generated->getContent(), true, flags: JSON_THROW_ON_ERROR)['body']);
        $providerData = json_decode($this->client->requests[0]['input'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['language', 'writing_style'], array_keys($providerData));
        $style = $providerData['writing_style'];
        self::assertArrayNotHasKey('phrasing', $style);
        self::assertSame(['SELECTED_PHRASING_ONE', 'SELECTED_PHRASING_TWO', 'SELECTED_PHRASING_THREE'], array_column($style['phrasing_examples'], 'text'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testGeneratePlacesOperatorForwardingInTheOpening(bool $fixedOpening): void
    {
        $finding = $this->finding();
        $this->saveContact($finding, 'security@email.fixture.invalid');
        $profiles = $this->writingProfiles();
        $statement = 'I would like to report an issue confidentially.';
        $forwarding = 'Kindly send this notice to your website team.';
        $blocks = $fixedOpening ? [
            ['name'=>'salutation', 'position'=>'start', 'text'=>"Dear team,\n\n$statement"],
        ] : [];
        $profile = $profiles->save($this->profileInput(['blocks'=>$blocks, 'mode'=>EmailWritingProfileService::STRUCTURE_ONLY]));
        $profiles->setTechnicalSlot($profile['id'], EmailWritingBlocks::OPERATOR_FORWARDING_SLOT, 'en', $forwarding, false);
        $this->client->opening = $fixedOpening ? 'I can share more details.' : "Dear team,\n\n$statement";
        self::getContainer()->set(EmailPreparationService::class, $this->preparation);
        $path = '/findings/'.$finding->getId().'/prepare-email';
        $input = ['_token'=>$this->pageConfig($this->request($path))['csrfToken'], 'language'=>'en', 'profileId'=>$profile['id']];
        $preview = json_decode($this->request($path.'/preview', 'POST', $input)->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $response = $this->request($path.'/generate', 'POST', $input + ['fingerprint'=>$preview['fingerprint']]);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['body'];
        self::assertStringStartsWith("Dear team,\n\n$statement $forwarding\n\n", $body);
        self::assertSame(1, substr_count($body, $forwarding));
        self::assertStringNotContainsString(EmailWritingBlocks::managedForwarding(false, 'en'), $body);
    }

    #[TestWith(['Quiet lanterns illuminate the narrow garden path tonight.'], 'words')]
    #[TestWith(['✦👋✦'], 'symbols only')]
    public function testGenerateRejectsAnEchoThatOnlyAppearsInThePhrasingExamples(string $privatePhrase): void
    {
        $finding = $this->finding();
        $profile = $this->writingProfiles()->save($this->profileInput([
            'instructions'=>'', 'example_names'=>[], 'example_texts'=>[],
            'phrasing'=>[['field'=>'opening', 'language'=>'en', 'text'=>$privatePhrase]],
        ]));
        $this->client->opening = $privatePhrase;
        self::getContainer()->set(EmailPreparationService::class, $this->preparation);
        $path = '/findings/'.$finding->getId().'/prepare-email';
        $input = ['_token'=>$this->pageConfig($this->request($path))['csrfToken'], 'language'=>'en', 'profileId'=>$profile['id']];
        $previewResponse = $this->request($path.'/preview', 'POST', $input);
        self::assertSame(200, $previewResponse->getStatusCode());
        $preview = json_decode($previewResponse->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $response = $this->request($path.'/generate', 'POST', $input + ['fingerprint'=>$preview['fingerprint']]);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(1, $this->client->calls);
        $wire = json_decode($this->client->requests[0]['input'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['phrasing_examples'=>[['field'=>'opening', 'text'=>$privatePhrase]]], $wire['writing_style']);
        $error = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($error['ok']);
        self::assertSame('invalid_output', $error['code']);
        self::assertArrayNotHasKey('body', $error);
        self::assertStringNotContainsString($privatePhrase, json_encode($error, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function testIndependentPreparationServiceUsesTheInstallationWritingProfile(): void
    {
        $finding = $this->finding();
        $profiles = $this->writingProfiles();
        $profile = $profiles->save($this->profileInput());
        $id = $profile['id'];
        $profiles->setDefault($id, 1, 1);
        $db = $this->entityManager->getConnection();
        $other = new EmailPreparationService($db, $this->reports, $this->contacts, $this->client, new EmailWritingProfileService($db));
        $state = $other->initialState($finding, 'en');
        self::assertSame(['builtin', $id], array_column($state['profiles'], 'id'));
        self::assertSame($id, $state['defaultProfileId']);
        self::assertSame($this->preparation->preview($finding, 'en', $id), $other->preview($finding, 'en', $id));
        self::assertSame(0, $this->client->calls);
    }

    private function writingProfiles(): EmailWritingProfileService
    {
        $db = $this->entityManager->getConnection();
        foreach (['Version20261124010000','Version20261124090000','Version20261124110000','Version20261125120808'] as $version) {
            require_once dirname(__DIR__).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        }
        $profiles = new EmailWritingProfileService($db);
        $this->preparation = new EmailPreparationService($db, $this->reports, $this->contacts, $this->client, $profiles);
        return $profiles;
    }

    private function profileInput(array $changes = []): array
    {
        return array_replace(['action' => 'create', 'name' => 'Local writing profile', 'instructions' => 'Be concise and calm.',
            'example_names' => ['Example'], 'example_texts' => ['PRIVATE_STYLE_SAMPLE']], $changes);
    }

    public function testAnAlreadyContactedCaseIsNotANewDisclosureEvenWhenItsEvidenceIsEligible(): void
    {
        $finding = $this->finding();
        $finding->setContactedAt(new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->flush(); $this->reports->refresh($finding);
        self::assertSame('eligible', $this->reports->current($finding)['gate']);
        self::assertFalse($this->preparation->initialState($finding, 'en')['eligible']);
        try { $this->preparation->preview($finding, 'en'); self::fail('Previously contacted case accepted as a new disclosure.'); }
        catch (EmailPreparationException) { self::assertSame(0, $this->client->calls); }
    }

    public function testHistoricalReportedAtBlocksANewDisclosureIndependentlyOfCurrentStatus(): void
    {
        $finding = $this->finding();
        $finding->setReportedAt(new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->flush(); $this->reports->refresh($finding);
        self::assertNotSame('reported', $finding->getStatus());
        self::assertSame('eligible', $this->reports->current($finding)['gate']);
        self::assertFalse($this->preparation->initialState($finding, 'en')['eligible']);
        try { $this->preparation->preview($finding, 'en'); self::fail('Historically reported case accepted as a new disclosure.'); }
        catch (EmailPreparationException $error) {
            self::assertSame('workflow_blocked', $error->errorCode);
            self::assertSame(0, $this->client->calls);
        }
    }

    public function testPageAndPreviewDoNotGenerateAndControllerRequiresExplicitCsrfProtectedJson(): void
    {
        self::getContainer()->set(EmailPreparationService::class, $this->preparation);
        $finding = $this->finding(); $before = $this->facts();
        $path = '/findings/'.$finding->getId().'/prepare-email';
        $page = $this->request($path);
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        self::assertStringNotContainsString(self::POC, $page->getContent());
        self::assertSame($before, $this->facts());
        self::assertSame(0, $this->client->calls);
        $input = ['_token' => $this->pageConfig($page)['csrfToken'], 'language' => 'de'];
        $previewResponse = $this->request($path.'/preview', 'POST', $input);
        self::assertSame(200, $previewResponse->getStatusCode(), $previewResponse->getContent());
        $preview = json_decode($previewResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($preview['ok']);
        self::assertSame(0, $this->client->calls);
        self::assertSame(403, $this->request($path.'/generate', 'POST', array_replace($input, ['_token' => 'invalid', 'fingerprint' => $preview['fingerprint']]))->getStatusCode());
        self::assertSame(400, $this->request($path.'/generate', 'POST', $input)->getStatusCode());
        self::assertSame(405, $this->request($path.'/generate')->getStatusCode());
        self::assertSame(405, $this->request($path.'/preview')->getStatusCode());
        self::assertSame(404, $this->request('/findings/not-a-uuid/prepare-email')->getStatusCode());
        self::assertSame(0, $this->client->calls);
        $generated = $this->request($path.'/generate', 'POST', $input + ['fingerprint' => $preview['fingerprint']]);
        self::assertSame(200, $generated->getStatusCode(), $generated->getContent());
        self::assertStringContainsString('no-store', $generated->headers->get('Cache-Control'));
        $draft = json_decode($generated->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($draft['ok']);
        self::assertFalse($draft['reviewed']);
        self::assertStringContainsString(self::POC, $draft['body']);
        self::assertSame(1, $this->client->calls);
        self::assertSame($before, $this->facts());
    }

    public function testControllerKeepsStalePreviewFailuresSeparateFromProviderCalls(): void
    {
        self::getContainer()->set(EmailPreparationService::class, $this->preparation);
        $finding = $this->finding(); $path = '/findings/'.$finding->getId().'/prepare-email';
        $input = ['_token' => $this->pageConfig($this->request($path))['csrfToken'], 'language' => 'de'];
        $preview = json_decode($this->request($path.'/preview', 'POST', $input)->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->saveContact($finding, 'changed@example.org');
        $response = $this->request($path.'/generate', 'POST', $input + ['fingerprint' => $preview['fingerprint']]);
        self::assertSame(409, $response->getStatusCode());
        $error = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($error['ok']);
        self::assertSame('stale_preview', $error['code']);
        self::assertSame(0, $this->client->calls);
    }

    private function request(string $path, string $method = 'GET', ?array $input = null): Response
    {
        $request = Request::create($path, $method, [], [], [], $input === null ? [] : ['CONTENT_TYPE' => 'application/json'], $input === null ? null : json_encode($input, JSON_THROW_ON_ERROR));
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }

    private function pageConfig(Response $page): array
    {
        $document = new \DOMDocument(); @$document->loadHTML($page->getContent());
        $scripts = (new \DOMXPath($document))->query('//script[@id="email-preparation-config"]');
        self::assertSame(1, $scripts->length);
        return json_decode($scripts->item(0)->textContent, true, 512, JSON_THROW_ON_ERROR);
    }

    private function finding(string $poc = self::POC): Finding
    {
        $finding = self::getContainer()->get(FindingService::class)->createFinding($poc, type: 'unclassified', expectedEvidence: 'OPENBUG');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')->setFinishedAt(new \DateTimeImmutable())->setRawResult([
            'proofContext' => WorkerProofResolver::captureContext($finding), 'dialogEvents' => [['message' => 'OPENBUG PRIVATE_DIALOG_EVIDENCE']],
        ]);
        $this->entityManager->persist($run); $this->entityManager->flush();
        self::assertSame('eligible', $this->reports->refresh($finding)['gate']);
        $this->saveContact($finding);
        return $finding;
    }

    private function saveContact(Finding $finding, string $destination = 'security@example.org', string $channel = 'email'): void
    {
        $this->contacts->save($finding, ['mode' => 'manual', 'revision' => $this->contacts->state($finding)['revision'], 'channel' => $channel,
            'destination' => $destination, 'person' => 'CONTACT_PRIVATE_PERSON', 'source' => 'https://example.org/security', 'notes' => 'CONTACT_PRIVATE_NOTE']);
    }

    private function facts(): array
    {
        $db = $this->entityManager->getConnection(); $state = [];
        foreach (['finding', 'finding_assessment', 'screenshot_job', 'evidence', 'retest_run', 'finding_claim', 'finding_report_revision', 'finding_report_context', 'finding_behavior_fact', 'finding_contact_route', 'disclosure_activity', 'disclosure_reminder'] as $table) {
            $state[$table] = $db->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY rowid');
        }
        return $state;
    }
}

final class EmailPreparationTestClient implements EmailDraftClientInterface
{
    public bool $ready = true;
    public int $calls = 0;
    public array $requests = [];
    public ?\Closure $duringGenerate = null;
    public ?string $opening = null;
    public function configured(): bool { return $this->ready; }
    public function model(): string { return 'gpt-6.2-sol'; }
    public function reasoning(): string { return 'medium'; }
    public function generate(array $request): array
    {
        ++$this->calls; $this->requests[] = $request;
        ($this->duringGenerate ?? static fn () => null)();
        $de = json_decode($request['input'][1]['content'], true, flags: JSON_THROW_ON_ERROR)['language'] === 'de';
        return ['subject' => $de ? 'Sicherheitsmeldung' : 'Security report',
            'opening' => $this->opening ?? ($de ? 'Ich möchte Ihnen einen Hinweis geben.' : 'I would like to bring a finding to your attention.'),
            'closing' => $de ? 'Vielen Dank für Ihre Prüfung.' : 'Please let me know if you have any questions.',
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50, 'total_tokens' => 150]];
    }
}
