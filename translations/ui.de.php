<?php

/**
 * German phrases are the source keys of the UI; English is its default. Keeping the
 * source phrases as stable keys makes omissions visible instead of hiding them
 * behind generated identifiers. This includes the shared noVNC panel: new
 * source phrases in ui.en.php automatically remain identical in German.
 *
 * @var array<string, string> $english
 */
$english = require __DIR__.'/ui.en.php';

// Established keys still used by the existing review and statistics templates.
return array_replace(array_combine(array_keys($english), array_keys($english)), [
    'Als verwundbar bewerten' => 'Als bestätigt bewerten',
    'Bei „Vulnerable“ ist das Vormerken vorausgewählt. Du kannst die Auswahl für jeden Fall ändern.' => 'Bestätigte Fälle werden standardmäßig für Kontakt vorgemerkt. Du kannst die Auswahl für jeden Fall ändern.',
    'Hier nach links für Not vulnerable oder nach rechts für Vulnerable wischen.' => 'Nach links wischen für „Behoben“, nach rechts für „Bestätigt“.',
    '„Not vulnerable“ speichert „Behoben“. „Vulnerable“ bestätigt den Befund. {keep}Überspringen lässt den Fall unverändert.' => 'Die Bewertung speichert „Behoben“ oder „Bestätigt“. {keep}Überspringen lässt den Fall unverändert.',
    'Cribrum-Claims nach Zustand' => 'Cribrum-Erkenntnisse nach Zustand',
    'Aktive Fälle · gespeicherte Claim-Zustände · unabhängig vom Zeitraum' => 'Aktive Fälle · Belegstand aus Cribrum · unabhängig vom Zeitraum',
    'Diese Bestandszahlen folgen dem TLD-Filter, nicht dem Aktivitätszeitraum. Die Karten kennzeichnen ihren jeweiligen Zählumfang; jede Gruppe verlinkt genau ihre gezählten Fälle.' => 'Diese Bestandszahlen folgen dem TLD-Filter und sind unabhängig vom Aktivitätszeitraum. Jeder Link öffnet die Fälle, die in seiner Gruppe gezählt werden.',
    'inventory.batch.invalid_request' => 'Wähle eine Sammelaktion und übergib eine Liste von Fall-IDs.',
    'inventory.batch.csrf' => 'Das Formular ist abgelaufen oder ungültig. Bitte lade die Seite neu.',
    'inventory.batch.limit_exceeded' => 'Die maximale Anzahl pro Sammelaktion ist {limit}.',
    'inventory.batch.invalid_id' => 'Die Fall-ID ist ungültig.',
    'inventory.batch.duplicate_id' => 'Dieser Fall ist bereits in der Auswahl.',
    'inventory.batch.not_found' => 'Fall nicht gefunden.',
    'inventory.batch.archived' => 'Dieser Fall wurde verworfen oder ist ein Duplikat.',
    'inventory.batch.already_deferred' => 'Dieser Fall ist bereits zurückgestellt.',
    'inventory.batch.review_protected' => 'Dieser Fall hat ein geschütztes Urteil oder erfordert eine manuelle Prüfung.',
    'inventory.batch.checks_blocked' => 'Prüfungen sind für diesen Fall gesperrt oder die Nachverfolgung ist beendet.',
    'inventory.batch.deferred' => 'Bis zur manuellen Wiederaufnahme zurückgestellt.',
    'inventory.batch.reclassified' => 'Cribrum hat die gespeicherte Beobachtung ausgewertet.',
    'inventory.batch.no_observation' => 'Für die erneute Auswertung liegt keine gespeicherte Beobachtung vor.',
    'inventory.batch.operation_failed' => 'Die Aktion konnte für diesen Fall nicht abgeschlossen werden.',
    'inventory.batch.action_unavailable' => 'Diese Aktion steht für die Sammelverarbeitung nicht zur Verfügung.',
    'inventory.batch.exported' => 'Im Export enthalten.',
    'nav.review_ready' => 'Bildbereite Fälle: {count}',
]);
