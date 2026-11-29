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
    'Only XSS' => 'Nur XSS',
    'Only Information Disclosure' => 'Nur Informationsoffenlegung',
    'nav.review_ready' => 'Bildbereite Fälle: {count}',
    'nav.intake' => 'Erfassen',
    'nav.intake_session_count' => '{count} in dieser Session',
    'nav.intake_today_count' => '{count} heute',
    'inbox.title' => 'Wiedervorlagen',
    'inbox.urgency' => 'Dringlichkeit',
    'inbox.overdue' => 'Überfällig',
    'inbox.today' => 'Heute',
    'inbox.upcoming' => 'Kommend',
    'inbox.undated' => 'Ohne Termin',
    'inbox.all_groups' => 'Alle Termine',
    'inbox.workbasket' => 'Arbeitskorb',
    'inbox.empty' => 'Keine offenen manuellen Wiedervorlagen',
    'inbox.view_all' => 'Alle Wiedervorlagen ansehen',
    'inbox.back' => 'Zu den Wiedervorlagen',
    'inbox.pagination' => 'Seitennavigation der Wiedervorlagen',
    'inbox.page' => 'Seite {page} von {pages}',
    'intake.case' => 'Fall',
    'intake.cases' => 'Fälle',
    'intake.pace_window' => 'Zeitfenster',
    'inventory.batch.scope_legend' => 'Welche ausgewählten Fälle?',
    'inventory.batch.scope_hidden' => '{total} Fälle sind ausgewählt, {hidden} davon sind in dieser Ansicht ausgeblendet.',
    'inventory.batch.scope_visible_only' => '{count} ausgewählte Fälle, alle in dieser Ansicht sichtbar.',
    'inventory.batch.scope_visible' => 'Nur {count} sichtbare',
    'inventory.batch.scope_all' => 'Alle {count} ausgewählten, einschließlich {hidden} ausgeblendeter',
    'inventory.batch.confirm' => '{action} · {count} Fälle',
    'inventory.batch.selection_updated' => '{removed} erfolgreich verarbeitete Fälle aus der Auswahl entfernt, {kept} bleiben ausgewählt',
]);
