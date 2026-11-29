<?php

namespace App\Service;

/** One binding vocabulary for validation, hints and keyboard dispatch. */
final class ShortcutSettings
{
    public const PALETTE_SHORTCUT = 'Ctrl+K';
    public const PALETTE_SHORTCUT_MAC = 'Meta+K';
    public const FIXED_BINDINGS = [
        'palette.open' => self::PALETTE_SHORTCUT,
        'palette.open.mac' => self::PALETTE_SHORTCUT_MAC,
    ];

    public const DEFAULTS = [
        'review.fixed' => 'ArrowLeft',
        'review.confirmed' => 'ArrowRight',
        'review.skip' => 'Enter',
        'review.quick_defer' => 'D',
        'review.back' => 'ArrowDown',
        'review.poc' => 'ArrowUp',
        'review.copy' => 'C',
        'review.focus' => 'F',
        'review.menu' => 'M',
        'review.details' => 'I',
        'review.controls' => 'H',
        'inventory.next' => 'J',
        'inventory.previous' => 'K',
        'inventory.select' => 'X',
        'inventory.range' => 'Shift+X',
        'inventory.poc' => 'O',
        'inventory.copy' => 'C',
        'inventory.menu' => '.',
        'inventory.search' => '/',
        'nav.intake' => 'Alt+Shift+1',
        'nav.review' => 'Alt+Shift+2',
        'nav.inventory' => '',
        'nav.statistics' => '',
        'nav.export' => '',
        'nav.status' => 'Alt+Shift+4',
        'nav.settings' => '',
    ];

    public const LABELS = [
        'review.fixed' => 'Als behoben bewerten',
        'review.confirmed' => 'Als verwundbar bewerten',
        'review.skip' => 'Überspringen',
        'review.quick_defer' => 'Zurückstellen: Offline/Wartung',
        'review.back' => 'Vorherigen Fall ansehen',
        'review.poc' => 'PoC öffnen',
        'review.copy' => 'PoC kopieren',
        'review.focus' => 'Kompakt',
        'review.menu' => 'Mehr',
        'review.details' => 'Angaben & Optionen ein-/ausblenden',
        'review.controls' => 'Bedienelemente ein-/ausblenden',
        'inventory.next' => 'Bestand: Nächste Zeile',
        'inventory.previous' => 'Bestand: Vorherige Zeile',
        'inventory.select' => 'Bestand: Fall auswählen',
        'inventory.range' => 'Bestand: Zeilenbereich auswählen',
        'inventory.poc' => 'Bestand: PoC im Browser öffnen',
        'inventory.copy' => 'Bestand: PoC-URL kopieren',
        'inventory.menu' => 'Bestand: Fallmenü öffnen',
        'inventory.search' => 'Bestand: Suche fokussieren',
        'nav.intake' => 'Erfassen',
        'nav.review' => 'Prüfen',
        'nav.inventory' => 'Bestand',
        'nav.statistics' => 'Statistiken',
        'nav.export' => 'Export',
        'nav.status' => 'Status',
        'nav.settings' => 'Einstellungen',
    ];

    private const ADDED_DEFAULTS = [
        'review.menu', 'review.details', 'review.controls', 'review.copy', 'review.quick_defer',
        'nav.intake', 'nav.review', 'nav.status',
        'inventory.next', 'inventory.previous', 'inventory.select', 'inventory.range', 'inventory.poc', 'inventory.copy',
        'inventory.menu', 'inventory.search',
    ];

    public function __construct(private readonly SettingsService $settings)
    {
    }

    /** @return array<string, string> */
    public function bindings(): array
    {
        try {
            $stored = json_decode($this->settings->getString('ui.shortcuts', '{}'), true, 16, JSON_THROW_ON_ERROR);
            // Older settings forms saved empty bindings for all navigation
            // actions. Keep those explicit choices and any custom bindings.
            return self::validate($stored);
        } catch (\InvalidArgumentException|\JsonException) {
            return self::DEFAULTS;
        }
    }

    /** @return array<string, string> */
    public static function validate(mixed $values, ?array &$invalidActions = null): array
    {
        $invalidActions = [];
        if (!is_array($values) || array_diff_key($values, self::DEFAULTS) !== []) {
            throw new \InvalidArgumentException('Ungültige Tastenkürzel.');
        }
        $provided = [];
        $providedScopes = [];
        foreach ($values as $action => $value) {
            try {
                if (!is_string($value)) throw new \InvalidArgumentException('Ungültige Tastenkürzel.');
                $provided[$action] = self::normalize($value);
            } catch (\InvalidArgumentException $error) {
                $invalidActions = [$action];
                throw $error;
            }
            $providedScopes[$provided[$action]][strstr($action, '.', true)] = true;
        }
        $bindings = self::DEFAULTS;
        $used = [];
        foreach ($bindings as $action => $default) {
            $scope = strstr($action, '.', true);
            $value = $provided[$action] ?? $default;
            // A newly introduced default yields to a saved binding in the same scope.
            if (!array_key_exists($action, $provided) && in_array($action, self::ADDED_DEFAULTS, true)
                && self::overlaps($scope, $providedScopes[$default] ?? [])) {
                $value = '';
            }
            if ($value !== '' && str_starts_with($action, 'nav.') && !preg_match('/(?:Ctrl|Alt|Meta)\+/', $value)) {
                $invalidActions = [$action];
                throw new \InvalidArgumentException('Seitenwechsel benötigen eine Tastenkombination mit Ctrl, Alt oder Meta.');
            }
            if ($value !== '' && self::overlaps($scope, $used[$value] ?? [])) {
                $conflicts = array_filter($used[$value], static fn (string $usedScope): bool => self::overlaps($scope, [$usedScope => true]), ARRAY_FILTER_USE_KEY);
                $invalidActions = [$action, ...array_values($conflicts)];
                throw new \InvalidArgumentException('Jedes Tastenkürzel darf nur einmal vergeben werden.');
            }
            if ($value !== '') $used[$value][$scope] = $action;
            $bindings[$action] = $value;
        }
        return $bindings;
    }

    /** Navigation shortcuts are active on both Review and Inventory. */
    private static function overlaps(string $scope, array $assignedScopes): bool
    {
        return isset($assignedScopes[$scope]) || isset($assignedScopes['nav']) || ($scope === 'nav' && $assignedScopes !== []);
    }

    public static function normalize(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';
        if (strlen($value) > 64) throw new \InvalidArgumentException('Ungültige Tastenkürzel.');
        $parts = explode('+', $value);
        $key = array_pop($parts);
        if (strlen($key) === 1) $key = strtoupper($key);
        if (!preg_match('~^(?:[A-Z0-9./]|ArrowLeft|ArrowRight|ArrowUp|ArrowDown|Enter|Space)$~D', $key)) {
            throw new \InvalidArgumentException('Verwende Buchstaben, Ziffern, Pfeiltasten, Enter oder Space mit optionalen Modifikatortasten.');
        }
        if (count($parts) !== count(array_unique($parts)) || array_diff($parts, ['Ctrl', 'Alt', 'Shift', 'Meta']) !== []) {
            throw new \InvalidArgumentException('Ungültige Tastenkürzel.');
        }
        $modifiers = array_values(array_intersect(['Ctrl', 'Alt', 'Shift', 'Meta'], $parts));
        $binding = implode('+', [...$modifiers, $key]);
        // AltGr is text entry on many keyboards, never a workspace command.
        if (in_array('Ctrl', $modifiers, true) && in_array('Alt', $modifiers, true)) {
            throw new \InvalidArgumentException('Ctrl+Alt ist für AltGr-Texteingaben reserviert.');
        }
        if (in_array($binding, self::FIXED_BINDINGS, true)) {
            throw new \InvalidArgumentException('Diese Tastenkombination ist für die Befehlspalette reserviert.');
        }
        if (in_array('Ctrl', $modifiers, true) || in_array('Meta', $modifiers, true)) {
            if (!in_array('Shift', $modifiers, true) || in_array($key, ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', 'Q', 'R', 'S', 'T', 'U', 'V', 'W', 'X', 'Y', 'Z'], true)) {
                throw new \InvalidArgumentException('Diese Tastenkombination ist für Browser oder Texteingabe reserviert.');
            }
        }
        if (in_array('Alt', $modifiers, true) && !in_array('Shift', $modifiers, true)
            && in_array($key, ['ArrowLeft', 'ArrowRight', 'Enter', 'D', 'F', 'Space', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], true)) {
            throw new \InvalidArgumentException('Diese Tastenkombination ist für Browser oder Texteingabe reserviert.');
        }
        return $binding;
    }
}
