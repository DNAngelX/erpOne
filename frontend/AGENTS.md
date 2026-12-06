# ERP-Frontend

- Verwende den [Masterplan-Stand und die Bindungsübersicht](docs/planning-baseline.json) sowie die aktuelle Planung für die betroffenen Funktions-IDs.
- Folge den [Entwicklungsstandards](docs/standards.md), dem [Designsystem](docs/design-system.md) und der [Orchestrator-Übergabe](docs/orchestrator.md).
- Halte Weboberfläche und erlaubte Clientinteraktionen im Frontend. Laravel prüft Fachregeln, Datenintegrität, Mandanten und Berechtigungen.
- Ergänze Fachintegrationen erst am belegten nativen API-Vertrag. Isoliere synthetische Fixtures in Demo und Tests.
- Führe für Änderungen `npm run check` und `npm run test:e2e -- --workers=2` aus. Prüfe neue Fachbindungen zusätzlich an einer isolierten nativen Laufzeit.
