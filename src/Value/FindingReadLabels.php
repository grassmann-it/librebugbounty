<?php

namespace App\Value;

use App\Entity\ScreenshotJob;
use App\Service\ValidationService;
use App\Service\WorkerFailure;

/** Shared wording for the independent dimensions of the finding read model. */
final class FindingReadLabels
{
    public static function status(string $status): string
    {
        return match ($status) {
            FindingStatus::NEW => 'Neu',
            FindingStatus::VERIFIED => 'Bestätigt',
            FindingStatus::REPORTED => 'Gemeldet',
            FindingStatus::FIXED => 'Behoben',
            FindingStatus::WONTFIX => 'Wird nicht behoben',
            FindingStatus::DUPLICATE => 'Duplikat',
            FindingStatus::DISCARDED => 'Verworfen',
            default => 'Unbekannter Status',
        };
    }

    public static function assessment(?string $assessment, ?string $reason = null): string
    {
        return match ($assessment) {
            ManualAssessment::CONFIRMED => 'Verwundbar',
            ManualAssessment::FIXED => 'Behoben',
            ManualAssessment::DISCARDED => $reason === ManualAssessment::DUPLICATE ? 'Verworfen · Duplikat' : 'Verworfen',
            null => 'Keine aufgezeichnete manuelle Bewertung',
            default => $assessment,
        };
    }

    public static function observation(?string $result): string
    {
        return match ($result) {
            RetestResult::STILL_VULNERABLE => 'Nachweis (still_vulnerable)',
            RetestResult::FIXED => 'Kein Nachweis (fixed)',
            RetestResult::INCONCLUSIVE => 'Uneindeutig (inconclusive)',
            RetestResult::ERROR => 'Fehler (error)',
            RetestResult::PENDING => 'Ausstehend (pending)',
            null => 'Keine gespeicherte technische Beobachtung',
            default => $result,
        };
    }

    public static function contact(?\DateTimeImmutable $contactedAt): string
    {
        return $contactedAt === null ? 'Nicht kontaktiert' : 'Kontaktiert';
    }

    public static function deferralReason(?string $reason): string
    {
        return match ($reason) {
            'unreachable' => 'Ziel nicht erreichbar / Serverfehler',
            'protection' => 'Schutzseite oder CAPTCHA',
            'poc_unreproducible' => 'PoC derzeit nicht reproduzierbar',
            'evidence' => 'Beleg fehlt oder ist unbrauchbar',
            'do_not_report' => 'Bewusst nicht melden',
            default => 'Anderer Grund',
        };
    }

    public static function captureError(?string $message): string
    {
        // Older records can contain raw worker, transport, or database errors.
        return match ($message) {
            'The active PoC changed before screenshot dispatch.',
            'The active PoC changed; request a screenshot for the current URL.' => 'Der aktive PoC hat sich geändert. Fordere einen Screenshot für die aktuelle URL an.',
            'The review disposition changed during capture; request a new screenshot after resuming the finding.' => 'Der Prüfstatus hat sich während der Aufnahme geändert. Fordere nach der Wiederaufnahme einen neuen Screenshot an.',
            'Previous screenshot worker stopped before completing this job; queued again.' => 'Die Aufnahme wurde unterbrochen und erneut eingereiht.',
            'Screenshot metadata could not be saved; an unreferenced file may remain. Run app:artifacts:audit.' => 'Die Aufnahmedaten konnten nicht gespeichert werden. Prüfe die Artefakte mit app:artifacts:audit.',
            'Weitere Prüfungen sind für diesen Fall gesperrt oder die Nachverfolgung ist beendet.',
            ValidationService::FINDING_BROWSER_URL_ERROR => $message,
            default => 'Die Aufnahme konnte nicht abgeschlossen werden.',
        };
    }

    public static function retryMessage(string $message): string
    {
        if (WorkerFailure::reference($message) !== null) return $message;
        return match ($message) {
            'Der Fall wurde vor dem Versuch geändert.',
            'Der einmalige Versuch wurde unterbrochen; bitte bei Bedarf einen neuen Termin wählen.',
            'Das verspätete Ergebnis wurde wegen einer zwischenzeitlichen Änderung nicht übernommen.',
            'Neuer Dialogbeleg liegt zur Sichtung bereit.',
            'Kein belastbarer Dialogbeleg; der Fall bleibt zurückgestellt.',
            'Der Versuch konnte nicht gespeichert werden.',
            ValidationService::FINDING_BROWSER_URL_ERROR => $message,
            default => 'Die technische Prüfung konnte nicht abgeschlossen werden.',
        };
    }

    public static function screenshotFailure(callable $t, ScreenshotJob $job): string
    {
        $reason = $t(self::captureError($job->getErrorMessage()));
        $failure = $job->getCaptureMetadata()['workerFailure'] ?? null;

        return is_string($failure) && WorkerFailure::reference($failure) !== null
            ? $reason.' · '.WorkerFailure::translate($t, $failure) : $reason;
    }

    public static function retestFailure(callable $t, string $message): string
    {
        if ($message === ValidationService::FINDING_BROWSER_URL_ERROR) return $t($message);

        return WorkerFailure::reference($message) === null
            ? $t('Die technische Prüfung konnte nicht abgeschlossen werden.') : WorkerFailure::translate($t, $message);
    }
}
