# Foundation-Architektur

## Struktur

App/Foundation enthält die HTTP-, Tenancy- und Audit-Verträge. App/Modules/Identity besitzt globale Benutzer, lokale Rollen und Mitgliedschaften sowie die Token-Ausgabe. App/Modules/Reference demonstriert eine eigene Domain-Schicht, mandantengebundene Modelle, Versionierung, Schreibtransaktionen, Audits und einen asynchronen Lesezustand. Mandanten sind eine ERP-Sicherheitsgrenze. Shops, Standorte und historische PlentyONE-IDs erhalten später eigene Identitäten innerhalb dieser Grenze.

Der Modulregistrar verbindet Provider und versionierte Routendateien. Fachanwendungen hängen von ihrem Modul und veröffentlichten Foundation-Verträgen ab. Controller besitzen keine eigenen Zugriffspfade auf die Datenbank. Die Referenzmigration nutzt die von Identity veröffentlichte Mandanten-ID als Fremdschlüssel. Zusammengesetzte Schlüssel verhindern beispielsweise die Zuweisung einer Rolle oder eines Outbox-Eintrags zum falschen Mandanten.

## Zugriff und Verträge

Login akzeptiert eine Zielmandanten-ID und prüft Mitgliedschaft vor der Token-Ausgabe. Ein JSON-Client schickt den Sanctum-Bearer-Token und X-Tenant-ID. Die API vergleicht Token-Bindung, aktuelle Mandantenaktivität, Mitgliedschaft und Berechtigung. Der Querschnitt schützt Tenant-Modelle auch außerhalb von HTTP, indem Zugriff ohne gesetzten Mandanten fehlschlägt. Jobs tragen explizite Mandanten- und Outbox-IDs und setzen den Kontext innerhalb ihrer Bearbeitung. Ein fremder Datensatz wird bei einem berechtigten Suchaufruf wie ein nicht vorhandener behandelt.

OpenAPI dokumentiert die sechs nativen Operationen. Requests und Responses werden anhand tatsächlicher Laravel-Responses getestet. Der Vertrag definiert erlaubte Statusfilter und Sortierungen, ein begrenztes Paging und JSON-Fehler ohne interne Details. Die Request-ID entsteht auf dem Server. Die liveness-Route meldet den API-Prozess, während Compose Datenbankbereitschaft und Migration vor dem API-Start prüft.

## Audit und Queue

Entry, Audit und Outbox werden atomar geschrieben. Der Scheduler reicht nur zuvor festgeschriebene Ereignisse weiter. Der Relay reserviert Zeilen mit einer kurzen Lease in der Datenbank. Ein fehlgeschlagener Broker-Aufruf lässt die Zeile nach Ablauf der Lease wieder verarbeitbar werden. Doppelte Redis-Nachrichten werden durch Zeilensperre und Abschlussmarker im Job idempotent verarbeitet. MariaDB ist die Quelle des Zustands. Redis wird für Cache, Rate Limits und Queue verwendet. Entwicklungscontainer führen API, Worker und Scheduler getrennt aus. Die Referenzprojektion setzt lediglich den Verarbeitungszeitpunkt.

Das lokale Demo-Kommando erzeugt nur synthetische Benutzer mit zufälligem Kennwort. Authentifizierung bleibt eine Foundation und umfasst weder öffentliches Registrieren noch produktives Provisioning oder SSO. Die Entwicklungs-API veröffentlicht standardmäßig auf Loopback. Die lokale Compose-Override-Datei des Proxmox-Gasts veröffentlicht sie zusätzlich auf seiner LAN-IP. Datenbank und Redis bleiben im Compose-Netz.

## Abnahme

Pest prüft Unit-Regeln, Modulgrenzen, registrierte Routen, erlaubte Filter, Token-Lebenszyklus, tenantbezogene Datenbank-Constraints, Rollback und Redis. Redocly prüft den OpenAPI-Vertrag strukturell. OpenSpec beschreibt die fachlichen Foundation-Anforderungen. In CI laufen beide Compose-Profile und ein API-Starttest. Schnelle lokale SQLite-Tests überspringen den Redis-Integrationstest. Das vollständige Testprofil nutzt eine gesonderte MariaDB und Redis-Instanz.
