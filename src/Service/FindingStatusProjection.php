<?php

namespace App\Service;

use App\Dto\FindingReadView;
use App\Entity\RetestRun;
use App\Entity\ScreenshotJob;
use App\Pipeline\FindingState\EvidenceState;
use App\Value\FindingProblemCause;
use App\Value\FindingStatus;
use App\Value\ManualAssessment;
use App\Value\RetestResult;
use App\Value\ReviewState;
use App\Value\ScreenshotJobStatus;

/** Read-only status strip for a stored finding. Labels, sources and causes are UI catalog keys. */
final class FindingStatusProjection
{
    public function __construct(private readonly FindingProblemCauseNormalizer $causes)
    {
    }

    /**
     * Pass the latest capture for the current PoC and the retest corresponding to
     * observationId when those records are loaded. draftAt denotes a recorded draft.
     *
     * @return array<string, array{label: string, tone: string, at: \DateTimeImmutable|string|null, source: ?string, cause: ?string}>
     */
    public function project(
        FindingReadView $finding,
        ?ScreenshotJob $capture = null,
        ?RetestRun $retest = null,
        ?\DateTimeImmutable $draftAt = null,
    ): array {
        $badges = $this->cribrumBadges($finding);
        return [
            'Erfassung' => $this->intake($finding, $badges, $capture, $retest),
            'Maschine' => $this->machine($badges),
            'Urteil' => $this->verdict($finding),
            'Meldung' => $this->disclosure($finding, $draftAt),
        ];
    }

    private function intake(FindingReadView $finding, array $badges, ?ScreenshotJob $capture, ?RetestRun $retest): array
    {
        $captureMetadata = $capture?->getCaptureMetadata() ?? [];
        $captureAt = $capture?->getCapturedAt() ?? $capture?->getFinishedAt()
            ?? $capture?->getStartedAt() ?? $capture?->getRequestedAt();
        $retest = $retest?->getId() === $finding->observationId ? $retest : null;
        $retestMetadata = $retest?->getRawResult() ?? [];
        $problems = [];

        if ($this->hasProtectionChallenge($retestMetadata)) {
            $problems[] = $this->cell('Browser-Schutz aktiv', 'warn', $finding->observationAt, 'Retest', 'Schutzseite oder CAPTCHA');
        } elseif ($finding->observationResult === RetestResult::ERROR) {
            $problems[] = $this->cell('Technischer Fehler', 'err', $finding->observationAt, 'Retest',
                $this->causeLabel($retest?->getErrorMessage(), $retest?->getHttpStatus()));
        }
        if ($this->hasProtectionChallenge($captureMetadata)) {
            $problems[] = $this->cell('Browser-Schutz aktiv', 'warn', $captureAt, 'Bildaufnahme', 'Schutzseite oder CAPTCHA');
        } elseif ($capture?->getStatus() === ScreenshotJobStatus::FAILED) {
            $status = $captureMetadata['httpStatus'] ?? null;
            $problems[] = $this->cell('Aufnahme fehlgeschlagen', 'err', $captureAt, 'Bildaufnahme',
                $this->causeLabel($capture->getErrorMessage(), is_int($status) ? $status : null));
        }

        foreach ($badges as $badge) {
            if ($badge['code'] === 'waf_block') {
                $problems[] = $this->cell('Browser-Schutz aktiv', 'warn', $this->date($badge['observedAt']), 'Cribrum', 'WAF-Blockade');
            }
        }

        if ($problems !== []) {
            usort($problems, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
            return $problems[0];
        }

        return match ($capture?->getStatus()) {
            ScreenshotJobStatus::QUEUED => $this->cell('Aufnahme ausstehend', 'info', $captureAt, 'Bildaufnahme'),
            ScreenshotJobStatus::RUNNING => $this->cell('Aufnahme läuft', 'info', $captureAt, 'Bildaufnahme'),
            ScreenshotJobStatus::AVAILABLE => $this->cell('Aufnahme abgeschlossen', 'ok', $captureAt, 'Bildaufnahme'),
            default => $finding->observationResult === RetestResult::INCONCLUSIVE
                ? $this->cell('Uneindeutig', 'warn', $finding->observationAt, 'Retest')
                : $this->cell('Erfasst', 'info', $finding->submittedAt ?? $finding->createdAt),
        };
    }

    private function hasProtectionChallenge(array $metadata): bool
    {
        return ($metadata['challengeDetected'] ?? null) === true && ($metadata['challengeCleared'] ?? null) === false;
    }

    /** @return list<array<string, mixed>> */
    private function cribrumBadges(FindingReadView $finding): array
    {
        $snapshot = $finding->reportProjection;
        $claims = $finding->cribrumClaims ?: ($snapshot['claims'] ?? []);
        $manualHints = [];
        $machineClaims = [];
        foreach ($claims as $claim) {
            if (($claim['source'] ?? null) === 'manual') {
                $manualHints[] = 'claim:'.$claim['claim'];
            } else {
                $machineClaims[] = $claim;
            }
        }
        if ($snapshot !== null && $manualHints !== []) {
            // A report hint can mirror a stored manual claim.
            $snapshot['tags'] = array_diff($snapshot['tags'] ?? [], $manualHints);
            $snapshot['caseSummary']['hints'] = array_diff($snapshot['caseSummary']['hints'] ?? [], $manualHints);
        }
        if (!isset($snapshot['wafReview']['pending']) && is_bool($snapshot['wafBlockReview']['pending'] ?? null)) {
            // Older snapshots record only whether a WAF block was pending.
            $snapshot['wafReview']['pending'] = $snapshot['wafBlockReview']['pending'] ? [['observedAt' => $snapshot['decidedAt'] ?? null]] : [];
        }

        return CribrumFindingSummary::derive($snapshot, $machineClaims, $finding->reportProjectionCurrent)['badges'];
    }

    private function machine(array $badges): array
    {
        $strongest = null;
        foreach ($badges as $badge) {
            if ($badge['code'] !== 'waf_block'
                && EvidenceState::rank($badge['state']) > EvidenceState::rank($strongest['state'] ?? 'unknown')) {
                $strongest = $badge;
            }
        }

        $at = $this->date($strongest['observedAt'] ?? $strongest['recognizedAt'] ?? null);
        return match ($strongest['state'] ?? null) {
            'confirmed' => $this->cell('Bestätigt', 'ok', $at, 'Cribrum'),
            'suspected' => $this->cell('Verdacht', 'warn', $at, 'Cribrum'),
            'observed' => $this->cell('Beobachtet', 'info', $at, 'Cribrum'),
            default => $this->cell('Offen'),
        };
    }

    private function verdict(FindingReadView $finding): array
    {
        if ($finding->discarded || $finding->assessment === ManualAssessment::DISCARDED
            || in_array($finding->legacyStatus, [FindingStatus::DISCARDED, FindingStatus::DUPLICATE], true)) {
            $duplicate = $finding->discardReason === ManualAssessment::DUPLICATE || $finding->legacyStatus === FindingStatus::DUPLICATE;
            return $this->cell('Verworfen', 'outline', $finding->assessedAt,
                $finding->assessment === ManualAssessment::DISCARDED ? 'Manuelle Prüfung' : null,
                $duplicate ? 'Duplikat' : null);
        }

        return match (true) {
            $finding->assessment === ManualAssessment::CONFIRMED => $this->cell('Verwundbar', 'err', $finding->assessedAt, 'Manuelle Prüfung'),
            $finding->assessment === ManualAssessment::FIXED,
            $finding->legacyReviewState === ReviewState::CONFIRMED_FIXED => $this->cell('Behoben', 'ok', $finding->assessedAt, 'Manuelle Prüfung'),
            $finding->legacyStatus === FindingStatus::FIXED => $this->cell('Behoben', 'ok'),
            default => $this->cell('Offen'),
        };
    }

    private function disclosure(FindingReadView $finding, ?\DateTimeImmutable $draftAt): array
    {
        return match (true) {
            $finding->pursuit === 'closed' => $this->cell('Erledigt', 'outline'),
            $finding->reminderDueOn !== null => $this->cell('Wiedervorlage', 'info', $finding->reminderDueOn),
            $finding->sentAt !== null => $this->cell('Gemeldet', 'ok', $finding->sentAt),
            $finding->lastDisclosureActivity === 'reported' => $this->cell('Gemeldet', 'ok', $finding->lastDisclosureActivityOn, 'Meldeakte'),
            $finding->legacyStatus === FindingStatus::REPORTED => $this->cell('Gemeldet', 'ok'),
            $draftAt !== null => $this->cell('Entwurf angelegt', 'info', $draftAt),
            $finding->contactedAt !== null => $this->cell('Kontaktiert', 'info', $finding->contactedAt),
            $finding->contactRouteChannel !== null => $this->cell('Kontakt belegt', 'ok'),
            $finding->assessment === ManualAssessment::CONFIRMED => $this->cell('Kontakt fehlt', 'warn'),
            default => $this->cell('Offen'),
        };
    }

    private function causeLabel(?string $message, ?int $httpStatus): string
    {
        return match ($this->causes->normalize($message, $httpStatus)) {
            FindingProblemCause::TIMEOUT => 'Zeitüberschreitung',
            FindingProblemCause::CONNECTION => 'DNS oder Verbindung',
            FindingProblemCause::TLS => 'TLS oder Zertifikat',
            FindingProblemCause::HTTP_STATUS => 'HTTP-Fehlerstatus',
            FindingProblemCause::BROWSER_CRASH => 'Browser-Absturz oder -Abbruch',
            FindingProblemCause::EMPTY_SCREENSHOT => 'Leerer oder schwarzer Screenshot',
            FindingProblemCause::MISSING_IMAGE => 'Fehlende oder unlesbare Bilddatei',
            FindingProblemCause::OTHER => 'Ursache unbekannt',
        };
    }

    private function date(?string $date): ?\DateTimeImmutable
    {
        if ($date === null || $date === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($date);
        } catch (\DateMalformedStringException) {
            return null;
        }
    }

    /** String dates are calendar dates in YYYY-MM-DD format. */
    private function cell(string $label, string $tone = 'outline', \DateTimeImmutable|string|null $at = null, ?string $source = null, ?string $cause = null): array
    {
        return compact('label', 'tone', 'at', 'source', 'cause');
    }
}
