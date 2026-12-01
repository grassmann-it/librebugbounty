# LibreBugBounty · Designsprache v2 · Migration der Fallseite

Auszug aus dem Astra-Paketregister für UI6 auf `ux/integration`.

| Paket | Abhängigkeit | Umsetzung | Abnahme |
| --- | --- | --- | --- |
| UI6a · Fallkopf, Belege, Verlauf | UI4b, UI3b | `finding.php` und `finding-tabs/` liefern Übersicht, Beleg, Prüfung und Technik. Native `?tab=`-Links und die vorhandenen Anker wählen den Bereich. Der Beleg hat Filmstreifen, Vergleich und Zugang zur interaktiven Prüfung. Cribrum-Befunde und Retest-Verlauf stehen unter Prüfung. Aufnahmediagnose, Rohdaten und der Link zur detaillierten Observation-Diagnostik stehen unter Technik. | Adressierbare Tabs, Browser-Zurück und alte Anker mit und ohne JavaScript prüfen. Fallseite bei 1440 × 900 und 390 × 844 ohne Text unter 12 px. |
| UI6b · Urteil und Gefahr | UI6a, UI3c | Der Inspector bündelt Urteil und Bewertungsgrundlage. Notizen liegen in der Übersicht, Verwerfen und Löschen im Gefahrenbereich unter Technik. Prüfung zeigt die E5-Frist und den deaktivierten KI-Beleg-Check mit Link zu Modelle & Routen. | Verwundbar in Rot und Behoben in Grün. Verwerfen und Löschen verwenden die bestehenden Formulare und Routen. E5-Korrektur verlangt Bestätigung und bleibt im Verlauf sichtbar. |
| UI6c · Meldeweg am Fall | UI6a | Die Übersicht zeigt den vollständigen Status4 und einen Stepper mit dem nächsten offenen Schritt. Kontakte bündelt die Quellen und den Meldeweg. Meldung bündelt Berichtsrunden, E-Mail, Board, Versand, Wiedervorlage und Nachverfolgung. Analyse bindet das vorhandene Befundanalyse-Panel ein. Kompakte Status4-Chips kennzeichnen jede Ebene mit Symbol und Textalternative. | Rückkehr aus dem Fall erhält Review-Durchlauf, Karte, Filter und Beleg. Bei 1440 × 900 bleiben mindestens zwölf Bestandszeilen vollständig sichtbar. |
