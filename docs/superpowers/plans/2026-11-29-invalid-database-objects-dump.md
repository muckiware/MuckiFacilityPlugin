# Ungueltige Datenbankobjekte beim DB-Dump — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Der DB-Dump sichert jede Datenbank vollstaendig, auch wenn sie ungueltige Views oder Trigger/Routinen/Events mit
fehlendem DEFINER enthaelt: diese Objekte werden uebersprungen, ihre Definition landet in einer Begleitdatei, der Lauf endet
mit dem neuen Status `warning`, und MuckiSafe zeigt die uebersprungenen Objekte aller Repositories an.

**Architecture:** Ein rein lesender Preflight (`MysqlObjectInspector`) liefert eine `DatabaseInspection`. Der Dump bleibt
streng (Exit-Code ≠ 0 = Fehler); ungueltige Views werden ueber `ignore-table` in der mysqldump-Optionsdatei ausgeschlossen,
Trigger/Routinen/Events mit fehlendem DEFINER nach dem Dump per Stream-Filter aus der Partial-Datei entfernt. Runner melden
einen strukturierten `DumpReport` an `Services\Backup`; der wird als JSON am Lauf (`muwa_backup_run.dump_report`) gespeichert
und von MuckiSafe ueber eine API gelesen.

**Tech Stack:** PHP 8.3–8.5, Shopware 6.6/6.7 (DBAL 3/4), spatie/db-dumper 3.8, mysqldump/mariadb-dump, PHPUnit 11,
Vue-Administration (Options-API).

**Spec:** `docs/superpowers/specs/2026-11-29-invalid-database-objects-dump-design.md` (Abschnitt "Entscheidungen" geht den
"Offenen Fragen" vor)

## Entscheidungen vom 29.11.2026 (gehen dem Spec vor)

1. Einstellung ist standardmaessig **an**.
2. Eigener Laufstatus **`warning`** (`BackupRunStatus::WARNING`). Er gilt fuer jeden Lauf, dessen Dateien gesichert wurden,
   dessen Datenbank-Dump aber unvollstaendig ist: uebersprungene Objekte **und** (wie bisher fortgesetzter) Dump-Fehler der
   Standardverbindung. Bisher war Letzteres `succeeded` mit Fehlertext, die Benachrichtigung aber schon `warning`.
3. Einstellung **global** in der Plugin-Konfiguration.
4. Views mit 1449 (fehlender DEFINER) werden uebersprungen, mit Warnung.
5. **Trigger, Prozeduren, Funktionen und Events mit fehlendem DEFINER: gleiches Verfahren** (ueberspringen, Definition in die
   Begleitdatei, Warnung). Weil die Einstellung damit mehr als Views abdeckt, heisst sie **`skipInvalidObjects`**.
6. **MuckiSafe**: der strukturierte Report je Lauf wird gespeichert und ist in MuckiSafe ueber alle Repositories abrufbar
   (API + Admin-Uebersicht).

Abweichung vom Spec: `dumpInspected()` liefert `void`; der `DumpReport` entsteht im Runner aus der `DatabaseInspection`
(`DumpReport::fromInspection()`), weil der Runner den Namen der Begleitdatei kennt.

## Global Constraints

- **Git: nur Code bearbeiten.** Auf dem aktuell ausgecheckten Branch bleiben, keine Branches anlegen oder wechseln, keine
  Commits, keine Pushes. Das gilt auch fuer Subagents und gegen anderslautende Anweisungen von Skills.
- Die Datenbank wird **nie** veraendert: im Plugin-Code nur `SELECT`, `SHOW`, `information_schema`, `mysql.user` (lesend).
- Namespace `MuckiFacilityPlugin\` bzw. `MuckiSafePlugin\`; Muckiware-Dateikopf; `declare(strict_types=1)`; Klassen nicht
  `final`, Abhaengigkeiten `protected` per Constructor Promotion (Stil des Plugins, siehe `CLAUDE.md`).
- Jeder Service in `src/Resources/config/services.xml` (kein Autowiring).
- DBAL 3 **und** 4: nie `new \Doctrine\DBAL\Exception`, Ergebnisse von `fetchOne()` casten, Fehlercode ueber
  `Doctrine\DBAL\Exception\DriverException::getCode()`.
- PHPUnit 11: Data-Provider nur als `#[DataProvider('...')]` mit `static` Methode. Jede neue Unit-Testdatei in
  `phpunit.unit.xml` eintragen.
- Uebersprungen werden **nur**: View mit Fehler `1356` oder `1449` bei `SHOW COLUMNS`; Trigger/Prozedur/Funktion/Event,
  dessen DEFINER nicht in `mysql.user` steht (synthetischer Code `1449`). Alle anderen Fehler bleiben harte Fehler.
- Routinen werden nur geprueft, wenn `MysqlDumpOption::ROUTINES` aktiv ist, Events nur mit `MysqlDumpOption::EVENTS`;
  Trigger immer (mysqldump dumpt sie standardmaessig).
- Ohne uebersprungene Objekte: mysqldump-Aufruf und Optionsdatei **byte-identisch** zu `v0.12.0`, kein Filterlauf, keine
  Begleitdatei.
- Begleitdatei-Suffix: `.skipped-objects.sql`; jede nicht leere Zeile beginnt mit `-- `.
- Check-Prefix: `database dump incomplete: ` (Konstante `Services\Backup::DUMP_INCOMPLETE_PREFIX`), Status-Text max.
  `CHECK_FAILED_MAX_LENGTH` (200) Zeichen nach dem Prefix.
- Flow-Event: `mucki_facility.database_dump.incomplete`.
- Config: `MuckiFacilityPlugin.config.skipInvalidObjects`, Default `true` (nie gespeichert = `true`).
- Laufstatus-Wert: `warning`.
- Report-JSON (`muwa_backup_run.dump_report`) enthaelt **keine** Definitionen und keine Zugangsdaten.
- Passwoerter nie in Report, Begleitdatei, Logs oder Exceptions (bestehendes `maskPassword()` nutzen).

## Review Focus

1. **View-/Trigger-Namen mit Sonderzeichen** (Backtick, `$`, `-`, Leerzeichen, Umlaut): `SHOW COLUMNS` muss korrekt quoten,
   die Optionsdatei den Namen exakt uebernehmen; nur Zeilenumbruch, NUL und `"` fuehren zum strengen Abbruch.
   → Tests in Task 2 und Task 4.
2. **`mysql.user` nicht lesbar** (Shared Hosting, eingeschraenkter Backup-User): kein Absturz, keine Trigger/Routinen
   uebersprungen, Report traegt `definerCheckAvailable = false`, Lauf ohne sonstige Abweichung bleibt `succeeded`.
   → Test in Task 3 und Task 10.
3. **Sehr lange Zeilen im Dump** (Extended-Insert mit mehreren MB), Datei ohne abschliessenden Zeilenumbruch: der Filter
   darf Datenzeilen nicht veraendern. → Test in Task 5.
4. **Dump-Fehler und uebersprungene Objekte im selben Lauf**: Fehler gewinnt (roter Check, `DatabaseDumpFailedEvent`),
   Lauf-Status `warning` (Standardverbindung) bzw. Abbruch (eigene Verbindung / `failOnDumpError`). → Test in Task 10.
5. **Objektname enthaelt "fail" oder "error"** (z. B. View `failed_orders`): Check muss gelb, nicht rot sein — die
   Administration prueft das Warn-Prefix vor dem Fehler-Muster. → Test in Task 12.

## Ausfuehrung und Testbefehle

Alle Befehle aus dem Projekt-Root `muckidrive/` (ddev). Plugin-Pfad: `custom/static-plugins/MuckiFacilityPlugin`.

```bash
# Unit (schnell, ohne Shopware-Bootstrap)
ddev exec "cd custom/static-plugins/MuckiFacilityPlugin && /var/www/html/vendor/bin/phpunit -c phpunit.unit.xml --filter <Testname>"
# komplette Unit-Suite
ddev exec "cd custom/static-plugins/MuckiFacilityPlugin && /var/www/html/vendor/bin/phpunit -c phpunit.unit.xml"
# PHPStan
ddev exec "cd custom/static-plugins/MuckiFacilityPlugin && composer run-script phpstan"
```

Git: Es wird nur Code bearbeitet. Kein Branch-Wechsel, keine Commits, keine Pushes — die Arbeit bleibt als Aenderung im
aktuell ausgecheckten Branch liegen.

---

### Task 0: Spike — Optionsdatei und Dump-Format verifizieren

Kein Produktivcode. Ergebnis sind Fixtures und drei Fakten, auf denen Task 4, 5 und 8 aufbauen.

**Files:**
- Create: `tests/Backup/Database/_fixtures/dump-mysql84.sql`, `tests/Backup/Database/_fixtures/dump-mariadb11.sql`
- Modify: `docs/superpowers/specs/2026-11-29-invalid-database-objects-dump-design.md` (neuer Abschnitt "Spike-Ergebnisse")

- [ ] **Step 1: Wegwerf-Schema anlegen** (ddev-DB-Server, nicht die Shop-Datenbank)

`ddev mysql -uroot -proot` → Schema `muwa_spike` mit: Tabelle `t` (2 Zeilen), gueltigem View `v_ok`, View `v_bad` (auf Spalte,
die danach per `ALTER TABLE` entfernt wird), Trigger `trg_ok` und `trg_orphan` auf `t`, Prozedur `p_orphan`, Funktion
`f_orphan`, Event `e_orphan` — die `*_orphan`-Objekte mit `DEFINER=\`ghost\`@\`%\`` (User existiert nicht).

- [ ] **Step 2: Optionsdatei pruefen** — MySQL-8.4-Client (ddev-Container) und MariaDB-11-Client
  (`docker run --rm --network ddev_default mariadb:11 mariadb-dump …`):

```ini
[client]
user = 'root'
password = 'root'
host = 'db'
[mysqldump]
ignore-table = "muwa_spike.v_bad"
```

Erwartet: `mysqldump --defaults-extra-file=<datei> --routines --events muwa_spike` → Exit 0, `v_bad` fehlt im Dump.
Zusaetzlich zwei `ignore-table`-Zeilen und ein Name mit `-` pruefen.

- [ ] **Step 3: Dump-Format festhalten** — Dumps aus Step 2 (gekuerzt auf Trigger-, Routinen-, Event-Bloecke plus eine
  `INSERT`-Zeile) als Fixtures speichern.

- [ ] **Step 4: Tabellen-Dump pruefen** — `mysqldump … --routines --events muwa_spike t`: enthaelt er Routinen/Events?

- [ ] **Step 5: Ergebnisse dokumentieren und Schema loeschen**

Abschnitt "Spike-Ergebnisse" im Spec: (a) Optionsdatei funktioniert ja/nein je Client, (b) Statement-Kopf je Objekttyp und
Client (exakte Zeile), (c) Routinen/Events in Tabellen-Dumps ja/nein. `DROP DATABASE muwa_spike`.

**Gate:** Scheitert (a), gilt der Fallback aus dem Spec (Task 4 dann: `excludeTables()` nur fuer Namen nach
`^[A-Za-z0-9_]+$`, andere ungueltige Views → kein Skip). Scheitert die Statement-Erkennung (b) fuer einen Client, wird Task 5
fuer diesen Typ nicht umgesetzt und das Objekt nur gemeldet — vorher Rueckfrage beim Nutzer.

---

### Task 1: Datenstrukturen

**Files:**
- Create: `src/Entity/SkippedDatabaseObject.php`, `src/Entity/DatabaseInspection.php`, `src/Entity/DumpReport.php`
- Test: `tests/Entity/DumpReportTest.php` (in `phpunit.unit.xml` eintragen)

**Interfaces:**
- Produces:
  - `SkippedDatabaseObject` — Konstanten `TYPE_VIEW='view'`, `TYPE_TRIGGER='trigger'`, `TYPE_PROCEDURE='procedure'`,
    `TYPE_FUNCTION='function'`, `TYPE_EVENT='event'`; Konstruktor
    `(string $type, string $name, int $errorCode, string $reason, ?string $definition = null, ?string $table = null)`;
    Getter; `toArray(): array{type,name,table,errorCode,reason}` (ohne `definition`); `label(): string` → `"view frontend (1356)"`
  - `DatabaseInspection` — Konstruktor
    `(string $databaseName, array $dumpableTables, array $skippedObjects, bool $definerCheckAvailable)`;
    `getDumpableTables(): array<int,string>`, `getSkippedObjects(): array<int,SkippedDatabaseObject>`,
    `hasSkippedObjects(): bool`, `getIgnoredViews(): array<int,string>` (Namen der uebersprungenen Views),
    `getRemovableObjects(array $tables): array<int,SkippedDatabaseObject>` (Trigger/Routinen/Events, die ein Dump von
    `$tables` enthaelt; `[]` = ganze DB), `isDefinerCheckAvailable(): bool`; statisch `empty(string $databaseName): self`
  - `DumpReport` — `fromInspection(DatabaseInspection $i, ?string $companionFile): self`, `isEmpty(): bool`,
    `getSkippedObjects()`, `getCompanionFile(): ?string` (nur Dateiname), `toArray(): array` mit Schluessel `version` = 1,
    `databaseName`, `definerCheckAvailable`, `companionFile`, `skippedObjects` (Liste von `toArray()`)

- [ ] **Step 1: Failing tests**

```php
public function testToArrayNeverContainsDefinitions(): void
{
    $object = new SkippedDatabaseObject('view', 'frontend', 1356, 'invalid', 'CREATE VIEW secret');
    $report = DumpReport::fromInspection(new DatabaseInspection('db', ['a'], [$object], true), '/x/1_db.skipped-objects.sql');
    $array = $report->toArray();
    static::assertSame(1, $array['version']);
    static::assertSame('1_db.skipped-objects.sql', $array['companionFile']);
    static::assertSame([['type' => 'view', 'name' => 'frontend', 'table' => null, 'errorCode' => 1356, 'reason' => 'invalid']], $array['skippedObjects']);
    static::assertStringNotContainsString('CREATE VIEW', json_encode($array, JSON_THROW_ON_ERROR));
}

public function testRemovableObjectsFollowTables(): void
{
    $trigger = new SkippedDatabaseObject('trigger', 'trg', 1449, 'x', null, 't1');
    $procedure = new SkippedDatabaseObject('procedure', 'p', 1449, 'x');
    $view = new SkippedDatabaseObject('view', 'v', 1356, 'x');
    $inspection = new DatabaseInspection('db', ['t1', 't2'], [$trigger, $procedure, $view], true);
    static::assertSame([$trigger, $procedure], $inspection->getRemovableObjects([]));
    static::assertSame(['v'], $inspection->getIgnoredViews());
    // t2 enthaelt den Trigger nicht; Routinen je nach Spike-Ergebnis (c)
    static::assertNotContains($trigger, $inspection->getRemovableObjects(['t2']));
}

public function testEmptyInspectionGivesEmptyReport(): void
{
    static::assertTrue(DumpReport::fromInspection(DatabaseInspection::empty('db'), null)->isEmpty());
}
```

- [ ] **Step 2: Run** — `--filter DumpReportTest` → FAIL (Klassen fehlen)
- [ ] **Step 3: Implementieren.** `getRemovableObjects()` nimmt Routinen/Events bei Tabellenliste nur auf, wenn der Spike (c)
  "ja" ergab — als Klassenkonstante `ROUTINES_IN_TABLE_DUMPS` festhalten.
- [ ] **Step 4: Run** → PASS

---

### Task 2: Preflight fuer Views

**Files:**
- Create: `src/Backup/Database/MysqlObjectInspector.php`, `src/Backup/Database/InspectionOptions.php`
- Test: `tests/Backup/Database/MysqlObjectInspectorTest.php`

**Interfaces:**
- Consumes: Task 1
- Produces:
  - `InspectionOptions` — `(bool $skipInvalidObjects, bool $includeRoutines, bool $includeEvents)`, readonly Properties
  - `MysqlObjectInspector::inspect(Connection $dbal, string $databaseName, InspectionOptions $options): DatabaseInspection`
  - `MysqlObjectInspector::quoteIdentifier(string $name): string`
  - Konstante `SKIPPABLE_VIEW_ERRORS = [1356, 1449]`

- [ ] **Step 1: Failing tests** (DBAL-`Connection` gemockt; Fehler als `Doctrine\DBAL\Exception\DriverException` mit
  Driver-Exception-Code)

```php
public function testInvalidViewIsSkippedWithDefinition(): void
// TABLES: [t BASE TABLE, frontend VIEW, ok VIEW]; SHOW COLUMNS FROM `db`.`frontend` wirft 1356; SHOW CREATE VIEW liefert 'CREATE … VIEW `frontend` …'
// → dumpableTables ['t','ok']; skipped[0]: type view, name frontend, errorCode 1356, definition 'CREATE … VIEW `frontend` …'

public function testMissingDefinerViewIsSkipped(): void            // 1449 → skipped
public function testPermissionErrorIsNotSkipped(): void            // 1142 → frontend bleibt in dumpableTables, kein skipped
public function testShowCreateViewFailureKeepsSkipWithoutDefinition(): void   // definition null
public function testSkipDisabledKeepsEveryObject(): void           // skipInvalidObjects=false → keine SHOW COLUMNS-Abfrage, nichts skipped

#[DataProvider('mariaDbTypes')]
public function testNonViewTypesAreAlwaysDumpable(string $type): void   // 'SEQUENCE', 'SYSTEM VERSIONED', 'BASE TABLE'

public function testQuoteIdentifierDoublesBackticks(): void
{
    static::assertSame('`we``ird name$-ä`', (new MysqlObjectInspector($this->createMock(LoggerInterface::class)))->quoteIdentifier('we`ird name$-ä'));
}
```

- [ ] **Step 2: Run** `--filter MysqlObjectInspectorTest` → FAIL
- [ ] **Step 3: Implementieren.** Abfragen exakt:
  `SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema ORDER BY TABLE_NAME`,
  je View `SHOW COLUMNS FROM <db>.<view>`, bei Skip `SHOW CREATE VIEW <db>.<view>` (Spalte 2 = Definition).
  `reason` = Meldung der Driver-Exception. Konstruktor: `(protected LoggerInterface $logger)`.
- [ ] **Step 4: Run** → PASS

---

### Task 3: Preflight fuer Trigger, Routinen und Events mit fehlendem DEFINER

**Files:**
- Modify: `src/Backup/Database/MysqlObjectInspector.php`
- Test: `tests/Backup/Database/MysqlObjectInspectorTest.php`

**Interfaces:**
- Consumes: Task 2
- Produces: `inspect()` liefert zusaetzlich Objekte vom Typ `trigger` (mit `table`), `procedure`, `function`, `event`,
  `errorCode` 1449, `reason` = `definer \`ghost\`@\`%\` does not exist`

- [ ] **Step 1: Failing tests**

```php
public function testTriggerWithMissingDefinerIsSkipped(): void
// mysql.user liefert [['root','%'],['db','%']]; TRIGGERS: trg_ok (db@%) auf t, trg_orphan (ghost@%) auf t
// → skipped: trigger trg_orphan, table 't', 1449, definition aus SHOW CREATE TRIGGER (Spalte 'SQL Original Statement')

public function testRoutinesAndEventsOnlyWithTheirDumpOption(): void
// ROUTINES/EVENTS mit ghost-Definer; includeRoutines=false, includeEvents=false → keine Abfrage auf ROUTINES/EVENTS
// includeRoutines=true → procedure p_orphan + function f_orphan; includeEvents=true → event e_orphan

public function testUnreadableUserTableDisablesDefinerCheck(): void
// SELECT auf mysql.user wirft 1142 → nichts skipped (ausser Views), isDefinerCheckAvailable() false, Log-Eintrag info

public function testDefinerHostIsSplitAtLastAt(): void
// DEFINER 'a@b'@'%' als 'a@b@%' → User 'a@b', Host '%'
```

- [ ] **Step 2: Run** → FAIL
- [ ] **Step 3: Implementieren.** `SELECT User, Host FROM mysql.user` (Fehler → Check nicht verfuegbar);
  `information_schema.TRIGGERS` (`TRIGGER_NAME`, `EVENT_OBJECT_TABLE`, `DEFINER`, Filter `TRIGGER_SCHEMA`),
  `information_schema.ROUTINES` (`ROUTINE_NAME`, `ROUTINE_TYPE`, `DEFINER`, Filter `ROUTINE_SCHEMA`),
  `information_schema.EVENTS` (`EVENT_NAME`, `DEFINER`, Filter `EVENT_SCHEMA`); Definition per
  `SHOW CREATE TRIGGER|PROCEDURE|FUNCTION|EVENT`, Fehler → `definition = null`.
- [ ] **Step 4: Run** → PASS

---

### Task 4: Optionsdatei mit `ignore-table`

**Files:**
- Create: `src/Backup/Database/MuwaMySql.php`
- Test: `tests/Backup/Database/MuwaMySqlTest.php`

**Interfaces:**
- Produces: `MuwaMySql extends Spatie\DbDumper\Databases\MySql` mit
  `setIgnoredObjects(string $databaseName, array $names): static` (wirft `\InvalidArgumentException` bei Zeilenumbruch, NUL,
  `"`) und ueberschriebenem `getContentsOfCredentialsFile(): string`

- [ ] **Step 1: Failing tests**

```php
public function testWithoutIgnoredObjectsContentIsIdenticalToSpatie(): void
{
    $spatie = MySql::create()->setUserName('u')->setPassword('p')->setHost('h');
    $muwa = MuwaMySql::create()->setUserName('u')->setPassword('p')->setHost('h');
    static::assertSame($spatie->getContentsOfCredentialsFile(), $muwa->getContentsOfCredentialsFile());
}

public function testIgnoredObjectsAreAppendedAsMysqldumpGroup(): void
{
    $muwa = MuwaMySql::create()->setUserName('u')->setPassword('p')->setHost('h')
        ->setIgnoredObjects('db', ['frontend', 'we`ird name$-ä']);
    static::assertStringEndsWith(
        PHP_EOL . '[mysqldump]' . PHP_EOL . 'ignore-table = "db.frontend"' . PHP_EOL . 'ignore-table = "db.we`ird name$-ä"',
        $muwa->getContentsOfCredentialsFile()
    );
}

#[DataProvider('unsafeNames')]   // "a\nb", "a\0b", 'a"b'
public function testUnsafeNamesAreRejected(string $name): void
```

- [ ] **Step 2: Run** → FAIL
- [ ] **Step 3: Implementieren** (Format exakt wie im Test; Ergebnis von Task 0 Step 2 beachten)
- [ ] **Step 4: Run** → PASS

---

### Task 5: Stream-Filter fuer Trigger/Routinen/Events

**Files:**
- Create: `src/Backup/Database/DumpObjectFilter.php`
- Test: `tests/Backup/Database/DumpObjectFilterTest.php` (nutzt die Fixtures aus Task 0)

**Interfaces:**
- Consumes: Task 1
- Produces: `DumpObjectFilter::remove(string $dumpFile, array $objects): array<int, SkippedDatabaseObject>` — entfernt die
  Statements der uebergebenen Objekte in place (ueber Temp-Datei im selben Ordner + `rename()`), liefert die tatsaechlich
  entfernten Objekte. Leere `$objects` → Datei wird nicht angefasst.

- [ ] **Step 1: Failing tests**

```php
#[DataProvider('fixtures')]   // dump-mysql84.sql, dump-mariadb11.sql
public function testRemovesOnlyOrphanObjects(string $fixture): void
// remove(copy, [trigger trg_orphan, procedure p_orphan, function f_orphan, event e_orphan]) → alle 4 zurueck
// Ergebnis enthaelt 'trg_ok', enthaelt nicht 'TRIGGER `trg_orphan`', 'PROCEDURE `p_orphan`', 'FUNCTION `f_orphan`', 'EVENT `e_orphan`'
// Anzahl 'DELIMITER ;;' == Anzahl 'DELIMITER ;' + Rest unveraendert (Vergleich der INSERT-Zeile byte-genau)

public function testLongLinesAndMissingTrailingNewlineStayUntouched(): void
// Datei: 'INSERT … ' + 5 MB + ohne "\n" am Ende, kein Objekt passt → Datei byte-identisch, Rueckgabe []

public function testEmptyObjectListDoesNotRewriteTheFile(): void   // mtime/inode unveraendert
```

- [ ] **Step 2: Run** → FAIL
- [ ] **Step 3: Implementieren** — zeilenweiser Zustandsautomat:

```
ausserhalb: Zeile == "DELIMITER ;;" → innerhalb, schreiben
innerhalb:  Zeile == "DELIMITER ;"  → ausserhalb, schreiben
            Statement sammeln bis Zeile auf ";;" endet (rtrim "\r\n")
            Kopfzeile des Statements gegen /\b(TRIGGER|PROCEDURE|FUNCTION|EVENT)\s+`((?:[^`]|``)+)`/ pruefen
            Treffer in $objects (Typ + Name) → Statement verwerfen, sonst schreiben
```
  Kopfzeilen-Muster bei Bedarf mit den Spike-Ergebnissen (b) abgleichen. `fgets()` ohne Laengenlimit.
- [ ] **Step 4: Run** → PASS

---

### Task 6: Begleitdatei

**Files:**
- Create: `src/Backup/Database/SkippedObjectsWriter.php`
- Test: `tests/Backup/Database/SkippedObjectsWriterTest.php`

**Interfaces:**
- Consumes: Task 1
- Produces: `SkippedObjectsWriter::write(string $directory, string $baseName, DatabaseInspection $inspection): ?string`
  → Pfad `<directory>/<baseName>.skipped-objects.sql`, `null` ohne uebersprungene Objekte. Konstante
  `SUFFIX = '.skipped-objects.sql'`.

- [ ] **Step 1: Failing tests**

```php
public function testEveryNonEmptyLineIsAComment(): void
// 2 Objekte (View mit mehrzeiliger Definition, Trigger ohne Definition) → jede nicht leere Zeile beginnt mit '-- '
// enthaelt 'view frontend (1356)', 'trigger trg_orphan on t (1449)', 'definition not available'

public function testNothingIsWrittenWithoutSkippedObjects(): void   // null, Datei existiert nicht
```

- [ ] **Step 2: Run** → FAIL
- [ ] **Step 3: Implementieren.** Kopf: Datenbank, Zeitpunkt (ISO 8601), Hinweis
  `This file is not meant to be imported. It documents objects that were skipped by the backup.`
- [ ] **Step 4: Run** → PASS

---

### Task 7: `MysqlDatabaseDumper` — Inspektion, Ausschluss, Diagnose, Einstellung

**Files:**
- Create: `src/Backup/Database/InspectingDatabaseDumperInterface.php`
- Modify: `src/Backup/Database/MysqlDatabaseDumper.php`, `src/Core/Database/Database.php` (Getter `getConnection(): Connection`),
  `src/Services/Settings.php`, `src/Services/SettingsInterface.php`, `src/Core/ConfigPath.php`,
  `src/Resources/config/config.xml`, `src/Resources/config/services.xml`
- Test: `tests/Backup/Database/MysqlDatabaseDumperTest.php`, `tests/Services/SettingsTest.php`

**Interfaces:**
- Consumes: Task 2–5
- Produces:
  - `InspectingDatabaseDumperInterface extends DatabaseDumperInterface` mit
    `inspect(ResolvedDatabaseConnection $connection): DatabaseInspection` und
    `dumpInspected(ResolvedDatabaseConnection $connection, string $dumpFile, DatabaseInspection $inspection, array $tables = []): void`
  - `SettingsInterface::isSkipInvalidObjectsEnabled(): bool`
  - `ConfigPath::CONFIG_PATH_SKIP_INVALID_OBJECTS = 'MuckiFacilityPlugin.config.skipInvalidObjects'`

- [ ] **Step 1: Failing tests** (bestehende Helper `createDumperWithSpatie()` nutzen, `createDumper()` liefert jetzt `MuwaMySql`)

```php
public function testDumpInspectedPassesIgnoredViewsToOptionFile(): void
// Inspection mit skipped view 'frontend' → $spatieDumper->expects(once())->method('setIgnoredObjects')->with('shopware', ['frontend'])

public function testDumpWithoutSkippedObjectsNeverTouchesIgnoreListOrFilter(): void
// dump() wie bisher → setIgnoredObjects never; DumpObjectFilter::remove never

public function testOrphanObjectsAreRemovedAndMissingRemovalFailsTheDump(): void
// Filter liefert weniger Objekte als getRemovableObjects() → DatabaseBackupFailedException 'Dump failed: could not remove trigger trg_orphan from dump', keine Zieldatei

public function testDumpFailureMessageUsesMysqldumpErrorOutput(): void
{
    // createFakeMysqldump() erweitern: schreibt "mysqldump: Couldn't execute 'SHOW FIELDS FROM `frontend`': … (1356)" auf stderr, exit 2
    // → Meldung === "Dump failed: mysqldump exit code 2: mysqldump: Couldn't execute 'SHOW FIELDS FROM `frontend`': … (1356)"
}

public function testInspectUsesSystemConnectionForDefaultConnection(): void   // CoreDatabase::getConnection() wird genutzt
public function testInspectionOptionsFollowDumpOptionsAndSetting(): void      // ROUTINES/EVENTS aus extra['dumpOptions'], skip aus Settings; Settings null → true
```
  In `SettingsTest`: `testSkipInvalidObjectsDefaultsToTrueWhenNeverSaved()` (`config->get()` liefert `null` → `true`;
  gespeichertes `false` → `false`).

  **Bestehender Test anpassen:** `testDumpFailureIsWrappedWithLegacyPrefixAndMaskedPassword` prueft weiter
  `assertStringStartsWith('Dump failed:')` und Passwortmaskierung — muss unveraendert gruen bleiben.

- [ ] **Step 2: Run** `--filter "MysqlDatabaseDumperTest|SettingsTest"` → FAIL
- [ ] **Step 3: Implementieren.**
  - `dump()` = `dumpInspected($c, $f, DatabaseInspection::empty($c->getDatabaseName()), $tables)`
  - `runDump()`: nach `$process->run()` bei `!$process->isSuccessful()` eigene Meldung bauen (stderr-Zeilen ohne
    `[Warning]`, mit Leerzeichen verbunden), sonst `checkIfDumpWasSuccessFul()`; danach Filter mit
    `$inspection->getRemovableObjects($tables)` auf die Partial-Datei, Vergleich der Anzahl, dann `rename()`
  - neue Constructor-Dependencies (optional mit Default `null` → `new …`, damit bestehende Konstruktionen in fremdem Code
    weiterlaufen): `?MysqlObjectInspector $inspector = null`, `?DumpObjectFilter $filter = null`
  - `config.xml`: Feld `skipInvalidObjects` (bool, `defaultValue` `true`), de/en-Label + Hilfetext:
    "Ungültige Views sowie Trigger, Routinen und Events mit fehlendem DEFINER beim Datenbank-Dump überspringen. Ihre
    Definition wird in einer Begleitdatei gesichert, der Lauf endet mit Warnung."
- [ ] **Step 4: Run** → PASS, danach komplette Unit-Suite + PHPStan

---

### Task 8: Runner

**Files:**
- Create: `src/Backup/Database/DumpWarningAwareInterface.php`
- Modify: `src/Backup/Database/CompleteFileRunner.php`, `src/Backup/Database/CompleteFilesRunner.php`,
  `src/Backup/BackupRunnerFactory.php` (Writer injizieren), `src/Resources/config/services.xml`
- Test: `tests/Backup/Database/CompleteFileRunnerTest.php`, `tests/Backup/Database/CompleteFilesRunnerTest.php`

**Interfaces:**
- Consumes: Task 6, Task 7
- Produces: `DumpWarningAwareInterface::getDumpReport(): ?DumpReport` — `null` = Dumper ohne Inspektion oder Dump nicht
  gelaufen, leerer Report = keine Abweichung. Beide Runner implementieren es.

- [ ] **Step 1: Failing tests**

```php
// CompleteFileRunnerTest
public function testInspectingDumperWritesCompanionFileAndReport(): void
// Dumper-Mock (InspectingDatabaseDumperInterface): inspect → 1 skipped view; dumpInspected once
// → getDumpReport()->getCompanionFile() === '<ts>_shopware.skipped-objects.sql', getDumpFailures() === []

public function testLegacyDumperKeepsOldPathAndHasNoReport(): void   // nur DatabaseDumperInterface → dump() once, getDumpReport() null

public function testOwnConnectionDoesNotAbortOnSkippedObjects(): void   // eigene Verbindung + skipped → keine Exception

// CompleteFilesRunnerTest
public function testTablesComeFromInspectionAndInvalidViewIsNotDumped(): void
// inspect → dumpableTables ['a','b'], skipped view 'frontend' → dumpInspected genau fuer ['a'] und ['b'], eine Begleitdatei

public function testInspectionFailureCountsAsDumpFailure(): void   // inspect wirft → Standardverbindung: Failure, eigene: Exception
```
  Bestehender Test `testUsesTableListOfTargetDumper` bleibt fuer den Legacy-Weg gruen.

- [ ] **Step 2: Run** → FAIL
- [ ] **Step 3: Implementieren.** Basisname der Begleitdatei: Dump-Dateiname ohne `.backup.sql` (Single-File) bzw.
  `<timestamp>_<db>` im Unterordner (Separate-Files). Inspektionsfehler laufen ueber den bestehenden `handleFailure()`.
- [ ] **Step 4: Run** → PASS

---

### Task 9: Flow-Event `mucki_facility.database_dump.incomplete`

**Files:**
- Create: `src/Events/DatabaseDumpIncompleteEvent.php`
- Modify: `src/Subscriber/RepositoryUploadBusinessEventSubscriber.php`
- Test: `tests/Events/DatabaseDumpIncompleteEventTest.php`, `tests/Subscriber/RepositoryUploadBusinessEventSubscriberTest.php`

**Interfaces:**
- Produces: `DatabaseDumpIncompleteEvent(BackupRepositorySettings $settings, DumpReport $report, Context $context)`,
  `EVENT_NAME = 'mucki_facility.database_dump.incomplete'`, `FlowEventAware`, `MailAware`, `ScalarValuesAware`;
  `getValues()`: `backupRepositoryId`, `backupRepositoryName`, `skippedCount` (int), `skippedObjects` (Labels mit `PHP_EOL`),
  `message` (Status-Text aus Task 10 ist nicht verfuegbar → Labels mit `', '`)

- [ ] **Step 1: Failing tests** — analog `DatabaseDumpFailedEventTest` (`testValues`, `testValuesWithoutRepository`,
  `testNameWorksWithoutConstructor`, `testAvailableDataMatchesValues`); Subscriber-Test registriert jetzt 4 Events.
- [ ] **Step 2: Run** → FAIL
- [ ] **Step 3: Implementieren**
- [ ] **Step 4: Run** → PASS

---

### Task 10: `Services\Backup` — Warnung auswerten

**Files:**
- Modify: `src/Services/Backup.php`
- Test: `tests/Services/BackupTest.php` (Helper `createDumpFailureService()` um einen Report-Parameter erweitern)

**Interfaces:**
- Consumes: Task 8, Task 9
- Produces: `Backup::DUMP_INCOMPLETE_PREFIX = 'database dump incomplete: '`, `getDumpWarning(): ?string`,
  `getDumpReport(): ?DumpReport` (Report des letzten `createBackup()`-Laufs, auch bei Dump-Fehler)

- [ ] **Step 1: Failing tests**

```php
public function testSkippedObjectsSaveYellowCheckAndDispatchIncompleteEvent(): void
// Report mit view frontend (1356) → $saved[1]['status'] === 'database dump incomplete: skipped 1 object: view frontend (1356)'
// Events: [DatabaseDumpIncompleteEvent::EVENT_NAME, AfterDatabaseDumpCreatedEvent::NAME, AfterBackupCreatedEvent::NAME]
// getDumpWarning() === Status-Text, getDumpFailure() null, Mirror bekommt restic-Check-Id

public function testIncompleteStatusIsTruncatedWithRemainingCount(): void
// 30 Objekte mit langen Namen → Teil nach Prefix <= 200 Zeichen, endet auf ' (+N more)', N korrekt

public function testFailureWinsOverSkippedObjects(): void
// Failures ['Dump failed:boom'] + Report mit 1 Objekt → nur roter Check 'database dump failed: …', DatabaseDumpFailedEvent, kein Incomplete-Event,
// getDumpWarning() null, getDumpReport() nicht null

public function testUnavailableDefinerCheckAloneIsNoWarning(): void
// leerer Report mit definerCheckAvailable=false → kein Extra-Check, getDumpWarning() null

public function testFailingIncompleteListenerDoesNotChangeTheRun(): void
```

- [ ] **Step 2: Run** → FAIL
- [ ] **Step 3: Implementieren.** Status-Text: `skipped <n> object(s): <label>, <label> …`; Labels anhaengen, solange der Teil
  nach dem Prefix ≤ 200 Zeichen bleibt, Rest als ` (+<k> more)`. `saveDumpFailureCheck()` → `saveDumpStatusCheck()` speichert
  Fehler oder Warnung (+1 ms).
- [ ] **Step 4: Run** → PASS

---

### Task 11: Laufstatus `warning` und Report am Lauf

**Files:**
- Create: `src/Migration/Migration1795910400.php` (Spalte `dump_report`)
- Modify: `src/Core/BackupRunStatus.php`, `src/BackupRun/BackupRunTracker.php`,
  `src/Core/Content/BackupRepository/Runs/BackupRunDefinition.php`,
  `src/Core/Content/BackupRepository/Runs/BackupRunEntity.php` (Property `dumpReport`, `?array`),
  `src/Schedule/BackupExecution.php`, Admin-Snippets `de-DE.json` / `en-GB.json`,
  `page/muwa-backup-repository-list/index.js` (`RUN_VARIANTS`)
- Test: `tests/BackupRun/BackupRunSchemaTest.php`, `tests/BackupRun/BackupRunTrackerTest.php`,
  `tests/Schedule/BackupExecutionTest.php`, `tests/Administration/BackupRunStatusAdministrationTest.php`

**Interfaces:**
- Consumes: Task 10
- Produces:
  - `BackupRunStatus::WARNING = 'warning'` (`isActive()` false)
  - `BackupRunTracker::finish(string $runId, BackupRunStatus $status, ?string $error = null, ?DumpReport $dumpReport = null): void`
    — schreibt `dump_report` = `json_encode($report->toArray())`, wenn nicht `null`
  - Spalte `muwa_backup_run.dump_report JSON NULL` (nach `error`), DAL `JsonField('dump_report', 'dumpReport')`,
    `ApiAware`, `WriteProtected(SYSTEM_SCOPE)` wie alle Felder

- [ ] **Step 1: Failing tests**

```php
// BackupRunSchemaTest
public function testDumpReportMigrationAddsNullableJsonColumnOnlyOnce(): void   // SQL enthaelt 'ADD COLUMN `dump_report` JSON NULL', columnExists-Guard
// testAllFieldsAreWriteProtectedForGenericApi deckt dumpReport mit ab
public function testWarningIsNotActive(): void

// BackupRunTrackerTest
public function testFinishStoresDumpReportAsJson(): void

// BackupExecutionTest
public function testDumpWarningFinishesRunAsWarningWithReport(): void
// getDumpWarning() 'database dump incomplete: …' → finish($runId, WARNING, 'database dump incomplete: …', $report); notify('warning', '…notification.backupDumpIncomplete', ['name'=>…, 'warning'=>…])
public function testDumpFailureFinishesRunAsWarning(): void
// bisher SUCCEEDED → jetzt WARNING, Benachrichtigung backupDumpFailed unveraendert
public function testCleanRunStillSucceedsAndStoresEmptyReport(): void

// BackupRunStatusAdministrationTest
public function testWarningRunStatusHasVariantAndSnippets(): void
// RUN_VARIANTS enthaelt "warning: 'warning'", Snippet run.status.warning in de-DE ("Mit Warnung") und en-GB ("Completed with warnings")
```

- [ ] **Step 2: Run** (`BackupRunSchemaTest|BackupRunTrackerTest|BackupExecutionTest|BackupRunStatusAdministrationTest`) → FAIL
- [ ] **Step 3: Implementieren.** Snippet `notification.backupDumpIncomplete`:
  de "Backup „{name}“ abgeschlossen, ungültige Datenbankobjekte wurden übersprungen: {warning}",
  en "Backup “{name}” completed, invalid database objects were skipped: {warning}".
  Die Fehlerzeile der Liste (bisher fuer beendete Laeufe) zeigt den Warntext ohne Aenderung.
- [ ] **Step 4: Run** → PASS; Migration lokal: `ddev exec bin/console plugin:update MuckiFacilityPlugin`, dann
  `ddev mysql -e "SHOW COLUMNS FROM muwa_backup_run LIKE 'dump_report'"` → eine Zeile

---

### Task 12: Administration — Check-Anzeige

**Files:**
- Modify: `page/muwa-backup-repository-list/index.js` + `muwa-backup-repository-list.html.twig`,
  `component/muwa-backup-status-dashboard-widget/index.js` (unter
  `src/Resources/app/administration/src/module/muwa-backup-repository/`)
- Test: `tests/Administration/DumpWarningAdministrationTest.php` (neu, Stil wie `BackupRunStatusAdministrationTest`)

**Interfaces:**
- Produces: Konstante `CHECK_STATUS_WARNING_PREFIX = 'database dump incomplete'` in beiden JS-Dateien; Liste:
  Methode `isCheckStatusWarning(item)` + Icon `regular-exclamation-triangle` (Klasse `is--warning`); Widget:
  `checkStatusVariant()` liefert `'warning'`, **vor** dem Error-Muster geprueft

- [ ] **Step 1: Failing tests** — Quelltext-Assertions: Prefix-Konstante identisch zu `Backup::DUMP_INCOMPLETE_PREFIX`
  (ohne `': '`), im Widget steht die Warn-Pruefung im Code vor `CHECK_STATUS_ERROR_PATTERN.test`, Template nutzt
  `isCheckStatusWarning(item)`.
- [ ] **Step 2: Run** → FAIL
- [ ] **Step 3: Implementieren**
- [ ] **Step 4: Run** → PASS; Admin-Build: `ddev exec bin/build-administration.sh`

---

### Task 13: Begleitdatei im Restore-Browser

**Files:**
- Modify: `src/Services/RestoreDirectoryBrowser.php`
- Test: `tests/Services/RestoreDirectoryBrowserTest.php`

**Interfaces:**
- Consumes: `SkippedObjectsWriter::SUFFIX` (Task 6)
- Produces: `RestoreDirectoryBrowser::COMPANION_FILE_SUFFIXES = [SkippedObjectsWriter::SUFFIX]`; `isDumpFile()` →
  `isDownloadableFile()` (Dumps oder Begleitdatei) fuer `downloadable`, `resolveDownloadFile()` und `delete`

- [ ] **Step 1: Failing tests** — `testCompanionFileIsDownloadableAndDeletable()`,
  `testOtherSqlFilesStayNotDownloadable()` (`x.sql`, `x.skipped-objects.sql.bak`)
- [ ] **Step 2: Run** → FAIL
- [ ] **Step 3: Implementieren**
- [ ] **Step 4: Run** → PASS

---

### Task 14: Facility — Doku, Version, Gesamtpruefung

**Files:**
- Modify: `CLAUDE.md` (Abschnitte "Dump-Datei und Shell", "Fehlersemantik", "mysqldump-Optionen", Konfiguration, Entities
  `muwa_backup_run`, MessageQueue/Laufstatus), `CHANGELOG.md`, `composer.json` (`v0.13.0`), `README.md` (Konfiguration),
  `src/Resources/public/administration/**` (Build)

- [ ] **Step 1:** CHANGELOG `v0.13.0`: neue Einstellung `skipInvalidObjects` (Default an, **Verhaltensaenderung**), Laufstatus
  `warning` (auch fuer fortgesetzte Dump-Fehler, bisher `succeeded`), Begleitdatei, Flow-Event, lesbare mysqldump-Meldungen
- [ ] **Step 2:** komplette Unit-Suite, PHPStan, Admin-Build → alles gruen

---

### Task 15: MuckiSafe — Report-API

Repo: `custom/static-plugins/MuckiSafePlugin`, Testbefehl analog mit `phpunit.unit.xml` dieses Plugins.

**Files:**
- Create: `src/DumpReport/DumpReportReader.php`, `src/Controller/DumpReportController.php`
- Modify: `src/Resources/config/services.xml` (Controller mit `controller.service_arguments`, Muster wie
  `BackupPlanController`; `routes.xml` liest die Attribute bereits ein),
  `composer.json` (`muckiware/facility-plugin: ^0.13.0`)
- Test: `tests/DumpReport/DumpReportReaderTest.php`, `tests/Controller/DumpReportControllerTest.php`

**Interfaces:**
- Consumes: Spalte `muwa_backup_run.dump_report` (Task 11), Status-Werte aus `BackupRunStatus`
- Produces:
  - `DumpReportReader::fetchLatest(): list<array{repositoryId: string, repositoryName: string, runId: string, status: string, finishedAt: ?string, report: ?array}>`
    — je **aktivem** Repository der letzte **beendete** Lauf (`finished_at IS NOT NULL`), sortiert nach Name; `report` =
    dekodiertes JSON oder `null`
  - `GET /api/_action/muckisafe/dump-reports` → `{"reports": [...]}`, ACL `muwa_backup_repository:read`

- [ ] **Step 1: Failing tests**

```php
public function testReturnsLatestFinishedRunPerActiveRepository(): void
// Connection-Mock liefert Zeilen; ungueltiges JSON → report null (kein Fehler), Hex-Ids lowercase

public function testControllerRequiresReadPrivilegeAndReturnsReports(): void   // Route-Attribut mit ACL, JSON-Struktur
```

- [ ] **Step 2: Run** → FAIL
- [ ] **Step 3: Implementieren.** SQL mit `ROW_NUMBER() OVER (PARTITION BY backup_repository_id ORDER BY finished_at DESC)`
  (MySQL 8 / MariaDB 10.2+, wie `BackupRunTracker::statusMap()`), Join `muwa_backup_repository` mit `COALESCE(r.active, 0) = 1`.
- [ ] **Step 4: Run** → PASS

---

### Task 16: MuckiSafe — Admin-Uebersicht und Doku

**Files:**
- Create: `src/Resources/app/administration/src/module/muckisafe-dump-reports/` (Modul als `settingsItem` unter
  Einstellungen → Plugins, Seite mit `sw-data-grid`, Snippets de-DE/en-GB)
- Modify: `src/Resources/app/administration/src/main.js`, `README.md`, `CLAUDE.md`, `CHANGELOG.md`, `composer.json` (`v0.3.0`)
- Test: `tests/administration/dump-reports.test.mjs` (Node-Test fuer den Helper, Stil wie die bestehenden `*.test.mjs`)

**Interfaces:**
- Consumes: API aus Task 15
- Produces: Helper `helper/summarize-report.js` → `summarizeReport(report)` liefert
  `{ state: 'clean'|'warning'|'unknown', skippedCount, labels }` (`unknown` bei `report === null`)

- [ ] **Step 1: Failing test** — `summarizeReport(null).state === 'unknown'`, leerer Report → `clean`,
  1 Objekt → `warning` mit `labels: ['view frontend (1356)']`, `definerCheckAvailable: false` → zusaetzlicher Hinweis
- [ ] **Step 2: Run** `node --test custom/static-plugins/MuckiSafePlugin/tests/administration/dump-reports.test.mjs` → FAIL
- [ ] **Step 3: Implementieren.** Spalten: Repository, Laufstatus, beendet, uebersprungene Objekte (Labels), Begleitdatei.
  Standardmaessig nur Repositories mit `state !== 'clean'`, Schalter "Alle anzeigen".
- [ ] **Step 4: Run** → PASS; Admin-Build MuckiSafe

---

### Task 17: End-to-End in muckidrive

Kein neuer Code. muckidrive hat genau den Ausloesefall (View `frontend`).

- [ ] **Step 1:** `ddev exec bin/console plugin:update MuckiFacilityPlugin && ddev exec bin/console plugin:update MuckiSafePlugin && ddev exec bin/console cache:clear`
- [ ] **Step 2:** Backup aus der Administration starten → Lauf `warning`, Check gelb
  `database dump incomplete: skipped 1 object: view frontend (1356)`, Benachrichtigung `backupDumpIncomplete`
- [ ] **Step 3:** Snapshot im Restore-Baum: Dump + `*.skipped-objects.sql` vorhanden und herunterladbar, Begleitdatei
  enthaelt die Definition von `frontend`, nur Kommentarzeilen
- [ ] **Step 4:** Dump in Wegwerf-Schema importieren (`ddev mysql -uroot -proot -e "CREATE DATABASE muwa_restore_test"`,
  Import, Fehlerfreiheit pruefen, `DROP DATABASE muwa_restore_test`)
- [ ] **Step 5:** `skipInvalidObjects` aus → Lauf `warning` mit lesbarer Meldung
  `database dump failed: Dump failed: mysqldump exit code 2: … SHOW FIELDS FROM \`frontend\` … (1356)`; wieder einschalten
- [ ] **Step 6:** MuckiSafe-Uebersicht zeigt das Repository mit `view frontend (1356)`
- [ ] **Step 7:** Ergebnisse dem Nutzer berichten (geaenderte Dateien je Repo, Testergebnisse)
