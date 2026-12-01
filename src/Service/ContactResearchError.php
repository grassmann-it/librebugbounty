<?php

declare(strict_types=1);

namespace App\Service;

final class ContactResearchError
{
    public const GENERIC = 'Die Kontaktrecherche konnte nicht abgeschlossen werden.';
    public const LEASE = 'Die Kontaktrecherche wurde unterbrochen. Es erfolgt keine automatische Wiederholung.';
    public const TIMEOUT = 'Die Quelle hat nicht rechtzeitig geantwortet.';
    public const TRANSPORT = 'Die Verbindung zur Quelle ist fehlgeschlagen.';
    public const TOO_LARGE = 'Die Antwort der Quelle war zu groß.';
    public const BLOCKED = 'Eine Anbieterabfrage für diese Domain läuft oder hat einen unklaren Ausgang. Keine weitere Abfrage gestartet.';

    public const WEB_ROUTE_MISSING = 'Die Websuche ist noch nicht eingerichtet.';
    public const WEB_ROUTE_CHANGED = 'Die Webrecherche-Konfiguration hat sich geändert. Bitte erneut bestätigen.';
    public const WEB_UNCERTAIN = 'Der Ausgang der Webrecherche ist unklar. Es erfolgt keine automatische Wiederholung.';
    public const PROVIDER_BUDGET = 'Das Anbieterbudget reicht für die Websuche nicht aus.';

    private const REASONS = [
        self::GENERIC, self::LEASE, self::TIMEOUT, self::TRANSPORT, self::TOO_LARGE, self::BLOCKED, self::PROVIDER_BUDGET,
        'Fall nicht gefunden.',
        'Unbekannter Kontaktanbieter.',
        'Fall oder Domain wurden geändert. Bitte lade die Seite neu.',
        'Fall oder Domain wurden geändert. Es wurde keine Anbieterabfrage gestartet.',
        'Fall oder Domain haben sich seit der Anbieterabfrage geändert. Die Vorschläge sind nicht mehr aktuell.',
        'Weitere Prüfungen sind für diesen Fall gesperrt oder die Nachverfolgung ist beendet.',
        'Kontaktermittlung ist für diesen Fall gesperrt.',
        'Dieser Fall ist für die Kontaktrecherche nicht verfügbar.',
        'Bitte zuerst die Datenbankmigration für Nachverfolgung und Kontakte ausführen.',
        'Bitte zuerst die Datenbankmigration für die Kontaktrecherche ausführen.',
        'Nur öffentliche DNS-Hostnamen werden abgefragt.',
        'Weiterleitungen werden nicht automatisch verfolgt.',
        'Kontaktdaten konnten nicht abgerufen werden.',
        'Die Antwort ist keine Textdatei.',
        'Die security.txt-Datei hat ein ungültiges Format.',
        'Signierte security.txt-Dateien werden derzeit nicht ausgewertet.',
        'Nicht unterstützter Kontaktweg wurde ausgelassen.',
        'Kontakt, gültiges Ablaufdatum oder passende kanonische Quelle fehlen.',
        'Die veröffentlichten Kontaktdaten sind abgelaufen.',
        'Hunter.io ist noch nicht auf dem Server konfiguriert.',
        'Hunter.io hat den API-Schlüssel abgelehnt.',
        'Hunter.io hat die Abfrage wegen eines Kontingent- oder Ratenlimits abgelehnt.',
        'Hunter.io hat die Abfrage abgelehnt. Es wurde kein Kontakt übernommen.',
        'Die Hunter-Antwort konnte nicht ausgewertet werden. Es erfolgt keine automatische Wiederholung.',
        'Der Ausgang der Hunter-Abfrage ist unklar. Es erfolgt keine automatische Wiederholung.',
        'Der Ausgang der Anbieterabfrage ist unklar. Es erfolgt keine automatische Wiederholung.',
        'Das lokale Anfragelimit von vier reservierten Abfragen für diese Domain ist erreicht.',
        self::WEB_ROUTE_MISSING,
        self::WEB_ROUTE_CHANGED,
        'Bestätige die angezeigte Domain und die möglichen Websuchkosten.',
        'Bestätige die angezeigte Domain und den möglichen Hunter-Creditverbrauch.',
        'Webrecherchen benötigen einen bestätigten Auftrag in der Kontaktliste.',
        'Die Domain oder OpenAI-Verbindung hat sich geändert. Bitte erneut bestätigen.',
        'OpenAI hat die Webrecherche abgelehnt. Prüfe Verbindung, Modellzugriff und Guthaben.',
        self::WEB_UNCERTAIN,
        ContactLookupRecovery::FAILED,
        ContactLookupRecovery::TIMED_OUT,
        ContactLookupRecovery::WEB_FAILED,
        ContactLookupRecovery::WEB_TIMED_OUT,
    ];

    public static function safe(mixed $reason): ?string
    {
        // Exception text and response bodies may contain credentials. Retain only
        // application-owned messages, a numeric HTTP status, or a fixed-format reference.
        return is_string($reason) && (in_array($reason, self::REASONS, true)
            || preg_match('/^HTTP [1-5][0-9]{2}$/D', $reason) || WorkerFailure::reference($reason) !== null)
            ? $reason : null;
    }

    public static function fromOutcome(array $outcome): ?string
    {
        foreach (array_reverse((array) ($outcome['warnings'] ?? [])) as $warning) {
            if (($reason = self::safe($warning)) !== null) return $reason;
        }
        return null;
    }

    public static function retryableInterruption(array $job): bool
    {
        $code = json_decode($job['interruption'] ?? 'null', true)['failure']['code'] ?? null;
        return in_array($code, [ContactResearchInterrupted::LEASE_EXPIRED, ContactResearchInterrupted::WORKER_RESTART], true)
            || ($code === null && ($job['error'] ?? null) === self::LEASE);
    }

    public static function sanitizeOutcome(array $outcome): array
    {
        if (in_array($outcome['status'] ?? '', ['error', 'invalid', 'expired'], true)) {
            $outcome['warnings'] = array_values(array_filter($outcome['warnings'] ?? [], self::safe(...)));
        }
        return $outcome;
    }

    public static function translate(callable $t, string $reason): string
    {
        if (preg_match('/^HTTP ([1-5][0-9]{2})$/D', $reason, $matches)) {
            return $t('Die Quelle antwortete mit HTTP {status}.', ['status' => $matches[1]]);
        }
        return WorkerFailure::translate($t, $reason);
    }
}
