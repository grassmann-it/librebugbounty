<?php

namespace App\Tests;

use App\Entity\Domain;
use App\Entity\Evidence;
use App\Entity\Finding;
use App\Entity\FindingAssessment;
use App\Entity\RetestRun;
use App\Entity\ScreenshotJob;
use App\Service\BrowserRetestClientInterface;
use App\Service\BrowserScreenshotClientInterface;
use App\Service\EvidenceStorageInterface;
use App\Service\FindingService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class StudioFindingTest extends DatabaseTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aG1sAAAAASUVORK5CYII=';
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());

        $retest = $this->createMock(BrowserRetestClientInterface::class);
        $retest->expects(self::never())->method('retest');
        self::getContainer()->set(BrowserRetestClientInterface::class, $retest);
        $screenshot = $this->createMock(BrowserScreenshotClientInterface::class);
        $screenshot->expects(self::never())->method('capture');
        $screenshot->expects(self::never())->method('waitUntilReady');
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $screenshot);
    }

    public function testStudioDetailIsReadOnlyAndTheLegacyBookmarkRedirectsToIt(): void
    {
        $finding = $this->finding('shared-detail');
        $this->observation($finding);
        $this->job($finding, 'queued', '2026-01-03');
        $this->imageEvidence($finding);
        $before = $this->snapshot();
        $storage = self::getContainer()->get(EvidenceStorageInterface::class);
        $paths = $storage->listPaths();

        $studio = $this->request($this->studioPath($finding));
        self::assertSame(200, $studio->getStatusCode());
        self::assertStringContainsString('text/html', (string) $studio->headers->get('Content-Type'));
        $xpath = $this->xpath($studio->getContent());
        self::assertStringContainsString($finding->getUrl(), $xpath->evaluate('string(//body)'));
        self::assertStringContainsString('fixture private note', $xpath->evaluate('string(//body)'));
        self::assertStringContainsString('inconclusive', $xpath->evaluate('string(//body)'));
        self::assertSame(1, $xpath->query('//form[@action="/findings/'.$finding->getId().'/assessment"]')->length);
        self::assertStringContainsString('no-store', (string) $studio->headers->get('Cache-Control'));
        $legacy = $this->request('/legacy/findings/'.$finding->getId().'?message=fixture');
        self::assertSame(308, $legacy->getStatusCode());
        self::assertSame('/findings/'.$finding->getId().'?message=fixture', $legacy->headers->get('Location'));
        self::assertSame($before, $this->snapshot());
        self::assertSame($paths, $storage->listPaths());
    }

    public function testUnknownAndMalformedStudioIdsReturn404WithoutChangingData(): void
    {
        $this->finding('not-found');
        $before = $this->snapshot();
        foreach (['00000000-0000-4000-8000-000000000000', 'not-an-id', 'broken%3Cmarkup%3E'] as $id) {
            self::assertSame(404, $this->request('/findings/'.$id)->getStatusCode());
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testProductTabsPreserveCaseReturnLinksAndWorkbasketContext(): void
    {
        $finding = $this->finding('workspace-tabs');
        $path = '/findings/'.$finding->getId();
        foreach ([
            '/review?kind=changed&images=all&after='.$finding->getId(),
            '/findings?view=workbasket&reminder=open&page=2',
        ] as $returnTo) {
            $response = $this->request($path.'?'.http_build_query(['return_to' => $returnTo]));
            self::assertSame(200, $response->getStatusCode());
            $xpath = $this->xpath($response->getContent());
            self::assertSame('/findings', $xpath->evaluate('string(//nav[@class="studio-workspace-nav"]//a[@aria-current]/@href)'));
            $back = $xpath->evaluate('string(//a[@class="studio-detail-back"]/@href)');
            self::assertStringStartsWith(strtok($returnTo, '?').'?', $back);
            self::assertStringContainsString(str_starts_with($returnTo, '/review') ? 'kind=changed' : 'view=workbasket', $back);
            if (str_starts_with($returnTo, '/findings')) {
                self::assertSame(1, $xpath->query('//nav[@data-workspace-tabs]/a[@href="'.$back.'"]')->length);
                self::assertStringContainsString('Zum Arbeitskorb', $xpath->evaluate('string(//a[@class="studio-detail-back"])'));
                self::assertSame($back, $xpath->evaluate('string(//nav[@data-workspace-tabs]/a[@aria-current]/@href)'));
                self::assertSame($back, $xpath->evaluate('string(//nav[@data-workspace-tabs]/a[@data-shortcut-action="nav.inventory"]/@href)'));
                self::assertStringContainsString('page=2', $back);
            } else {
                self::assertSame($back, $xpath->evaluate('string(//nav[@class="studio-workspace-nav"]//a[@data-shortcut-action="nav.review"]/@href)'));
            }
        }
    }

    public function testInvalidComparisonLinksBackToTheSameCaseWithoutInvalidParameters(): void
    {
        $finding = $this->finding('invalid-comparison');
        $path = '/findings/'.$finding->getId();
        $response = $this->request($path.'?compare_before=missing&return_to=%2Ffindings%3Fscope%3Dall');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
        $xpath = $this->xpath($response->getContent());
        self::assertSame($path.'?return_to=%2Ffindings%3Fscope%3Dall', $xpath->evaluate('string(//main/a/@href)'));
        self::assertStringContainsString('Der Vergleich benötigt Bildbelege dieses Falls.', $response->getContent());
    }

    public function testLegacyCaseFragmentsHaveContactAndDisclosureDataWithoutATabQuery(): void
    {
        $finding = $this->finding('legacy-fragment');
        $id = $finding->getId();
        $db = $this->entityManager->getConnection();
        $db->beginTransaction();
        try {
            $db->executeStatement('DROP TABLE disclosure_stage_run');
            foreach (['20261022000000', '20261124000000', '20261124060000', '20261124070000', '20261124080000', '20261126160200'] as $version) {
                require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
                $class = 'DoctrineMigrations\\Version'.$version;
                $migration = new $class($db, new \Psr\Log\NullLogger());
                $migration->up(new \Doctrine\DBAL\Schema\Schema());
                foreach ($migration->getSql() as $sql) {
                    $db->executeStatement($sql->getStatement());
                }
            }

            $time = '2026-11-29 10:00:00';
            $db->update('finding', ['contacted_at' => $time], ['id' => $id]);
            $db->insert('disclosure_stage_run', [
                'id' => 'fragment-stage', 'finding_id' => $id, 'basis' => str_repeat('a', 64),
                'stage' => 2, 'target' => 3, 'state' => 'blocked', 'reason' => 'operator_contacted',
                'details' => '{"contactChoice":{"confidence":0.9,"model":"fragment-fixture-model"}}',
                'history' => '[]', 'updated_at' => strtotime($time),
            ]);
            $db->insert('gmail_draft_attempt', [
                'attempt_id' => 'fragment-receipt', 'finding_id' => $id, 'case_key' => $id,
                'account' => 'writer@example.invalid', 'fingerprint' => str_repeat('b', 64), 'language' => 'en',
                'content_sha256' => str_repeat('c', 64), 'recipient' => 'contact@example.invalid',
                'subject' => 'Fixture', 'state' => 'verified', 'created_at' => $time, 'updated_at' => $time,
            ]);
            $db->insert('gmail_draft_follow_up', ['attempt_id' => 'fragment-receipt', 'finding_id' => $id, 'status' => 'draft']);

            // A browser requests this same URL for either fragment-only bookmark.
            $response = $this->request($this->studioPath($finding));
            self::assertSame(200, $response->getStatusCode());
            $xpath = $this->xpath($response->getContent());
            $contacts = '//*[@data-case-panel="contacts"]//*[@id="kontakte"]';
            $disclosure = '//*[@data-case-panel="disclosure"]';
            self::assertSame(1, $xpath->query($contacts)->length);
            self::assertSame('fragment-fixture-model', $xpath->evaluate('string('.$contacts.'//*[@data-contact-choice]//code)'));
            self::assertSame(1, $xpath->query($disclosure.'//*[@id="meldung"]')->length);
            self::assertStringContainsString('contact@example.invalid', $xpath->evaluate('string('.$disclosure.'//*[@id="gmail-tracking"])'));
            self::assertNotSame('', $xpath->evaluate('string('.$disclosure.'//form[contains(@action, "/contact-override")]/input[@name="revision"]/@value)'));
        } finally {
            $db->rollBack();
        }
    }

    public function testCaseTabAndVerdictReturnKeepTheReviewCardContext(): void
    {
        $finding = $this->finding('case-tab');
        $path = $this->studioPath($finding);
        $returnTo = '/review?images=all&after='.$finding->getId()
            .'&evidence=00000000-0000-4000-8000-000000000001&trail=00000000-0000-4000-8000-000000000002&card='.$finding->getId();
        $response = $this->request($path.'?'.http_build_query(['tab' => 'review', 'return_to' => $returnTo]));
        $html = $response->getContent();
        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($html);
        self::assertSame('review', $xpath->evaluate('string(//*[@data-case-selected]/@data-case-panel)'));
        self::assertSame('review', $xpath->evaluate('string(//a[@data-case-tab and @aria-current]/@data-case-tab)'));
        self::assertSame(7, $xpath->query('//a[@data-case-tab]')->length);
        self::assertSame($returnTo, $xpath->evaluate('string(//a[@class="studio-detail-back"]/@href)'));
        self::assertSame(1, $xpath->query('//*[@data-case-panel="technical"]//button[@form="assessment-form" and @value="discarded"]')->length);
        self::assertSame(1, $xpath->query('//*[@data-case-panel="technical"]//form[@data-studio-delete]')->length);
        self::assertSame(0, $xpath->query('//aside[@id="entscheidung"]//button[@value="discarded"]')->length);

        $saved = $this->request($path.'/assessment', 'POST', [
            '_token' => $this->token($html, 'assessment'),
            'assessment' => 'fixed',
            'return_to' => $returnTo,
            'tab' => 'review',
        ]);
        $this->assertStudioRedirect($saved, $finding);
        parse_str(parse_url($saved->headers->get('Location'), PHP_URL_QUERY), $query);
        self::assertSame('review', $query['tab']);
        self::assertSame($returnTo, $query['return_to']);

        $invalid = $this->xpath($this->request($path.'?tab[]=technical')->getContent());
        self::assertSame('overview', $invalid->evaluate('string(//*[@data-case-selected]/@data-case-panel)'));
    }

    public function testStoredMarkupAndFailedOrMissingCaptureDiagnosticsAreEscaped(): void
    {
        $finding = $this->finding('escaping');
        $markup = '<span id="stored-markup">untrusted & "quoted"</span>';
        $finding->setTitle($markup)->setPrivateNotes($markup)->setPayload($markup)->setExpectedEvidence($markup);
        $note = (new Evidence())->setFinding($finding)->setKind('note')->setValue($markup);
        $this->entityManager->persist($note);
        $run = $this->observation($finding);
        $run->setObservedEvidence($markup)->setErrorMessage($markup)->setRawResult(['screenshotCaptureError' => $markup]);
        $missing = $this->job($finding, 'available', '2026-01-02');
        $missing->setScreenshotPath('storage/artifacts/'.$finding->getId().'/missing.png');
        $missingEvidence = (new Evidence())->setFinding($finding)->setKind('screenshot')->setFilePath($missing->getScreenshotPath());
        $this->entityManager->persist($missingEvidence);
        $failed = $this->job($finding, 'failed', '2026-01-03');
        $failed->setErrorMessage($markup)->setCaptureMetadata([
            'challengeDetected' => true, 'challengeCleared' => false, 'challengeWaitedMs' => 30000,
        ]);
        $this->entityManager->flush();
        $before = $this->snapshot();

        $response = $this->request($this->studioPath($finding));

        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response->getContent());
        self::assertSame(0, $xpath->query('//*[@id="stored-markup"]')->length);
        self::assertStringContainsString($markup, $xpath->evaluate('string(//body)'));
        self::assertSame($markup, $xpath->evaluate('string(//textarea[@name="notes"])'));
        self::assertStringContainsString('Bilddatei nicht verfügbar', $xpath->evaluate('string(//body)'));
        self::assertStringContainsString('Aufnahme fehlgeschlagen', $xpath->evaluate('string(//body)'));
        self::assertStringContainsString('30,0 Sekunden gewartet.', $xpath->evaluate('string(//body)'));
        self::assertSame(0, $xpath->query('//img[contains(@src, "missing.png")]')->length);
        self::assertSame($before, $this->snapshot());
    }

    public function testImageEvidenceRemainsAvailableEvenWhenTheNewestScreenshotAttemptFailed(): void
    {
        $finding = $this->finding('retained-image');
        $evidence = $this->imageEvidence($finding);
        $this->job($finding, 'failed', '2026-01-03')->setErrorMessage('Fixture browser timed out.');
        $this->entityManager->flush();
        $before = $this->snapshot();
        $paths = self::getContainer()->get(EvidenceStorageInterface::class)->listPaths();

        $html = $this->request($this->studioPath($finding))->getContent();
        $xpath = $this->xpath($html);
        $images = $xpath->query('//img');
        self::assertGreaterThanOrEqual(1, $images->length);
        $image = $this->request($images->item(0)->getAttribute('src'));
        self::assertSame(200, $image->getStatusCode());
        self::assertSame('image/png', $image->headers->get('Content-Type'));
        self::assertSame(base64_decode(self::PNG, true), $image->getContent());
        self::assertStringContainsString('Die Aufnahme konnte nicht abgeschlossen werden.', $xpath->evaluate('string(//body)'));
        self::assertStringNotContainsString('Fixture browser timed out.', $xpath->evaluate('string(//body)'));
        self::assertNotNull($evidence->getFilePath());
        self::assertSame($before, $this->snapshot());
        self::assertSame($paths, self::getContainer()->get(EvidenceStorageInterface::class)->listPaths());
    }

    public function testInteractiveCaptureHasItsOwnHistoryAndNeverSelectsAnAssessmentBasis(): void
    {
        $finding = $this->finding('interactive-history')->setManualAssessment('confirmed', null, new \DateTimeImmutable('2026-01-01'));
        $ordinary = $this->imageEvidence($finding);
        $trigger = $this->job($finding, 'available', '2026-01-02')->setScreenshotPath($ordinary->getFilePath())
            ->setCaptureMetadata(['challengeDetected' => true, 'challengeCleared' => false]);
        $interactive = $this->imageEvidence($finding, 'interactive.png');
        $job = $this->job($finding, 'available', '2026-01-03')->setScreenshotPath(substr($interactive->getFilePath(), strlen('storage/artifacts/')))
            ->setCaptureMetadata([
                'interactive' => true, 'initialChallengeState' => 'detected', 'currentChallengeState' => 'cleared',
                'initialUrl' => $finding->getUrl(), 'finalUrl' => 'https://target.invalid/page',
                'triggeredBy' => ['jobId' => $trigger->getId(), 'evidenceId' => $ordinary->getId()],
                'initialHttpStatus' => 403, 'currentHttpStatus' => 200,
                'captureMethod' => 'interactive-desktop-page',
                'manualActionCount' => 1,
            ]);
        $this->observation($finding);
        $this->entityManager->flush();
        $before = $this->snapshot();

        $response = $this->request($this->studioPath($finding));
        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response->getContent());
        self::assertSame(1, $xpath->query('//figure[@id="bild-'.$interactive->getId().'"]//strong[@data-interactive-capture]')->length);
        self::assertSame(0, $xpath->query('//figure[@id="bild-'.$ordinary->getId().'"]//*[@data-interactive-capture]')->length);
        $history = $xpath->query('//li[contains(@class,"studio-record")][.//code[text()="'.$job->getId().'"]]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $history);
        self::assertSame(1, $xpath->query('.//*[@data-interactive-capture]', $history)->length);
        foreach (['frischen Chromium-Kontext', 'Start erkannt → Aufnahme nicht erkannt', 'Nach manueller Bedienung', 'kein Schutzmerkmal erkannt',
            $finding->getUrl(), 'https://target.invalid/page', $trigger->getId(), $ordinary->getId(), '403', '200', 'Kein technisches Prüfergebnis'] as $text) {
            self::assertStringContainsString($text, $history->textContent);
        }
        $captureState = $xpath->evaluate('string(//div[contains(@class,"studio-capture-state")])');
        self::assertStringContainsString('frischen Chromium-Kontext', $captureState);
        self::assertStringContainsString('Start erkannt → Aufnahme nicht erkannt', $captureState);
        self::assertStringContainsString('Nach manueller Bedienung', $captureState);
        self::assertStringNotContainsString('Zielseite als Bild gespeichert', $captureState);
        self::assertSame(0, $xpath->query('//*[@data-assessment-basis]')->length);
        self::assertSame(0, $xpath->query('//select[@name="evidence_id"]/option[@selected and @value!=""]')->length);
        self::assertSame($before, $this->snapshot());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('interactiveChallengeHistory')]
    public function testInteractiveHistoryOnlyClaimsManualClearanceWhenEstablished(array $metadata, string $state, bool $cleared): void
    {
        $finding = $this->finding('interactive-state');
        $image = $this->imageEvidence($finding);
        $this->job($finding, 'available', '2026-01-03')->setScreenshotPath($image->getFilePath())
            ->setCaptureMetadata(['interactive' => true, 'initialChallengeState' => 'detected'] + $metadata);
        $this->entityManager->flush();
        $before = $this->snapshot();
        $response = $this->request($this->studioPath($finding));
        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response->getContent());
        $text = $xpath->evaluate('string(//div[contains(@class,"studio-capture-state")])');
        self::assertStringContainsString('Aufnahme '.$state, $text);
        self::assertSame($cleared, str_contains($text, 'Nach manueller Bedienung'));
        self::assertStringNotContainsString('Nach manueller Freigabe', $text);
        self::assertStringNotContainsString('Zielseite als Bild gespeichert', $text);
        self::assertStringNotContainsString('Browser-Schutz erkannt und beendet;', $text);
        self::assertSame($before, $this->snapshot());
    }

    public static function interactiveChallengeHistory(): iterable
    {
        yield 'cleared with confirmed input' => [['currentChallengeState' => 'cleared', 'manualActionCount' => 1], 'nicht erkannt', true];
        yield 'cleared without confirmed input' => [['currentChallengeState' => 'cleared'], 'nicht erkannt', false];
        yield 'cleared zero inputs overrides manual flag' => [['currentChallengeState' => 'cleared', 'manualActionCount' => 0, 'manualInteraction' => true], 'nicht erkannt', false];
        yield 'still protected' => [['currentChallengeState' => 'detected'], 'erkannt', false];
        yield 'unknown' => [['currentChallengeState' => 'unknown'], 'unbekannt', false];
        yield 'inspection error overrides cleared' => [['currentChallengeState' => 'cleared', 'challengeSnapshot' => ['error' => 'inspection failed']], 'unbekannt', false];
        yield 'missing draft fields' => [[], 'unbekannt', false];
        yield 'draft positive clearance' => [['challengeDetected' => false, 'challengeCleared' => true], 'nicht erkannt', false];
    }

    public function testInteractiveProvenanceEscapesStoredValuesAndDoesNotClaimAFailedCaptureWasSaved(): void
    {
        $finding = $this->finding('interactive-escaped');
        $markup = '<script>captureProvenanceAttack()</script>';
        $this->job($finding, 'failed', '2026-01-03')->setCaptureMetadata([
            'interactive' => true, 'initialChallengeState' => 'detected', 'currentChallengeState' => 'cleared',
            'initialUrl' => $markup, 'finalUrl' => $markup, 'triggerJobId' => $markup, 'triggerEvidenceId' => $markup,
        ]);
        $this->entityManager->flush();
        $response = $this->request($this->studioPath($finding));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString($markup, $response->getContent());
        $xpath = $this->xpath($response->getContent());
        self::assertSame(0, $xpath->query('//script[contains(text(), "captureProvenanceAttack")]')->length);
        $text = $xpath->evaluate('string(//div[contains(@class,"studio-capture-state")])');
        self::assertStringContainsString($markup, $xpath->evaluate('string(//section[@aria-labelledby="studio-job-history-title"])'));
        self::assertStringNotContainsString('als Bild gespeichert', $text);
    }

    public function testStudioActionsCoverHistoricalInconclusiveAndProtectedDecisions(): void
    {
        $new = $this->finding('new');
        $legacy = $this->finding('legacy');
        $legacy->setStatus('fixed')->setReviewState('confirmed_fixed');
        $inconclusive = $this->finding('inconclusive');
        $inconclusive->setStatus('verified')->setReviewState('manual_checking');
        $this->observation($inconclusive);
        $fixed = $this->finding('fixed');
        $confirmed = $this->finding('confirmed');
        $duplicate = $this->finding('duplicate');
        $service = self::getContainer()->get(FindingService::class);
        $service->assess($fixed, 'fixed');
        $service->assess($confirmed, 'confirmed');
        $service->assess($duplicate, 'discarded', 'duplicate');
        $this->entityManager->flush();
        $before = $this->snapshot();
        foreach ([
            [$new, ['fixed', 'discarded']],
            [$legacy, ['confirmed', 'fixed', 'discarded']],
            [$inconclusive, ['confirmed', 'fixed', 'discarded']],
            [$fixed, ['confirmed', 'discarded']],
            [$confirmed, ['fixed', 'discarded']],
            [$duplicate, ['confirmed', 'fixed']],
        ] as [$finding, $expected]) {
            $studio = $this->request($this->studioPath($finding))->getContent();
            self::assertEqualsCanonicalizing($expected, $this->assessmentActions($studio));
        }
        $legacyText = $this->xpath($this->request($this->studioPath($legacy))->getContent())->evaluate('string(//body)');
        self::assertStringContainsString('Historischer Bestand', $legacyText);
        self::assertStringContainsString('Entscheidungsgrundlage unbekannt', $legacyText);
        self::assertNull($this->reload($legacy)->getManualAssessment());
        self::assertNull($this->reload($legacy)->getAssessedAt());
        self::assertSame($before, $this->snapshot());
    }

    public function testLaterInconclusiveObservationReopensConfirmationAndBasisIsNeverPreselected(): void
    {
        $finding = $this->finding('later-observation');
        $this->observation($finding);
        $evidence = $this->imageEvidence($finding);
        self::getContainer()->get(FindingService::class)->assess($finding, 'confirmed');
        $studio = $this->request($this->studioPath($finding))->getContent();
        self::assertNotContains('confirmed', $this->assessmentActions($studio));
        $finding = $this->reload($finding);
        $laterAt = $finding->getAssessedAt()->modify('+1 minute');
        $later = $this->observation($finding);
        $later->setStartedAt($laterAt)->setFinishedAt($laterAt);
        $this->entityManager->flush();
        $before = $this->snapshot();
        $html = $this->request($this->studioPath($finding))->getContent();
        self::assertContains('confirmed', $this->assessmentActions($html));
        $xpath = $this->xpath($html);
        foreach (['observation_id', 'evidence_id'] as $name) {
            $select = $xpath->query('//select[@name="'.$name.'"]')->item(0);
            self::assertInstanceOf(\DOMElement::class, $select);
            self::assertSame(0, $xpath->query('.//option[@selected and @value!=""]', $select)->length);
            self::assertSame('', $xpath->query('.//option', $select)->item(0)->getAttribute('value'));
        }
        self::assertSame(1, $xpath->query('//select[@name="observation_id"]/option[@value="'.$later->getId().'"]')->length);
        self::assertSame(1, $xpath->query('//select[@name="evidence_id"]/option[@value="'.$evidence->getId().'"]')->length);
        self::assertSame($before, $this->snapshot());
    }

    public function testStaleObservationsAreExcludedFromCaseAssessmentBasis(): void
    {
        $finding = $this->finding('stale-basis')->setPocUrl('http://localhost/active-poc', 1);
        $context = [
            'pocUrl' => $finding->getPocUrl(),
            'pocRevision' => $finding->getPocRevision(),
            'expectedMarkerRevision' => $finding->getExpectedMarkerRevision(),
        ];
        $current = $this->observation($finding)->setRawResult($context);
        $staleRuns = [];
        foreach ([
            ['stalePoc' => true],
            ['staleFindingContext' => true],
            ['pocUrl' => $finding->getUrl()],
            ['pocRevision' => 0],
            ['expectedMarkerRevision' => $finding->getExpectedMarkerRevision() + 1],
        ] as $staleContext) {
            $staleRuns[] = $this->observation($finding)->setRawResult($staleContext + $context);
        }
        $this->entityManager->flush();

        $path = $this->studioPath($finding);
        $html = $this->request($path)->getContent();
        $xpath = $this->xpath($html);
        $options = '//select[@name="observation_id"]/option';
        self::assertSame(1, $xpath->query($options.'[@value="'.$current->getId().'"]')->length);

        $before = $this->snapshot();
        $parameters = ['_token' => $this->token($html, 'assessment'), 'assessment' => 'confirmed'];
        foreach ($staleRuns as $run) {
            self::assertSame(0, $xpath->query($options.'[@value="'.$run->getId().'"]')->length);
            $response = $this->request($path.'/assessment', 'POST', $parameters + ['observation_id' => $run->getId()]);
            self::assertSame(409, $response->getStatusCode());
            self::assertSame($before, $this->snapshot());
        }

        $response = $this->request($path.'/assessment', 'POST', $parameters + ['observation_id' => $current->getId()]);
        $this->assertStudioRedirect($response, $finding);
        $history = $this->entityManager->getRepository(FindingAssessment::class)->findBy(['finding' => $finding]);
        self::assertCount(1, $history);
        self::assertSame($current->getId(), $history[0]->getObservationId());
    }

    public function testStudioAssessmentContactAndNotesReturnToStudioAndRemainVisible(): void
    {
        $finding = $this->finding('writes');
        $this->observation($finding);
        $response = $this->submit($finding, 'assessment', ['assessment' => 'confirmed']);
        $this->assertStudioRedirect($response, $finding);
        $finding = $this->reload($finding);
        self::assertSame('confirmed', $finding->getManualAssessment());
        $history = $this->entityManager->getRepository(FindingAssessment::class)->findBy(['finding' => $finding]);
        self::assertCount(1, $history);
        self::assertNull($history[0]->getObservationId());
        self::assertNull($history[0]->getEvidenceId());
        self::assertNull($history[0]->getReferenceSnapshot());

        $contactToken = $this->token($this->request($this->studioPath($finding))->getContent(), 'mark-contacted');
        $response = $this->submit($finding, 'mark-contacted', ['return_to' => '/']);
        $this->assertStudioRedirect($response, $finding);
        $finding = $this->reload($finding);
        $firstContact = $finding->getContactedAt();
        self::assertInstanceOf(\DateTimeImmutable::class, $firstContact);
        $this->assertStudioRedirect($this->request('/findings/'.$finding->getId().'/mark-contacted', 'POST', [
            '_token' => $contactToken,
        ]), $finding);
        self::assertSame($firstContact->format(DATE_ATOM), $this->reload($finding)->getContactedAt()->format(DATE_ATOM));

        $notes = "Updated fixture note\nSecond line & <em>literal markup</em>";
        $this->assertStudioRedirect($this->submit($finding, 'notes', ['notes' => $notes]), $finding);
        $finding = $this->reload($finding);
        self::assertSame($notes, $finding->getPrivateNotes());
        self::assertSame('confirmed', $finding->getManualAssessment());
        self::assertCount(1, $this->entityManager->getRepository(FindingAssessment::class)->findBy(['finding' => $finding]));
        $detail = $this->request($this->studioPath($finding));
        self::assertSame(200, $detail->getStatusCode());
        $detailText = $this->xpath($detail->getContent())->evaluate('string(//body)');
        self::assertStringContainsString('Verwundbar', $detailText);
        self::assertStringContainsString($notes, $detailText);
        self::assertStringContainsString('Kontaktiert', $detailText);
    }

    public function testInvalidCsrfAndNonScalarInputsNeverWrite(): void
    {
        $finding = $this->finding('invalid-writes');
        $other = $this->finding('csrf-other');
        $otherHtml = $this->request($this->studioPath($other))->getContent();
        $before = $this->snapshot();
        foreach (['assessment', 'mark-contacted', 'notes'] as $action) {
            foreach ([null, 'forged', $this->token($otherHtml, $action), ['not-a-token']] as $token) {
                $parameters = ['assessment' => 'fixed', 'notes' => 'do not store'];
                if ($token !== null) {
                    $parameters['_token'] = $token;
                }
                self::assertSame(403, $this->request('/findings/'.$finding->getId().'/'.$action, 'POST', $parameters)->getStatusCode());
                self::assertSame($before, $this->snapshot());
            }
        }
        foreach ([
            ['assessment', ['assessment' => ['fixed']]],
            ['assessment', ['assessment' => 'fixed', 'observation_id' => []]],
            ['assessment', ['assessment' => 'fixed', 'evidence_id' => []]],
            ['notes', ['notes' => ['do not store']]],
            ['notes', []],
            ['notes', ['notes' => 'do not store', 'surface' => ['studio']]],
            ['mark-contacted', ['surface' => ['studio']]],
        ] as [$action, $parameters]) {
            self::assertSame(400, $this->submit($finding, $action, $parameters)->getStatusCode());
            self::assertSame($before, $this->snapshot());
        }
    }

    public function testLegacySurfaceIsNotRenderedAndCannotSelectAnotherReturnTarget(): void
    {
        $finding = $this->finding('return-surface');
        $html = $this->request($this->studioPath($finding))->getContent();
        foreach (['assessment', 'mark-contacted', 'notes'] as $action) {
            $form = $this->form($html, $action);
            self::assertSame(0, $this->xpath($form)->query('//input[@name="surface"]')->length);
        }
        foreach ([null, 'classic', 'https://outside.invalid/destination', '//outside.invalid', '/arbitrary/internal/path'] as $surface) {
            $parameters = ['_token' => $this->token($html, 'notes'), 'notes' => 'surface fixture'];
            if ($surface !== null) {
                $parameters['surface'] = $surface;
            }
            $response = $this->request('/findings/'.$finding->getId().'/notes', 'POST', $parameters);
            self::assertSame(302, $response->getStatusCode());
            self::assertSame('/findings/'.$finding->getId(), parse_url($response->headers->get('Location'), PHP_URL_PATH));
            self::assertContains(parse_url($response->headers->get('Location'), PHP_URL_HOST), [null, 'localhost']);
        }
        $response = $this->request('/findings/'.$finding->getId().'/assessment', 'POST', [
            '_token' => $this->token($html, 'assessment'), 'assessment' => 'fixed',
        ]);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/findings/'.$finding->getId(), parse_url($response->headers->get('Location'), PHP_URL_PATH));
    }

    public function testDiscardingAsDuplicateRetainsArtifactsNotesAndExplicitDecisionHistory(): void
    {
        $finding = $this->finding('discard-duplicate');
        $this->imageEvidence($finding);
        $this->observation($finding);
        $storage = self::getContainer()->get(EvidenceStorageInterface::class);
        $paths = $storage->listPaths();
        $response = $this->submit($finding, 'assessment', ['assessment' => 'discarded', 'discard_reason' => 'duplicate']);
        $this->assertStudioRedirect($response, $finding);
        $finding = $this->reload($finding);
        self::assertSame('discarded', $finding->getManualAssessment());
        self::assertSame('duplicate', $finding->getDiscardReason());
        self::assertSame('fixture private note', $finding->getPrivateNotes());
        self::assertCount(1, $this->entityManager->getRepository(FindingAssessment::class)->findBy(['finding' => $finding]));
        self::assertCount(1, $this->entityManager->getRepository(Evidence::class)->findBy(['finding' => $finding]));
        self::assertCount(1, $this->entityManager->getRepository(RetestRun::class)->findBy(['finding' => $finding]));
        $html = $this->request($this->studioPath($finding))->getContent();
        self::assertStringContainsString('Verworfen · Duplikat', $this->xpath($html)->evaluate('string(//body)'));
        self::assertSame(0, $this->xpath($html)->query('//form[@action="/findings/'.$finding->getId().'/retest" or @action="/findings/'.$finding->getId().'/screenshots"]')->length);
        self::assertSame($paths, $storage->listPaths());
    }

    private function finding(string $label): Finding
    {
        $domain = $this->entityManager->getRepository(Domain::class)->findOneBy(['hostname' => 'localhost']);
        if (!$domain instanceof Domain) {
            $domain = (new Domain())->setHostname('localhost')->setScheme('http');
            $this->entityManager->persist($domain);
        }
        $finding = (new Finding())->setDomain($domain)->setTitle($label)->setType('other')->setSeverity('medium')
            ->setUrl('http://localhost/fixture/'.$label)->setMethod('GET')->setStatus('new')->setPrivateNotes('fixture private note');
        $this->entityManager->persist($finding);
        $this->entityManager->flush();

        return $finding;
    }

    private function observation(Finding $finding): RetestRun
    {
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('inconclusive')
            ->setStartedAt(new \DateTimeImmutable('2026-01-02T12:00:00+00:00'))
            ->setFinishedAt(new \DateTimeImmutable('2026-01-02T12:01:00+00:00'));
        $this->entityManager->persist($run);
        $this->entityManager->flush();

        return $run;
    }

    private function job(Finding $finding, string $status, string $date): ScreenshotJob
    {
        $job = (new ScreenshotJob())->setFinding($finding)->setUrl($finding->getUrl())->setStatus($status)
            ->setRequestedAt(new \DateTimeImmutable($date));
        $this->entityManager->persist($job);
        $this->entityManager->flush();

        return $job;
    }

    private function imageEvidence(Finding $finding, string $filename = 'fixture.png'): Evidence
    {
        $stored = self::getContainer()->get(EvidenceStorageInterface::class)->storeContents($finding, base64_decode(self::PNG, true), $filename);
        $evidence = (new Evidence())->setFinding($finding)->setKind('screenshot')->setFilePath($stored->relativePath);
        $this->entityManager->persist($evidence);
        $this->entityManager->flush();

        return $evidence;
    }

    private function studioPath(Finding $finding): string
    {
        return '/findings/'.$finding->getId();
    }

    private function request(string $path, string $method = 'GET', array $parameters = []): Response
    {
        $request = Request::create($path, $method, $parameters);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);

        return $response;
    }

    private function submit(Finding $finding, string $action, array $parameters = []): Response
    {
        $html = $this->request($this->studioPath($finding))->getContent();

        return $this->request('/findings/'.$finding->getId().'/'.$action, 'POST', $parameters + [
            '_token' => $this->token($html, $action),
        ]);
    }

    private function form(string $html, string $action): string
    {
        $xpath = $this->xpath($html);
        $form = $xpath->query('//form[substring(@action, string-length(@action) - string-length("/'.$action.'") + 1) = "/'.$action.'"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);

        return $form->ownerDocument->saveHTML($form);
    }

    private function token(string $html, string $action): string
    {
        $field = $this->xpath($this->form($html, $action))->query('//input[@name="_token"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $field);
        self::assertNotSame('', $field->getAttribute('value'));

        return $field->getAttribute('value');
    }

    private function assessmentActions(string $html): array
    {
        $values = [];
        foreach ($this->xpath($html)->query('//button[@name="assessment"] | //input[@type="submit" and @name="assessment"]') as $button) {
            $values[] = $button->getAttribute('value');
        }

        return $values;
    }

    private function assertStudioRedirect(Response $response, Finding $finding): void
    {
        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->studioPath($finding), parse_url($response->headers->get('Location'), PHP_URL_PATH));
        self::assertContains(parse_url($response->headers->get('Location'), PHP_URL_HOST), [null, 'localhost']);
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new \DOMXPath($document);
    }

    private function reload(Finding $finding): Finding
    {
        $reloaded = $this->entityManager->find(Finding::class, $finding->getId());
        self::assertInstanceOf(Finding::class, $reloaded);

        return $reloaded;
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['domain', 'finding', 'finding_assessment', 'evidence', 'retest_run', 'screenshot_job', 'setting'] as $table) {
            $snapshot[$table] = $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        }

        return $snapshot;
    }
}
