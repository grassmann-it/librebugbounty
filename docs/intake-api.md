# Intake API für Browser-Clients

`POST /api/findings/batch` verwendet dieselben Anmeldedaten und denselben CSRF-Token `finding_create` wie `POST /api/findings`. Sende JSON mit `_token` und der Liste `entries` mit **1 bis 25 Einträgen**. Jeder Eintrag benötigt `url` und eine eigene UUID in `idempotencyKey`. Die optionalen Felder `payload`, `annotate`, `declaredType` und `browserIntake` entsprechen dem Einzel-POST. Mit `browserIntake: true` gilt dieselbe Browsersession wie beim Einzel-POST.

```json
{
  "_token": "<finding_create>",
  "entries": [
    {
      "idempotencyKey": "3afad679-6488-437a-8c73-4153a08507f0",
      "url": "https://example.org/demo",
      "browserIntake": true
    }
  ]
}
```

HTTP 200 enthält `{"results":[...]}` mit genau einem Objekt pro Eingabe in Anfrage-Reihenfolge.

| `outcome` | Rückgabe |
| --- | --- |
| `created` | Neuer Fall mit `finding: {id, url, detailUrl}` und `stored: true`. |
| `duplicate` | Derselbe Finding-Verweis bei einer vorhandenen URL oder bei Replay. `stored` zeigt, ob die ursprüngliche Anfrage für diesen Schlüssel den Fall angelegt hat. |
| `invalid` | `error`, `errorKey` und `errorParameters`. Andere gültige Einträge im Bündel werden gespeichert. Ein inzwischen gelöschter Fall mit noch gültigem Beleg ergibt `invalid` mit `status: 410`. |

Erfolgreiche Einträge können `status` und bei Browser-Zuordnung `intakeSessionId`, `intakeSessionGeneration` und `intakeScopeId` enthalten. Fehlenden `status` kann der Client über `GET /api/findings/status?ids[]=<id>` nachladen.

Schlüssel vor dem ersten Senden dauerhaft ablegen und bei Timeout und HTTP 503 für alle unbestätigten Einträge beibehalten. Bei SQLite-Sperren antworten beide POST-Endpunkte mit **503 und `Retry-After`**. Die Wartezeit aus dem Header einhalten und einen kleinen zufälligen Aufschlag hinzufügen. Bei 404 oder 405 am Batch-Endpunkt mit denselben UUIDs als `Idempotency-Key` einzeln an `POST /api/findings` senden. Einzelantworten behalten HTTP 200/201 und die Outcomes `stored` und `duplicate`.

Belege gelten sieben Tage. Für die Wartung löscht `app:intake:prune-receipts` pro Aufruf bis zu 250 abgelaufene Belege. Die Web-Outbox berücksichtigt `Retry-After` und wiederholt ausstehende Anfragen automatisch innerhalb ihres Wiederholungsfensters. HTTP 410 beim Einzel-POST und `status: 410` pro Batch-Eintrag beenden Wiederholungen für den betreffenden Schlüssel.

`GET /api/findings/{id}/intake-configuration` liest Notiz, Kennzeichen und vermutete Fundart eines bearbeitbaren Falls. `PATCH` erwartet den CSRF-Token `finding_intake_configuration` sowie je geändertem Feld den zuletzt gelesenen Wert in `expectedPrevious`. HTTP 409 signalisiert zwischenzeitliche Änderungen oder einen inzwischen gesperrten Fall.
