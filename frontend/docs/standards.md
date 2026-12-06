# Verbindliche Frontend-Entwicklungsstandards

## Architektur und Zuständigkeit

- Organisiere Fachoberflächen in `src/features/<fachmodul>`. Lege Router, Session, Anzeigepräferenzen, Query-Konfiguration und i18n in `src/app`. Halte `src/design` frei von Fachmodul-Importen und fachlichen Seiteneffekten.
- Verwende Vue SFCs mit `<script setup lang="ts">`, strikte TypeScript-Prüfung und lesbare Props, Emits und Slots. Halte Dateinamen und technische IDs stabil. Verwende lokale Komponentenregistrierung und lade Seiten über Route-Chunks.
- Verwende Pinia für Sitzungszustand und Anzeigepräferenzen. TanStack Query verwaltet Serverzustand, plant Revalidierung und bricht überholte Lesevorgänge über `AbortSignal` ab. Verwende zusammengesetzte Query-Schlüssel aus bestätigtem Mandant, Benutzer, Ressource und wirksamen Eingaben.
- Laravel entscheidet über Fachregeln, Zugriff, Validierung, Nebenwirkungen, Konsistenz und Audit. Clientvalidierung prüft Bedien- und Eingabeformate und zeigt Laravel-Feldfehler neben den Feldern. Ein UI-Grant ist ein Darstellungshinweis. Jeder Fachaufruf wird serverseitig autorisiert.
- Verwende semantische HTML-Elemente, sichtbare Labels, Fokusindikatoren, benannte Dialoge, bedienbare Zustände und verständliche Statusmeldungen. Alle Oberflächentexte erhalten deutsche und englische Schlüssel. Werte, Datumsformate und Sortierung verwenden den konkret vereinbarten Vertrag.

## Native Verträge

| Operation | Native Route | Umfang | Vertragsnachweis |
| --- | --- | --- | --- |
| `issueToken` | `POST /api/v1/tokens` | E-Mail, Passwort, Mandanten-ID, gebundenes Bearer-Token mit Ablauf | `AuthenticationTest.php` |
| `getCurrentIdentity` | `GET /api/v1/me` | Benutzer-ID und bestätigter Mandant, `identity.me.read` | `CurrentIdentityApiTest.php` |
| `revokeToken` | `DELETE /api/v1/tokens/current` | Server widerruft das aktuelle Token | `AuthenticationTest.php`, `CurrentIdentityApiTest.php` |
| `listUnits` | `GET /api/v1/units` | `settings.units.read`, feste Reihenfolge und Paginierung | `SettingsUnitsApiTest.php` |
| `listGeographyCurrencies` | `GET /api/v1/currencies` | `settings.geo.read`, Seite und Sortierung `code` / `-code` | `SettingsGeoApiTest.php` |
| `listRoles` | `GET /api/v1/roles` | `identity.roles.read`, Rollennamen, Seite und Sortierung `name` / `-name` | `IdentityRolesApiTest.php` |

- Verifiziere vor jeder Erweiterung den nativen OpenAPI-Stand, die Laufzeitroute, Berechtigung und Ein- und Ausgabe am zuständigen Integrationscommit. Ersetze den Snapshot mit dokumentierter Revision und Prüfsumme, führe `npm run api:generate` aus und aktualisiere den Nachweis der aufrufenden Funktionen. `npm run api:check` prüft Snapshot, Typgenerierung und deklarierte API-Verwendung.
- Alle Fachrequests verwenden den typisierten `openapi-fetch`-Client. Module übersetzen UI-Parameter im Adapter in erlaubte HTTP-Parameter. Der native Pfad hat den Präfix `/api/v1`. Verwende strukturierte Fehler und die Request-ID. Fachmutationen erhalten explizite Rückmeldung und Cache-Invalidierung nach Erfolg. Automatische Wiederholung von Schreibvorgängen setzt einen belegten Idempotenzvertrag voraus.
- Behandle `401` als Sitzungsverlust. `403` sperrt die betroffene Oberfläche und erhält die Sitzung. `409` zeigt einen Konflikt, `422` zeigt Feld- oder Aktivitätsfehler und `429` meldet die Begrenzung. Zeige Lade-, Leer-, Ergebnis- und Fehlerzustände. Biete Wiederholung für vorübergehende Ladefehler an. Token, Passwörter und private Nutzlasten gehören weder in Browser-Speicher noch in Logs.
- Halte das Token im Arbeitsspeicher. Ein Reload und ein Mandantenwechsel führen zu einer neuen Anmeldung. Logout, Ablauf und `401` leeren die Sitzungs- und Query-Daten. `X-Tenant-ID` stammt aus dem bestätigten, tokengebundenen Kontext. Der Rollenkatalog gibt Rollen-IDs und Namen zurück. Effektive Grants, verfügbare Mandanten, Token-Erneuerung und gemeinsam gespeicherte Ansichten bleiben an ihre offenen Verträge gebunden.
- Zeige in der Navigation nur implementierte Zielrouten. Ohne kombinierten Grants-Vertrag bleiben ihre Titel Navigationsziele für angemeldete Benutzer. Der tatsächliche Aufruf entscheidet über Zugriff. Schreibaktionen brauchen einen freigegebenen Aktionsvertrag und eine belegte Berechtigungsquelle.

## Komponenten, Daten und Qualität

- Nutze deklarative Spezifikationen für einfache Einstellungen und Stammdaten. Halte Tabellen-, Filter- und Formzustand im Modul, sobald Schritte verknüpft sind oder Fachobjekte eigene Zustandsübergänge haben.
- Beschränke große Tabellen auf belegte Seitengrößen und stabile IDs. Übergib Sortierung, Filter und Paging an den zuständigen Adapter. Bei Mehrfachauswahl ist der Umfang sichtbar. Eine globale Auswahl benötigt einen API-Vertrag, der Ergebnisumfang, Ausnahmen und Wiederholung definiert.
- Speichere nur nicht vertrauliche Präferenzen im Browser. Verwende versionierte Schlüssel. Benutzer- und mandantenbezogene Ansichten erhalten zusätzlich ID und Tabellenkennung im Schlüssel. Die Foundation speichert Sprache und Dichte pro Browser, die Demo nur isolierte Beispielansichten.
- Schreibe Tests für Kerninteraktion, Fehler, eingeschränkte Rollen, Mandantenwechsel und Direktlinks. Führe Playwright auf kompaktem Desktop und Touch-Viewport aus. Bei Importen und großen Stapeln prüfe für die spätere Fachintegration Nebenwirkungen, Teilfehler und Wiederanlauf gegen echte Verträge im isolierten Backend.
- Halte synthetische Fixtures im Demo- oder Testmodul. Dokumentiere Browserprüfungen, die HTTP-Antworten abfangen, getrennt von automatisierten oder manuellen Prüfungen am echten Backend. Die Deployment-CI verwendet Standard-Builds ohne Demo.
- Aktualisiere Abhängigkeiten über `package-lock.json`. TypeScript 5.9 ist der kompatible stabile Stand für `openapi-typescript` 7. Vue I18n referenziert in der veröffentlichten Deklaration einen Typ aus der nächsten Vue-Linie. `skipLibCheck` beschränkt diese Ausnahme auf Bibliotheksdeklarationen. Der Projektcode bleibt strikt geprüft. PrimeVue 4.5.5 und die MIT-Themes der 2er-Linie erfüllen das Open-Source-Ziel des Masterplans. [Lizenzübergang bei PrimeUI](https://primeui.dev/nextchapter)

## Browserprüfung am nativen Backend

Verwende einen Checkout der dokumentierten Backend-Revision und eine frische migrierte SQLite-Datei in einem temporären Verzeichnis. Laravel und Vite laufen für diese Prüfung auf Loopback. Die Seed-Routine prüft die effektive Datenbank und schreibt ausschließlich synthetische Fixtures. Sie setzt einen leeren Teststand voraus.

```sh
export APP_ENV=testing DB_CONNECTION=sqlite
export DB_DATABASE=/absoluter/testpfad/frontend-native-smoke.sqlite
php tests/native/seed.php /pfad/zum/backend-checkout > /absoluter/testpfad/fixture.json
npm run test:native -- http://127.0.0.1:4181 /absoluter/testpfad/fixture.json
```

Der lokale Vite-Proxy auf Port 4181 muss auf den isolierten Laravel-Dienst zeigen. Der Test prüft Anmelden, Identität, Einheiten, Währungssortierung und den Rollenkatalog. Er prüft außerdem Mandantenabweichung, Tokenwiderruf und Rollenverweigerung. Entferne die temporäre SQLite-Datei und das Fixture nach dem Lauf. Die normale GitHub-CI verwendet reproduzierbare Browser-Fixtures und benötigt keine Backend-Zugangsdaten.
