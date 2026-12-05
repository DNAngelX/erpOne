# ERP Master Orchestrator

Die Steuerung arbeitet lokal mit SQLite und Git-Worktrees. Sie nutzt den geprüften Masterplan einschließlich Coverage-, API- und Unknowns-Registern, die Laravel Foundation, projektbezogene Agentenregeln und OpenSpec. Die zehn versionierten Skills liegen unter .agents/skills. Der private Originaldump und unbereinigte Systemevidenz werden weder importiert noch in Worker-Worktrees gemountet.

## Installation und erste Prüfung

Vorausgesetzt sind Linux, Python ab 3.11 und Git. Für die spätere Codex-Ausführung kommen eine kompatible Codex CLI, ein eigenes berechtigtes Konto und die vertrauenswürdige Foundation-Toolchain hinzu. Der Simulator benötigt keine Pakete aus PyPI, keine Docker-Dienste und keine Inferenz.

    cd /root/erp-backend
    python3 -m unittest discover -s orchestrator -t . -v
    python3 -m orchestrator demo
    python3 -m orchestrator models
    python3 -m orchestrator provider-limits

Der Demo-Lauf erzeugt ein isoliertes temporäres Git-Repo und eine separate Queue. Er prüft unabhängige Pakete, einen Retry, einen offenen Entscheid und die Freigabe nach Neustart. Die Model-Abfrage verwendet die offizielle Codex-App-Server-Schnittstelle. Ein Modell im Katalog ist noch kein Kontoberechtigungsnachweis. [Codex App Server](https://developers.openai.com/codex/app-server) · [Codex CLI](https://developers.openai.com/codex/noninteractive)

## Projektstatus und Bedienung

Ohne abweichende Optionen liegt die Statusdatenbank unter ~/.local/state/erp-orchestrator/queue.sqlite3. Die globale CLI-Reihenfolge ist python3 -m orchestrator, danach Optionen wie --state, --config und --repo, danach der Unterbefehl. Die geprüften und bereinigten Planungsdateien können zusammen auf einen anderen lokalen Entwicklungsserver kopiert werden. Optional werden aus dem lokalen Positionsprofil ausschließlich Tabellen- und Spaltenpositionsmetadaten importiert.

    python3 -m orchestrator init --plan /root/planning
    python3 -m orchestrator control dry_run
    python3 -m orchestrator status
    python3 -m orchestrator export-plan
    python3 -m orchestrator export-decisions

Der separate Befehl adopt-foundation prüft den vorhandenen Foundation-Commit erneut in isolierter Infrastruktur und erfasst core.foundation, core.api und core.security als getestet. Er startet keine Inferenz. Die übrigen Arbeitspakete bleiben gemäß Masterplan offen.

Init startet im Status stopped. Ein importierter Projektplan ist für das Simulations-Backend zur Ansicht, Planung und Pflege verfügbar. Die separate Demo läuft mit Fixture-Daten. Für einen freigegebenen Pilot startet ein Operator den Koordinator über run --wait und die Bedienoberfläche über dashboard. Beide Prozesse verwenden dieselbe Konfiguration über --config oder ERP_ORCHESTRATOR_CONFIG. Beim systemd-Dienst gehört diese Variable in die geschützte EnvironmentFile. ERP_ORCHESTRATOR_PASSWORD wird im Dashboard-Prozess sicher gesetzt. Die Anmeldung lautet operator. Der Standardzugriff ist http://127.0.0.1:8090. Für direkten LAN-Zugriff erfordert dashboard --host 192.168.11.137 --port 8090 zusätzlich --tls-cert und --tls-key. Bei vorgeschaltetem Proxy setzt ERP_ORCHESTRATOR_ORIGIN die verwendete HTTPS-Origin. Alternativ ist das Loopback-Interface über einen SSH-Tunnel nutzbar.

Auf dem Proxmox-Gast startet `erp-orchestrator.target` den Koordinator, beide Dashboard-Bindings, den Foundation-Stack und die Timer. Die Live-Konfiguration liegt in `/etc/erp-orchestrator/runtime.json`. Sie nutzt die vorhandene ChatGPT-Anmeldung und lässt drei Worker-Slots zu. Der persistente Projektmodus steuert die Auftragsvergabe unabhängig von systemd. Der eingerichtete Projektmodus ist `stopped`.

    systemctl start erp-orchestrator.target
    systemctl start erp-orchestrator-health.service
    journalctl -u erp-orchestrator.service -u erp-orchestrator-health.service
    python3 -m orchestrator --config /etc/erp-orchestrator/runtime.json status

Der lokale Dashboard-Zugriff läuft über `http://127.0.0.1:8090`, der LAN-Zugriff über `https://192.168.11.137:8090`. Das Betreiberkonto heißt `operator`. Passwort, privater TLS-Schlüssel und öffentliches Dashboard-Zertifikat liegen unter `/etc/erp-orchestrator`. Der Client kann dem über SSH bezogenen `dashboard.crt` für den LAN-Zugriff vertrauen. Die Foundation-API bindet auf beiden Schnittstellen an Port 8080.

Der Health-Timer prüft SQLite, die lokale Git-Integrationsreferenz, beide HTTP-Bindings, die Datenbank- und Redis-Dienste, den Laravel-Worker und Scheduler sowie die Codex-Anmeldung und das Kontingent. Der Backup-Timer sichert SQLite täglich im Statusverzeichnis. MariaDB und Redis verwenden persistente Docker-Volumes. Das Release-Gate setzt seine eigene synthetische MariaDB, Redis-Instanz und einen Queue-Worker pro Prüflauf auf. Für eine SQLite-Wiederherstellung muss der Koordinator-Dienst gestoppt sein, damit seine Prozesssperre frei wird.

Control unterstützt start, pause, stop, resume, pilot, dry_run, set_concurrency, worker, priority, pause_task, retry, decision, model, integrate, regression, approve_scope, backup und restore. Stop lässt aktive Tasks auslaufen und setzt die Vergabe und Integration aus. Ein pausierter Pilot behält bei Resume seinen Umfang. Ein explizit gestoppter Worker beendet seinen nächsten Heartbeat und gibt die Aufgabe für die begrenzte Wiederholung frei. Typische Eingaben:

    python3 -m orchestrator control pilot '{"task_id":"fixture.schema"}'
    python3 -m orchestrator control pilot '{"task_ids":["fixture.schema","fixture.independent"]}'
    python3 -m orchestrator control set_concurrency '{"concurrency":2}'
    python3 -m orchestrator control worker '{"worker_id":"worker-1","operation":"pause"}'
    python3 -m orchestrator control decision '{"decision_id":"D-EXAMPLE","operation":"answer","value":"Konkrete geprüfte Antwort"}'
    python3 -m orchestrator control integrate '{"task_id":"fixture.schema"}'
    python3 -m orchestrator control regression '{"task_id":"fixture.schema","reason":"Reproduzierbare Beobachtung"}'
    python3 -m orchestrator backup

Die Dashboard-Aktionen teilen die Datenbank mit der CLI. Bei Webhooks können Betreiber ERP_ORCHESTRATOR_N8N_WEBHOOK und ERP_ORCHESTRATOR_MATTERMOST_WEBHOOK auf autorisierte HTTPS-Ziele setzen und deren Hosts in der Konfiguration freigeben. Die Nutzlast enthält Entscheid-ID und Ereignistyp. Bei Antworten über die Weboberfläche bleibt die Verlaufshistorie in SQLite. Die optionale Zustellung wird im Audit protokolliert. Ein Test versendet keine Nachrichten an echte Empfänger.

Das Dashboard zeigt Modell- und Reasoning-Kombinationen aus dem vom Health Check erfassten Codex-Katalog. Profilregeln, Eskalationsstufen und Overrides werden in SQLite gespeichert und vom Koordinator bei der nächsten Modellauswahl übernommen. Die Ansicht für Testergebnisse liest die aufgezeichneten Foundation-, Kandidaten- und Integrationsprüfungen einschließlich des Git-Commits und der bestandenen Testdateien.

Der Playwright-Test verwendet eine separate SQLite-Queue und ein temporäres Git-Repository. Für einen zusätzlichen Test des laufenden LAN-Dashboards kann `ERP_DASHBOARD_LIVE_URL` gesetzt werden. Dieser Teil liest die Betreiberanmeldung aus der geschützten Gastdatei und führt einen Trockenlauf aus.

    PLAYWRIGHT_MODULE=/pfad/zu/playwright-core node --test orchestrator/test_dashboard_browser.cjs

## Vergabe, Modellwahl und Kostengrenzen

Die ausführbaren Profile richten sich nach Fachrisiko und spezifizierter Abnahme.

| Profil | Ausführung im Live-Backend |
| --- | --- |
| Routine | Betreiberfreigabe pro Paket in `workflow.routine_packages`. Für vollständig spezifizierte native CRUD-Arbeiten ohne Tabellenmigration folgen auf eine kompakte Umsetzung mit OpenSpec und Tests das deterministische Kandidatengate und ein unabhängiger Review. |
| Standard | Reguläre Umsetzung mit deterministischen Tests und unabhängigem Review. Die Evidenzanalyse kann bei explizit freigegebenen Paketen in `workflow.standard_packages` und ohne offene Paketbefunde entfallen. |
| Complex | Abgegrenzte Evidenzanalyse, Umsetzung, deterministische Gates und unabhängiger Review. Dazu gehören die Geo- und VAT-Importe. |
| Critical | Evidenzanalyse und unabhängiger Review bleiben getrennt. Kritische Fundamente, Identität, Finanzverträge und Migrationen verwenden ein stärkeres konfiguriertes Modellprofil. Ein übergroßes Paket kann einen eigenen geprüften Split benötigen. |

Die Konfiguration enthält zunächst leere Freigabelisten und der vollständige ERP-Lauf bleibt gesperrt. Reviews laufen in getrennten Sitzungen auf demselben geprüften Kandidaten. Ein Fehler im Review-Aufruf wiederholt das Review anhand des gespeicherten Kandidaten. Ein fachlicher Befund enthält die Reproduktion und fließt in die nächste Umsetzung ein. Die serielle Integration prüft den Merge erneut.

Der Koordinator erwirbt die exklusive Projektprozesssperre. SQLite sperrt Claims transaktional. Jede Phase besitzt einen Lease-Schlüssel, der durch Heartbeats fortgeschrieben wird. Nach einem Absturz darf ein alter Versuch die neue Aufgabe nicht abschließen. Unter bereiten Aufgaben entscheiden explizite Priorität und Länge des abhängigen Pfads. Ein Pilot mit `task_ids` vergibt ausschließlich die genannten Pakete und weist bereite, unabhängige Pakete getrennten Worker-Sitzungen zu. Nachfolgepakete warten auf integrierte Voraussetzungen. Gemeinsame Änderungen an Verträgen oder Registrierung gehören in ein vorgelagertes Paket oder in eine serielle Zuweisung.

Modellrouting liest den tatsächlich vom lokalen CLI gelieferten Katalog und dessen Reasoning-Stufen. Es klassifiziert anhand der Paketgröße, Fachrisiken und benötigten Fähigkeiten. Konfigurierbare Tier-Familien und Preise beeinflussen die Auswahl. Rollen-, Domain-, Modul-, Task- und Worker-Overrides greifen in dieser Reihenfolge. Explizite Fallbacks oder stärkere verfügbare Modellstufen dienen der Eskalation. Der App-Server meldet je nach Anmeldung das Standardkontingent und seine Rücksetzzeit. Ein ausgeschöpftes Fenster oder ein Rate-Limit-Signal verzögert neue Modellaufrufe. Der Koordinator prüft Reservierungen vor jeder Phase. Prüfe Konto, Preise und Modellzugriff mit einem freigegebenen Pilot vor realer Nutzung.

Die Gastkonfiguration startet Routine mit `gpt-6.1-terra / low`, Standard mit `gpt-6.2-sol / medium`, Complex mit `gpt-6.2-sol / high` und Critical mit `gpt-6.2-astra / high`. Eine explizit fehlgeschlagene Implementierung kann beim direkten Wiederholungsversuch um eine Stufe steigen. Zeit-, Format- und Reviewfehler oder eine offene Entscheidung behalten ihr jeweiliges Phasenprofil. Der Start protokolliert Routinggrund sowie Kontext- und Promptgröße. Pro Paket sind bis zu drei Versuche möglich. Zwei gleiche Fehler in Folge beenden die automatische Wiederholung. Ein getesteter Kandidat bleibt bei einem vorübergehend fehlgeschlagenen Review erhalten. Nach einem Neustart übernimmt eine neue Sitzung den reservierten Auftrag nach Ablauf des Leases.

Jede Phase speichert Modell, Reasoning-Stufe, separate Sitzungs-ID, Zeit, Ergebnis sowie gemeldete Tokenzähler. Auf Linux sind CPU-Zeit und maximaler RSS des Codex-Prozesses optional sichtbar. Nachfolger des Prozesses werden darin nicht bilanziert. Geldwerte entstehen aus konfigurierten Preisen pro Million Tokens und sind Schätzungen. Bei aktivierten Geldgrenzen erfordert der Router eine Rate für das konkrete Modell. Die CLI berichtet normal erst am Turn-Ende. Reservierungen reduzieren Starts bei unzureichendem Budget, ersetzen aber kein hartes Anbieter-Abrechnungslimit. Laufende CLI-Phasen sind zeitlich begrenzt. Ein abgebrochener Prozess kann beim Anbieter bereits nicht gemeldeten Verbrauch ausgelöst haben.

Für Codex gelten im Pilot und im Dauerbetrieb dieselbe Wochenreserve und die gegebenenfalls konfigurierten Geldgrenzen. Standardmäßig reserviert die Queue die letzten 10 Prozent des vom Anbieter gemeldeten Kontingents. Die Einstellung lässt sich dauerhaft im Dashboard ändern. `pilot_limits` kann zusätzlich die Aufrufe und die Zeit ab Start eines einzelnen Pilots begrenzen. Aktive Phasen dürfen abschließen. Die Vorgabe in der Laufzeitvorlage beträgt 12 Aufrufe und 45 Minuten. Gemeldete und gecachte Tokens sowie Aufrufzahlen bleiben als Messwerte sichtbar.

Modellphasen dürfen weiterlaufen, solange Codex neue Arbeitsereignisse meldet. Der Standardwert `phase_idle_seconds` beträgt 1.800 Sekunden. Neue Tool- und Arbeitsergebnisse setzen das Inaktivitätsfenster zurück. Wiederholte Events und Lease-Heartbeats zählen dabei nicht als Fortschritt. Der Operator kann Worker weiterhin stoppen. Test-Gates behalten eigene Zeitgrenzen.

Der Koordinator ermittelt das Wochenfenster anhand der vom Anbieter gemeldeten Dauer von sieben Tagen. Sobald die Reserve erreicht ist, lässt er laufende Phasen auslaufen. Er fragt den Kontingentstand weiter ab und nimmt neue Phasen automatisch wieder auf, wenn die nächste Woche erreicht, ein externer Reset erfasst oder die Reserve entsprechend angepasst wurde. Fehlt ein frischer Wochenwert, wartet die Vergabe auf einen neuen Messwert. Drosselung zählt nicht als Implementierungsfehler. Bereits geprüfte Kandidaten bleiben für den Review erhalten.

## Git, Test-Gates und Release

| Freigabe | Maßstab |
| --- | --- |
| Gate A – Orchestrator Readiness | Isolierte parallele Ausführung, serielles Git, bindende lokale und Remote-Gates, persistente Entscheidungen und Abhängigkeiten, Budgetgrenzen, Wiederaufnahme und Zugriffsschutz. Der Entwicklungsbetrieb verlangt Gate A und eine ausdrückliche Betreiberfreigabe. |
| Gate B – Module Readiness | Implementierung und Nachweise je Funktion. Ein Nachfolger mit Funktionsauflage braucht den verifizierten Coverage-Eintrag und das abgeschlossene Besitzerpaket. Native API, Geschäftsregeln, Datenintegrität und PlentyONE-Parität werden einzeln belegt. |
| Gate C – ERP Production Readiness | Integrale ERP-Abnahme einschließlich Migration, Betrieb, Sicherheit, Cutover und Rückfall. |

Das [ERP-Ruleset](../.github/erp-branch-ruleset.json) schützt `main` mit PR-Pflicht, Update-Pflicht vor dem Merge, aufgelösten Gesprächen und gesperrten Force-Pushes und Löschungen. `ERP contract gate`, `ERP foundation gate` und `ERP orchestrator gate` bleiben als GitHub-Actions-Pflichtchecks bestehen. `ERP independent review gate` erzwingt zusätzlich den unabhängigen KI-Review. Die `workflows`-Regel muss als Quelle den vorab geprüften, exakten Workflow-Commit (`sha`) festlegen. Der Koordinator prüft diese Serverregel. Die menschliche Freigabequote ist null. [GitHub REST API für Rulesets](https://docs.github.com/en/rest/repos/rules)

Der Koordinator prüft den Abschluss der separaten Review-Sitzung und das bestandene Kandidatengate in der lokalen Queue. Er schreibt den Nachweis als strukturierten GitHub-PR-Review-Kommentar. GitHub liefert die Identität des Repository-Inhabers und den Commit des Reviews. Der CI-Check verlangt diese Identität und vergleicht Repository, PR-Nummer, Head, Basis und Nachweis. Auf `main` prüft er den Nachweis gegen die Git-Eltern des Merge-Commits. Worker können ausschließlich Kandidatendateien ändern. Der Koordinator kontrolliert Git-Refs, Schutzdateien, Queue und GitHub-Zugang.

Für ein persönlich verwaltetes Repository verwendet der Koordinator ein auf dieses Repository beschränktes Credential des Repository-Inhabers. Die bestehenden Felder `github.repository` und `github.token_file` bleiben erhalten. Die Datei liegt direkt unter `/etc/erp-orchestrator` und ist nur für den Betreiber lesbar. Für automatisches Publizieren, Review-Kommentar und Merge benötigt das Credential `Contents: Write`, `Pull requests: Write`, `Checks: Read` und `Administration: Read`. GitHub Actions verwendet sein reguläres Lese-Token. Die Rechte zur Änderung des Rulesets gehören zum administrativen Rollout. Die Live-Abnahme setzt voraus, dass GitHub sowohl den geprüften Workflow-Commit als auch die leere Bypass-Liste ausweist.

Bei aktivierter automatischer Integration veröffentlicht der Koordinator den geprüften Commit auf `erp-candidate/<SHA>`, eröffnet oder findet den PR und registriert ihn in der Queue. Er lässt pro Integrationsschleife nur einen Kandidaten zu. Die Merge-Anfrage nennt den exakten erwarteten Head und verwendet `merge`. Die Queue-Zulassung wird unmittelbar beim Versand geprüft und der Versand mit einem Stopp serialisiert. Nach dem Merge prüft der Koordinator alle vier Pflichtchecks auf `main`, Git-Eltern und Merge-Tree. Erst ein bestandenes lokales Integrationsgate auf dem tatsächlichen Merge-Commit gibt abhängige Arbeit frei. Scheitert die lokale Prüfung nach dem Remote-Merge, bleibt der PR zur erneuten Prüfung registriert. Ein Kandidat von einer inzwischen veralteten Basis geht erneut durch Tests und Review. Ein Betreiber kann auch einen bestehenden PR über `control integrate` registrieren.

Nach der Live-Abnahme übernimmt `python3 -m orchestrator adopt-github-baseline --previous SHA --tree TREE` bei gestopptem Koordinatordienst den geschützten Stand in die lokale Integrationsreferenz. Die SHA der bisherigen Basis und der vor der Übernahme geprüfte Tree sind verbindlich. Eine Adoption erteilt keine Startfreigabe.

Der geprüfte **lokale Foundation-Commit** legt die Arbeitsgrundlage für Worktrees fest. Ergebnisse gehen in refs/heads/erp-orchestrator/integration. Diese Branch darf in keinem Worktree ausgecheckt sein. Worker erhalten einzelne getrennte Codex-Sitzungen sowie detached Worktrees. Die Modellwerkzeuge bleiben auf den Workspace beschränkt und verwenden keine Projekt-MCPs oder Netzwerkzugriffe. Der Codex-Prozess selbst verwendet die offizielle konfigurierte Anmeldeschnittstelle.

Die Live-Konfiguration erfordert backend=codex, einen importierten Masterplan, vertrauenswürdige vendor- und node_modules-Verzeichnisse sowie lokal vorhandene Images erp-foundation:dev, mariadb:11.4, redis:7.4-alpine und node:24-bookworm-slim. Die üblichen Foundation-Befehle composer install, npm ci und docker compose build bereiten diese bereit. Vor dem Pilot arbeitet der Operator mit auto_integrate=false und erp_enabled=false. Mit control pilot kann er ein bereites Paket begrenzt starten. Automatische Vollvergabe erfordert eine separate bewusste Änderung von erp_enabled.

Der geprüfte REST-Umfang des Masterplans wird beim Initialisieren einer Projekt-Queue mitgeladen. Vor neuen Zuweisungen übernimmt python3 -m orchestrator apply-rest-scope --plan /root/planning den neuen Umfang. Bereits zugewiesene Pilotpakete behalten ihre laufenden Sitzungen. Worker erhalten bei der nächsten Vergabe native Routen und freigegebene Kompatibilitätsrouten. Das Coverage-Register führt auch die historischen und offenen REST-Befunde für Recherche und spätere Freigaben.

Der Koordinator versiegelt nur erlaubte Pfade. Er schützt Orchestrator, Lockfiles, CI, Foundation-Grenzen, Testguardrails und proprietäres Plugin-System. Ein Kandidat benötigt eine OpenSpec-Änderung und einen synthetischen Test. Geplante native Operationen müssen in OpenAPI stehen, und neue native Operationen brauchen einen Eintrag im Paketplan. Danach laufen statische Prüfungen, Pest, OpenAPI/OpenSpec und eine HTTP-Abnahme mit getrenntem Redis-Worker in isolierter Infrastruktur. Die separate Review-Sitzung prüft den vollständigen Git-Diff und die Testevidenz. Bei einer Ablehnung hält sie Reproduktion und Korrekturbedingung fest. Integration baut auf dem neuesten Stand einen temporären Merge und führt die Gates erneut aus. Eine atomare Git-Referenzaktualisierung und ein persistenter Integrationsintent sichern die Wiederaufnahme.

    python3 -m orchestrator security-audit
    python3 -m orchestrator security-audit --online
    python3 -m orchestrator improvement

Security-Audit meldet auffällige Dateien, Lizenzangaben und optional die Ergebnisse der Paketmanager-Scans. Die feste Gate-Konfiguration verhindert, dass Kandidaten ihre eigenen Regeln absenken. Pattern-Scans können sowohl Fehlalarme als auch übersehene personenbezogene Daten enthalten. Eine Veröffentlichung verlangt zusätzlich Herkunfts- und Lizenzprüfung, Bestätigung der Scanbefunde und menschliche Freigabe. Verbesserungen werden als Vorschläge ausgegeben, nicht als Selbständerung ausgeführt. Änderungen an Skills bleiben normale Git-Änderungen und werden separat mit den Simulator- und Architekturtests bewertet.

## Entscheidungen, Coverage und Wiederherstellung

Erkannte Geschäftsfragen werden mit Belegen, Alternativen, Empfehlung und Auswirkungen gespeichert. Ein bereits beantworteter Fragen-Fingerprint bleibt beantwortet, bis die Evidenz sich ändert oder er korrigiert wird. Die freigegebene Antwort erzeugt eine versionierte fachliche Spezifikationsrevision in SQLite. Der nächste Context Bundle enthält sie. Ein geänderter Kandidat muss die ID in seiner OpenSpec-Änderung belegen. Korrekturen entwerten alte Ausführungsgenerationen und planen Regressionsaufgaben für bereits betroffene Implementierungen.

Der Coverage-Status bleibt von der Implementierungsqueue getrennt. Tabellen, Spaltenpositionen, REST-Operationen, Handbuchseiten, beobachtete Schnittstellen und Geschäftsprozesse werden als eigene Evidenzarten geführt. Menü- und interne API-Belege fehlen initial an Stellen ohne bereinigte Erhebung und bleiben Unknown. Bereinigte Records können über import-observations in den Typen menu, settings-page, internal-api, business-process oder capability gespeichert werden. Jedes Record braucht title und evidence, eine optionale package_id und einen passenden Erhebungsstatus. Nur ein unabhängiger Review mit nachvollziehbarem Contract-Nachweis und einem geänderten Feature-Test kann ein fachliches Registerelement nach Integration zu Verified heben.

Periodische Coverage-Checks erzeugen Review-Aufgaben im explizit gestarteten realen Lauf. Neue Funktionen und additive Graphänderungen gehen in den effektiven Masterplan in SQLite ein. Für einen neuen Modul- oder Domain-Owner bleiben die importierten Pakete bis approve_scope in Wartestellung. Export-plan erzeugt den aktuellen Stand. Überschreibt man die ursprünglichen Planungsdateien extern, stoppt Init beim geänderten Fingerabdruck. Bei exakt passendem bisherigem Plan kann Init im Zustand stopped die fehlenden tabellenbezogenen Unknowns nachtragen. Die Quellen, Aufgabe, Git-Basis und freigegebenen Entscheidungen bestimmen die Revision lokaler Context Bundles. Vor der Implementierung erzeugt eine eigene lesende Sitzung einen wiederverwendbaren Befund mit Quellen und offenen Punkten. Der Backend-Koordinator blockiert Frontend-Pakete bis zur Anbindung eines separaten Zielprojekts mit eigenem Gate.

Backup liefert eine konsistente SQLite-Kopie. Restore erfolgt nach Stop des Koordinators. Bewahre die Git-Integration und Kandidaten-Refs separat im lokalen Git-Backup auf. Stimmen Datenbank und Git-Referenz nach Wiederherstellung nicht überein, pausiert die Integration. Rekonstruiere den Stand zunächst in einer isolierten Kopie. Unbekannte Abrechnungsdaten, fehlende private Verhaltensbelege und Lizenzentscheidungen bleiben offen. Die [Requirements Coverage Matrix](requirements-coverage.json) benennt konkrete Grenzen pro Anforderung.
