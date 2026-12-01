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
        'review.manual_sql' => 'S',
        'inventory.next' => 'J',
        'inventory.previous' => 'K',
        'inventory.select' => 'X',
        'inventory.range' => 'Shift+X',
        'inventory.poc' => 'O',
        'inventory.copy' => 'C',
        'inventory.board' => 'B',
        'inventory.menu' => '.',
        'inventory.search' => '/',
        'nav.intake' => 'Alt+Shift+1',
        'nav.review' => 'Alt+Shift+2',
        'nav.inventory' => '',
        'nav.statistics' => '',
        'nav.export' => '',
        'nav.ai' => 'Alt+Shift+3',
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
        'review.manual_sql' => 'SQL-Injection-Verdacht hinzufügen',
        'inventory.next' => 'Bestand: Nächste Zeile',
        'inventory.previous' => 'Bestand: Vorherige Zeile',
        'inventory.select' => 'Bestand: Fall auswählen',
        'inventory.range' => 'Bestand: Zeilenbereich auswählen',
        'inventory.poc' => 'Bestand: PoC im Browser öffnen',
        'inventory.copy' => 'Bestand: PoC-URL kopieren',
        'inventory.board' => 'Bestand: Ins Kontaktboard',
        'inventory.menu' => 'Bestand: Fallmenü öffnen',
        'inventory.search' => 'Bestand: Suche fokussieren',
        'nav.intake' => 'nav.intake',
        'nav.review' => 'Prüfen',
        'nav.inventory' => 'Bestand',
        'nav.statistics' => 'Statistiken',
        'nav.export' => 'Export',
        'nav.ai' => 'Melden',
        'nav.status' => 'Status',
        'nav.settings' => 'Einstellungen',
    ];

    /** Ctrl+Shift letters without a Chromium/Firefox default on Linux and Windows. */
    private const SAFE_CTRL_SHIFT_LETTERS = ['F', 'L'];

    /**
     * macOS default system shortcuts (⌘ = Meta, ⌃ = Ctrl, ⌥ = Alt). The OS consumes
     * them before the browser, so a binding would never fire and could trigger a
     * screenshot, Spotlight, app switching, quitting or hiding instead. Entries use
     * the canonical modifier order and are checked before the key whitelist, so keys
     * the editor does not offer (Tab) stay explicitly reserved as well.
     */
    private const MACOS_SYSTEM_BINDINGS = [
        'Shift+Meta+3', 'Shift+Meta+4', 'Shift+Meta+5', 'Shift+Meta+6',
        'Ctrl+Shift+Meta+3', 'Ctrl+Shift+Meta+4', 'Ctrl+Shift+Meta+5', 'Ctrl+Shift+Meta+6',
        'Meta+Space', 'Alt+Meta+Space', 'Ctrl+Space', 'Ctrl+Alt+Space', 'Ctrl+Meta+Space',
        'Meta+Tab', 'Shift+Meta+Tab', 'Meta+Q', 'Shift+Meta+Q', 'Alt+Shift+Meta+Q', 'Ctrl+Meta+Q',
        'Meta+W', 'Alt+Meta+W', 'Meta+H', 'Alt+Meta+H', 'Meta+M', 'Alt+Meta+M',
        'Ctrl+Meta+F', 'Alt+Meta+D', 'Shift+Meta+/', 'Meta+.',
    ];

    private const ADDED_DEFAULTS = [
        'review.menu', 'review.details', 'review.controls', 'review.copy', 'review.manual_sql', 'review.quick_defer',
        'nav.intake', 'nav.review', 'nav.ai', 'nav.status',
        'inventory.next', 'inventory.previous', 'inventory.select', 'inventory.range', 'inventory.poc', 'inventory.copy',
        'inventory.board', 'inventory.menu', 'inventory.search',
    ];

    public function __construct(private readonly SettingsService $settings)
    {
    }

    /** @return array<string, string> */
    public function bindings(): array
    {
        return $this->load()[0];
    }

    /**
     * Saved bindings that a newer rule rejects (e.g. a macOS system shortcut).
     * They are disabled on load instead of discarding the whole profile.
     *
     * @return array<string, array{value: string, reason: string}>
     */
    public function invalidBindings(): array
    {
        return $this->load()[1];
    }

    /** @return array{array<string, string>, array<string, array{value: string, reason: string}>} */
    private function load(): array
    {
        try {
            $stored = json_decode($this->settings->getString('ui.shortcuts', '{}'), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($stored) || array_diff_key($stored, self::DEFAULTS) !== []) {
                return [self::DEFAULTS, []];
            }
            // A single binding that became invalid only disables that action;
            // every other saved choice keeps its meaning.
            $invalid = [];
            foreach ($stored as $action => $value) {
                if (!is_string($value)) return [self::DEFAULTS, []];
                try {
                    $stored[$action] = self::normalize($value);
                } catch (\InvalidArgumentException $error) {
                    $invalid[$action] = ['value' => $value, 'reason' => $error->getMessage()];
                    $stored[$action] = '';
                }
            }
            // Older settings forms saved empty bindings for all navigation
            // actions. Keep those explicit choices and any custom bindings.
            return [self::validate($stored), $invalid];
        } catch (\InvalidArgumentException|\JsonException) {
            return [self::DEFAULTS, []];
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
        if (count($parts) !== count(array_unique($parts)) || array_diff($parts, ['Ctrl', 'Alt', 'Shift', 'Meta']) !== []) {
            throw new \InvalidArgumentException('Ungültige Tastenkürzel.');
        }
        $modifiers = array_values(array_intersect(['Ctrl', 'Alt', 'Shift', 'Meta'], $parts));
        $binding = implode('+', [...$modifiers, $key]);
        if (in_array($binding, self::MACOS_SYSTEM_BINDINGS, true)) {
            throw new \InvalidArgumentException('Diese Tastenkombination ist unter macOS vom System belegt.');
        }
        if (!preg_match('~^(?:[A-Z0-9./]|ArrowLeft|ArrowRight|ArrowUp|ArrowDown|Enter|Space)$~D', $key)) {
            throw new \InvalidArgumentException('Verwende Buchstaben, Ziffern, Pfeiltasten, Enter oder Space mit optionalen Modifikatortasten.');
        }
        // AltGr is text entry on many keyboards, never a workspace command.
        if (in_array('Ctrl', $modifiers, true) && in_array('Alt', $modifiers, true)) {
            throw new \InvalidArgumentException('Ctrl+Alt ist für AltGr-Texteingaben reserviert.');
        }
        if (in_array($binding, self::FIXED_BINDINGS, true)) {
            throw new \InvalidArgumentException('Diese Tastenkombination ist für die Befehlspalette reserviert.');
        }
        if (in_array('Ctrl', $modifiers, true) || in_array('Meta', $modifiers, true)) {
            // Ctrl+Shift letters are mostly browser commands (tabs, devtools, Unicode
            // input); only the few without a default in Chromium/Firefox stay free.
            $letter = strlen($key) === 1 && ctype_alpha($key);
            $safeLetter = $binding === 'Ctrl+Shift+'.$key && in_array($key, self::SAFE_CTRL_SHIFT_LETTERS, true);
            if (!in_array('Shift', $modifiers, true) || ($letter && !$safeLetter)) {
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
