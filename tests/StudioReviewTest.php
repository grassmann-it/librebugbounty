<?php

namespace App\Tests;

use App\Entity\Domain;
use App\Entity\Evidence;
use App\Entity\Finding;
use App\Entity\HttpObservation;
use App\Entity\RetestRun;
use App\Entity\ScreenshotJob;
use App\Dto\BrowserInteractiveSessionResult;
use App\Dto\BrowserScreenshotResult;
use App\Service\BrowserRetestClientInterface;
use App\Service\BrowserInteractiveClientInterface;
use App\Service\BrowserScreenshotClientInterface;
use App\Service\EvidenceStorageInterface;
use App\Service\FindingNavigation;
use App\Service\FindingService;
use App\Service\ReviewQueueService;
use App\Service\SettingsService;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class StudioReviewTest extends DatabaseTestCase
{
    public function testGeneralCaseConfirmationDoesNotSelectOrAdoptAnUnchangedSqlClaim(): void
    {
        $finding = $this->finding('classifier claim is separate from case verdict');
        $this->image($finding);
        $claims = new \App\Service\CribrumClaimService($this->entityManager);
        $claim = $claims->apply($finding, 'sql_injection', 'suspected', false, 'classifier');
        $revision = $claim->revision;
        $before = $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM finding_claim WHERE finding_id=? AND claim=?', [$finding->getId(), 'sql_injection']);
        $response = $this->request('/review');
        self::assertSame(200, $response->getStatusCode());
        $html = $response->getContent();
        $xpath = $this->xpath($html);
        self::assertSame(0, $xpath->query('//input[@name="claims[sql_injection][report]"][@checked]')->length);
        self::assertSame(0, $xpath->query('//input[@name="claim_selection[sql_injection][selected]"][@checked]')->length);
        self::assertSame(1, $xpath->query('//input[@name="claim_selection[sql_injection][selected]"][@disabled]')->length);
        // A browser tab opened before the versioned selector still submits the
        // legacy payload. Its unchanged classifier claim must not be adopted.
        $legacyForm = $this->form($html);
        unset($legacyForm['claim_selection_version'], $legacyForm['claim_selection_observation']);
        $response = $this->submit($finding, array_merge($legacyForm, [
            'assessment' => 'confirmed',
            'claims' => ['sql_injection' => ['state' => 'suspected', 'revision' => (string) $revision]],
        ]));
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('confirmed', $this->state($finding)['manual_assessment']);
        self::assertSame($before, $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM finding_claim WHERE finding_id=? AND claim=?', [$finding->getId(), 'sql_injection']));
    }

    public function testInvalidAssessmentTokenPreservesTheActiveReviewTrail(): void
    {
        $finding = $this->finding('invalid-assessment-token');
        $this->image($finding);
        $page = $this->request('/review');
        $form = $this->form($page->getContent());
        $trails = $this->session->get('studio_review_trails');

        $response = $this->submit($finding, array_replace($form, [
            '_token' => 'invalid',
            'trail_id' => '',
            'assessment' => 'confirmed',
        ]));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame($trails, $this->session->get('studio_review_trails'));
        self::assertNull($this->state($finding)['manual_assessment']);
    }

    public function testReloadedReviewSavesWithOnlyALegacyClassification(): void
    {
        $finding = $this->finding('legacy observation');
        $this->image($finding);
        $observation = new HttpObservation($finding, $finding->getPocRevision(), 200, $finding->getPocUrl(), 'text/html', 0, false, 0, false,
            ['requestUrl' => $finding->getPocUrl()]);
        $claims = self::getContainer()->get(\App\Service\CribrumClaimService::class);
        $claims->attachClassification($observation, ['classifierVersion' => 'cribrum-1.3.1', 'suggestions' => []]);
        $claims->apply($finding, 'xss', 'observed', false, 'classifier', observationId: $observation->getId());

        $response = $this->request('/review');
        self::assertSame(200, $response->getStatusCode());
        $trail = $this->form($response->getContent())['trail_id'];
        $reloaded = $this->request('/review?trail='.$trail);
        self::assertSame(200, $reloaded->getStatusCode());
        $html = $reloaded->getContent();
        $xpath = $this->xpath($html);
        $fields = $this->form($html);
        self::assertSame(1, $xpath->query('//input[@name="claim_selection[xss][selected]"][@disabled and not(@checked)]')->length);
        $revision = $xpath->evaluate('string(//input[@name="claim_selection[xss][revision]"]/@value)');

        $db = $this->entityManager->getConnection();
        $before = $db->fetchAssociative('SELECT * FROM finding_claim WHERE finding_id=?', [$finding->getId()]);
        $saved = $this->submit($finding, $fields + [
            'assessment' => 'confirmed',
            'claim_selection' => ['xss' => ['revision' => $revision]],
        ]);
        self::assertSame(303, $saved->getStatusCode());
        self::assertSame('', $fields['claim_selection_observation']);
        self::assertSame('confirmed', $this->state($finding)['manual_assessment']);
        self::assertSame($before, $db->fetchAssociative('SELECT * FROM finding_claim WHERE finding_id=?', [$finding->getId()]));
    }

    public function testReviewRendersEvidenceAndDecisionsBesideOneCaseIdentity(): void
    {
        $finding = $this->finding('case-column');
        $this->image($finding);
        $response = $this->request('/review');
        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response->getContent());

        self::assertSame(1, $xpath->query('//section[@class="review-evidence"]//*[@data-review-interactive-entry]')->length);
        self::assertSame(1, $xpath->query('//section[@class="review-evidence"]//*[@data-review-viewer-tools]')->length);
        self::assertSame($finding->getDomain()->getHostname(), $xpath->evaluate('string(//aside/header//h2)'));
        self::assertSame(4, $xpath->query('//aside/dl[contains(@class,"lbb-status4--compact")]//dt')->length);
        self::assertSame($finding->getPocUrl(), $xpath->evaluate('string(//aside/section//code[@id="review-url"])'));
        self::assertSame(1, $xpath->query('//aside/following-sibling::section[@data-review-dock]//*[@data-review-confirm]')->length);
    }

    #[TestWith(['retest', 'Technischer Fehler', 'Zeitüberschreitung', 'studio-observation-history-title'])]
    #[TestWith(['capture', 'Aufnahme fehlgeschlagen', 'Zeitüberschreitung', 'studio-job-history-title'])]
    #[TestWith(['protection', 'Browser-Schutz aktiv', 'Schutzseite oder CAPTCHA', 'studio-job-history-title'])]
    public function testReviewShowsTechnicalCauseAndDiagnosisInTheSharedStatus(
        string $scenario,
        string $label,
        string $cause,
        string $anchor,
    ): void {
        $finding = $this->finding('status-'.$scenario);
        $image = $this->image($finding);
        $at = new \DateTimeImmutable('2026-01-02');

        if ($scenario === 'retest') {
            $record = (new RetestRun())->setFinding($finding)->setResult('error')->setMode('browser')
                ->setStartedAt($at)->setFinishedAt($at)->setErrorMessage('Timeout');
        } else {
            // A later job for a superseded PoC must not replace the current problem.
            $this->entityManager->persist((new ScreenshotJob())->setFinding($finding)->setUrl('https://localhost/previous')
                ->setStatus('failed')->setRequestedAt($at->modify('+1 day'))->setErrorMessage('connection refused'));
            $record = (new ScreenshotJob())->setFinding($finding)->setUrl($finding->getPocUrl())->setRequestedAt($at);
            if ($scenario === 'capture') {
                $record->setStatus('failed')->setErrorMessage('Timeout');
            } else {
                $record->setStatus('available')->setScreenshotPath($image->getFilePath())
                    ->setCaptureMetadata(['challengeDetected' => true, 'challengeCleared' => false]);
            }
        }
        $this->entityManager->persist($record);
        $this->entityManager->flush();

        $response = $this->request('/review?images=all');
        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response->getContent());
        $intake = '//dl[contains(@class,"lbb-status4--compact")]/div[dt="Erfassung"]';
        self::assertStringEndsWith(' · '.$label, $xpath->evaluate('string('.$intake.'/dd/@aria-label)'));
        self::assertStringContainsString($cause, $xpath->evaluate('string('.$intake.'//dd)'));
        self::assertSame($anchor, parse_url($xpath->evaluate('string('.$intake.'//a/@href)'), PHP_URL_FRAGMENT));
        self::assertSame(0, $xpath->query('//*[@class="review-alerts" or @class="review-queue-notice"]')->length);

        if ($scenario === 'retest') {
            $xpath = $this->xpath($this->request('/review?kind=error&images=all')->getContent());
            self::assertSame(1, $xpath->query('//p[contains(@class,"review-queue-notice")]')->length);
        }
    }

    public function testPermanentInteractiveEntryUsesNewestAvailableJobOnlyForItsRecommendation(): void
    {
        $finding = $this->finding('interactive-trigger-selection');
        $image = $this->image($finding);
        $trigger = (new ScreenshotJob())->setFinding($finding)->setUrl($finding->getUrl())->setStatus('available')
            ->setRequestedAt(new \DateTimeImmutable('2026-01-01'))
            ->setCapturedAt(new \DateTimeImmutable('2026-01-01 00:00:01'))
            ->setScreenshotPath($image->getFilePath())
            ->setCaptureMetadata(['challengeDetected' => true, 'challengeCleared' => false]);
        $failed = (new ScreenshotJob())->setFinding($finding)->setUrl($finding->getUrl())->setStatus('failed')
            ->setRequestedAt(new \DateTimeImmutable('2026-01-02'));
        $this->entityManager->persist($trigger);
        $this->entityManager->persist($failed);
        $this->entityManager->flush();
        $response = $this->request('/review?images=ready');
        self::assertSame(200, $response->getStatusCode());
        $entry = $this->interactiveEntry($response->getContent(), $finding);
        self::assertStringContainsString('review-interactive-recommended', $entry->getAttribute('class'));

        // A newer clear result removes the recommendation, while manual entry stays available.
        $newer = (new ScreenshotJob())->setFinding($finding)->setUrl($finding->getUrl())->setStatus('available')
            ->setRequestedAt(new \DateTimeImmutable('2026-01-03'))
            ->setCapturedAt(new \DateTimeImmutable('2026-01-03 00:00:01'))
            ->setScreenshotPath($image->getFilePath())
            ->setCaptureMetadata(['challengeDetected' => false, 'challengeCleared' => true]);
        $this->entityManager->persist($newer);
        $this->entityManager->flush();
        $response = $this->request('/review?images=ready');
        self::assertSame(200, $response->getStatusCode());
        $entry = $this->interactiveEntry($response->getContent(), $finding);
        self::assertStringNotContainsString('review-interactive-recommended', $entry->getAttribute('class'));
    }

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aG1sAAAAASUVORK5CYII=';
    private Session $session;
    private int $sequence = 0;

    public function testLegacyInteractiveStartExplainsInvalidStoredTarget(): void
    {
        $finding = $this->finding('invalid interactive target')->setUrl('https://elsewhere.example/poc');
        $image = $this->image($finding);
        $job = (new ScreenshotJob())->setFinding($finding)->setUrl($finding->getUrl())->setStatus('available')
            ->setCapturedAt(new \DateTimeImmutable('2026-01-02 12:00:01'))
            ->setScreenshotPath($image->getFilePath())
            ->setCaptureMetadata(['challengeDetected' => true, 'challengeCleared' => false]);
        $this->entityManager->persist($job);
        $this->entityManager->flush();
        $client = $this->createMock(BrowserInteractiveClientInterface::class);
        $client->expects(self::never())->method('startInteractive');
        self::getContainer()->set(BrowserInteractiveClientInterface::class, $client);

        $review = $this->request('/review?images=ready');
        self::assertSame(200, $review->getStatusCode());
        self::assertStringNotContainsString('data-review-poc-open', $review->getContent());
        self::assertStringNotContainsString('data-review-interactive-entry', $review->getContent());

        $response = $this->request('/review/'.$finding->getId().'/interactive-session/start', 'POST', [
            '_token' => $this->interactiveToken($finding),
            'return_query' => http_build_query(['evidence' => $image->getId()]),
        ]);

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString(\App\Service\ValidationService::FINDING_BROWSER_URL_ERROR, $response->getContent());
    }

    public function testInteractiveChallengeSessionCanBeResumedAndSavedAsProvenanceMarkedEvidence(): void
    {
        $finding = $this->finding('interactive challenge');
        $image = $this->image($finding);
        $job = (new ScreenshotJob())
            ->setFinding($finding)
            ->setUrl($finding->getUrl())
            ->setStatus('available')
            ->setCapturedAt(new \DateTimeImmutable('2026-01-02 12:00:01'))
            ->setScreenshotPath($image->getFilePath())
            ->setCaptureMetadata(['challengeDetected' => true, 'challengeCleared' => false]);
        $this->entityManager->persist($job);
        $this->entityManager->flush();

        $sessionId = str_repeat('a1b2', 12);
        $createdAt = new \DateTimeImmutable('now');
        $expiresAt = $createdAt->modify('+20 minutes');
        $session = new BrowserInteractiveSessionResult(
            id: $sessionId,
            createdAt: $createdAt,
            expiresAt: $expiresAt,
            finalUrl: $finding->getUrl(),
            httpStatus: 403,
            challenge: ['active' => true, 'snapshot' => ['title' => 'Just a moment…']],
            initialChallenge: ['active' => true, 'snapshot' => ['title' => 'Just a moment…']],
        );
        $client = $this->createMock(BrowserInteractiveClientInterface::class);
        $client->method('waitUntilReady');
        $client->method('startInteractive')->willReturn($session);
        $client->method('interactiveStatus')->willReturn($session);
        $client->method('interactiveInput')->willReturn($session);
        $client->method('interactiveFrame')->willReturn(base64_decode(self::PNG, true));
        $client->method('captureInteractive')->willReturn(new BrowserScreenshotResult(
            screenshotBase64: self::PNG,
            capturedAt: new \DateTimeImmutable('2026-01-03 12:00:00.000Z'),
            httpStatus: 200,
            finalUrl: $finding->getUrl(),
            captureMethod: 'interactive-desktop-page',
            metadata: [
                'interactive' => true,
                'initialChallengeDetected' => true,
                'challengeDetected' => false,
                'challengeCleared' => true,
            ],
        ));
        self::getContainer()->set(BrowserInteractiveClientInterface::class, $client);

        $review = $this->request('/review?images=ready');
        self::assertSame(200, $review->getStatusCode());
        $entry = $this->interactiveEntry($review->getContent(), $finding);
        parse_str((string) parse_url($entry->getAttribute('href'), PHP_URL_QUERY), $entryQuery);
        parse_str((string) parse_url($entryQuery['return_to'], PHP_URL_QUERY), $returnQuery);
        // Exercise the retained PNG compatibility API directly; Review now links
        // to the read-only noVNC page rather than submitting this start route.
        $startParameters = [
            '_token' => $this->interactiveToken($finding),
            'return_query' => http_build_query($returnQuery + ['evidence' => $image->getId()], '', '&', PHP_QUERY_RFC3986),
        ];

        $started = $this->request('/review/'.$finding->getId().'/interactive-session/start', 'POST', $startParameters);
        self::assertSame(303, $started->getStatusCode());
        self::assertSame('/review/'.$finding->getId().'/interactive-session', $started->getTargetUrl());

        $show = $this->request($started->getTargetUrl());
        self::assertSame(200, $show->getStatusCode());
        self::assertStringContainsString('Live-Browseransicht', $show->getContent());

        $input = $this->request('/review/'.$finding->getId().'/interactive-session/input', 'POST', [
            '_token' => $startParameters['_token'],
            'action' => 'click',
            'click_x' => '100',
            'click_y' => '200',
        ]);
        self::assertSame(303, $input->getStatusCode());

        $frame = $this->request('/review/'.$finding->getId().'/interactive-session/frame');
        self::assertSame(200, $frame->getStatusCode());
        self::assertSame('image/png', $frame->headers->get('Content-Type'));

        $saved = $this->request('/review/'.$finding->getId().'/interactive-session/save', 'POST', [
            '_token' => $startParameters['_token'],
        ]);
        self::assertSame(303, $saved->getStatusCode());
        self::assertStringContainsString('evidence=', $saved->getTargetUrl());

        $this->entityManager->clear();
        $jobs = $this->entityManager->getRepository(ScreenshotJob::class)->findBy(['finding' => $finding]);
        self::assertCount(2, $jobs);
        $interactive = array_values(array_filter($jobs, static fn (ScreenshotJob $entry): bool => ($entry->getCaptureMetadata()['interactive'] ?? false) === true))[0] ?? null;
        self::assertInstanceOf(ScreenshotJob::class, $interactive);
        self::assertTrue($interactive->getCaptureMetadata()['initialChallengeDetected']);
        self::assertTrue($interactive->getCaptureMetadata()['challengeCleared']);
    }

    protected function usesGermanCopy(): bool
    {
        return false;
    }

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

    public function testQueueUsesLatestRecordedResultActualFilesAndExplicitManualDecisions(): void
    {
        $inconclusive = $this->finding('inconclusive');
        $this->observation($inconclusive, 'inconclusive');
        $this->image($inconclusive);
        $this->image($inconclusive);
        $error = $this->finding('error');
        $this->observation($error, 'error');
        $missing = (new Evidence())->setFinding($error)->setKind('screenshot')->setFilePath('storage/artifacts/missing.png');
        $availableJob = (new ScreenshotJob())->setFinding($error)->setUrl($error->getUrl())->setStatus('available')->setScreenshotPath('storage/artifacts/missing.png');
        $this->entityManager->persist($missing);
        $this->entityManager->persist($availableJob);
        $this->entityManager->flush();
        $unchecked = $this->finding('unchecked');
        $this->image($unchecked);
        $this->finding('unchecked-no-image');
        $legacy = $this->finding('legacy-manual-marker')->setReviewState('manually_checked');
        $this->image($legacy);
        $legacyFixed = $this->finding('legacy-fixed-status')->setStatus('fixed')->setReviewState('confirmed_fixed');
        $this->image($legacyFixed);

        foreach (['still_vulnerable', 'fixed', 'pending'] as $result) {
            $excluded = $this->finding('automatic-'.$result);
            $this->observation($excluded, 'inconclusive');
            // Same-second insertion must win over random UUID ordering.
            $this->observation($excluded, $result);
            $this->image($excluded);
        }
        foreach (['confirmed', 'fixed', 'discarded'] as $assessment) {
            $excluded = $this->finding('manual-'.$assessment);
            $this->observation($excluded, 'inconclusive');
            $this->image($excluded);
            self::getContainer()->get(FindingService::class)->assess($excluded, $assessment);
        }
        foreach (['duplicate', 'discarded'] as $status) {
            $excluded = $this->finding('legacy-'.$status)->setStatus($status);
            $this->image($excluded);
        }
        $this->entityManager->flush();
        $before = $this->snapshot();
        $queue = self::getContainer()->get(ReviewQueueService::class);
        $view = $queue->get([]);
        self::assertSame(['all' => 6, 'inconclusive' => 1, 'error' => 1, 'unchecked' => 4, 'ready' => 4, 'missing' => 2, 'changed' => 0], $view->counts);
        self::assertSame($view->counts['ready'], $queue->readyCount());
        self::assertSame(4, $view->total);
        self::assertSame($inconclusive->getId(), $view->detail->finding->getId());
        self::assertSame($error->getId(), $queue->get(['kind' => 'error', 'images' => 'all'])->detail->finding->getId());
        self::assertSame(2, $queue->get(['images' => 'missing'])->total);
        self::assertSame($unchecked->getId(), $queue->get(['kind' => 'unchecked'])->detail->finding->getId());
        self::assertSame($before, $this->snapshot());
    }

    public function testFooterTracksReviewSupplyBeforeTheRevisionMigration(): void
    {
        self::assertFalse($this->entityManager->getConnection()->fetchOne("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'review_supply_revision'"));
        $image = $this->image($this->finding('footer review count'));
        $footerCount = 'string((//a[@data-footer-review-count]//span[@data-footer-count="review"])[1]/@data-studio-review-ready-count)';
        $response = $this->request('/findings');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('1', $this->xpath($response->getContent())->evaluate($footerCount));

        self::getContainer()->get(EvidenceStorageInterface::class)->deleteFile($image->getFilePath());
        foreach (['/findings', '/review'] as $path) {
            $response = $this->request($path);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('0', $this->xpath($response->getContent())->evaluate($footerCount));
        }
    }

    public function testGetAndSkipAreNeutralAndPoCIsEscapedWithUnknownCaptureTime(): void
    {
        $first = $this->finding('first <tag>');
        $first->setMethod('POST')->setRequestParams(['input' => 'literal <mark>'])
            ->setPayload('stored fixture <payload>')->setExpectedEvidence('fixture marker');
        $this->image($first);
        $next = $this->finding('next');
        $this->image($next);
        $before = $this->snapshot();
        $paths = self::getContainer()->get(EvidenceStorageInterface::class)->listPaths();
        $response = $this->request('/review');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertStringContainsString('POST', $response->getContent());
        self::assertStringContainsString('stored fixture &lt;payload&gt;', $response->getContent());
        self::assertStringContainsString('fixture marker', $response->getContent());
        $xpath = $this->xpath($response->getContent());
        self::assertSame(1, $xpath->query('//a[@data-review-poc-open]')->length);
        self::assertSame(1, $xpath->query('//*[@data-review-dock]//a[@data-review-poc-open]')->length);
        self::assertSame(1, $xpath->query('//figcaption[@data-review-image-caption]//details//a[@href and @target="_blank"]')->length);
        $view = self::getContainer()->get(ReviewQueueService::class)->get([]);
        $skipped = $this->request($view->nextPath);
        self::assertStringContainsString('/review/'.$next->getId().'/assessment', $skipped->getContent());
        self::assertSame($before, $this->snapshot());
        self::assertSame($paths, self::getContainer()->get(EvidenceStorageInterface::class)->listPaths());
    }

    public function testSkippedCasesMoveBehindUnseenOnesUntilTheirObservationChanges(): void
    {
        $first = $this->finding('skipped earlier');
        $this->image($first);
        $second = $this->finding('unseen');
        $this->image($second);
        $third = $this->finding('skipped twice');
        $this->image($third);
        $this->seedReviewSkips($first, 1);
        $this->seedReviewSkips($third, 2);
        $queue = self::getContainer()->get(ReviewQueueService::class);

        $view = $queue->get([]);
        self::assertSame($second->getId(), $view->detail->finding->getId());

        $this->observation($first, 'inconclusive');
        $view = $queue->get([]);
        self::assertSame($first->getId(), $view->detail->finding->getId());
    }

    public function testSkipContinuesFromTheDisplayedPositionAndPreviewsEachUpcomingCaseOnce(): void
    {
        $first = $this->finding('first unseen');
        $firstImage = $this->image($first);
        $skipped = $this->finding('already skipped twice');
        $skippedImage = $this->image($skipped);
        $this->seedReviewSkips($skipped, 2);
        $second = $this->finding('second unseen');
        $secondImage = $this->image($second);

        $initial = $this->request('/review');
        self::assertSame($first->getId(), $this->xpath($initial->getContent())->evaluate('string(//body/@data-current-id)'));
        $queue = self::getContainer()->get(ReviewQueueService::class);
        self::assertSame([$secondImage->getId(), $skippedImage->getId()], array_column($queue->get([])->preloadImages, 'evidenceId'));

        $skip = $this->request('/review/'.$first->getId().'/skip', 'POST', $this->form($initial->getContent(), 'review-skip-form'));
        self::assertSame(303, $skip->getStatusCode());
        $nextPath = $skip->headers->get('Location');
        $next = $this->request($nextPath);
        self::assertSame($second->getId(), $this->xpath($next->getContent())->evaluate('string(//body/@data-current-id)'));

        $queryString = parse_url($nextPath, PHP_URL_QUERY);
        $preview = $this->request('/review/preview?'.$queryString);
        self::assertSame(200, $preview->getStatusCode());
        $batch = json_decode($preview->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$second->getId(), $first->getId(), $skipped->getId()], array_column($batch['cards'], 'id'));
        self::assertTrue($batch['exhausted']);
        $cursorRank = '0';
        foreach ($batch['cards'] as $rank => $card) {
            parse_str(parse_url($card['url'], PHP_URL_QUERY), $cardQuery);
            self::assertSame($cursorRank, $cardQuery['after_rank']);
            $cursorRank = $this->xpath($card['html'])->evaluate('string(//body/@data-review-skip-rank)');
            self::assertSame((string) $rank, $cursorRank);
        }
        self::assertSame([$firstImage->getId(), $skippedImage->getId()], array_column(json_decode(
            $this->xpath($next->getContent())->evaluate('string(//*[@data-review-preloads]/@data-review-preloads)'), true, flags: JSON_THROW_ON_ERROR,
        ), 'evidenceId'));

        $saved = $this->submit($second, $this->form($next->getContent()) + ['assessment' => 'confirmed']);
        self::assertSame(303, $saved->getStatusCode());
        $next = $this->request($saved->headers->get('Location'));
        self::assertSame($first->getId(), $this->xpath($next->getContent())->evaluate('string(//body/@data-current-id)'));

        // At rank two the first case would come before the other skipped case.
        // A second Skip must still advance instead of showing it immediately.
        $skip = $this->request('/review/'.$first->getId().'/skip', 'POST', $this->form($next->getContent(), 'review-skip-form'));
        self::assertSame(303, $skip->getStatusCode());
        $next = $this->request($skip->headers->get('Location'));
        self::assertSame($skipped->getId(), $this->xpath($next->getContent())->evaluate('string(//body/@data-current-id)'));
    }

    public function testBackAfterSkipUsesTheOriginalPositionForPreviewAndAssessment(): void
    {
        $first = $this->finding('first');
        $this->image($first);
        $second = $this->finding('second');
        $secondImage = $this->image($second);
        $third = $this->finding('third');
        $thirdImage = $this->image($third);

        $initial = $this->request('/review');
        $skip = $this->request('/review/'.$first->getId().'/skip', 'POST', $this->form($initial->getContent(), 'review-skip-form'));
        $next = $this->request($skip->headers->get('Location'));
        $back = $this->request('/review/back', 'POST', $this->form($next->getContent(), 'review-back-form'));
        $reopened = $this->request($back->headers->get('Location'));
        $xpath = $this->xpath($reopened->getContent());
        self::assertSame($first->getId(), $xpath->evaluate('string(//body/@data-current-id)'));
        self::assertSame('1', $xpath->evaluate('string(//body/@data-review-skip-rank)'));
        self::assertSame('0', $xpath->evaluate('string(//body/@data-review-cursor-rank)'));
        self::assertSame([$secondImage->getId(), $thirdImage->getId()], array_column(json_decode(
            $xpath->evaluate('string(//*[@data-review-preloads]/@data-review-preloads)'), true, flags: JSON_THROW_ON_ERROR,
        ), 'evidenceId'));

        parse_str(parse_url($back->headers->get('Location'), PHP_URL_QUERY), $query);
        $preview = $this->request('/review/preview?'.http_build_query([
            'trail' => $query['trail'], 'after' => $first->getId(), 'after_rank' => '0',
        ]));
        $batch = json_decode($preview->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$second->getId(), $third->getId()], array_column($batch['cards'], 'id'));

        $saved = $this->submit($first, $this->form($reopened->getContent()) + ['assessment' => 'confirmed']);
        self::assertSame(303, $saved->getStatusCode());
        $next = $this->request($saved->headers->get('Location'));
        self::assertSame($second->getId(), $this->xpath($next->getContent())->evaluate('string(//body/@data-current-id)'));
    }

    public function testQueuedSkipValidatesCsrfAndContextAndRecordsOneTrailStep(): void
    {
        $first = $this->finding('first');
        $this->image($first);
        $second = $this->finding('second');
        $this->image($second);
        $initial = $this->request('/review')->getContent();
        $assessment = $this->form($initial);
        $parameters = $this->form($initial, 'review-skip-form') + [
            'queued_card' => $assessment['queued_card'], 'queued_token' => $assessment['queued_token'],
            'operation_id' => \Symfony\Component\Uid\Uuid::v7()->toRfc4122(),
        ];
        $parameters['_token'] = $parameters['queued_skip_token'];
        unset($parameters['queued_skip_token']);
        $path = '/review/'.$first->getId().'/queued-skip';
        $db = $this->entityManager->getConnection();
        self::assertSame(403, $this->request($path, 'POST', array_replace($parameters, ['_token' => 'invalid']))->getStatusCode());
        self::assertSame(409, $this->request($path, 'POST', array_replace($parameters, ['context_token' => 'invalid']))->getStatusCode());
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM finding_review_skip'));
        for ($i = 0; $i < 2; ++$i) {
            $saved = $this->request($path, 'POST', $parameters);
            self::assertSame(200, $saved->getStatusCode());
            $receipt = json_decode($saved->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($receipt['ok']);
            self::assertSame(1, $receipt['trailVersion']);
            self::assertSame($parameters['operation_id'], $receipt['operationId']);
            self::assertSame($i === 1, $receipt['replayed']);
        }
        self::assertSame(1, (int) $db->fetchOne('SELECT skip_count FROM finding_review_skip WHERE finding_id = ?', [$first->getId()]));
        self::assertNull($this->state($first)['manual_assessment']);
        $next = $this->request('/review');
        self::assertSame($second->getId(), $this->xpath($next->getContent())->evaluate('string(//body/@data-current-id)'));
    }

    public function testSkipBadgeAndEscapedIntakeNoteAppearOnTheCard(): void
    {
        $finding = $this->finding('with note')->setPrivateNotes('Keep <em>literal</em> & quotes.');
        $this->image($finding);
        $other = $this->finding('without note')->setPrivateNotes(null);
        $this->image($other);
        $this->entityManager->flush();
        $this->seedReviewSkips($finding, 2);
        $html = $this->request('/review')->getContent();
        $xpath = $this->xpath($html);
        self::assertSame(0, $xpath->query('//*[@data-review-skip-badge or @data-review-intake-note]')->length);

        $html = $this->request('/review?after='.$other->getId())->getContent();
        $xpath = $this->xpath($html);
        self::assertSame('Übersprungen (2×)', $xpath->evaluate('string(//*[@data-review-case-heading]//*[@data-review-skip-badge])'));
        self::assertSame('Erfassungsnotiz · Keep <em>literal</em> & quotes.', $xpath->evaluate('string(//*[@id="review-url"]/following-sibling::*[1][@data-review-intake-note])'));
        self::assertStringContainsString('Keep &lt;em&gt;literal&lt;/em&gt; &amp; quotes.', $html);
    }

    #[TestWith([null, 7])]
    #[TestWith(['3', 3])]
    #[TestWith(['0', 7])]
    #[TestWith(['91', 7])]
    public function testQuickDeferSchedulesOfflineDispositionAndCanResumeFromBack(?string $setting, int $days): void
    {
        $first = $this->finding('offline');
        $this->image($first);
        $second = $this->finding('next');
        $this->image($second);
        if ($setting !== null) self::getContainer()->get(SettingsService::class)->save(['review.offline_defer_days' => $setting]);
        $db = $this->entityManager->getConnection();
        $recheck = '2030-01-01 09:00:00';
        $db->update('finding', ['next_due_at' => $recheck], ['id' => $first->getId()]);
        $db->insert('finding_review_disposition', [
            'finding_id' => $first->getId(), 'revision' => 1, 'state' => 'active', 'reason' => 'unreachable',
            'note' => 'Keep the maintenance note', 'changed_at' => '2026-01-01 09:00:00',
        ]);
        $html = $this->request('/review')->getContent();
        self::assertSame('review-quick-defer-form', $this->xpath($html)->evaluate('string(//*[@data-review-dock]//button[@data-shortcut-action="review.quick_defer"]/@form)'));
        $fields = $this->form($html, 'review-quick-defer-form');
        self::assertSame('unreachable', $fields['reason']);
        self::assertSame('offline', $fields['schedule']);
        $response = $this->request('/review/'.$first->getId().'/defer', 'POST', $fields);
        self::assertSame(303, $response->getStatusCode());
        $due = (new \DateTimeImmutable('today 09:00', new \DateTimeZone('Europe/Berlin')))->modify('+'.$days.' days')
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        $disposition = $db->fetchAssociative('SELECT state, reason, due_at, retry_state, note FROM finding_review_disposition WHERE finding_id = ?', [$first->getId()]);
        self::assertSame(['state' => 'deferred', 'reason' => 'unreachable', 'due_at' => $due, 'retry_state' => 'pending', 'note' => 'Keep the maintenance note'], $disposition);
        self::assertSame($recheck, $db->fetchOne('SELECT next_due_at FROM finding WHERE id = ?', [$first->getId()]));
        self::assertNull($this->state($first)['manual_assessment']);
        $next = $this->request($response->headers->get('Location'));
        self::assertSame($second->getId(), $this->xpath($next->getContent())->evaluate('string(//body/@data-current-id)'));
        $back = $this->request('/review/back', 'POST', $this->form($next->getContent(), 'review-back-form'));
        self::assertSame(303, $back->getStatusCode());
        $previous = $this->request($back->headers->get('Location'))->getContent();
        self::assertStringContainsString('Zurückgestellt bis', $this->xpath($previous)->evaluate('string(//*[@data-review-deferred-banner]/strong)'));
        self::assertSame(1, $this->xpath($previous)->query('//*[@data-review-deferred-banner]//button')->length);
        $resume = $this->request('/review/'.$first->getId().'/resume', 'POST', $this->form($previous, 'review-resume-form'));
        self::assertSame(303, $resume->getStatusCode());
        $resumed = $this->xpath($this->request($resume->headers->get('Location'))->getContent());
        self::assertSame($first->getId(), $resumed->evaluate('string(//body/@data-current-id)'));
        self::assertSame(0, $resumed->query('//*[@data-review-deferred-banner]')->length);
        self::assertSame('active', $db->fetchOne('SELECT state FROM finding_review_disposition WHERE finding_id = ?', [$first->getId()]));
        self::assertSame($recheck, $db->fetchOne('SELECT next_due_at FROM finding WHERE id = ?', [$first->getId()]));
    }

    public function testSuccessfulAssessmentAndNextDoNotSkipARecordRemovedFromQueue(): void
    {
        $first = $this->finding('first');
        $this->image($first);
        $second = $this->finding('second');
        $this->image($second);
        $third = $this->finding('third');
        $this->image($third);
        $parameters = $this->form($this->request('/review')->getContent());
        $saved = $this->submit($first, $parameters + ['assessment' => 'confirmed']);
        self::assertSame(303, $saved->getStatusCode());
        self::assertStringContainsString('after='.$first->getId(), $saved->headers->get('Location'));
        self::assertStringContainsString('reviewed='.$first->getId(), $saved->headers->get('Location'));
        self::assertStringContainsString(rawurlencode('Bewertung „Verwundbar“ gespeichert.'), $saved->headers->get('Location'));
        self::assertSame('confirmed', $this->state($first)['manual_assessment']);
        $history = $this->history($first);
        self::assertCount(1, $history);
        self::assertNull($history[0]['observation_id']);
        self::assertNull($history[0]['evidence_id']);
        $next = $this->request($saved->headers->get('Location'));
        self::assertStringContainsString('/review/'.$second->getId().'/assessment', $next->getContent());
        self::assertStringContainsString('/findings/'.$first->getId(), $next->getContent());
        $queue = self::getContainer()->get(ReviewQueueService::class);
        self::assertSame(2, $queue->get(['after' => $first->getId()])->remaining);

        $discarded = $this->submit($second, $this->form($next->getContent()) + ['assessment' => 'discarded', 'discard_reason' => 'duplicate']);
        self::assertSame(303, $discarded->getStatusCode());
        self::assertSame('duplicate', $this->state($second)['discard_reason']);
        $last = $this->request($discarded->headers->get('Location'));
        self::assertStringContainsString('/review/'.$third->getId().'/assessment', $last->getContent());
        self::assertSame('fixture private note', $this->state($first)['private_notes']);
        self::assertNull($this->state($first)['last_retested_at']);
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM screenshot_job'));
    }

    #[TestWith(['de', 'Behoben', 'Verwundbar', 'Nach links wischen für „Behoben“, nach rechts für „Verwundbar“.', 'Prüftasten'])]
    #[TestWith(['en', 'Fixed', 'Vulnerable', 'Swipe left for “Fixed” or right for “Vulnerable”.', 'Review keys'])]
    public function testDecisionControlsUseTheSameLocalizedLabels(string $locale, string $fixed, string $confirmed, string $swipe, string $keys): void
    {
        $this->image($this->finding('Localized decision'));
        $response = $this->request('/review', locale: $locale);
        self::assertSame(200, $response->getStatusCode());
        $html = $response->getContent();
        $xpath = $this->xpath($html);
        foreach (['fixed' => $fixed, 'confirm' => $confirmed] as $control => $label) {
            self::assertSame($label, $xpath->evaluate('string(//button[@data-review-'.$control.']/span)'));
            self::assertSame(1, $xpath->query('//button[@data-review-'.$control.']/kbd[@aria-hidden="true"]')->length);
            self::assertStringContainsString($label, $xpath->evaluate('string(//*[@data-review-gesture])'));
        }
        self::assertSame($swipe, $xpath->evaluate('string(//*[@data-review-gesture][@role="group"]/@aria-label)'));
        self::assertSame($keys, $xpath->evaluate('string(//*[@class="review-keypad"][@role="group"]/@aria-label)'));
        $catalog = json_decode($xpath->evaluate('string(//script[@id="studio-i18n"])'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($fixed, $catalog['messages']['Behoben']);
        self::assertSame($confirmed, $catalog['messages']['Verwundbar']);
        self::assertStringNotContainsString('Not vulnerable', $html);
    }

    public function testFixedManualJudgmentStoresItsBasisAndAdvancesWithoutTechnicalChanges(): void
    {
        $finding = $this->finding('not-vulnerable')->setLastRetestedAt(new \DateTimeImmutable('2026-01-02 12:00:01'))
            ->setContactedAt(new \DateTimeImmutable('2026-01-03 09:00:00'));
        $image = $this->image($finding);
        $run = $this->observation($finding, 'inconclusive');
        $job = (new ScreenshotJob())->setFinding($finding)->setUrl($finding->getUrl())->setStatus('available')
            ->setScreenshotPath($image->getFilePath())->setCapturedAt(new \DateTimeImmutable('2026-01-02 12:00:30'))
            ->setCaptureMetadata(['fixture' => true]);
        $this->entityManager->persist($job);
        $this->entityManager->flush();
        $next = $this->finding('after-fixed');
        $this->image($next);
        $before = $this->snapshot();
        $parameters = $this->form($this->request('/review')->getContent());
        $response = $this->submit($finding, array_replace($parameters, [
            'assessment' => 'fixed', 'evidence_id' => $image->getId(), 'observation_id' => $run->getId(),
        ]));
        self::assertSame(303, $response->getStatusCode());
        self::assertStringContainsString('after='.$finding->getId(), $response->headers->get('Location'));
        self::assertStringContainsString(rawurlencode('Bewertung „Behoben“ gespeichert.'), $response->headers->get('Location'));
        $state = $this->state($finding);
        self::assertSame('fixed', $state['manual_assessment']);
        self::assertSame('fixed', $state['status']);
        self::assertSame('confirmed_fixed', $state['review_state']);
        self::assertNotNull($state['assessed_at']);
        $history = $this->history($finding);
        self::assertCount(1, $history);
        self::assertSame('fixed', $history[0]['assessment']);
        self::assertSame($run->getId(), $history[0]['observation_id']);
        self::assertSame($image->getId(), $history[0]['evidence_id']);
        self::assertSame('inconclusive', json_decode($history[0]['reference_snapshot'], true)['observation']['result']);
        $after = $this->snapshot();
        foreach (['evidence', 'retest_run', 'screenshot_job'] as $table) {
            self::assertSame($before[$table], $after[$table]);
        }
        $oldFinding = array_values(array_filter($before['finding'], static fn (array $row): bool => $row['id'] === $finding->getId()))[0];
        foreach (['url', 'private_notes', 'contacted_at', 'last_retested_at', 'notified_owner_at'] as $field) {
            self::assertSame($oldFinding[$field], $state[$field]);
        }
        $nextResponse = $this->request($response->headers->get('Location'));
        self::assertStringContainsString('Bewertung „Behoben“ gespeichert.', $nextResponse->getContent());
        self::assertStringContainsString('/review/'.$next->getId().'/assessment', $nextResponse->getContent());
        self::assertNull($this->state($next)['manual_assessment']);
        self::assertSame(1, self::getContainer()->get(ReviewQueueService::class)->get([])->counts['all']);
        $inventory = $this->request('/findings?scope=active&assessment=fixed');
        self::assertSame(200, $inventory->getStatusCode());
        self::assertStringContainsString('/findings/'.$finding->getId(), $inventory->getContent());
    }

    public function testCsrfValidationAndInvalidInputsStayOnCurrentCardWithoutSaving(): void
    {
        $finding = $this->finding('validation');
        $this->image($finding);
        $parameters = $this->form($this->request('/review')->getContent());
        $before = $this->snapshot();
        foreach ([
            [403, ['_token' => 'wrong', 'assessment' => 'confirmed']],
            [400, ['assessment' => 'invented']],
            [400, ['assessment' => ['confirmed']]],
            [400, ['assessment' => 'discarded', 'discard_reason' => 'invented']],
            [400, ['assessment' => 'confirmed', 'discard_reason' => 'duplicate']],
            [400, ['assessment' => 'confirmed', 'kind' => ['all']]],
            [409, ['assessment' => 'confirmed', 'context_token' => 'forged']],
        ] as [$status, $override]) {
            $response = $this->submit($finding, array_replace($parameters, $override));
            self::assertSame($status, $response->getStatusCode());
            self::assertNull($response->headers->get('Location'));
            if ($status === 403) {
                self::assertStringContainsString('Formular bitte neu laden.', $response->getContent());
            } else {
                self::assertStringContainsString('/review/'.$finding->getId().'/assessment', $response->getContent());
            }
            self::assertSame($before, $this->snapshot());
        }
    }

    public function testChangedObservationAndConcurrentDecisionRejectOldForms(): void
    {
        $finding = $this->finding('changed-run');
        $this->image($finding);
        $parameters = $this->form($this->request('/review')->getContent());
        $this->observation($finding, 'inconclusive');
        $before = $this->snapshot();
        $stale = $this->submit($finding, $parameters + ['assessment' => 'fixed']);
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame($before, $this->snapshot());
        $fresh = $this->form($stale->getContent());
        $saved = $this->submit($finding, $fresh + ['assessment' => 'fixed']);
        self::assertSame(303, $saved->getStatusCode());
        $beforeReplay = $this->snapshot();
        $replay = $this->submit($finding, $fresh + ['assessment' => 'discarded']);
        self::assertSame(409, $replay->getStatusCode());
        self::assertStringContainsString('/findings/'.$finding->getId(), $replay->getContent());
        self::assertSame($beforeReplay, $this->snapshot());
        self::assertCount(1, $this->history($finding));
    }

    public function testSameObservationIdEditedElsewhereIsRefreshedBeforeIssuingNewContext(): void
    {
        $finding = $this->finding('edited-observation');
        $this->image($finding);
        $run = $this->observation($finding, 'inconclusive');
        $queue = self::getContainer()->get(ReviewQueueService::class);
        $view = $queue->get([]);
        self::assertSame('inconclusive', $view->detail->assessmentState->latestRun->getResult());
        $oldForm = $this->form($this->request('/review')->getContent());
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE retest_run SET result = ?, observed_evidence = ?, error_message = ? WHERE id = ?',
            ['error', 'edited elsewhere', 'new external result', $run->getId()],
        );
        $freshView = $queue->get([]);
        self::assertSame('error', $freshView->detail->assessmentState->latestRun->getResult());
        self::assertSame('edited elsewhere', $freshView->detail->assessmentState->latestRun->getObservedEvidence());
        self::assertNotSame($view->stateFingerprint, $freshView->stateFingerprint);
        $before = $this->snapshot();
        $stale = $this->submit($finding, $oldForm + ['assessment' => 'confirmed']);
        self::assertSame(409, $stale->getStatusCode());
        self::assertStringContainsString('data-result="error"', $stale->getContent());
        self::assertSame($before, $this->snapshot());
        $saved = $this->submit($finding, $this->form($stale->getContent()) + ['assessment' => 'confirmed']);
        self::assertSame(303, $saved->getStatusCode());
        self::assertCount(1, $this->history($finding));
    }

    #[TestWith([['staleFindingContext' => true], 'confirmed'])]
    #[TestWith([['stalePoc' => true], 'confirmed'])]
    #[TestWith([['pocUrl' => 'http://localhost/previous-poc'], 'confirmed'])]
    #[TestWith([['staleFindingContext' => true], 'keep'])]
    #[TestWith([['stalePoc' => true], 'keep'])]
    #[TestWith([['pocUrl' => 'http://localhost/previous-poc'], 'keep'])]
    public function testStaleObservationCannotBeUsedAsReviewBasis(array $staleContext, string $assessment): void
    {
        $finding = $this->finding('stale-observation');
        $this->image($finding);
        if ($assessment === 'keep') {
            self::getContainer()->get(FindingService::class)->assess($finding, 'fixed');
        }
        $current = $this->observation($finding, 'inconclusive');
        $stale = $this->observation($finding, 'inconclusive')->setRawResult($staleContext + [
            'pocRevision' => $finding->getPocRevision(),
            'expectedMarkerRevision' => $finding->getExpectedMarkerRevision(),
            'pocUrl' => $finding->getPocUrl(),
        ]);
        $this->entityManager->flush();

        $html = $this->request($assessment === 'keep' ? '/review?kind=changed' : '/review')->getContent();
        $xpath = $this->xpath($html);
        $options = '//select[@name="observation_id"]/option';
        self::assertSame(1, $xpath->query($options.'[@value="'.$current->getId().'"]')->length);
        self::assertSame(0, $xpath->query($options.'[@value="'.$stale->getId().'"]')->length);

        $before = $this->snapshot();
        $response = $this->submit($finding, $this->form($html) + [
            'assessment' => $assessment,
            'observation_id' => $stale->getId(),
        ]);
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('Die gewählte Beobachtung ist veraltet.', $response->getContent());
        self::assertSame($before, $this->snapshot());
        self::assertSame(0, $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM finding_review_acknowledgement'));
    }

    public function testExplicitBasisMustBelongToCaseAndDisplayedImageDoesNotChooseBasis(): void
    {
        $finding = $this->finding('basis');
        $firstImage = $this->image($finding);
        $secondImage = $this->image($finding);
        $run = $this->observation($finding, 'inconclusive');
        $other = $this->finding('other');
        $otherImage = $this->image($other);
        $otherRun = $this->observation($other, 'inconclusive');
        $parameters = $this->form($this->request('/review?evidence='.$secondImage->getId())->getContent());
        $parameters['displayed_evidence_id'] = $secondImage->getId();
        $before = $this->snapshot();
        foreach ([['evidence_id' => $otherImage->getId()], ['observation_id' => $otherRun->getId()]] as $foreign) {
            $response = $this->submit($finding, array_replace($parameters, $foreign, ['assessment' => 'confirmed']));
            self::assertSame(400, $response->getStatusCode());
            self::assertSame($secondImage->getId(), $this->form($response->getContent())['displayed_evidence_id']);
            self::assertSame($before, $this->snapshot());
        }
        $response = $this->submit($finding, array_replace($parameters, [
            'assessment' => 'confirmed', 'observation_id' => $run->getId(), 'evidence_id' => $firstImage->getId(),
        ]));
        self::assertSame(303, $response->getStatusCode());
        $history = $this->history($finding)[0];
        self::assertSame($firstImage->getId(), $history['evidence_id']);
        self::assertSame($run->getId(), $history['observation_id']);
        self::assertSame('inconclusive', json_decode($history['reference_snapshot'], true)['observation']['result']);
    }

    public function testDisappearedImageAndPersistenceFailureDoNotAdvance(): void
    {
        $finding = $this->finding('missing-after-render');
        $image = $this->image($finding);
        $parameters = $this->form($this->request('/review')->getContent());
        self::getContainer()->get(EvidenceStorageInterface::class)->deleteFile($image->getFilePath());
        $before = $this->snapshot();
        $response = $this->submit($finding, array_replace($parameters, ['assessment' => 'fixed', 'evidence_id' => $image->getId()]));
        self::assertSame(409, $response->getStatusCode());
        self::assertNull($response->headers->get('Location'));
        self::assertStringContainsString('/review/'.$finding->getId().'/assessment', $response->getContent());
        self::assertSame($before, $this->snapshot());

        // A real SQLite failure during the atomic history write exercises the
        // closed-EntityManager fallback, rather than mocking the implementation.
        $parameters = $this->form($this->request('/review?images=all')->getContent());
        $this->entityManager->getConnection()->executeStatement("CREATE TRIGGER reject_review_history BEFORE INSERT ON finding_assessment BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        $response = $this->submit($finding, array_replace($parameters, ['assessment' => 'fixed']));
        self::assertSame(500, $response->getStatusCode());
        self::assertNull($response->headers->get('Location'));
        self::assertStringContainsString('/review/'.$finding->getId().'/assessment', $response->getContent());
        self::assertNull($this->state($finding)['manual_assessment']);
        self::assertSame([], $this->history($finding));
    }

    public function testEmptyAndInvalidSelectionsNeverCreateWork(): void
    {
        $before = $this->snapshot();
        self::assertSame(200, $this->request('/review')->getStatusCode());
        foreach (['kind=other', 'images=other', 'kind[]=all', 'after=broken', 'after=00000000-0000-4000-8000-000000000000', 'reviewed[]=broken'] as $query) {
            self::assertSame(400, $this->request('/review?'.$query)->getStatusCode());
        }
        self::assertSame(404, $this->request('/review/broken/assessment', 'POST')->getStatusCode());
        self::assertSame($before, $this->snapshot());
    }

    public function testReviewDetailAndNotesKeepValidatedReturnAndImageContext(): void
    {
        $finding = $this->finding('return');
        $image = $this->image($finding);
        $path = '/review?kind=unchecked&images=all&after='.$finding->getId().'&after_rank=1&evidence='.$image->getId();
        $navigation = self::getContainer()->get(FindingNavigation::class);
        self::assertSame($path, $navigation->listReturnPath($path));
        foreach (['https://example.test/review', '//example.test/review', '/review?kind[]=all', '/review?after=broken', '/review?after_rank=1', '/review?evidence=broken', '/review#fragment', '/review?images=other'] as $invalid) {
            self::assertNull($navigation->listReturnPath($invalid));
        }
        $detailPath = '/findings/'.$finding->getId();
        $response = $this->request($detailPath.'?'.http_build_query(['return_to' => $path], '', '&', PHP_QUERY_RFC3986));
        $xpath = $this->xpath($response->getContent());
        self::assertSame($path, $xpath->evaluate('string(//a[@class="studio-detail-back"]/@href)'));
        $notesForm = '//form[@data-studio-notes]';
        $saved = $this->request($detailPath.'/notes', 'POST', [
            '_token' => $xpath->evaluate('string('.$notesForm.'//input[@name="_token"]/@value)'),
            'return_to' => $xpath->evaluate('string('.$notesForm.'//input[@name="return_to"]/@value)'),
            'notes' => 'updated via normal detail',
        ]);
        self::assertSame(302, $saved->getStatusCode());
        $location = $saved->headers->get('Location');
        self::assertSame($detailPath, parse_url($location, PHP_URL_PATH));
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame('overview', $query['tab']);
        self::assertSame($path, $query['return_to']);
        self::assertSame('Notiz gespeichert.', $query['message']);
        $savedDetail = $this->xpath($this->request($location)->getContent());
        self::assertSame($path, $savedDetail->evaluate('string(//a[@class="studio-detail-back"]/@href)'));
        self::assertSame('updated via normal detail', $savedDetail->evaluate('string('.$notesForm.'//textarea)'));
        $assessmentToken = $xpath->evaluate('string(//form[contains(@action,"/assessment")]//input[@name="_token"]/@value)');
        $assessed = $this->request($detailPath.'/assessment', 'POST', [
            '_token' => $assessmentToken, 'return_to' => $path, 'assessment' => 'confirmed',
        ]);
        self::assertSame(302, $assessed->getStatusCode());
        self::assertSame($detailPath, parse_url($assessed->headers->get('Location'), PHP_URL_PATH));
        parse_str(parse_url($assessed->headers->get('Location'), PHP_URL_QUERY), $query);
        self::assertSame($path, $query['return_to']);
        self::assertArrayHasKey('message', $query);
        self::assertCount(1, $this->history($finding));
    }

    public function testPreloadHintsAreBoundedFilteredAndMatchTheNextCardsWithoutWrites(): void
    {
        $first = $this->finding('preload-first');
        $this->image($first);
        $second = $this->finding('preload-second');
        $a = $this->image($second)->setSha256(str_repeat('a', 64));
        $b = $this->image($second)->setSha256(str_repeat('b', 64));
        // Same timestamp needs the same deterministic tie-breaker as details.
        $expected = strcmp($a->getId(), $b->getId()) > 0 ? $a : $b;
        $missing = (new Evidence())->setFinding($second)->setKind('screenshot')->setFilePath('storage/artifacts/missing-newest.png');
        $unsafe = (new Evidence())->setFinding($second)->setKind('screenshot')->setFilePath('../outside.png');
        $this->entityManager->persist($missing);
        $this->entityManager->persist($unsafe);
        $third = $this->finding('preload-third');
        $thirdImage = $this->image($third);
        $this->observation($third, 'error');
        $fourth = $this->finding('preload-fourth');
        $fourthImage = $this->image($fourth);
        $this->observation($fourth, 'error');
        $this->finding('preload-missing');
        $this->finding('preload-no-evidence');
        $this->entityManager->flush();
        $connection = $this->entityManager->getConnection();
        foreach ([$a, $b, $missing, $unsafe] as $item) {
            $connection->executeStatement('UPDATE evidence SET created_at = ? WHERE id = ?', [
                in_array($item, [$a, $b], true) ? '2026-01-01 12:00:00' : '2026-02-01 12:00:00', $item->getId(),
            ]);
        }
        $before = $this->snapshot();
        $queue = self::getContainer()->get(ReviewQueueService::class);
        $view = $queue->get([]);
        self::assertSame([$expected->getId(), $thirdImage->getId(), $fourthImage->getId()], array_column($view->preloadImages, 'evidenceId'));
        self::assertSame($expected->getSha256(), $view->preloadImages[0]['sha256']);
        self::assertSame($expected->getId(), $queue->get(['after' => $first->getId()])->selectedEvidenceId);
        self::assertSame([$fourthImage->getId()], array_column($queue->get(['kind' => 'error'])->preloadImages, 'evidenceId'));
        self::assertSame([], $queue->get(['images' => 'missing'])->preloadImages);
        self::assertSame([], $queue->get(['after' => $fourth->getId()])->preloadImages);
        // Back/explicit card uses its own cursor, not the old forward cursor.
        self::assertSame([$thirdImage->getId(), $fourthImage->getId()], array_column(
            $queue->get(['after' => $third->getId()], $second->getId(), true)->preloadImages, 'evidenceId',
        ));
        self::assertSame([], $queue->get(['images' => 'all', 'after' => $fourth->getId()])->preloadImages);

        $html = $this->request('/review')->getContent();
        $hints = json_decode($this->xpath($html)->evaluate('string(//*[@data-review-preloads]/@data-review-preloads)'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($view->preloadImages, $hints);
        $session = $this->session->all();
        foreach ($hints as $hint) {
            self::assertStringStartsWith('/artifacts/', $hint['url']);
            $response = $this->request($hint['url']);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(base64_decode(self::PNG, true), $response->getContent());
        }
        self::assertSame($session, $this->session->all(), 'Reading upcoming images cannot advance the review trail');
        self::assertSame($before, $this->snapshot());

        $findings = self::getContainer()->get(FindingService::class);
        $findings->assess($findings->getFindingOrFail($second->getId()), 'confirmed');
        $queue = self::getContainer()->get(ReviewQueueService::class);
        self::assertSame([$thirdImage->getId(), $fourthImage->getId()], array_column($queue->get([])->preloadImages, 'evidenceId'));
    }

    public function testConfiguredPreloadsUseThirtyRealImagesWhilePreviewRequestsStayBoundedAndReadOnly(): void
    {
        $findings = [];
        $images = [];
        for ($index = 0; $index <= 30; ++$index) {
            $finding = $this->finding('configured-preload-'.$index);
            $findings[] = $finding;
            $images[] = $this->image($finding);
        }
        $settings = self::getContainer()->get(SettingsService::class);
        $queue = self::getContainer()->get(ReviewQueueService::class);
        $connection = $this->entityManager->getConnection();
        $upcomingIds = array_map(static fn (Evidence $image): string => $image->getId(), array_slice($images, 1));

        foreach (['0' => 0, '30' => 30, '50' => 30, 'invalid' => 5] as $stored => $expectedCount) {
            $settings->save(['review.preload_count' => (string) $stored]);
            $before = $this->snapshot();
            $connection->executeStatement('PRAGMA query_only = ON');
            try {
                $view = $queue->get([]);
                self::assertSame(array_slice($upcomingIds, 0, $expectedCount), array_column($view->preloadImages, 'evidenceId'));
                $response = $this->request('/review');
                self::assertSame(200, $response->getStatusCode());
                $xpath = $this->xpath($response->getContent());
                self::assertSame($stored === 'invalid' ? '5' : (string) $stored, $xpath->evaluate('string(//body/@data-review-preload-count)'));
                $hints = json_decode($xpath->evaluate('string(//*[@data-review-preloads]/@data-review-preloads)'), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($view->preloadImages, $hints);
            } finally {
                $connection->executeStatement('PRAGMA query_only = OFF');
            }
            self::assertSame($before, $this->snapshot());
        }

        $settings->save(['review.preload_count' => '30']);
        $form = $this->form($this->request('/review')->getContent());
        $trail = $this->session->get('studio_review_trails');
        $before = $this->snapshot();
        $connection->executeStatement('PRAGMA query_only = ON');
        try {
            self::assertCount(10, $queue->preview(['after' => $findings[0]->getId()], 30));
            $response = $this->request('/review/preview?'.http_build_query([
                'trail' => $form['trail_id'],
                'after' => $findings[0]->getId(),
                'limit' => 30,
            ]));
            self::assertSame(200, $response->getStatusCode());
            $preview = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(
                array_map(static fn (Finding $finding): string => $finding->getId(), array_slice($findings, 1, 10)),
                array_column($preview['cards'], 'id'),
            );
            self::assertFalse($preview['exhausted']);
            foreach ($preview['cards'] as $card) {
                self::assertSame('30', $this->xpath($card['html'])->evaluate('string(//body/@data-review-preload-count)'));
            }
        } finally {
            $connection->executeStatement('PRAGMA query_only = OFF');
        }
        self::assertSame($trail, $this->session->get('studio_review_trails'));
        self::assertSame($before, $this->snapshot());
    }

    private function seedReviewSkips(Finding $finding, int $count): void
    {
        $id = $finding->getId();
        $this->entityManager->getConnection()->insert('finding_review_skip', [
            'finding_id' => $id,
            'context_fingerprint' => self::getContainer()->get(ReviewQueueService::class)->fingerprint($id),
            'actions' => json_encode(range(1, $count), JSON_THROW_ON_ERROR),
            'skip_count' => $count,
            'prompted' => 0,
        ]);
    }

    private function finding(string $label): Finding
    {
        $domain = $this->entityManager->getRepository(Domain::class)->findOneBy(['hostname' => 'fixture.localhost']);
        if (!$domain instanceof Domain) {
            $domain = (new Domain())->setHostname('fixture.localhost')->setScheme('http');
            $this->entityManager->persist($domain);
        }
        $finding = (new Finding())->setDomain($domain)->setTitle($label)->setType('other')->setSeverity('medium')
            ->setUrl('http://fixture.localhost/fixture/'.rawurlencode($label))->setMethod('GET')->setStatus('new')->setPrivateNotes('fixture private note');
        $this->entityManager->persist($finding);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->executeStatement('UPDATE finding SET created_at = ? WHERE id = ?', [sprintf('2026-01-%02d 12:00:00', ++$this->sequence), $finding->getId()]);

        return $finding;
    }

    private function observation(Finding $finding, string $result): RetestRun
    {
        $run = (new RetestRun())->setFinding($finding)->setResult($result)->setMode('browser')
            ->setStartedAt(new \DateTimeImmutable('2026-01-02 12:00:00'))->setFinishedAt(new \DateTimeImmutable('2026-01-02 12:00:01'));
        $this->entityManager->persist($run);
        $this->entityManager->flush();

        return $run;
    }

    private function image(Finding $finding): Evidence
    {
        $stored = self::getContainer()->get(EvidenceStorageInterface::class)->storeContents($finding, base64_decode(self::PNG, true), 'fixture.png');
        $image = (new Evidence())->setFinding($finding)->setKind('screenshot')->setFilePath($stored->relativePath);
        $this->entityManager->persist($image);
        $this->entityManager->flush();

        return $image;
    }

    private function request(string $path, string $method = 'GET', array $parameters = [], string $locale = 'de'): Response
    {
        $request = Request::create($path, $method, $parameters, ['lbb_locale' => $locale]);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);

        return $response;
    }

    private function submit(Finding $finding, array $parameters): Response
    {
        return $this->request('/review/'.$finding->getId().'/assessment', 'POST', $parameters);
    }

    private function interactiveEntry(string $html, Finding $finding): \DOMElement
    {
        $xpath = $this->xpath($html);
        $entries = $xpath->query('//a[@data-review-interactive-entry]');
        self::assertSame(1, $entries->length);
        $entry = $entries->item(0);
        self::assertInstanceOf(\DOMElement::class, $entry);
        self::assertSame('/review/'.$finding->getId().'/interactive', parse_url($entry->getAttribute('href'), PHP_URL_PATH));
        self::assertSame('Interaktiv prüfen', trim($entry->textContent));
        self::assertSame(0, $xpath->query('ancestor::details | ancestor::*[@hidden]', $entry)->length);
        self::assertSame(0, $xpath->query('//form[contains(@action, "/interactive-session/start")]')->length);

        return $entry;
    }

    private function interactiveToken(Finding $finding): string
    {
        $request = Request::create('/review');
        $request->setSession($this->session);
        $stack = self::getContainer()->get(RequestStack::class);
        $stack->push($request);
        try {
            return self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken('review_interactive_'.$finding->getId())->getValue();
        } finally {
            $stack->pop();
        }
    }

    private function form(string $html, string $id = 'review-assessment-form'): array
    {
        $fields = [];
        foreach ($this->xpath($html)->query('//form[@id="'.$id.'"]//input[@type="hidden"]') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertNotEmpty($fields['_token'] ?? null);
        if ($id !== 'review-back-form') {
            self::assertNotEmpty($fields['context_token'] ?? null);
        }

        return $fields;
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new \DOMXPath($document);
    }

    private function state(Finding $finding): array
    {
        return $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM finding WHERE id = ?', [$finding->getId()]);
    }

    private function history(Finding $finding): array
    {
        return $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM finding_assessment WHERE finding_id = ?', [$finding->getId()]);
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
