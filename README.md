# ERP Backend Foundation

API-First Laravel-Anwendung mit MariaDB, Redis, OpenAPI, Pest, Laravel Boost und OpenSpec. Das technische Referenzmodul zeigt die Schreib- und Zugriffsgrenzen für spätere Fachmodule.

## Start

    docker compose up --build --wait

Die API ist lokal unter http://127.0.0.1:8080/api/v1/health erreichbar. Compose installiert PHP-Abhängigkeiten, erzeugt beim ersten Start den lokalen App-Schlüssel und migriert ausschließlich die Entwicklungsdatenbank. Docker startet API, Datenbank, Cache, Queue-Worker und Scheduler getrennt. ERP_API_PORT kann den veröffentlichten Port ändern. Für den LAN-Zugriff kann eine lokale compose.override.yaml unter services.api.ports die geprüfte Gast-IP mit demselben Port ergänzen.

Opt-in-Demodaten erzeugen:

    docker compose exec -T api php artisan foundation:demo

Der Befehl liefert eine synthetische Tenant-ID sowie E-Mail und ein kurzzeitig zu verwendendes Demo-Kennwort. Die JSON-Werte an POST /api/v1/tokens schicken. Anschließend den Token als Authorization Bearer und die Tenant-ID als X-Tenant-ID an GET oder POST /api/v1/entries senden. DELETE /api/v1/tokens/current widerruft den Token.

## Prüfen

    docker compose run --build --rm tests
    docker compose run --rm tooling

Das Testprofil verwendet eine eigene MariaDB und Redis-Instanz mit ausschließlich synthetischen Daten. Das Tooling prüft OpenAPI und OpenSpec. GitHub Actions führt dieselben Prüfungen und tests/smoke.py gegen die gestarteten Dienste aus. Der HTTP-Smoketest prüft Token, Mandantenschutz und den asynchronen Redis-Worker.

Laravel Boost wird über den laufenden API-Container per MCP gestartet. Die [Architektur](docs/architecture.md) und [Agentenregeln](AGENTS.md) erläutern Mandantenzugriff, Modulschnittstellen und Tests. Der [native API-Vertrag](openapi/v1.json) beschreibt alle Foundation-Routen.

Das historische ERP-Backup ist eine private, schreibgeschützte Referenz außerhalb des Projekts.
