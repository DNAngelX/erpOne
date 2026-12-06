# erpOne Frontend

Eigenständiges Vue-Frontend für die native Laravel-API. Die Foundation enthält die Anmeldung mit mandantengebundenem Token, den responsiven Arbeitsbereich, lokale Anzeigeeinstellungen und drei lesende Referenzlisten für Einheiten, Währungen und Rollen.

## Lokal starten

Voraussetzung ist Node.js 24 LTS. Für die Anwendungsrouten braucht der Vite-Proxy einen Laravel-Dienst mit den freigegebenen Operationen in [native-v1.json](contracts/native-v1.json). Der Standard für den lokalen Proxy ist `http://127.0.0.1:8080`. Bei einem anderen Ziel `ERP_API_TARGET` in `.env.local` setzen.

```sh
cd frontend
npm ci
npm run dev
```

Der Browser ruft `/api/v1` über dieselbe Origin auf. Bei einer statischen Bereitstellung leitet der Webserver `/api/v1` an Laravel und Frontend-Direktlinks an `index.html`. Für eine angebundene Umgebung HTTPS verwenden. Der Vite-Preview-Server dient der technischen Vorschau.

## Komponenten-Demo

```sh
VITE_ENABLE_COMPONENT_DEMO=true npm run dev
```

Unter `/design-system` lassen sich Tabelle, Filter, Inline- und Stapelbearbeitung, Formularvalidierung, Entity Picker, Baum, Detailansicht, Audit, Import, Export und Tastaturbedienung prüfen. Sämtliche Demodaten sind synthetisch und bleiben in der Demoroute. Standard-Builds schließen die Demoroute und ihre Daten aus.

## Tests und Standards

```sh
npm run check
npx playwright install chromium
npm run test:e2e -- --workers=2
```

- [Entwicklungsstandards und Vertragstabelle](docs/standards.md)
- [Designsystem und Komponentenübersicht](docs/design-system.md)
- [Übergabe für den Frontend-Orchestrator](docs/orchestrator.md)
- [Versionsnachweis der Planungsquellen und API-Bindungen](docs/planning-baseline.json)
