<?php
/** @var int $recheckIntervalDays */
/** @var int $recheckErrorBackoffDays */
/** @var string $helpDialogExample */
$helpHeadingTag = ($helpHeadingTag ?? null) === 'h2' ? 'h2' : 'h3';
?>
<div class="studio-intake-help-content" data-intake-help-content>
  <section class="studio-intake-help-section">
    <<?= $helpHeadingTag ?>><?= $escape($t('URL und Kennzeichen')) ?></<?= $helpHeadingTag ?>>
    <p><?= $escape($t('Füge die vollständige, reproduzierbare URL samt Payload ein. Das Kennzeichen ist der erwartete Dialogtext, zum Beispiel:')) ?> <code data-intake-help-example><?= $escape($helpDialogExample) ?></code></p>
    <p><?= $escape($t('Das Kennzeichen-Feld ergänzt keinen Payload in der URL. Dialoge werden erfasst; das Kennzeichen ist derzeit kein strenger Erfolgsfilter.')) ?></p>
  </section>
  <section class="studio-intake-help-section">
    <<?= $helpHeadingTag ?>><?= $escape($t('Speichern und prüfen')) ?></<?= $helpHeadingTag ?>>
    <p><?= $escape($t('Aus Zwischenablage einfügen sendet gültige URLs sofort.')) ?> <?= $escape($t('Ein Klick auf „Hinzufügen“ liest bei leerem URL-Feld die Zwischenablage.')) ?> <?= $escape($t('Mehrere URLs auf eigene Zeilen setzen.')) ?></p>
    <p><?= $escape($t('Firefox zeigt beim Button jedes Mal ein „Einfügen“-Menü. Ohne Menü: Strg+V mit „Absenden bei Strg+V“ nutzen, oder in about:config dom.events.testing.asyncClipboard auf true setzen (gilt für alle Seiten). Chrome und Chromium fragen nur beim ersten Mal.')) ?></p>
    <p><?= $escape($t('„Hinzufügen“ speichert den Fall lokal im Bestand. Danach wird ein Screenshot im Hintergrund eingereiht. Währenddessen kannst du die nächste URL erfassen.')) ?></p>
    <p><?= $escape($t('Ein gespeicherter Fall ist noch kein Bildbeleg. Wenn der Worker ausfällt oder deaktiviert ist, bleibt der Fall erhalten; der Screenshot-Status zeigt, ob ein Bild verfügbar ist.')) ?></p>
    <p><?= $escape($t('Danach sichtest du den Beleg manuell im Review. Es wird keine Meldung an die Website versendet; ein Screenshot-Auftrag kann später einen Browseraufruf auslösen.')) ?></p>
    <p><?= $escape($t('Jede erfolgreiche URL-Erfassung hält die Session aktiv. Nach 2 Std. 30 Min. ohne Erfassung beginnt mit der nächsten URL eine neue Session. Öffnen und Review verlängern sie nicht.')) ?></p>
  </section>
  <section class="studio-intake-help-section">
    <<?= $helpHeadingTag ?>><?= $escape($t('Doppelte URLs')) ?></<?= $helpHeadingTag ?>>
    <p><?= $escape($t('Exakt dieselbe URL führt zum vorhandenen Fall. Sein Kennzeichen, seine Notiz, Belege und Entscheidungen bleiben unverändert; es entsteht kein neuer Fall oder neues Urteil.')) ?></p>
    <p><?= $escape($t('Andere Parameter, Payloads oder Kodierungen können eigene Fälle für dieselbe Lücke erzeugen.')) ?></p>
  </section>
  <section class="studio-intake-help-section">
    <<?= $helpHeadingTag ?>><?= $escape($t('Automatische Rechecks')) ?></<?= $helpHeadingTag ?>>
    <p><?= $escape($t('Aktuell werden Rechecks nach {interval} Tagen fällig, nach technischen Fehlern nach {backoff} Tagen. Der tatsächliche Start hängt von der Warteschlange ab.', ['interval' => $recheckIntervalDays, 'backoff' => $recheckErrorBackoffDays])) ?></p>
    <p><?= $escape($t('Während manueller Prüfung oder einer Prüfsperre pausieren Rechecks. Behobene und verworfene Fälle sind ausgeschlossen.')) ?> <a href="/settings#settings-recheck-interval"><?= $escape($t('Intervalle in den Einstellungen ändern')) ?></a></p>
  </section>
</div>
