# ERP-Designsystem

## Gestaltung

Die Oberfläche kombiniert eine dunkelblaue Navigation, eine helle Arbeitsfläche und violette Fokus- und Aktionsfarben. `theme.css` definiert Farb-, Abstands- und Oberflächenvariablen. Tabellen verwenden eine kompakte Dichte und eine optionale komfortable Darstellung. Bei schmalen Viewports bleibt horizontaler Bildlauf auf die Tabelle begrenzt. Navigation, Filter und Dialoge passen sich der verfügbaren Breite an.

Statusanzeigen kombinieren Text und Farbe. Verwende sichtbare Labels, Fokusindikatoren, semantische Tabellenköpfe und explizite Aktionsnamen. Spaltensortierung und Bearbeitung sind mit Tab und Enter erreichbar. Für Checkboxen gilt die Leertaste. Dialoge und Menüs unterstützen Escape. Der Baum verwendet die Pfeiltasten. PrimeVue übernimmt Fokusverwaltung und Menü-, Baum- und Dialog-Interaktionen.

## Komponenten

| Baustein | Zuständigkeit |
| --- | --- |
| `App`, `AsyncState` | Anwendungsrahmen, Direktnavigation, Meldungen, Lade-, Leer- und Fehlerzustände |
| `DataGrid<Row>` | Seitengröße, Seitengrenze, sichtbare Sortierung, Zeilenauswahl je Seite, Zellslots und Inline-Bearbeitung mit Fehleranzeige |
| `ColumnPicker` | Sichtbarkeit und Reihenfolge mit tastaturbedienbaren Schaltern und versionierter lokaler Speicherung |
| `FilterPanel` | Deklarative Eingaben für kombinierte Filter, benannte Ansichten, Wiederaufruf und Rücksetzung. Die Demo zeigt Text, Auswahl und numerische Bereichsgrenzen. |
| `BatchBar`, `BatchResult` | Auswahlumfang, Übergabe an Modulaktion, Gesamtresultat und optionale Wiederholung einzelner Fehler |
| `SettingsPage<Row>`, `SettingsSpec<Row>` | Typisierte Listen für einfache Einstellungen. Das Modul stellt Übersetzungen, Identität, Spalten, erlaubte Sortierung und Ladefunktion bereit. |
| `SchemaForm`, `Field` | Eingabeart und Pflegefelder, Format- und Pflichtprüfung, Werteauswahl, lokalisierte Meldungen, Backend-Feldfehler und Fokus |
| `TreePanel`, `EntityPicker<Entity>` | Tastaturfähiger Baum sowie Suchdialog mit verzögerter Abfrage und Abbruch überholter Suchen |
| `DetailPanel`, `StatusBadge`, `AuditHistory` | Benannte Details, Status und chronologische Audit-Darstellung mit Zeitpunkt, Akteur und optionaler Request-ID |
| `ActionDialog`, `ActionMenu<Row>`, `can` | Dialoge, Menüaktionen und Anzeige anhand expliziter Grants |
| `DataJobDialog` | Importdatei, Endung und Größenlimit, Exportformat und Auswahlumfang, laufender Vorgang und Fehlerzustand |

Für neue Tabellen implementiert das Modul `PageResult<Row>` und konsistente `Column<Row>`-Beschreibungen. Der Adapter legt fest, welche Sortierungen und Filter an den Dienst gesendet werden. Mehrfachauswahl bleibt über Seiten hinweg über IDs erhalten und wird bei einem Wechsel der Filterdomäne zurückgesetzt. Eine serverseitige Massenaktion liefert später ein prüfbares Ergebnis je Entität. `BatchResult` stellt das Ergebnis dar.

Die Demoseite erzeugt 1.280 synthetische Artikel. Ihre Adapter simulieren Sortierung, Filterung, Stapeländerung und Audit lokal. Der Demo-Import prüft die Dateiauswahl. Der Demo-Export erzeugt einen lokalen CSV-Download. Rechte pro Fachobjekt, asynchrone Jobprotokolle, gemeinsam gespeicherte Ansichten und persistentes Audit nutzen später die jeweiligen Backend-Verträge.

## Bewertung für schema-driven Seiten

| Verwendung | Kandidaten und Grenze |
| --- | --- |
| Umgesetzt | Einheiten mit fester Sortierung, Währungskatalog mit Code-Sortierung, Rollenkatalog mit Namenssortierung. Jeweils die belegte Leseoperation mit nativer Paginierung. |
| Weitere passende Referenzlisten | Länder sowie Zahlungsarten können mit den jeweiligen nativen Leseschemata als eigenes, abgegrenztes Paket geprüft werden. Der Anwendungsfall entscheidet über Filter, angezeigte Felder und Rechte. |
| Einfache Pflege als späteres Paket | Einheitennamen, eindeutige Labels oder Stammdatenwerte können ein `SchemaForm` verwenden, sobald Schreibvertrag und Formatregeln freigegeben sind. Wirkungen wie Umrechnungsfaktoren, Zuweisung und Rollenänderung brauchen eine eigene Abnahme. |
| Individuelle Fachoberflächen | Variantenvererbung, Bestellung und Retoure, Lagerbuchung, steuerliche Gültigkeit sowie Flow- und Import-Mapping verwenden passende Komponenten in modulspezifischen Abläufen. |

Spezifikationen sind TypeScript mit statischen Props und Funktionen. Module können einzelne Zellen und Abschnitte über Slots belegen. Die Foundation führt keine generische Ausführungsschicht für beliebige JSON-Oberflächen oder Fachregeln ein.
