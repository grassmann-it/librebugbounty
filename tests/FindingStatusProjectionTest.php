<?php

namespace App\Tests;

use App\Dto\FindingReadView;
use App\Entity\RetestRun;
use App\Entity\ScreenshotJob;
use App\Service\FindingProblemCauseNormalizer;
use App\Service\FindingStatusProjection;
use App\Service\StudioView;
use App\Service\UiTranslator;
use App\Value\FindingStatus;
use App\Value\ManualAssessment;
use App\Value\RetestResult;
use App\Value\ScreenshotJobStatus;
use PHPUnit\Framework\TestCase;

final class FindingStatusProjectionTest extends TestCase
{
    public function testMachineCanConfirmWhileTheHumanVerdictIsOpen(): void
    {
        $status = $this->projection()->project($this->finding([
            'legacyStatus' => FindingStatus::VERIFIED,
            'cribrumClaims' => [
                ['claim' => 'sql_injection', 'state' => 'suspected', 'source' => 'classifier'],
                ['claim' => 'xss', 'state' => 'confirmed', 'source' => 'classifier', 'updatedAt' => '2026-11-25T10:00:00+00:00'],
            ],
        ]));

        self::assertSame(['Erfassung', 'Maschine', 'Urteil', 'Meldung'], array_keys($status));
        self::assertSame('Erfasst', $status['Erfassung']['label']);
        self::assertSame('Bestätigt', $status['Maschine']['label']);
        self::assertSame('Cribrum', $status['Maschine']['source']);
        self::assertSame('2026-11-25T10:00:00+00:00', $status['Maschine']['at']->format(DATE_ATOM));
        self::assertSame('Offen', $status['Urteil']['label']);
    }

    public function testOnlyCurrentMachineEvidenceFeedsTheMachineBadge(): void
    {
        $claims = [
            ['claim' => 'information_disclosure', 'state' => 'confirmed', 'source' => 'manual'],
            ['claim' => 'sql_injection', 'state' => 'confirmed', 'source' => 'classifier', 'observationCurrent' => false],
            ['claim' => 'local_file_inclusion', 'state' => 'confirmed', 'source' => 'classifier', 'mode' => 'shadow'],
        ];
        $status = $this->projection()->project($this->finding([
            'cribrumClaims' => $claims,
            'reportProjection' => ['caseSummary' => ['hints' => ['claim:information_disclosure']]],
        ]));
        self::assertSame('Offen', $status['Maschine']['label']);

        $status = $this->projection()->project($this->finding([
            'reportProjection' => ['tags' => ['xss_execution_confirmed']],
            'reportProjectionCurrent' => false,
        ]));
        self::assertSame('Offen', $status['Maschine']['label']);

        $status = $this->projection()->project($this->finding([
            'reportProjection' => ['components' => [['code' => 'xss_confirmed', 'certainty' => 'confirmed']]],
            'reportProjectionCurrent' => true,
        ]));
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
            ['assessment' => ManualAssessment::FIXED],
            ['legacyStatus' => FindingStatus::FIXED, 'observationResult' => RetestResult::INCONCLUSIVE],
        ] as $finding) {
            $status = $this->projection()->project($this->finding($finding));
            self::assertSame('Behoben', $status['Urteil']['label']);
            self::assertSame('ok', $status['Urteil']['tone']);
        }

        $status = $this->projection()->project($this->finding(['legacyStatus' => FindingStatus::DUPLICATE]));
        self::assertSame('Verworfen', $status['Urteil']['label']);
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

        $status = $this->projection()->project($this->finding([
            'reportProjection' => ['wafBlockReview' => ['pending' => true], 'decidedAt' => '2026-11-25T10:00:00+00:00'],
        ]));
        self::assertSame('Browser-Schutz aktiv', $status['Erfassung']['label']);
        self::assertSame('WAF-Blockade', $status['Erfassung']['cause']);
        self::assertSame('Offen', $status['Maschine']['label']);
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
        $run = (new RetestRun())->setErrorMessage("TimeoutError\nCall log:\nhttps://synthetic.example/private");
        $status4 = $this->projection()->project($this->finding([
            'assessment' => ManualAssessment::CONFIRMED,
            'observationId' => $run->getId(),
            'observationAt' => new \DateTimeImmutable('2026-11-25T10:00:00+00:00'),
            'observationResult' => RetestResult::ERROR,
            'reportProjection' => ['tags' => ['xss_execution_confirmed']],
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
                self::assertSame($error, $xpath->evaluate('string(//dl/div[1]/dd/span)'));
                self::assertSame($confirmed, $xpath->evaluate('string(//dl/div[2]/dd/span)'));
                self::assertSame($vulnerable, $xpath->evaluate('string(//dl/div[3]/dd/span)'));
                self::assertStringContainsString($cause, $xpath->evaluate('normalize-space(//dl/div[1]/dd/div)'));
                self::assertStringContainsString($date, $xpath->evaluate('normalize-space(//dl/div[1]/dd/div)'));
                self::assertSame($compact ? 0 : 1, $xpath->query('//dl//a[@href="#diagnostics"]')->length);
                self::assertStringNotContainsString('synthetic.example', $html);
            }
        }
    }

    private function projection(): FindingStatusProjection
    {
        return new FindingStatusProjection(new FindingProblemCauseNormalizer());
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
