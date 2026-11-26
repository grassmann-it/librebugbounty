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
    'Diese Bestandszahlen folgen dem TLD-Filter, nicht dem Aktivitätszeitraum. Die Karten kennzeichnen ihren jeweiligen Zählumfang; jede Gruppe verlinkt genau ihre gezählten Fälle.' => 'Diese Bestandszahlen folgen dem TLD-Filter und sind unabhängig vom Aktivitätszeitraum. Links zu aktuellen Cribrum-Zuständen öffnen die jeweilige Befundgruppe.',
]);
