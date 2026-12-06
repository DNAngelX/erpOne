# Übergabe für den Frontend-Orchestrator

Die Foundation liefert Infrastruktur und Referenzoberflächen. Der spätere Orchestrator bearbeitet abgegrenzte Funktionen. Die 294 nachgewiesenen Oberflächen gehören zum Inventar. Mit abgeleiteten und unbekannten Einträgen umfasst der geprüfte Stand 307 Seiten. Die Planungsgrundlage ist in [planning-baseline.json](planning-baseline.json) mit SHA-256 je Eingabedatei dokumentiert.

## Eingaben und Entscheidung

| Quelle im Planungsworkspace | Verwendung |
| --- | --- |
| Masterplan-Review, Architektur, Roadmap und Definition of Done | Native API, fachliche Zuständigkeit, Nachweise und Lieferfolge |
| `frontend/modules.json`, `frontend/navigation.json`, `frontend/pages.json` | Fachgrenze, Einstieg, Alias, Rollenbezug und Seitenkriterien |
| `frontend/components.json` | Entscheidungsgrundlage für Komponenten und offene Feld- oder Filtermetadaten |
| `frontend/api-mapping.json`, `frontend/backend-observations.json` | Funktion, Operation, Besitzer, Beleg und Vertragsscope |
| `frontend/coverage.json`, `frontend/unknowns.json` | Evidenzgrenzen, Abdeckung und Abschlusskriterien |
| `frontend/dependencies.json`, `frontend/user-workflows.json` | Lieferwellen, Abhängigkeiten und übergreifende Szenarien |
| `frontend/roadmap.md`, `frontend/backend-handoff*.json`, `frontend/handoffs/*` | Übergabeformat, Review und Übernahmequittungen für Backend-Vorschläge |
| `implementation-queue.json`, `functional-backend-scope.json` | Masterplan-Pakete und fachlicher Nachtrag. Operativen Paketstand beim Backend-Eigner abfragen. |

```sh
npm run plan:inspect -- /pfad/zu/planning settings.system-item-units \
  'settings.system-item-units#einheitenkatalog-suchen'
```

Der lesende Bericht liefert Funktionskriterien, Paketbesitzer, offene Evidenz und den im Plan registrierten Vertragsstand. `review-required` bleibt bis zur Freigabe am tatsächlichen Integrationsstand gesetzt. Eine Handoff-Quittung belegt die Übernahme in die Queue. Der relevante Backend-Commit und seine Tests belegen die fertige Schnittstelle.

## Arbeitspaket

1. Wähle eine stabile Seiten-ID und die zu implementierenden Funktions-IDs. Belege dazu Navigation, Rollen, Mandant, Eingaben, fachlichen Umfang und Abnahmeszenarien. Ungeklärte Funktionen erhalten eine Evidenzaufgabe mit Abschlusskriterium.
2. Prüfe je Funktion Paketbesitzer und harte Voraussetzungen. Dokumentiere Backend-Revision, native Operationen, Berechtigungsquelle und Testnachweis. Ein integrierter Lesekatalog kann getrennt von späterer Pflege aufgenommen werden. Der Währungskatalog dieser Foundation liefert beispielsweise die native Liste. Die inventarisierte Pflege von Systemwährung und Umrechnungsfaktoren bleibt offen.
3. Erfasse im Arbeitsauftrag `pageId`, `functionIds`, `backendRevision`, `nativeOperations`, `ownerPackageIds`, `remainingEvidenceIds`, Prüfpfade und erwartete Ergebnisse. Gib den freigegebenen Umfang auf einem separaten Frontend-Branch und Worktree vor.
4. Implementiere mit den gemeinsamen Komponenten oder einer begründet individuellen Fachoberfläche. Führe Vertragsprüfung, Build, Unit- und Browsertests aus. Prüfe echte Schnittstellen mit synthetischen Testdaten in einem isolierten Backend und lege den geprüften Backend-Stand mit dem Ergebnis ab.
5. Lege zur unabhängigen Abnahme die betroffenen IDs, geänderten Dateien, Testbefehle, Browsernachweise, Ergebnisse und bekannte Abweichungen vor. Übergib vertragsbezogene Lücken über ein eigenes Mapping an den zuständigen Backend-Review. Statusänderung, Annahme der Abweichung und Integration erfolgen im jeweiligen Freigabeprozess.

Navigationscontainer, Alias und ausgeschlossene proprietäre Oberflächen bleiben als Inventarbezüge erhalten. Sie erzeugen keine eigenständige Fachimplementierung. Rohdaten, private Quellen, Altoberflächen und Planungsdumps gehören nicht zum Bundle oder zu den CI-Artefakten.
