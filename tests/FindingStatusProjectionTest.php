<?php

namespace App\Tests;

use App\Dto\FindingReadView;
use App\Entity\Finding;
use App\Entity\HttpObservation;
use App\Entity\RetestRun;
use App\Entity\ScreenshotJob;
use App\Pipeline\FindingState\ClaimStateProjection;
use App\Service\CribrumClaimService;
use App\Service\FindingProblemCauseNormalizer;
use App\Service\FindingService;
use App\Service\FindingStatusProjection;
use App\Service\StudioView;
use App\Service\UiTranslator;
use App\Value\FindingStatus;
use App\Value\ManualAssessment;
use App\Value\RetestResult;
use App\Value\ScreenshotJobStatus;

final class FindingStatusProjectionTest extends DatabaseTestCase
{
    protected function tearDown(): void
    {
        if (isset($this->entityManager)) {
            $db = $this->entityManager->getConnection();
            $db->executeStatement('DROP VIEW IF EXISTS finding_report_current');
            $db->executeStatement('DROP TABLE IF EXISTS status_test_report');
        }
        parent::tearDown();
    }

    public function testPromotedCaptureUsesItsBoundPocUrlInTheBatchProjection(): void
    {
        $finding = $this->storedFinding('promoted-capture');
        $poc = $finding->getUrl().'?promoted=1';
        $finding->setPocUrl($poc, 1);
        $promoted = (new ScreenshotJob())->setFinding($finding)->setUrl($finding->getUrl())
            ->setStatus(ScreenshotJobStatus::AVAILABLE)->setCaptureMetadata(['pocUrl' => $poc, 'queuedPocRevision' => 1]);
        $outdated = (new ScreenshotJob())->setFinding($finding)->setUrl($poc)
            ->setStatus(ScreenshotJobStatus::FAILED)->setCaptureMetadata(['pocUrl' => $finding->getUrl(), 'queuedPocRevision' => 1]);
        $this->entityManager->persist($promoted);
        $this->entityManager->persist($outdated);
        $this->entityManager->flush();

        $latest = $this->entityManager->getRepository(ScreenshotJob::class)->latestCurrentForFindings([$finding->getId()]);
        self::assertSame($promoted, $latest[$finding->getId()] ?? null);
    }

    public function testMachineCanConfirmWhileTheHumanVerdictIsOpen(): void
    {
        $finding = $this->storedFinding('current');
        $claims = self::getContainer()->get(CribrumClaimService::class);
        $claims->apply($finding, 'sql_injection', 'suspected', false, 'classifier');
        $observation = $this->observation($finding, $finding->getPocRevision(), ['observedAt' => '2026-11-25T10:00:00+00:00']);
        $claims->apply($finding, 'xss', 'confirmed', false, 'classifier', observationId: $observation->getId());
        $status = $this->projection()->project($this->finding([
            'id' => $finding->getId(),
            'legacyStatus' => FindingStatus::VERIFIED,
        ]));

        self::assertSame(['Erfassung', 'Maschine', 'Urteil', 'Meldung'], array_keys($status));
        self::assertSame('Erfasst', $status['Erfassung']['label']);
        self::assertSame('Bestätigt', $status['Maschine']['label']);
        self::assertSame('info', $status['Maschine']['tone']);
        self::assertSame('Cribrum', $status['Maschine']['source']);
        self::assertSame('2026-11-25T10:00:00+00:00', $status['Maschine']['at']->format(DATE_ATOM));
        self::assertSame('Offen', $status['Urteil']['label']);
    }

    public function testOnlyCurrentMachineEvidenceFeedsTheMachineBadge(): void
    {
        $finding = $this->storedFinding('mixed');
        $observation = $this->observation($finding, $finding->getPocRevision() + 1);
        $claims = self::getContainer()->get(CribrumClaimService::class);
        $claims->apply($finding, 'information_disclosure', 'confirmed', false, 'manual');
        $claims->apply($finding, 'sql_injection', 'confirmed', false, 'classifier', observationId: $observation->getId());
        $claims->apply($finding, 'local_file_inclusion', 'resolved', false, 'classifier');
        $this->storeSnapshot($finding, ['caseSummary' => ['hints' => ['claim:information_disclosure', 'claim:sql_injection']]]);
        $status = $this->projection()->project($this->finding(['id' => $finding->getId()]));
        self::assertSame('Offen', $status['Maschine']['label']);

        $stale = $this->storedFinding('stale');
        $this->storeSnapshot($stale, ['tags' => ['xss_execution_confirmed']], current: false);
        $status = $this->projection()->project($this->finding(['id' => $stale->getId()]));
        self::assertSame('Offen', $status['Maschine']['label']);

        $current = $this->storedFinding('report');
        $this->storeSnapshot($current, ['components' => [['code' => 'xss_confirmed', 'certainty' => 'confirmed']]]);
        $status = $this->projection()->project($this->finding(['id' => $current->getId()]));
        self::assertSame('Bestätigt', $status['Maschine']['label']);
    }

    public function testManualVerdictAndLegacyFixedUseTheSameTermsAcrossSources(): void
    {
        $at = new \DateTimeImmutable('2026-11-25T13:00:00+00:00');
        $status = $this->projection()->project($this->finding([
            'assessment' => ManualAssessment::CONFIRMED,
            'assessedAt' => $at,
            'observationResult' => RetestResult::INCONCLUSIVE,
        ]));
        self::assertSame('Verwundbar', $status['Urteil']['label']);
        self::assertSame('err', $status['Urteil']['tone']);
        self::assertSame('Manuelle Prüfung', $status['Urteil']['source']);
        self::assertSame($at, $status['Urteil']['at']);
        self::assertSame('Kontakt fehlt', $status['Meldung']['label']);

        foreach ([
            'Manuelle Prüfung' => ['assessment' => ManualAssessment::FIXED],
            'Keine aufgezeichnete manuelle Bewertung' => ['legacyStatus' => FindingStatus::FIXED, 'observationResult' => RetestResult::INCONCLUSIVE],
        ] as $source => $finding) {
            $status = $this->projection()->project($this->finding($finding));
            self::assertSame('Behoben', $status['Urteil']['label']);
            self::assertSame('ok', $status['Urteil']['tone']);
            self::assertSame($source, $status['Urteil']['source']);
        }

        $status = $this->projection()->project($this->finding(['legacyStatus' => FindingStatus::DUPLICATE]));
        self::assertSame('Verworfen', $status['Urteil']['label']);
        self::assertSame('Im Archiv · historische Kennzeichnung', $status['Urteil']['source']);
        self::assertSame('Duplikat', $status['Urteil']['cause']);
    }

    public function testLatestActiveIntakeProblemKeepsItsSourceAndClassifiedCause(): void
    {
        $checkAt = new \DateTimeImmutable('2026-11-25T10:00:00+00:00');
        $captureAt = $checkAt->modify('+1 hour');
        $run = (new RetestRun())
            ->setResult(RetestResult::ERROR)
            ->setErrorMessage("TimeoutError\nCall log:\nhttps://synthetic.example/private");
        $finding = $this->finding([
            'observationId' => $run->getId(),
            'observationResult' => RetestResult::ERROR,
            'observationAt' => $checkAt,
        ]);
        $capture = (new ScreenshotJob())
            ->setStatus(ScreenshotJobStatus::AVAILABLE)
            ->setCapturedAt($captureAt);
        $status = $this->projection()->project($finding, capture: $capture, retest: $run);
        self::assertSame('Technischer Fehler', $status['Erfassung']['label']);
        self::assertSame('Zeitüberschreitung', $status['Erfassung']['cause']);
        self::assertSame('Retest', $status['Erfassung']['source']);
        self::assertSame($checkAt, $status['Erfassung']['at']);
        self::assertSame('Offen', $status['Urteil']['label']);

        $status = $this->projection()->project($finding, retest: (new RetestRun())->setErrorMessage('TimeoutError'));
        self::assertSame('Ursache unbekannt', $status['Erfassung']['cause']);

        $capture->setCapturedAt(null)->setFinishedAt($captureAt)
            ->setStatus(ScreenshotJobStatus::FAILED)->setErrorMessage('Browser closed');
        $status = $this->projection()->project($finding, capture: $capture, retest: $run);
        self::assertSame('Aufnahme fehlgeschlagen', $status['Erfassung']['label']);
        self::assertSame('Browser-Absturz oder -Abbruch', $status['Erfassung']['cause']);
        self::assertSame('Bildaufnahme', $status['Erfassung']['source']);
        self::assertSame($captureAt, $status['Erfassung']['at']);
    }

    public function testProtectionPageIsAnIntakeProblem(): void
    {
        $capture = (new ScreenshotJob())->setStatus(ScreenshotJobStatus::AVAILABLE)
            ->setCaptureMetadata(['challengeDetected' => true, 'challengeCleared' => false]);
        $status = $this->projection()->project($this->finding(), capture: $capture);
        self::assertSame('Browser-Schutz aktiv', $status['Erfassung']['label']);
        self::assertSame('Schutzseite oder CAPTCHA', $status['Erfassung']['cause']);

        $capture->setCaptureMetadata(['challengeDetected' => true, 'challengeCleared' => true]);
        $status = $this->projection()->project($this->finding(), capture: $capture);
        self::assertSame('Aufnahme abgeschlossen', $status['Erfassung']['label']);
        self::assertSame('info', $status['Erfassung']['tone']);

        $finding = $this->storedFinding('waf');
        $this->storeSnapshot($finding, ['wafBlockReview' => ['pending' => true], 'decidedAt' => '2026-11-25T10:00:00+00:00']);
        $status = $this->projection()->project($this->finding(['id' => $finding->getId()]));
        self::assertSame('Browser-Schutz aktiv', $status['Erfassung']['label']);
        self::assertSame('WAF-Blockade', $status['Erfassung']['cause']);
        self::assertSame('2026-11-25T10:00:00+00:00', $status['Erfassung']['at']->format(DATE_ATOM));
        self::assertSame('Offen', $status['Maschine']['label']);

        $this->storeSnapshot($finding, ['wafBlockReview' => ['pending' => false]]);
        $status = $this->projection()->project($this->finding(['id' => $finding->getId()]));
        self::assertSame('Erfasst', $status['Erfassung']['label']);

        $this->storeSnapshot($finding, ['wafReview' => ['pending' => [['observedAt' => '2026-11-25T09:30:00+00:00']]]]);
        $status = $this->projection()->project($this->finding(['id' => $finding->getId()]));
        self::assertSame('2026-11-25T09:30:00+00:00', $status['Erfassung']['at']->format(DATE_ATOM));
    }

    public function testDisclosureUsesTheMostAdvancedRecordedStage(): void
    {
        $at = new \DateTimeImmutable('2026-11-25T13:00:00+00:00');
        $finding = ['contactRouteChannel' => 'email'];
        self::assertSame('Kontakt belegt', $this->projection()->project($this->finding($finding))['Meldung']['label']);
        self::assertSame('Entwurf angelegt', $this->projection()->project($this->finding($finding), draftAt: $at)['Meldung']['label']);

        $finding += ['sentAt' => $at];
        self::assertSame('Gemeldet', $this->projection()->project($this->finding($finding), draftAt: $at)['Meldung']['label']);

        $finding += ['reminderDueOn' => '2026-12-09'];
        $status = $this->projection()->project($this->finding($finding));
        self::assertSame('Wiedervorlage', $status['Meldung']['label']);
        self::assertSame('2026-12-09', $status['Meldung']['at']);

        $finding += ['pursuit' => 'closed'];
        self::assertSame('Erledigt', $this->projection()->project($this->finding($finding))['Meldung']['label']);
    }

    public function testBothStatusVariantsRenderTheSameLocalizedStates(): void
    {
        $finding = $this->storedFinding('localized');
        $this->storeSnapshot($finding, ['tags' => ['xss_execution_confirmed']]);
        $run = (new RetestRun())->setErrorMessage("TimeoutError\nCall log:\nhttps://synthetic.example/private");
        $status4 = $this->projection()->project($this->finding([
            'id' => $finding->getId(),
            'assessment' => ManualAssessment::CONFIRMED,
            'observationId' => $run->getId(),
            'observationAt' => new \DateTimeImmutable('2026-11-25T10:00:00+00:00'),
            'observationResult' => RetestResult::ERROR,
        ]), retest: $run);

        foreach ([
            'de' => ['Fallstatus', 'Erfassung', 'Technischer Fehler', 'Zeitüberschreitung', 'Bestätigt', 'Verwundbar', '25.11.2026'],
            'en' => ['Case status', 'Intake', 'Technical error', 'Timeout', 'Confirmed', 'Vulnerable', '25/11/2026'],
        ] as $locale => [$label, $intake, $error, $cause, $confirmed, $vulnerable, $date]) {
            $i18n = new UiTranslator($locale);
            $t = $i18n->trans(...);
            $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $status4DiagnosisHref = '#diagnostics';

            foreach (['full', 'compact'] as $status4Variant) {
                $response = StudioView::response('partials/status4', compact(
                    'i18n', 't', 'escape', 'status4', 'status4Variant', 'status4DiagnosisHref',
                ));
                $html = $response->getContent();
                $document = new \DOMDocument();
                $document->loadHTML('<meta charset="utf-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
                $xpath = new \DOMXPath($document);
                $compact = $status4Variant === 'compact';

                self::assertSame($label, $xpath->evaluate('string(//dl/@aria-label)'));
                self::assertSame($compact ? 'lbb-status4 lbb-status4--compact' : 'lbb-status4', $xpath->evaluate('string(//dl/@class)'));
                self::assertSame(4, $xpath->query('//dl/div')->length);
                self::assertSame($intake, $xpath->evaluate('string(//dl/div[1]/dt)'));
                self::assertSame($compact ? 'lbb-visually-hidden' : 'lbb-status4-stage', $xpath->evaluate('string(//dl/div[1]/dt/@class)'));
                self::assertSame($error, $xpath->evaluate('normalize-space(//dl/div[1]/dd/span/text()[last()])'));
                self::assertSame($confirmed, $xpath->evaluate('normalize-space(//dl/div[2]/dd/span/text()[last()])'));
                self::assertSame($vulnerable, $xpath->evaluate('normalize-space(//dl/div[3]/dd/span/text()[last()])'));
                self::assertSame($compact ? 4 : 0, $xpath->query('//dd[@aria-label]/span[@title]/span[@aria-hidden="true"]')->length);
                if ($compact) {
                    self::assertSame($t('Bildaufnahme').' · '.$error, $xpath->evaluate('string(//dl/div[1]/dd/@aria-label)'));
                    self::assertSame($t('Maschine').' · '.$confirmed, $xpath->evaluate('string(//dl/div[2]/dd/@aria-label)'));
                    self::assertSame($t('Urteil').' · '.$vulnerable, $xpath->evaluate('string(//dl/div[3]/dd/@aria-label)'));
                    self::assertSame($t('Meldung').' · '.$t('Kontakt fehlt'), $xpath->evaluate('string(//dl/div[4]/dd/@aria-label)'));
                }
                self::assertSame('lbb-badge lbb-badge--info', $xpath->evaluate('string(//dl/div[2]/dd/span/@class)'));
                self::assertSame('lbb-badge lbb-badge--err', $xpath->evaluate('string(//dl/div[3]/dd/span/@class)'));
                self::assertStringContainsString($cause, $xpath->evaluate('normalize-space(//dl/div[1]/dd/div)'));
                self::assertStringContainsString($date, $xpath->evaluate('normalize-space(//dl/div[1]/dd/div)'));
                self::assertSame(1, $xpath->query('//dl/div[1]/dd//a[@href="#diagnostics"]')->length);
                self::assertStringNotContainsString('synthetic.example', $html);
            }
        }
    }

    private function projection(): FindingStatusProjection
    {
        return new FindingStatusProjection(
            new FindingProblemCauseNormalizer(),
            new ClaimStateProjection($this->entityManager->getConnection()),
        );
    }

    private function storedFinding(string $path): Finding
    {
        return self::getContainer()->get(FindingService::class)->createFinding('https://synthetic.example/'.$path);
    }

    private function observation(Finding $finding, int $pocRevision, ?array $metadata = null): HttpObservation
    {
        $observation = new HttpObservation($finding, $pocRevision, 200, null, null, 0, false, 0, false, $metadata);
        $this->entityManager->persist($observation);
        $this->entityManager->flush();

        return $observation;
    }

    private function storeSnapshot(Finding $finding, array $snapshot, bool $current = true): void
    {
        $db = $this->entityManager->getConnection();
        $db->executeStatement('CREATE TABLE IF NOT EXISTS status_test_report (finding_id TEXT PRIMARY KEY, snapshot_json TEXT, is_current INTEGER)');
        $db->executeStatement('CREATE VIEW IF NOT EXISTS finding_report_current AS SELECT * FROM status_test_report');
        $db->executeStatement('INSERT OR REPLACE INTO status_test_report VALUES (?, ?, ?)', [
            $finding->getId(), json_encode($snapshot, JSON_THROW_ON_ERROR), (int) $current,
        ]);
    }

    private function finding(array $fields = []): FindingReadView
    {
        return new FindingReadView(...($fields + [
            'id' => 'test-finding',
            'domain' => 'synthetic.example',
            'title' => 'Synthetic finding',
            'type' => 'unclassified',
            'severity' => 'medium',
            'legacyStatus' => FindingStatus::NEW,
            'legacyReviewState' => null,
            'assessment' => null,
            'discardReason' => null,
            'assessedAt' => null,
            'submittedAt' => null,
            'createdAt' => new \DateTimeImmutable('2026-11-25T08:00:00+00:00'),
            'contactedAt' => null,
            'observationId' => null,
            'observationResult' => null,
            'observationMode' => null,
            'observationAt' => null,
            'discarded' => false,
        ]));
    }
}
