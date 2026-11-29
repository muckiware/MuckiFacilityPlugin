# Konzept: Ungueltige Datenbankobjekte beim DB-Dump

Design-Dokument, 29.11.2026. Plugin `muckiware/facility-plugin` (aktuell `v0.12.0`).

## Ziel-Umgebung

- Shopware: `~6.6.10.14 || ~6.7.6` (DBAL 3 und 4), keine getrennten Branches
- PHP: 8.3 – 8.5
- Datenbank: MySQL 8.0 / 8.4 und MariaDB 10.6+ (Server **und** Client-Binary `mysqldump` / `mariadb-dump`
  koennen in beliebiger Kombination vorkommen)
- `spatie/db-dumper` 3.8.x (im Projekt installiert: 3.8.3)
- Einsatz: beliebige Shop-Datenbanken, ueber MuckiSafe shopuebergreifend

## Anforderung

### Ausloeser

In muckidrive scheitert jeder DB-Dump mit

```
mysqldump: Couldn't execute 'SHOW FIELDS FROM `frontend`': View 'db.frontend' references invalid
table(s) or column(s) or function(s) or definer/invoker of view lack rights to use them (1356)
```

Der View `frontend` (`SELECT * FROM sales_channel`) verweist auf Spalten, die eine spaetere Migration
entfernt hat. mysqldump bricht mit Exit-Code 2 ab, das Backup laeuft (Standardverbindung) ohne Datenbank
weiter. In Check und Run steht nur `mysqldump: Couldn't execute 'SH` — der Rest ist abgeschnitten.

### Fachliche Anforderungen

1. **Die Datenbank wird nie veraendert.** Kein `DROP`, `CREATE OR REPLACE`, kein `ALTER`, keine
   Sperren ausser denen von mysqldump selbst. Das Plugin liest nur.
2. **Datenfehler bleiben harte Fehler.** Kann eine Tabelle nicht gelesen werden (defekter Tablespace,
   fehlende Rechte auf Daten, Verbindungsabbruch), ist der Dump unbrauchbar und scheitert wie heute.
3. **Ungueltige Views verhindern nicht mehr das Sichern der Daten.** Ein View enthaelt keine Daten.
   Ist er ungueltig, wird er uebersprungen, der Rest der Datenbank vollstaendig gesichert.
4. **Nichts geht verloren.** Die Definition jedes uebersprungenen Objekts wird neben dem Dump im
   Snapshot abgelegt.
5. **Nichts wird verschwiegen.** Ein Dump mit uebersprungenen Objekten ist weder "Erfolg" noch
   "Fehler", sondern ein eigener Zustand **"Dump vollstaendig mit Warnung"** — sichtbar in Check, Lauf,
   Admin-Benachrichtigung und als Flow-Builder-Trigger.
6. **Gesunde Datenbanken bleiben unberuehrt.** Ohne ungueltige Objekte ist der mysqldump-Aufruf
   byte-identisch zu heute, das Dump-Format aendert sich nicht.
7. **Fehlermeldungen sind lesbar.** Gespeichert wird die Ursache aus mysqldump, nicht der Kopftext
   von spatie.
8. **Abwaertskompatibel** fuer Plugins, die ueber `ResolveDatabaseConnectionEvent` eigene Dumper
   (`DatabaseDumperInterface`) mitbringen.

### Abgrenzung

- Ein ungueltiger View laesst sich **grundsaetzlich nicht wiederherstellen**: `CREATE VIEW` prueft die
  referenzierten Spalten beim Anlegen. Ziel ist daher nicht, ihn "mitzunehmen", sondern seine
  Definition aufzubewahren und alles andere korrekt zu sichern.
- Das Entfernen der Views in muckidrive ist ein eigenes Thema (muckiware/core, muckiware/master).
- Kein eigener PHP-Dumper — mysqldump bleibt das Werkzeug.

## Technischer Ansatz

### Gewaehlter Loesungsweg: Preflight → strenger Dump → Begleitdatei

```
Runner ──inspect()──► MysqlDatabaseDumper ──(nur lesend)──► information_schema / SHOW COLUMNS / SHOW CREATE VIEW
   │                         │
   │                         └─► DatabaseInspection { dumpableTables, skippedObjects[] }
   │
   ├─dumpInspected()──► mysqldump (Exit != 0 bleibt Fehler)
   │                    ungueltige Views per ignore-table in der Optionsdatei, nicht im Shell-String
   │
   ├─SkippedObjectsWriter ──► <dump>.skipped-objects.sql  (alles auskommentiert)
   │
   └─getDumpWarnings() ──► Services\Backup ──► gelber Check, Lauf mit Warnung,
                                               DatabaseDumpIncompleteEvent, Admin-Benachrichtigung
```

1. **Preflight (nur lesend).** Vor dem Dump liest der Dumper die Objektliste aus
   `information_schema.TABLES` und prueft jeden View mit genau der Abfrage, an der mysqldump scheitert:
   `SHOW COLUMNS FROM \`<db>\`.\`<view>\``. Damit ist das Kriterium identisch zu mysqldump, und es
   werden keine Daten gelesen (anders als `SELECT * … LIMIT 0`, das bei `ALGORITHM=TEMPTABLE` den
   View materialisieren kann).
2. **Uebersprungen** werden nur Views mit Fehlercode
   - `1356` (`ER_VIEW_INVALID`): verweist auf fehlende Spalten, Tabellen oder Funktionen
   - `1449` (`ER_NO_SUCH_USER`): DEFINER existiert nicht (typisch nach Hosterwechsel)

   Alle anderen Fehler (z. B. `1142` fehlendes `SHOW VIEW`-Recht) werden **nicht** uebersprungen: das
   ist ein Konfigurationsproblem, kein kaputtes Objekt. Der Dump laeuft dann wie heute und scheitert mit
   klarer Meldung.
3. **Strenger Dump.** mysqldump laeuft unveraendert. Neu ist nur je uebersprungenem View eine Zeile
   `ignore-table = <db>.<view>` in der **mysqldump-Optionsdatei** (siehe unten). Exit-Code ≠ 0 bleibt
   Fehler, `checkIfDumpWasSuccessFul()` unveraendert.
4. **Begleitdatei.** Je uebersprungenem View: Fehlercode, Grund und die Definition aus
   `SHOW CREATE VIEW` (funktioniert auch bei ungueltigen Views; nachgewiesen durch den `--force`-Test,
   dort schreibt mysqldump sie als Kommentar). Jede Zeile beginnt mit `-- `, ein versehentlicher
   Import ist damit wirkungslos.
5. **Warnzustand.** Die Runner melden die uebersprungenen Objekte strukturiert an `Services\Backup`,
   analog zu `DumpFailureAwareInterface`.

### Abweichungen vom ersten Entwurf (Begruendung)

| Entwurf | Jetzt | Grund |
|---|---|---|
| `--ignore-table` ueber spatie `excludeTables()`, Namen per `DbIdentifier` | `ignore-table` in der Optionsdatei (`[mysqldump]`-Gruppe) | spatie setzt `--ignore-table={$db}.{$table}` **unquotiert** in den Shell-String (`MySql.php:282`). `DbIdentifier` erlaubt `$`, ein View `a$HOME` wuerde von der Shell expandiert und der falsche Name ignoriert. View-Namen mit `-` o. ae. waeren gar nicht ausschliessbar. Die Optionsdatei geht nie durch die Shell. |
| `SELECT * FROM v LIMIT 0` | `SHOW COLUMNS FROM v` | identisch zum mysqldump-Kriterium, liest keine Daten |
| `getLastDumpReport()` am Dumper (zustandsbehaftet) | `inspect()` + `dumpInspected()` mit explizitem Rueckgabewert | kein versteckter Zustand; `CompleteFilesRunner` braucht die Inspektion einmal fuer N Dumps |

### Verworfene Alternativen

- **`--force` und Exit-Code 2 akzeptieren:** verschluckt auch Datenfehler. Ein Filter auf erlaubte
  stderr-Muster haengt an mysqldump-Variante, Version und Sprache — fuer ein Tool in fremden
  Umgebungen zu fragil.
- **Views generell nicht dumpen:** aendert das Dump-Format fuer alle, auch gesunde Datenbanken; der
  Restore braeuchte zwei Importe in fester Reihenfolge.
- **Feste Ausnahmeliste je Datenbank:** Handpflege, nicht allgemein.
- **Nur Basistabellen (`TABLE_TYPE = 'BASE TABLE'`):** auf MariaDB fielen damit auch `SEQUENCE` und
  `SYSTEM VERSIONED` weg. Der Preflight behandelt deshalb **nur** `VIEW` gesondert, alle anderen Typen
  bleiben wie bisher im Dump.

## Komponenten

### Entities

Keine DAL-Entities, keine Schemaaenderung. Neue Plain-PHP-Structs in `src/Entity/`:

- **`SkippedDatabaseObject`**
  - Felder: `type` (`string`, vorerst nur `view`), `name`, `errorCode` (`int`), `reason` (Meldung des
    Servers, passwortmaskiert), `definition` (`?string`, aus `SHOW CREATE VIEW`, `null` wenn nicht lesbar)
  - `toArray()` ohne `definition` fuer Event-/Flow-Daten
- **`DatabaseInspection`**
  - Felder: `databaseName`, `dumpableTables` (`array<int, string>`: Tabellen **und** gueltige Views,
    Reihenfolge wie `SHOW TABLES`), `skippedObjects` (`array<int, SkippedDatabaseObject>`)
  - `hasSkippedObjects()`, `getSkippedNames()`
- **`DumpReport`**
  - Felder: `skippedObjects`, `companionFile` (`?string`, Pfad der Begleitdatei)
  - Rueckgabe von `dumpInspected()`; ein leerer Report bedeutet "Dump ohne Abweichung"

### Interfaces

- **`Backup\Database\InspectingDatabaseDumperInterface extends DatabaseDumperInterface`** (neu, optional)
  ```php
  /** Rein lesend. @throws DatabaseBackupFailedException */
  public function inspect(ResolvedDatabaseConnection $connection): DatabaseInspection;

  /**
   * Wie dump(), schliesst aber die in $inspection uebersprungenen Objekte aus.
   * @param array<int, string> $tables leer = alle dumpableTables
   * @throws DatabaseBackupFailedException
   */
  public function dumpInspected(
      ResolvedDatabaseConnection $connection,
      string $dumpFile,
      DatabaseInspection $inspection,
      array $tables = []
  ): DumpReport;
  ```
  `DatabaseDumperInterface` bleibt **unveraendert**. Runner pruefen per `instanceof`; fremde Dumper
  laufen ueber den bisherigen `dump()`-Weg weiter.
- **`Backup\Database\DumpWarningAwareInterface`** (neu, analog `DumpFailureAwareInterface`)
  ```php
  /** @return array<int, SkippedDatabaseObject> Objekte des letzten createBackupData()-Laufs */
  public function getDumpWarnings(): array;
  ```

### Services

- **`Backup\Database\MysqlObjectInspector`** (neu)
  - Zweck: Preflight fuer MySQL/MariaDB
  - Dependencies: keine (bekommt die DBAL-`Connection` als Parameter), `LoggerInterface`
  - Methoden:
    - `inspect(Connection $dbal, string $databaseName, bool $skipInvalidViews): DatabaseInspection`
    - `isSkippableError(\Throwable $e): bool` — `1356`, `1449`; Code ueber
      `Doctrine\DBAL\Exception\DriverException::getCode()` (DBAL 3 und 4)
    - `quoteIdentifier(string $name): string` — Backticks, `` ` `` verdoppelt; unabhaengig von
      DBAL-Versionen (`quoteIdentifier()`/`quoteSingleIdentifier()` unterscheiden sich zwischen 3 und 4)
  - Abfragen (alle mit gebundenem Parameter fuer das Schema):
    - `SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME`
    - je View: `SHOW COLUMNS FROM <db>.<view>`, bei Fehler `SHOW CREATE VIEW <db>.<view>`
  - `skipInvalidViews = false`: es wird nichts uebersprungen, Inspection = alle Objekte (heutiges Verhalten)
  - Views, die auf einen ungueltigen View aufbauen, liefern selbst `1356` und werden automatisch mit
    uebersprungen.

- **`Backup\Database\MysqlDatabaseDumper`** (geaendert, implementiert jetzt
  `InspectingDatabaseDumperInterface`)
  - neue Dependency: `MysqlObjectInspector`
  - `inspect()`: Standardverbindung ueber die Shopware-Systemverbindung aus `CoreDatabase` (neuer Getter
    `getConnection()`), eigene Verbindung ueber das bestehende `withConnection()`
  - `dumpInspected()`: wie `dump()`, zusaetzlich `ignore-table`-Eintraege; `dump()` ruft intern
    `dumpInspected()` mit einer leeren Inspection auf (unveraendertes Verhalten)
  - `listTables()`: unveraendert (Interface-Vertrag), wird von den eigenen Runnern nicht mehr genutzt
  - `createDumper()` liefert **`MuwaMySql`** (siehe unten)
  - **Diagnose:** `runDump()` faengt `DumpFailed` selbst ab und baut die Meldung aus
    `$process->getExitCode()` und `$process->getErrorOutput()` (Zeilen mit `[Warning]` entfernt, auf
    eine Zeile normalisiert):
    `Dump failed: mysqldump exit code 2: Couldn't execute 'SHOW FIELDS FROM …' (1356)`.
    Die Faelle "Datei nicht erstellt" / "Datei leer" behalten ihre spatie-Texte.

- **`Backup\Database\MuwaMySql extends Spatie\DbDumper\Databases\MySql`** (neu)
  - `setIgnoredObjects(string $databaseName, array $names): static`
  - ueberschreibt `getContentsOfCredentialsFile()`: haengt an den `[client]`-Block von spatie einen
    Block an
    ```ini
    [mysqldump]
    ignore-table = "db.frontend"
    ignore-table = "db.frontend_translation"
    ```
  - Namen mit Zeilenumbruch, NUL oder `"` werden abgelehnt (dann kein Skip, Dump scheitert streng mit
    Meldung "invalid view <name> cannot be excluded safely"); sonst ist jeder Name moeglich
  - Die Datei ist die bestehende `tmpfile()`-Credentials-Datei, wird also wie heute sofort geloescht

- **`Backup\Database\SkippedObjectsWriter`** (neu)
  - Zweck: Begleitdatei schreiben
  - Methode: `write(string $dumpFile, DatabaseInspection $inspection): ?string` — `null` ohne
    uebersprungene Objekte
  - Dateiname: `<dump ohne .backup.sql>.skipped-objects.sql`; beim `CompleteFilesRunner`
    `<timestamp>_<db>.skipped-objects.sql` im Unterordner
  - Inhalt: Kopf (Datenbank, Zeitpunkt, Hinweis "nicht importierbar, Definitionen zur manuellen
    Wiederherstellung"), je Objekt Typ, Name, Fehlercode, Grund, Definition — **jede Zeile** mit `-- `
  - wird nicht komprimiert (klein, direkt lesbar)

- **`Backup\Database\CompleteFileRunner`** (geaendert, implementiert `DumpWarningAwareInterface`)
  - Dumper mit `InspectingDatabaseDumperInterface`: `inspect()` → `dumpInspected()` → Writer;
    `dumpWarnings = skippedObjects`
  - sonst: `dump()` wie heute

- **`Backup\Database\CompleteFilesRunner`** (geaendert, implementiert `DumpWarningAwareInterface`)
  - holt die Tabellenliste aus `inspect()->getDumpableTables()` statt `listTables()` (heute liefert
    `SHOW TABLES` auch ungueltige Views, jeder davon waere ein eigener Dump-Fehler)
  - eine Begleitdatei pro Lauf, nicht pro Tabelle
  - leere Liste bleibt Dump-Fehler (bestehende Regel)

- **`Services\Backup`** (geaendert)
  - `startBackupRunner()`: liest zusaetzlich `getDumpWarnings()`; ruft `handleDumpWarnings()` auf, wenn
    keine Dump-Fehler vorliegen (Fehler gewinnt)
  - `handleDumpWarnings()`: setzt `$this->dumpWarning`, dispatcht `DatabaseDumpIncompleteEvent`
    (Listener-Fehler werden geloggt, aendern den Lauf nicht), danach wie gehabt
    `AfterDatabaseDumpCreatedEvent` — der Dump **ist** erstellt
  - neue Konstante `DUMP_INCOMPLETE_PREFIX = 'database dump incomplete: '`
  - Status-Text: `database dump incomplete: skipped 1 invalid view: frontend (1356)`, bei mehreren
    `skipped 3 invalid views: a, b, c (+2)`, max. `CHECK_FAILED_MAX_LENGTH`. **Darf weder "error" noch
    "fail" enthalten** (sonst faerbt das Admin rot).
  - `saveDumpFailureCheck()` → `saveDumpStatusCheck()`: speichert Fehler **oder** Warnung, +1 ms wie heute
  - neuer Getter `getDumpWarning(): ?string`
  - Mirror unveraendert: die Mirror-Message bekommt weiter die restic-Check-Id

- **`Schedule\BackupExecution`** (geaendert)
  - nach `getDumpFailure()` zusaetzlich `getDumpWarning()`: Lauf `SUCCEEDED`, `error` = Warntext,
    Benachrichtigung `warning` mit neuem Snippet `notification.backupDumpIncomplete`

- **`Services\RestoreDirectoryBrowser`** (geaendert)
  - neue Konstante `COMPANION_FILE_SUFFIXES = ['.skipped-objects.sql']`, `downloadable` und
    `resolveDownloadFile()` akzeptieren sie zusaetzlich; `delete` ebenso

- **`Services\Settings`** / `SettingsInterface` (geaendert)
  - `isSkipInvalidViewsEnabled(): bool` — nie gespeichert (`null`) = `true`

### Events

- Zu nutzende Events: `AfterDatabaseDumpCreatedEvent` (weiterhin auch bei Warnung), Shopware
  `BusinessEventCollectorEvent` (Registrierung wie bei den bestehenden Flow-Events)
- Eigene Events:
  - **`DatabaseDumpIncompleteEvent`** — `mucki_facility.database_dump.incomplete`,
    `FlowEventAware`, `MailAware`, `ScalarValuesAware` (Aufbau wie `DatabaseDumpFailedEvent`)
    - Daten: `backupRepositoryId`, `backupRepositoryName`, `skippedCount` (int),
      `skippedObjects` (string, z. B. `view frontend (1356)` je Zeile), `message`
    - keine Definitionen, keine Zugangsdaten

### Subscriber

- **`RepositoryUploadBusinessEventSubscriber`** (geaendert): `DatabaseDumpIncompleteEvent` in die Liste
  der Flow-Events aufnehmen
- **`MysqlDatabaseConnectionSubscriber`**: unveraendert (die Einstellung liest der Dumper selbst aus
  `SettingsInterface`, damit greift sie auch fuer fremd aufgeloeste MySQL-Verbindungen)

### Commands

- Keine neuen. `muckiware:db:dump` (`createDump()`) profitiert automatisch und gibt die Warnung auf der
  CLI aus.
- Optional (nicht Teil dieses Konzepts): `muckiware:db:inspect` — nur Preflight-Ergebnis anzeigen.

### Storefront

Nicht relevant.

### Administration

- **Check-Faerbung** in `page/muwa-backup-repository-list/index.js` und
  `component/muwa-backup-status-dashboard-widget/index.js`: neues Muster
  `CHECK_STATUS_WARNING_PATTERN = /^database dump incomplete/i` → Variante `warning` (vor dem
  Error-Muster pruefen). Auf der Detailseite (Tab Repository-Status) ebenso, falls dort gefaerbt wird.
- **Restore-Baum** (`muwa-restore-directory-tree`): Begleitdatei herunterladbar, kein Umbau noetig
  (nutzt `downloadable`)
- **Plugin-Konfiguration**: neues Feld `skipInvalidViews` mit Hilfetext
- **Snippets** (de-DE / en-GB):
  - `notification.backupDumpIncomplete`: "Backup „{name}“ abgeschlossen, ungültige Datenbankobjekte
    wurden übersprungen: {warning}"
  - Flow-Builder-Triggername fuer `mucki_facility.database_dump.incomplete`
- Build ueber die Plugin-Pipeline, `public/administration` neu erzeugen

## Migrations

Keine. `check_status` (`varchar(255)`) und `muwa_backup_run.error` reichen: der Status-Text ist auf
`CHECK_FAILED_MAX_LENGTH` (200) begrenzt, und durch die neue Diagnose steht die Ursache am Anfang statt
hinter dem spatie-Kopftext.

## Konfiguration

| Feld (`config.xml`) | Typ | Default | Bedeutung |
|---|---|---|---|
| `skipInvalidViews` | bool | `true` | Ungueltige Views (1356/1449) ueberspringen, Definition in Begleitdatei, Dump mit Warnung. `false` = heutiges Verhalten (Dump scheitert). Gilt fuer Standard- **und** eigene Verbindungen. |

- `ConfigPath::CONFIG_PATH_SKIP_INVALID_VIEWS = 'MuckiFacilityPlugin.config.skipInvalidViews'`
- `failOnDumpError` bleibt unveraendert: es betrifft nur echte Dump-Fehler, nicht Warnungen.

## Tests

Unit (`phpunit.unit.xml` ergaenzen):

- `MysqlObjectInspectorTest`: gueltiger View, 1356, 1449, 1142 (nicht ueberspringen),
  `skipInvalidViews=false`, MariaDB-Typen `SEQUENCE` / `SYSTEM VERSIONED` bleiben dumpbar, Namen mit
  Backtick werden korrekt quotiert, `SHOW CREATE VIEW` scheitert → `definition = null`
- `MuwaMySqlTest`: Optionsdatei mit `[client]` unveraendert + `[mysqldump]`-Block, ohne Objekte kein
  Block (byte-identisch), Namen mit Zeilenumbruch / NUL / `"` abgelehnt
- `SkippedObjectsWriterTest`: jede nicht leere Zeile beginnt mit `-- `, Dateiname, kein Schreiben ohne
  Objekte
- `MysqlDatabaseDumperTest`: Diagnose-Meldung aus stderr, Passwortmaskierung bleibt
- `CompleteFileRunnerTest` / `CompleteFilesRunnerTest`: Inspection-Weg, Fallback fuer Dumper ohne neues
  Interface, eine Begleitdatei pro Lauf
- `BackupTest`: Warnung → Check mit Prefix, `DatabaseDumpIncompleteEvent`, kein
  `DatabaseDumpFailedEvent`; Fehler + Warnung → Fehler gewinnt; Listener-Exception aendert nichts
- `BackupExecutionTest` / `BackupNotificationAdministrationTest`: Lauf `SUCCEEDED` mit Warntext,
  Benachrichtigung `warning`
- `DatabaseDumpIncompleteEventTest`, `RepositoryUploadBusinessEventSubscriberTest`
- `RestoreDirectoryBrowser`-Tests: Begleitdatei downloadable, andere `.sql` weiterhin nicht
- Admin-Tests: Faerbung `warning` fuer den neuen Prefix in Liste und Widget

Manuell (ddev, muckidrive — hat genau diesen Fall):

1. Backup starten → Dump erfolgreich, Check gelb, Lauf mit Warnung, Begleitdatei im Snapshot mit
   `frontend`
2. Dump in eine Wegwerf-Datenbank importieren → Import ohne Fehler
3. `skipInvalidViews = false` → Verhalten wie heute, Meldung jetzt vollstaendig lesbar
4. Gesunde Datenbank → mysqldump-Aufruf und Optionsdatei identisch zu `v0.12.0`

## Umsetzungsreihenfolge

0. **Spike (vorab, kurz):** `ignore-table` in der `[mysqldump]`-Gruppe einer `--defaults-extra-file`
   mit MySQL-8.0-, 8.4- und MariaDB-Client (`mariadb-dump` liest `[mysqldump]` laut Doku mit) pruefen,
   mehrfache Eintraege, Quoting. Scheitert das, Fallback: `excludeTables()` nur fuer Namen nach
   strengerem Muster `^[A-Za-z0-9_]+$`, sonst kein Skip.
1. Structs, Interfaces, `MysqlObjectInspector`, `MuwaMySql`, `SkippedObjectsWriter` + Unit-Tests
2. `MysqlDatabaseDumper` (inkl. Diagnose), `CoreDatabase::getConnection()`
3. Runner
4. `Services\Backup`, `BackupExecution`, Event + Subscriber
5. Settings / `config.xml` / `ConfigPath`
6. `RestoreDirectoryBrowser`
7. Administration (Faerbung, Snippets, Build)
8. Doku: `CLAUDE.md` (Abschnitte "Dump-Datei und Shell", "Fehlersemantik"), `CHANGELOG.md`,
   Version `v0.13.0` (neues Feature, geaendertes Default-Verhalten)

## Entscheidungen (29.11.2026)

Gehen den offenen Fragen unten vor; Umsetzung: `docs/superpowers/plans/2026-11-29-invalid-database-objects-dump.md`.

1. Default **an**.
2. Eigener Laufstatus **`warning`**, auch fuer den fortgesetzten Dump-Fehler der Standardverbindung (bisher `succeeded`).
3. Einstellung **global** in der Plugin-Konfiguration.
4. Views mit 1449 werden uebersprungen, mit Warnung.
5. Trigger, Prozeduren, Funktionen und Events mit fehlendem DEFINER: **gleiches Verfahren** (ueberspringen, Begleitdatei,
   Warnung). Erkennung ueber `mysql.user`; ist die Tabelle nicht lesbar, wird nichts davon uebersprungen und der Report
   vermerkt es. Ausschluss per Stream-Filter auf der Partial-Datei, da mysqldump keinen Einzel-Ausschluss kennt. Die
   Einstellung heisst deshalb **`skipInvalidObjects`**.
6. Der Report wird je Lauf gespeichert (`muwa_backup_run.dump_report`) und ist in MuckiSafe ueber alle Repositories
   abrufbar (API + Admin-Uebersicht).

## Offene Fragen (Stand vor den Entscheidungen)

1. **Default von `skipInvalidViews`**: Vorschlag `true` — fuer ein Backup-Tool ist "Daten gesichert,
   Warnung" besser als "keine Datenbank im Backup". Das aendert aber das Verhalten fuer Bestandsnutzer.
2. **Eigener Laufstatus?** Vorschlag: `SUCCEEDED` + `error`-Text wie heute beim Dump-Fehler der
   Standardverbindung. Alternative: neuer `BackupRunStatus::SUCCEEDED_WITH_WARNINGS` — klarer, aber
   Aenderung an Tracker, Liste und Polling.
3. **Einstellung pro Verbindung?** Vorschlag: global. Pro Verbindung waere ein Feld an
   `muwa_database_connection` (Migration, `WriteProtected`) noetig.
4. **1449 (fehlender DEFINER) ueberspringen?** Ein solcher View waere technisch wiederherstellbar
   (nur Warnung beim Anlegen). Vorschlag: trotzdem ueberspringen, denn mysqldump scheitert daran;
   die Begleitdatei enthaelt die Definition.
5. **Weitere Objekttypen** (Trigger/Routinen mit fehlendem DEFINER): mysqldump scheitert daran nach
   heutigem Stand nicht. Vorschlag: nicht in diesem Schritt, `SkippedDatabaseObject::type` haelt es offen.
6. **MuckiSafe**: soll der strukturierte Report (uebersprungene Objekte je Lauf) shopuebergreifend
   abrufbar sein? Dann waere eine Spalte am Lauf (`muwa_backup_run.warnings` JSON) sinnvoll — nicht
   Teil dieses Konzepts, die Structs sind darauf vorbereitet.

## Risiken

- **Abhaengigkeit von spatie-Interna:** `getContentsOfCredentialsFile()` wird ueberschrieben (zusaetzlich
  zu den schon genutzten `getProcess()` / `setTempFileHandle()` / `checkIfDumpWasSuccessFul()`).
  `MuwaMySqlTest` prueft das Format; bei spatie-Updates kontrollieren.
- **Zeitfenster zwischen Preflight und Dump:** wird ein View dazwischen ungueltig, scheitert der Dump
  streng wie heute — korrekt, kein falscher Erfolg.
- **Restore ohne View:** die wiederhergestellte Datenbank hat den ungueltigen View nicht. Anwendungen,
  die ihn brauchen, funktionieren danach genauso wenig wie vorher; die Begleitdatei dokumentiert das.
- **Verhaltensaenderung:** Shops, deren Dump bisher an einem kaputten View scheiterte, bekommen jetzt
  einen Dump mit Warnung statt eines Fehlers. CHANGELOG und Hilfetext muessen das klar sagen.
- **Rechte:** `information_schema` zeigt nur Objekte, auf die der User Rechte hat. Fehlende Rechte
  fuehren nicht zum Skip (nur 1356/1449), sondern wie heute zum Fehler.
- **Performance:** ein `information_schema`-Query plus ein `SHOW COLUMNS` je View — vernachlaessigbar.
  Kein Datenzugriff im Preflight.
- **MariaDB / Client-Mix:** Fehlercodes 1356/1449 sind in MySQL und MariaDB gleich. Das Lesen der
  `[mysqldump]`-Gruppe durch `mariadb-dump` wird im Spike verifiziert.

## Spike-Ergebnisse

Stand 29.11.2026, Task 0. Server: MySQL 8.4.5 (ddev). Clients: `mysqldump` 8.4.3 (ddev-web) und
`mariadb-dump` 10.19 / 10.11.16 (Image `ddev/ddev-dbserver-mariadb-10.11:v1.25.2` statt `mariadb:11`;
Fixture daher `dump-mariadb1011.sql`). Unverifiziert: ein MariaDB-**Server** (der MariaDB-Client lief gegen den
MySQL-8.4-Server), die Kopfzeilen koennten dort bei Triggern/Events leicht abweichen (`/*M!...*/`-Kommentare).

### (a) Optionsdatei mit `[mysqldump]` / `ignore-table`

| Client | Ergebnis |
|---|---|
| mysqldump 8.4 | JA: Exit 0, `v_bad` fehlt im Dump. Zwei `ignore-table`-Zeilen und ein Name mit `-` (`muwa_spike.v-bad3`, unquotiert in `"..."`) funktionieren ebenfalls. |
| mariadb-dump 10.11 | JA: gleiche Optionsdatei (`[client]` + `[mysqldump]`) wird gelesen, Exit 0, `v_bad`, `v_bad2` und `v-bad3` fehlen. |

Gegenprobe: bleibt ein ungueltiger View ohne `ignore-table`, bricht mysqldump mit Exit 2 ab
(`SHOW FIELDS FROM ... (1356)`). Das Gate fuer Task 4 (Fallback `^[A-Za-z0-9_]+$`) greift nicht.

### (b) Statement-Kopf je Objekttyp (identisch bei beiden Clients)

- Trigger: `/*!50003 CREATE*/ /*!50017 DEFINER=`ghost`@`%`*/ /*!50003 TRIGGER `trg_orphan` BEFORE UPDATE ON `t` FOR EACH ROW ... */;;`
  (einzeilig, Ende `;;`, umgeben von `DELIMITER ;;` ... `DELIMITER ;` und je 8 `/*!50003 SET ...*/`-Zeilen davor/danach)
- Event: `/*!50106 CREATE*/ /*!50117 DEFINER=`ghost`@`%`*/ /*!50106 EVENT `e_orphan` ON SCHEDULE ... */ ;;`
  (Block in `DELIMITER ;;` mit `SET`-Zeilen; davor `/*!50106 DROP EVENT IF EXISTS `e_orphan` */;`)
- Funktion: `CREATE DEFINER=`ghost`@`%` FUNCTION `f_orphan`() RETURNS int` (mehrzeilig, Ende `;;`;
  davor `/*!50003 DROP FUNCTION IF EXISTS `f_orphan` */;`)
- Prozedur: `CREATE DEFINER=`ghost`@`%` PROCEDURE `p_orphan`()` (mehrzeilig, Ende `;;`;
  davor `/*!50003 DROP PROCEDURE IF EXISTS `p_orphan` */;`)

Unterschiede der Clients (fuer die Erkennung irrelevant): MariaDB schreibt `INSERT INTO `t` VALUES` mehrzeilig
(eine Zeile je Datensatz), `/*!40101 SET NAMES` statt `/*!50503`, die `sql_mode`-Zeilen der Routinen stehen vor
statt nach dem ersten `DELIMITER`, Kopfzeile `-- MariaDB dump`, erste Zeile `/*M!999999\- enable the sandbox mode */`.
Trigger sind mit `ghost` und `root` im selben Dump erkennbar. Das Gate fuer Task 5 greift nicht.

### (c) Tabellen-Dump (`--routines --events muwa_spike t`)

JA, beide Clients: der Dump enthaelt weiterhin **alle** Routinen und Events des Schemas (und die Trigger der
angegebenen Tabelle). Die Statement-Filterung (Task 5) muss deshalb auch bei Tabellenlisten greifen.

### Fixtures

`tests/Backup/Database/_fixtures/dump-mysql84.sql` und `dump-mariadb1011.sql` (gekuerzt: Kopf, ein `INSERT`,
Trigger `trg_ok`/`trg_orphan`, Event, Funktion, Prozedur, View `v_ok`).
