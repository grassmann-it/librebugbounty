# Synthetischer Vergleich für Writer und Reviewer

Die acht Fälle in `tests/Fixtures/report-benchmark-v1.json` enthalten fiktive Betreiberhinweise mit Status, Kontaktgrund, Fundstelle und Abhilfe. Beide Rollen bekommen dieselben vier deutschen und vier englischen Fälle. Der Reviewer erhält zusätzlich einen festen Entwurf pro Fall. Vier Entwürfe sind freigabefähig und vier enthalten einen vorab festgelegten Fehler. Die erwarteten Urteile und Prüffelder bleiben im lokalen Auswertungsschlüssel.

## Eingaben ohne Anbieteranfrage prüfen

Im Worktree auf demselben Commit wie für den geplanten Lauf ausführen.

```sh
umask 077
ddev exec -d /var/www/html/.worktrees/writer-format-sol 'APP_DEBUG=0 php bin/console app:disclosure:review-probe --synthetic --role=writer --show-input' > writer-input.json
ddev exec -d /var/www/html/.worktrees/writer-format-sol 'APP_DEBUG=0 php bin/console app:disclosure:review-probe --synthetic --role=reviewer --show-input' > reviewer-input.json
```

Mit `--synthetic` stammen sämtliche Modelltexte aus den eingecheckten Fällen und den festgelegten Rollenregeln. Die Vorschau erzeugt die Eingabe vor der Profilauswahl.

## Routen und geplante Kosten prüfen

`--plan` zeigt für die ausgewählten Routen die tarifbasierte Schätzung aller vorgesehenen Erst- und Korrekturversuche. Verwenden lässt sich entweder die Profil-ID mit `--route` oder ein importiertes Modell mit `--model=anbieter=modell`. Die Modellauswahl für den Benchmark wird nur für den jeweiligen Aufruf verwendet.

```sh
ddev exec -d /var/www/html 'APP_DEBUG=0 php bin/console app:disclosure:review-probe --synthetic --role=writer --plan --model=openai=gpt-5.6-terra --model=openai=gpt-6.1-terra --model=openai=gpt-6-luna --model=openai=gpt-5.6-luna --model=openai=gpt-6.2-sol'
ddev exec -d /var/www/html 'APP_DEBUG=0 php bin/console app:disclosure:review-probe --synthetic --role=reviewer --plan --model=zaicoding=glm-5.4 --max-usd=0'
```

Öffentliche Modellkennungen dienen zur Auswahl. Der Plan prüft App-Konfiguration und Tarif, ein aktiver Lauf prüft die Anbieterantwort.

| Anbieter | Modell | Voraussetzung für den Lauf |
| --- | --- | --- |
| OpenAI | `gpt-5.6-terra`, `gpt-6.1-terra`, `gpt-6-luna`, `gpt-5.6-luna`, `gpt-6.2-sol` als Kontrolle | Exakte Tarife in der App. [OpenAI-Modellreferenz](https://developers.openai.com/api/reference/resources/beta/subresources/responses/methods/create/) |
| Z.ai Coding | `glm-5.4` | Das Modell ist als Abo enthalten und der konfigurierte Weg verwendet den Coding-Plan-Endpunkt. [ZCode-Dokumentation](https://zcode.z.ai/en/docs/qa) |
| Command Code | `moonshotai/kimi-k3` in der CLI, `moonshotai/Kimi-K3` in der bisherigen App-Probe | Die exakte importierte API-Kennung und der Modelltarif bestimmen den Probe-Weg. Die Provider-API rechnet gegen Credits ab. [Modellseite](https://commandcode.ai/models/kimi-k3), [Provider-API](https://commandcode.ai/docs/provider) |
| NanoGPT | `moonshotai/kimi-k3` | Kimi K3 steht im PAYG-Katalog. Die Abo-Liste enthält Kimi K2.5, K2.6 und K2.7 Code. Für Abo-Modelle prüft der Adapter vor dem Chat, dass der Schlüssel keine Balance ausgeben darf. [Kimi-K3-Mitteilung](https://nano-gpt.com/blog/kimi-k3-chinese-open-weight-ai), [Abo-Modellliste](https://api.nano-gpt.com/api/subscription/v1/models?detailed=true), [Abrechnung](https://nano-gpt.com/support) |
| Synthetic | `hf:moonshotai/Kimi-K3.1-Pro` im aktuellen Katalog | Für K3.1 Pro ist eine eigene Modellauswahl nötig. Der Anbieter unterstützt PAYG-Fallback per Kontoschalter, dessen Zustand die App auf diesem Weg nicht prüft. Der Benchmark verlangt für einen Lauf eine ausdrücklich tarifierte Route. [Modellkatalog](https://dev.synthetic.new/docs/api/models), [PAYG-Fallback](https://synthetic.new/blog/2025-12-30-glm-minimax) |

## Benchmark ausführen

Nach Freigabe dieselben Modelloptionen je Rolle mit dem genehmigten `--max-usd` verwenden. `--max-usd=0` bleibt technisch abgesicherten Abo-Routen vorbehalten. PAYG-Routen benötigen einen exakten Tarif und ein positives Limit. Eine als gratis deklarierte Route braucht einen technischen Nachweis beim Anbieter. Der Betrag begrenzt die tarifbasierte Vorabschätzung. OpenAI, Anthropic und Command Code unterliegen zusätzlich den jeweiligen Ausgabenlimits der App.

```sh
ddev exec -d /var/www/html 'APP_DEBUG=0 php bin/console app:disclosure:review-probe --synthetic --role=writer --model=openai=gpt-6.2-sol --max-usd=WRITER_LIMIT' > writer-private.jsonl
ddev exec -d /var/www/html 'APP_DEBUG=0 php bin/console app:disclosure:review-probe --synthetic --role=reviewer --model=zaicoding=glm-5.4 --max-usd=0' > reviewer-private.jsonl
```

Jede Route erhält für ihre Rolle dieselbe Anweisung und dieselben Fälle. Die Probe setzt 8.192 Kontext- und 2.048 Ausgabetokens an. Der reguläre Adapter setzt die anbieterspezifische Nachrichtenform und Modelloptionen um. Pro Lauf stehen geprüfte Antworten und Belege für Zustand, Format, Korrektur, Laufzeit, Tokens und Kosten zur Verfügung. `charge_microusd` verwendet die normale Abrechnung, einschließlich 0 bei Inklusivnutzung. `microusd` enthält berechenbare Vergleichskosten. Ein unbekannter Betrag bleibt `null`.

## Verblindete Bewertung mit Astra

Der Export zieht je Rolle und Route eine zufällige Kennung. Er übergibt Astra nur die Fälle und die validierten Antworten mit Kennung. Die Zuordnung und die Rohmetriken bleiben lokal. Vor der Weitergabe die Antworten auf Selbstauskünfte zum Modell prüfen.

```sh
python3 - writer-input.json reviewer-input.json writer-private.jsonl reviewer-private.jsonl <<'PY'
import json
import secrets
import sys
from pathlib import Path

plans = [json.loads(Path(path).read_text()) for path in sys.argv[1:3]]
rows = [json.loads(line) for path in sys.argv[3:] for line in Path(path).read_text().splitlines()]
identities = sorted({(row['role'], row['profile'], row['model']) for row in rows})
aliases = {identity: secrets.token_hex(8) for identity in identities}
blind = []
for row in rows:
    identity = (row['role'], row['profile'], row['model'])
    blind.append(dict(role=row['role'], case=row['case'], code=aliases[identity], answer=row['result']))
blind.sort(key=lambda row: (row['role'], row['case'], row['code']))
with Path('benchmark-blind.json').open('x') as output:
    json.dump({'plans': plans, 'answers': blind}, output, ensure_ascii=False, indent=2)
with Path('benchmark-key.private.json').open('x') as output:
    json.dump([dict(code=code, role=role, profile=profile, model=model)
               for (role, profile, model), code in aliases.items()], output, indent=2)
PY
```

- Writer je Fall bewerten. Prüfen, ob der Betreff kurz und neutral ist, der Einstieg in Ich-Form den Kontaktanlass und die richtige Stelle nennt und der Schluss Rückfragen anbietet. Dazu prüfen, ob der Text die Fakten respektiert und Status, Pfad und Abhilfe dem lokal eingefügten Teil überlässt. Jeder Punkt erhält 0, 1 oder 2 mit einer kurzen Begründung. Fehlende Antworten erhalten 0.
- Reviewer je Fall bewerten. Astra soll den vorgegebenen Entwurf selbst gegen die Fallfakten prüfen und dann Urteil, passende Prüfung und konkrete Korrektur beurteilen. Für freigabefähige Vorlagen zählt auch, ob das Modell unnötige Änderungen verlangt. Die Urteile zusätzlich lokal mit `expected_verdict` abgleichen. Bei korrekturbedürftigen Texten `expected_check` und sinngleiche Fehlerbeschreibung prüfen.
- Pro Rolle und Route die erste formatgültige Antwort, die nach einer Korrektur formatgültige Antwort und strikt unverpacktes JSON getrennt zählen. Eine bereits beim ersten Versuch eindeutig aus einem Wrapper extrahierte Antwort kann das Schema erfüllen. Bei einer abgeschlossenen HTTP-Auswertung mit `state=done` oder `state=missing_context` das vorhandene `result` und `output_format` beachten. Ablehnungen, Limits, Tarif- oder Transportfehler separat erfassen. Ergebnisse je acht Fällen sowie dokumentierte Ausfälle und ganzzahlige Mikro-USD angeben. Die Kennungen erst nach Festschreibung der Astra-Bewertung auflösen.
