<?php

namespace App\Service;

final class SettingsForm
{
    public const SECTIONS = [
        'general' => 'Allgemein',
        'review' => 'Prüfung & Retest',
        'inventory' => 'Bestand',
        'export' => 'Export',
    ];

    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function fields(): array
    {
        $fields = [
            'theme' => [
                'section' => 'general', 'key' => 'ui.theme', 'id' => 'settings-theme',
                'label' => 'Darstellung', 'help' => 'System übernimmt das Farbschema deines Geräts.',
                'value' => $this->settings->uiTheme(), 'choices' => SettingsService::UI_THEMES,
                'labels' => ['system' => 'System', 'dark' => 'Dunkel', 'light' => 'Hell'],
                'error' => 'Wähle System, Dunkel oder Hell.',
            ],
            'default_payload' => [
                'section' => 'general', 'key' => 'intake.default_payload', 'id' => 'settings-default-payload',
                'label' => 'Standardkennzeichen', 'help' => 'Wird beim Erfassen neuer URLs vorausgefüllt.',
                'value' => $this->settings->getDefaultPayload(), 'required' => true,
                'error' => 'Das Standardkennzeichen darf nicht leer sein.',
            ],
            'paste_submit' => [
                'section' => 'general', 'key' => 'intake.paste_submit', 'id' => 'settings-paste-submit',
                'label' => 'Bei Strg+V absenden',
                'help' => 'Sendet gültige URLs beim Einfügen im Eingang direkt ab.',
                'value' => $this->settings->isPasteSubmitEnabled(), 'checkbox' => true, 'presence' => 'paste_submit_present',
            ],
            'review_timeout_ms' => [
                'section' => 'review', 'key' => 'review.scan_timeout_ms', 'id' => 'settings-review-timeout',
                'label' => 'Browser-Zeitlimit', 'help' => 'Ein höherer Wert hilft langsamen Zielseiten, bindet die jeweilige Browserprüfung aber länger.',
                'value' => $this->settings->getReviewScanTimeoutMs(), 'required' => true,
                'range' => SettingsService::REVIEW_SCAN_TIMEOUT, 'unit' => 'ms', 'normalize' => true,
            ],
            'review_decision_delay_seconds' => [
                'section' => 'review', 'key' => 'review.decision_delay_seconds', 'id' => 'settings-review-decision-delay',
                'label' => 'Entscheidungspause im Review', 'help' => 'Neue Fälle können erst nach Ablauf der Pause bewertet werden.',
                'value' => $this->settings->getReviewDecisionDelaySeconds(), 'choices' => SettingsService::REVIEW_DECISION_DELAYS,
                'labels' => ['0' => 'Aus', '3' => '3 Sekunden', '5' => '5 Sekunden'], 'range' => [0, 5],
                'error' => 'Wähle für die Entscheidungspause Aus, 3 oder 5 Sekunden.',
            ],
            'review_preload_count' => [
                'section' => 'review', 'key' => 'review.preload_count', 'id' => 'settings-review-preload-count',
                'label' => 'Fälle vorladen', 'help' => 'Lädt die nächsten Fälle und vorhandenen Screenshots vor und füllt nach jeder Bewertung nach. 0 schaltet das Vorladen aus; maximal 50. Es werden keine neuen Aufnahmen gestartet.',
                'value' => $this->settings->getReviewPreloadCount(), 'range' => SettingsService::REVIEW_PRELOAD_COUNT,
            ],
            'review_offline_defer_days' => [
                'section' => 'review', 'key' => 'review.offline_defer_days', 'id' => 'settings-review-offline-defer-days',
                'label' => 'Wiedervorlage bei Offline/Wartung', 'help' => 'Tage bis zur Wiedervorlage um 09:00 Uhr (Berlin).',
                'value' => $this->settings->getReviewOfflineDeferDays(), 'range' => SettingsService::REVIEW_OFFLINE_DEFER_DAYS,
                'default' => SettingsService::DEFAULTS['review.offline_defer_days'], 'unit' => 'Tage',
            ],
            'recheck_interval_days' => [
                'section' => 'review', 'key' => 'recheck.interval_days', 'id' => 'settings-recheck-interval',
                'label' => 'Recheck-Intervall', 'help' => 'Tage nach einem abgeschlossenen Check. Verkürzen zieht bereits geplante Checks vor; Fehler-Backoffs bleiben unverändert.',
                'value' => $this->settings->getRecheckIntervalDays(), 'range' => SettingsService::RECHECK_INTERVAL, 'unit' => 'Tage',
            ],
            'recheck_error_backoff_days' => [
                'section' => 'review', 'key' => 'recheck.error_backoff_days', 'id' => 'settings-recheck-error-backoff',
                'label' => 'Wiederholung nach Fehlern', 'help' => 'Tage, bevor ein Fehlerergebnis erneut automatisch geprüft wird.',
                'value' => $this->settings->getRecheckErrorBackoffDays(), 'range' => SettingsService::RECHECK_ERROR_BACKOFF, 'unit' => 'Tage',
            ],
            'recheck_fixed_review_days' => [
                'section' => 'review', 'key' => 'recheck.fixed_review_days', 'id' => 'settings-recheck-fixed-review',
                'label' => 'Prüffrist nach automatisch gesetzter Behebung',
                'help' => 'So lange bleibt ein nach uneindeutigem Retest als behoben eingestufter Fall zur manuellen Prüfung vorgemerkt.',
                'value' => $this->settings->getRecheckFixedReviewDays(), 'range' => SettingsService::RECHECK_FIXED_REVIEW, 'unit' => 'Tage',
                'error' => 'Die Prüffrist muss eine ganze Zahl zwischen 1 und 90 Tagen sein.',
            ],
            'inventory_page_size' => [
                'section' => 'inventory', 'key' => 'inventory.page_size', 'id' => 'settings-inventory-page-size',
                'label' => 'Fälle pro Seite', 'help' => 'Alle Fälle kannst du im Bestand direkt wählen.',
                'value' => $this->settings->getInventoryPageSize(), 'choices' => SettingsService::INVENTORY_PAGE_SIZES,
                'range' => [min(SettingsService::INVENTORY_PAGE_SIZES), max(SettingsService::INVENTORY_PAGE_SIZES)],
                'error' => 'Wähle 10, 25, 50 oder 100 Fälle pro Seite.',
            ],
            'inventory_batch_limit' => [
                'section' => 'inventory', 'key' => 'inventory.batch_limit', 'id' => 'settings-inventory-batch-limit',
                'label' => 'Fälle pro Sammelaktion', 'help' => 'Begrenzt die Anzahl der Fälle in einer Sammelaktion.',
                'value' => $this->settings->getInventoryBatchLimit(), 'range' => [SettingsService::INVENTORY_BATCH_MIN, SettingsService::INVENTORY_BATCH_MAX],
                'error' => 'Die Sammelgrenze muss eine ganze Zahl zwischen {min} und {max} sein.',
            ],
            'export_profile' => [
                'section' => 'export', 'key' => 'export.default_profile', 'id' => 'settings-export-profile',
                'label' => 'Bevorzugte Exportvorlage', 'help' => 'Öffnet Export mit dieser Vorlage. Inhalte und private Notizen wählst du bei jedem Export selbst.',
                'value' => $this->settings->getExportProfile(), 'choices' => SettingsService::EXPORT_PROFILES,
                'labels' => ['report' => 'Meldung mit Belegen', 'state' => 'Aktueller Fallstand', 'urls' => 'URL-Liste'],
                'formats' => ['report' => 'ZIP', 'state' => 'JSON', 'urls' => 'JSON'],
                'error' => 'Wähle eine verfügbare Exportvorlage.',
            ],
            'export_screenshot_mode' => [
                'section' => 'export', 'key' => 'export.screenshot_mode', 'id' => 'settings-export-screenshots',
                'label' => 'Screenshots im Meldungspaket', 'help' => 'Startwert nur für ZIP-Pakete. Der neueste Screenshot ist nicht automatisch der Beleg deiner Bewertung.',
                'value' => $this->settings->getExportScreenshotMode(), 'choices' => SettingsService::EXPORT_SCREENSHOT_MODES,
                'labels' => ['latest' => 'Neuester gespeicherter Bildbeleg', 'basis' => 'Beleg meiner Bewertung', 'all' => 'Alle gespeicherten Bildbelege', 'none' => 'Keine Bilddateien'],
                'error' => 'Wähle eine verfügbare Screenshot-Auswahl.',
            ],
        ];

        $paletteValues = $this->settings->paletteSearchLimits();
        $paletteLabels = [
            'page_size' => ['Falltreffer pro Seite', 'Anzahl der Fälle pro Trefferseite in der Befehlspalette.'],
            'max_pages' => ['Maximale Zahl der Trefferseiten', 'Begrenzt die Trefferseiten der Befehlspalette.'],
            'query_length' => ['Maximale Länge des Suchbegriffs', 'Begrenzt die Zeichen pro Suchbegriff in der Befehlspalette.'],
        ];
        foreach (SettingsService::PALETTE_SEARCH_LIMITS as $name => $limit) {
            $field = 'palette_search_'.$name;
            $fields[$field] = [
                'section' => 'general', 'key' => 'palette.search_'.$name, 'id' => $field, 'palette' => $name,
                'name' => 'palette_search['.$name.']',
                'label' => $paletteLabels[$name][0], 'help' => $paletteLabels[$name][1],
                'value' => $paletteValues[$name], 'range' => [$limit['min'], $limit['max']], 'default' => $limit['default'],
                'normalize' => true,
            ];
        }
        foreach ($fields as $name => &$field) {
            $field['name'] ??= $name;
            if (isset($field['range'])) {
                $field['error'] ??= 'Gib eine ganze Zahl zwischen {min} und {max} ein.';
            }
            $field['default'] ??= SettingsService::DEFAULTS[$field['key']];
            $field['value'] = is_bool($field['value']) ? (string) (int) $field['value'] : (string) $field['value'];
        }
        unset($field);

        return $fields;
    }

    /**
     * Returns submitted values for redisplay, writes and field errors.
     * Invalid request shapes are handled separately from correctable field values.
     */
    public function validate(array $fields, array $input, UiTranslator $i18n): array
    {
        $palette = $input['palette_search'] ?? [];
        if (!is_array($palette)) {
            throw new \InvalidArgumentException();
        }

        $submitted = $values = $errors = [];
        foreach ($fields as $name => $field) {
            $source = isset($field['palette']) ? $palette : $input;
            $parameter = $field['palette'] ?? $name;
            if (isset($field['presence'])) {
                if (!array_key_exists($field['presence'], $source)) {
                    continue;
                }
                if ($source[$field['presence']] !== '1') {
                    throw new \InvalidArgumentException();
                }
                $source[$parameter] ??= '0';
            }
            if (!array_key_exists($parameter, $source) && !($field['required'] ?? false)) {
                continue;
            }
            if (!is_string($source[$parameter] ?? null)) {
                throw new \InvalidArgumentException();
            }

            $value = $source[$parameter];
            if (($field['checkbox'] ?? false) && !in_array(isset($field['presence']) ? $value : trim($value), ['0', '1'], true)) {
                throw new \InvalidArgumentException();
            }
            $submitted[$name] = $value = trim($value);

            if (isset($field['choices'])) {
                if (!in_array($value, $field['choices'], true)) {
                    $errors[$name] = $i18n->trans($field['error']);
                }
            } elseif (isset($field['range'])) {
                [$min, $max] = $field['range'];
                if (!ctype_digit($value) || (int) $value < $min || (int) $value > $max) {
                    $errors[$name] = $i18n->trans($field['error'], ['min' => $min, 'max' => $max]);
                } elseif ($field['normalize'] ?? false) {
                    $value = (string) (int) $value;
                }
            } elseif (($field['required'] ?? false) && $value === '') {
                $errors[$name] = $i18n->trans($field['error']);
            }

            $values[$field['key']] = $value;
        }

        return [$submitted, $values, $errors];
    }
}
