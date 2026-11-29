# Designvorbereitung für 2.3.0

Ausgangspunkt ist LibreBugBounty 2.2.0. Diese Unterlagen halten den UX/UI-Audit, die geplante gemeinsame Designsprache und eine interaktive Vorschau fest. Die vollständige Produktumstellung auf Dark/Light/System ist noch nicht implementiert.

- [UX/UI-Audit](ux-ui-audit-2026-11-23.md): belegte Probleme, vorhandene Stärken, begrenzte 2.2.1-Kandidaten und priorisierte 2.3.0-Pakete mit Abnahmekriterien.
- [Designsystem](2.3.0-design-system.md): Farbrollen, Typografie, Abstände, Controls, Zustände, Theming und schrittweise Migration. MeowChan dient als gezielt untersuchte Musterreferenz.
- [PHP-Oberfläche](php-ui-stack.md) dokumentiert die Stack-Entscheidung und mögliche Frontend-Erweiterungen.
- [Interaktiver Prototyp](prototype.html): Review, Inventar und Einstellungen mit synthetischen Daten. Direkt im Browser öffnen; alle Assets sind enthalten, es werden keine externen Ressourcen benötigt. Die Aktionen bleiben lokal in dieser Vorschau.

Alternativ lässt sich der Prototyp lokal aus diesem Verzeichnis öffnen:

```sh
python3 -m http.server 8030 --bind 127.0.0.1 --directory docs/design
```

Dann `http://127.0.0.1:8030/prototype.html` aufrufen. Der Server endet mit Strg+C.

Beim Vergleich zuerst Dark, Light und System wechseln, anschließend Review in voller und halber Fensterbreite sowie auf Mobil betrachten. Die Zustandsauswahl zeigt verfügbare, ausstehende, fehlende und fehlerhafte Belege. Inventarfilter und Einstellungsvalidierung illustrieren gemeinsame Controls. Die Darstellungsauswahl wird nur für diese Vorschau im Browser gespeichert.

Der Prototyp veranschaulicht die Gestaltung, nicht sämtliche fachlichen Abläufe: Er ersetzt weder die produktive Review-Warteschlange noch Belegprüfung, Speichern, PoC oder Nachverfolgung. Die bestehenden Verträge und Tests bleiben Grundlage der späteren Umsetzung. Das Audit unterscheidet Browserbelege, Quellnachweise und noch zu prüfende Designhypothesen ausdrücklich.

Der erste begrenzte Patch ist umgesetzt: **A01 / 221-01** hält Review-Notice-Aktionen und den Entscheidungs-Countdown außerhalb der ausblendbaren Domain-Spalte sichtbar. Er liegt auf `feat/2.2.1` und ist in `feat/2.3.0` übernommen; eine 2.2.1-Veröffentlichung ist damit noch nicht erfolgt. Die übrigen Auditpunkte bleiben priorisierte Aufgaben.

Prüfnachweise für diesen Patch: 20 reale DE/EN-Layoutkombinationen, sechs als solche gekennzeichnete geometrische Stresstests mit zusätzlichen Notice-Aktionen und die vorhandene Claim-Auswahl-Suite bestanden. `tests/browser/run_review_notice.py` führt die neue Regression mit eigener lokaler Fixture aus und ist in der CI registriert. Der Prototyp wurde separat in Dark/Light bei 1440, 960 und 390 Pixeln sowie auf Theme-, Fokus-, Formular- und Zustandswechsel geprüft.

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

`/dev/components` zeigt die Studio-Komponenten in den Symfony-Umgebungen `dev` und `demo`. Der [Browsercheck](../../tests/browser/component-catalog.cjs) prüft den Katalog und die Produktleiste gegen einen lokalen Demo-Server mit synthetischen Daten. Die [Referenzbilder](../../tests/browser/component-catalog.baselines) zeigen den Katalog in Hell und Dunkel bei 1440 und 390 Pixeln.

Der [Token-Lint](../../tests/StudioTokenLintTest.php) prüft die Studio-Stylesheets. Entferne beim Umstellen bestehender CSS-Deklarationen die zugehörigen Einträge aus den [Ausnahmen](../../tests/studio-token-exceptions.json).
