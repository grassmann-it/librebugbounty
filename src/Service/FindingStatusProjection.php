<?php

namespace App\Service;

use App\Dto\FindingReadView;
use App\Entity\RetestRun;
use App\Entity\ScreenshotJob;
use App\Pipeline\FindingState\ClaimStateProjection;
use App\Repository\RetestRunRepository;
use App\Repository\ScreenshotJobRepository;
use App\Value\FindingProblemCause;
use App\Value\FindingReadLabels;
use App\Value\FindingStatus;
use App\Value\ManualAssessment;
use App\Value\RetestResult;
use App\Value\ReviewState;
use App\Value\ScreenshotJobStatus;

/** Read-only status strip for a stored finding. Labels, sources and causes are UI catalog keys. */
final class FindingStatusProjection
{
    public function __construct(
        private readonly FindingProblemCauseNormalizer $causes,
        private readonly ClaimStateProjection $claims,
        private readonly ?DisclosureStageQueue $stages = null,
    ) {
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
        return $this->projectEvidence($finding, $this->claims->machineEvidence($finding->id), $capture, $retest, $draftAt,
            $this->stages?->summaries([$finding->id])[$finding->id] ?? null);
    }

    /** @param list<FindingReadView> $findings */
    public function projectList(array $findings, ScreenshotJobRepository $jobs, RetestRunRepository $runs): array
    {
        $ids = array_column($findings, 'id');
        $evidence = $this->claims->machineEvidenceForFindings($ids);
        $captures = $jobs->latestCurrentForFindings($ids);
        $observationIds = array_values(array_filter(array_column($findings, 'observationId')));
        $observations = [];
        foreach ($observationIds === [] ? [] : $runs->findBy(['id' => $observationIds]) as $run) {
            $observations[$run->getId()] = $run;
        }
        $stages = $this->stages?->summaries($ids) ?? [];
        $statuses = [];
        foreach ($findings as $finding) {
            $statuses[$finding->id] = $this->projectEvidence(
                $finding,
                $evidence[$finding->id] ?? [],
                $captures[$finding->id] ?? null,
                $observations[$finding->observationId] ?? null,
                stage: $stages[$finding->id] ?? null,
            );
        }

        return $statuses;
    }

    private function projectEvidence(
        FindingReadView $finding,
        array $evidence,
        ?ScreenshotJob $capture = null,
        ?RetestRun $retest = null,
        ?\DateTimeImmutable $draftAt = null,
        ?array $stage = null,
    ): array {
        $disclosure = $this->disclosure($finding, $draftAt);
        if ($stage) $disclosure['workflow'] = $stage + ['link'=>DisclosureStageQueue::reasonLink($stage['reason'])];
        $cells = [
            'Erfassung' => $this->intake($finding, $evidence['waf'] ?? null, $capture, $retest),
            'Maschine' => $this->machine($evidence['claim'] ?? null),
            'Urteil' => $this->verdict($finding),
            'Meldung' => $disclosure,
        ];
        foreach ($finding->cribrumClaims as $claim) {
            if ($claim['claim'] === 'sqli_suspected' && $claim['source'] === 'manual' && $claim['claimCurrent']) {
                $cells['Manueller Befund'] = $this->cell('SQL-Injection-Verdacht', 'warn', $this->date($claim['capturedAt']), 'Manuell');
            }
        }
        return $cells;
    }

    /** Project the same machine chip for lightweight read models such as intake. */
    public function projectMachine(string $findingId): array
    {
        return $this->machine($this->claims->machineEvidence($findingId)['claim'] ?? null);
    }

    private function intake(FindingReadView $finding, ?array $waf, ?ScreenshotJob $capture, ?RetestRun $retest): array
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

        if ($waf !== null) {
            $problems[] = $this->cell('Browser-Schutz aktiv', 'warn', $this->date($waf['evidence_at']), 'Cribrum', 'WAF-Blockade');
        }

        if ($problems !== []) {
            usort($problems, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
            return $problems[0];
        }

        return match ($capture?->getStatus()) {
            ScreenshotJobStatus::QUEUED => $this->cell('Aufnahme ausstehend', 'info', $captureAt, 'Bildaufnahme'),
            ScreenshotJobStatus::RUNNING => $this->cell('Aufnahme läuft', 'info', $captureAt, 'Bildaufnahme'),
            ScreenshotJobStatus::AVAILABLE => $this->cell('Aufnahme abgeschlossen', 'info', $captureAt, 'Bildaufnahme'),
            default => $finding->observationResult === RetestResult::INCONCLUSIVE
                ? $this->cell('Uneindeutig', 'warn', $finding->observationAt, 'Retest')
                : $this->cell('Erfasst', 'info', $finding->submittedAt ?? $finding->createdAt),
        };
    }

    private function hasProtectionChallenge(array $metadata): bool
    {
        return ($metadata['challengeDetected'] ?? null) === true && ($metadata['challengeCleared'] ?? null) === false;
    }

    private function machine(?array $evidence): array
    {
        $at = $this->date($evidence['evidence_at'] ?? null);
        return match ($evidence['state'] ?? null) {
            'confirmed' => $this->cell('Bestätigt', 'info', $at, 'Cribrum'),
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
                $finding->assessment === ManualAssessment::DISCARDED ? 'Manuelle Prüfung' : 'Im Archiv · historische Kennzeichnung',
                $duplicate ? 'Duplikat' : null);
        }

        return match (true) {
            $finding->assessment === ManualAssessment::CONFIRMED => $this->cell(FindingReadLabels::assessment(ManualAssessment::CONFIRMED), 'err', $finding->assessedAt, 'Manuelle Prüfung'),
            $finding->assessment === ManualAssessment::FIXED => $this->cell('Behoben', 'ok', $finding->assessedAt, 'Manuelle Prüfung'),
            $finding->legacyReviewState === ReviewState::CONFIRMED_FIXED,
            $finding->legacyStatus === FindingStatus::FIXED => $this->cell('Behoben', 'ok', source: FindingReadLabels::assessment(null)),
            default => $this->cell('Offen'),
        };
    }

    private function disclosure(FindingReadView $finding, ?\DateTimeImmutable $draftAt): array
    {
        return match (true) {
            $finding->pursuit === 'closed' => $this->cell('Erledigt', 'outline'),
            $finding->reminderDueOn !== null => $this->cell('Wiedervorlage', 'info', $finding->reminderDueOn),
            $finding->sentAt !== null => $this->cell('Gemeldet', 'info', $finding->sentAt),
            $finding->lastDisclosureActivity === 'reported' => $this->cell('Gemeldet', 'info', $finding->lastDisclosureActivityOn, 'Meldeakte'),
            $finding->legacyStatus === FindingStatus::REPORTED => $this->cell('Gemeldet', 'info'),
            $draftAt !== null => $this->cell('Entwurf angelegt', 'info', $draftAt),
            $finding->contactedAt !== null => $this->cell('Kontaktiert', 'info', $finding->contactedAt),
            $finding->contactRouteChannel !== null => $this->cell('Kontakt belegt', 'info'),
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
