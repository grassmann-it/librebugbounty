# Studio-Design in 2.3.0

Diese Unterlagen dokumentieren den UX/UI-Audit, das Studio-Designsystem und den interaktiven Prototyp aus der Entwicklung von 2.3.0. Studio unterstützt die Darstellung in Hell, Dunkel und nach Systemeinstellung.

- [UX/UI-Audit](ux-ui-audit-2026-11-23.md): belegte Probleme, vorhandene Stärken, begrenzte 2.2.1-Kandidaten und priorisierte 2.3.0-Pakete mit Abnahmekriterien.
- [Designsystem](2.3.0-design-system.md): Farbrollen, Typografie, Abstände, Controls, Zustände, Theming und schrittweise Migration. MeowChan dient als gezielt untersuchte Musterreferenz.
- [Interaktiver Prototyp](prototype.html): Review, Inventar und Einstellungen mit synthetischen Daten. Direkt im Browser öffnen; alle Assets sind enthalten, es werden keine externen Ressourcen benötigt. Die Aktionen bleiben lokal in dieser Vorschau.
- [Rollenbasierte Berichtsrunden](2.3.0-ai-report-rounds.md) mit Dry-Run, Queue-Start, Modellkonfiguration und Kostenbelegen.
- [KI-Entwürfe und MCP](2.3.0-ai-email-and-mcp.md): Architektur für wiederverwendbare Schreibprofile, Fallprojektion, direkten API-Zugriff und eine spätere MCP-Anbindung. Der erste Ablauf „E-Mail vorbereiten“ ist separat im [Benutzer- und Konfigurationsleitfaden](../AI_EMAIL.md) beschrieben.
- [Anbieter, Modelle und Empfehlungslinks](2.3.0-ai-providers-and-referrals.md): API-/CLI-Adapter, exakte Modellwahl, Katalogquellen, Fähigkeiten und die Empfehlungslinks des Betreibers. Der [interaktive Anbieter-Prototyp](ai-providers-prototype.html) zeigt den geplanten Einstieg; zusätzliche Anbieter sind dadurch noch nicht in der Anwendung angebunden.
- [PHP-/Frontend-Stack und visuelle KI-Hinweise](2.3.0-stack-and-visual-triage.md): Tailwind, kleine JS-Ergänzungen und Svelte im Vergleich; Composer-Nutzung, optionale Screenshot-Einschätzung und getrennte Anforderungen an einen Browser-Agenten. Die beschriebenen Stack- und KI-Ausbaustufen sind noch nicht umgesetzt.

Alternativ lässt sich der Prototyp lokal aus diesem Verzeichnis öffnen:

```sh
python3 -m http.server 8030 --bind 127.0.0.1 --directory docs/design
```

Dann `http://127.0.0.1:8030/prototype.html` aufrufen. Der Server endet mit Strg+C.

Beim Vergleich zuerst Dark, Light und System wechseln, anschließend Review in voller und halber Fensterbreite sowie auf Mobil betrachten. Die Zustandsauswahl zeigt verfügbare, ausstehende, fehlende und fehlerhafte Belege. Inventarfilter und Einstellungsvalidierung illustrieren gemeinsame Controls. Die Darstellungsauswahl wird nur für diese Vorschau im Browser gespeichert.

Der Prototyp veranschaulicht die Gestaltung, nicht sämtliche fachlichen Abläufe: Er ersetzt weder die produktive Review-Warteschlange noch Belegprüfung, Speichern, PoC oder Nachverfolgung. Die bestehenden Verträge und Tests bleiben Grundlage der späteren Umsetzung. Das Audit unterscheidet Browserbelege, Quellnachweise und noch zu prüfende Designhypothesen ausdrücklich.

## Abnahme Review v2

Review v2 übernimmt den MeowChan-Prüflauf mit großem Beleg, fester Fallspalte, Pfeilkreuz und Zifferntasten für die Befundauswahl. Die [Demo-Messwerte](../../tests/browser/ux-checks.baseline.json) halten Bildhöhe, Schriftgröße und sichtbare Aktionen für 1440 × 900 und 390 × 844 fest.

Auf Basis `5cd851b` zeigten die isolierten Fixtures folgende bereits vorhandene Abweichungen.

| Smoke | Befund auf der Basis |
|---|---|
| `studio-review-focus.cjs` | Der Selektor für den Seitenkopf erwartete ein direktes Kind der Shell. |
| `studio-review.cjs` | Der erste Kartencheck erwartete den Marker im sichtbaren Text bei geschlossenem Inspector. |
| `studio-review-comfort.cjs` | Der Datenbankvergleich nach der Tastaturprüfung meldete eine zusätzliche Bewertung. |
| `studio-review-notices.cjs` | Der Bestandshinweis-Zähler las im geschlossenen Bereich 0 statt 9. |
| Interaktiver Legacy-Ablauf in `run_review.py` | Der Test wartete bei aktiver Vorschau-Queue auf den `reviewed`-Parameter des normalen Speicherns. |
| `studio-case-layout.cjs` | Die Fallseite überschritt die erwartete vertikale Startposition des Bilds. Die separate Prüfung der Review-Ansicht besteht. |

Die ersten fünf Prüfungen bestehen mit Review v2. Die Fallseiten-Abweichung ist auch mit Review v2 reproduzierbar.

## Instrument-Komponentenkatalog

`/dev/components` zeigt die Studio-Partials ausschließlich in der Symfony-Umgebung `dev`. Die Referenzbilder decken Hell und Dunkel bei 1440 und 390 Pixeln ab. [component-catalog.baselines](../../tests/browser/component-catalog.baselines)

Studio verwendet ausgewählte Inline-SVGs aus `lucide-static` 1.72.0. Die [Lucide-Lizenzdatei](../../public/icons/LICENSE-lucide.txt) enthält die ISC-Lizenz sowie den MIT-Hinweis für von Feather abgeleitete Icons.

```sh
ddev exec 'bin/console app:demo:seed --database=/tmp/lbb-demo.sqlite'
ddev exec 'LBB_DEMO_ENV=dev scripts/demo-server.sh /tmp/lbb-demo.sqlite 18765'
```

Der Server lädt die synthetische SQLite-Datei und behält die isolierten Demo-Transporte bei. [Demo-Server](../../scripts/demo-server.sh)

Führe den Vergleich mit Chromium im DDEV-Playwright-Container in einem zweiten Terminal aus.

```sh
docker exec --user "$(id -u):$(id -g)" \
  -e PLAYWRIGHT_WORKER_NODE_MODULES=/var/www/html/playwright-worker/node_modules \
  ddev-librebugbounty-playwright node /var/www/html/tests/browser/component-catalog.cjs http://web:18765
```

Für einen Worktree das DDEV-Arbeitsverzeichnis, den Skriptpfad und den Demo-Port entsprechend setzen. `--write-baseline` aktualisiert die Referenzbilder nach einer beabsichtigten Designänderung. Der Token-Lint prüft `public/css`. Beim Umstellen alter Deklarationen die zugehörigen Vorkommen in `tests/studio-token-exceptions.json` entfernen.
