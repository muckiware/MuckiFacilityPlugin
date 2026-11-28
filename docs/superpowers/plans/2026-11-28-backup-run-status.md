# Backup-Laufstatus in der Repository-Liste — Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Jeder Backup-Lauf wird in `muwa_backup_run` gefuehrt; die Repository-Liste zeigt pro
Repository `waiting`/`running` samt aktuellem Schritt (bzw. das letzte Ergebnis) und aktualisiert
sich per Polling selbst. Manuelle Starts bei belegtem Lock werden eingereiht statt verworfen.

**Architecture:** Ein neuer Service `BackupRun\BackupRunTracker` schreibt per DBAL (keine
DAL-Writes) Laeufe und Schritte, haelt pro Lauf einen eigenen Symfony-Lock als Lebenszeichen und
heilt verwaiste Laeufe (`aborted`/`skipped`). `BackupExecution` startet/beendet Laeufe,
`Services\Backup`, `FilesRunner` und `BackupCommandSubscriber` melden nur Schritte. Der
`CreateBackupHandler` reiht bei belegtem Lock per `DelayStamp` neu ein und wirft nie mehr. Ein
schlanker Endpoint liefert die Status-Map, die Liste mischt sie per Polling in ein reaktives Objekt.

**Tech Stack:** PHP 8.2–8.5, Shopware 6.6 + 6.7 (DBAL 3/4, DAL read-only, Messenger, Symfony
Lock), Admin Vue Options-API (`Component.register`), PHPUnit 11.

**Spec:** `docs/superpowers/specs/2026-11-18-backup-run-status-design.md`

## Global Constraints

- Shopware 6.6 **und** 6.7: kein `new \Doctrine\DBAL\Exception`, DB-Skalare vor Vergleich casten, Pill = `sw-label` (kein 6.7-only-Component).
- Kein Autowiring: jeder neue Service/Controller/Handler in `src/Resources/config/services.xml`; Handler zusaetzlich `messenger.message_handler`-Tag.
- Plugin-Stil beibehalten (kein `final`/`readonly`-Umbau bestehender Klassen; neue Klassen duerfen dem Stil der `Schedule\`-Klassen folgen).
- Messages tragen nie Passwoerter: `CreateBackupMessage` bekommt nur zusaetzlich `?string $runId`.
- Fehlertexte in `muwa_backup_run.error` immer bereinigt (`ErrorSanitizer::sanitize($e, $repositoryPassword)`), max. 1024 Zeichen.
- Ein Fehler im Status-Tracking bricht **nie** ein Backup ab: jeder Tracker-Aufruf aus dem Backup-Pfad ist intern `try/catch` + Log.
- Konstanten (in `BackupRunTracker`): `REQUEUE_DELAY_MS = 30000`, `MAX_WAIT_SECONDS = 21600`, `KEEP_FINISHED_RUNS = 50`, `RUN_LOCK_PREFIX = 'mucki-facility.backup.run.'`, `ERROR_MAX_LENGTH = 1024`, `ERROR_PREVIEW_LENGTH = 300`, `WAIT_EXPIRED_ERROR = 'Maximum waiting time exceeded.'`.
- Fehlercode Doppelstart: HTTP 409, `MUWA_BACKUP_ALREADY_QUEUED`.
- Polling: 5 s solange ein Lauf aktiv ist, sonst 30 s; pausiert bei `document.hidden`.
- Snippets mit Platzhaltern nur per `$t(key, {...})`, nie `$tc`.
- Tests per `ddev exec "cd custom/static-plugins/MuckiFacilityPlugin && /var/www/html/vendor/bin/phpunit -c phpunit.unit.xml"` (vorher `ddev mutagen sync`); neue Testdateien in `phpunit.unit.xml` eintragen. Data-Provider nur `#[DataProvider]` + `static`.
- Version `v0.12.0` (letzter Tag `v0.11.3`), neuer Abschnitt `### [0.12.0]` in `CHANGELOG.md`.

## Review Focus

1. **Worker stirbt mitten im Lauf** (OOM, `kill -9`, Deploy) → Lauf darf nicht ewig `running` bleiben; naechster Status-Abruf zeigt `aborted`, neue Starts sind wieder moeglich. Test: Task 3 `testRunningRunWithFreeRunLockBecomesAborted`.
2. **Zwei schnelle Klicks auf "Backup starten"** (Race) → genau ein Lauf, zweiter Klick 409. Test: Task 7 `testQueueManualLocksRepositoryRowBeforeActiveCheck` (prueft `FOR UPDATE` in Transaktion) + manueller Browser-Test.
3. **Nachrichten aus der Queue vor dem Update** (ohne `runId`) → werden weiter ausgefuehrt, kein `\Error` durch uninitialisierte Property. Test: Task 6 `testLegacyMessageWithoutRunIdStillExecutes`.
4. **Repository waehrend `waiting` geloescht** → Lauf per FK-Cascade weg, Nachricht wird verworfen, keine Exception. Test: Task 6 `testMessageOfDeletedRunIsDropped`.
5. **Tracking-DB-Fehler waehrend eines Backups** (z. B. Tabelle fehlt nach Teil-Migration) → Backup laeuft durch, nur Log. Test: Task 2 `testWriteErrorsAreSwallowedAndLogged`, Task 4 `testTrackerFailureDoesNotAbortBackup`.

---

### Task 1: Schema, DAL-Definition, ACL, Uninstall

**Files:**
- Create: `src/Core/BackupRunStatus.php`, `src/Core/BackupRunStep.php`, `src/Core/BackupRunSource.php`
- Create: `src/Migration/Migration1795860000.php`
- Create: `src/Core/Content/BackupRepository/Runs/BackupRunDefinition.php`, `BackupRunEntity.php`, `BackupRunCollection.php`
- Modify: `src/Core/Content/BackupRepository/BackupRepositoryDefinition.php` (OneToMany `backupRuns`, neben `uploads` Zeile ~122)
- Modify: `src/Resources/config/services.xml` (Definition mit `shopware.entity.definition entity="muwa_backup_run"`)
- Modify: `src/MuckiFacilityPlugin.php:68` (`BackupRunDefinition::ENTITY_NAME` **vor** `BackupRepositoryDefinition::ENTITY_NAME`)
- Modify: `src/Resources/app/administration/src/module/muwa-backup-repository/acl/index.js` (viewer: `'muwa_backup_run:read'`)
- Test: `tests/BackupRun/BackupRunSchemaTest.php`, `tests/MuckiFacilityPluginUninstallTest.php`

**Interfaces:**
- Produces:
  - `enum BackupRunStatus: string { WAITING='waiting'; RUNNING='running'; SUCCEEDED='succeeded'; FAILED='failed'; SKIPPED='skipped'; ABORTED='aborted'; public function isActive(): bool }` (true fuer WAITING/RUNNING)
  - `enum BackupRunStep: string { QUEUED='queued'; WAITING_FOR_LOCK='waiting_for_lock'; PRE_COMMAND='pre_command'; DB_DUMP='db_dump'; DB_UPLOAD='db_upload'; FILES='files'; CHECK='check'; SNAPSHOTS='snapshots'; POST_COMMAND='post_command' }`
  - `enum BackupRunSource: string { MANUAL='manual'; SCHEDULE='schedule'; CLI='cli' }`
  - `BackupRunDefinition::ENTITY_NAME = 'muwa_backup_run'`; Felder `id`, `backupRepositoryId`, `status`, `step`, `stepCurrent`, `stepTotal`, `source`, `error`, `queuedAt`, `startedAt`, `finishedAt`, `createdAt`, `updatedAt`; ManyToOne `backupRepository`.

- [ ] **Step 1: Failing test `BackupRunSchemaTest`**

```php
public function testMigrationCreatesTableWithCascadeAndIndexes(): void
{
    $sql = (new \ReflectionMethod(Migration1795860000::class, 'sql'))->invoke(new Migration1795860000());
    self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `muwa_backup_run`', $sql);
    self::assertStringContainsString('REFERENCES `muwa_backup_repository` (`id`) ON DELETE CASCADE', $sql);
    self::assertStringContainsString('KEY `idx.muwa_backup_run.repository_created` (`backup_repository_id`, `created_at`)', $sql);
    self::assertStringContainsString('KEY `idx.muwa_backup_run.status` (`status`)', $sql);
    self::assertStringContainsString('`error` VARCHAR(1024) NULL', $sql);
}
public function testAllFieldsAreWriteProtectedForGenericApi(): void   // jedes Feld ausser createdAt/updatedAt/Assoc traegt WriteProtected mit Context::SYSTEM_SCOPE
public function testRepositoryExposesBackupRunsWithCascadeDelete(): void  // BackupRepositoryDefinition->getField('backupRuns') hat CascadeDelete
public function testStatusIsActiveOnlyForWaitingAndRunning(): void
```

Im Uninstall-Test die Reihenfolge-Assertion ergaenzen: `muwa_backup_run` wird vor `muwa_backup_repository` gedroppt (Muster wie Zeile 135f. fuer `_uploads`).

- [ ] **Step 2: Tests laufen lassen** — Expected: FAIL (Klassen fehlen).

- [ ] **Step 3: Implementieren.** Migration mit privater `sql()`-Methode (Muster `Migration1792800000`), Spalten exakt laut Spec-Tabelle (`status VARCHAR(16) NOT NULL`, `step VARCHAR(32) NULL`, `step_current`/`step_total INT NULL`, `source VARCHAR(16) NOT NULL`, `queued_at`/`started_at`/`finished_at DATETIME(3) NULL`, `created_at DATETIME(3) NOT NULL`, `updated_at DATETIME(3) NULL`), `utf8mb4`. Definition analog `BackupRepositoryUploadsDefinition`, alle Datenfelder `ApiAware` + `WriteProtected(Context::SYSTEM_SCOPE)`. OneToMany `backupRuns` mit `CascadeDelete` wie `uploads`.

- [ ] **Step 4: Tests laufen lassen** — Expected: PASS. Zusaetzlich `ddev exec bin/console database:migrate --all MuckiFacilityPlugin` → Tabelle existiert.

- [ ] **Step 5: Commit** — `feat: add muwa_backup_run table and read-only entity`

---

### Task 2: BackupRunTracker — Lauf-Lebenszyklus

**Files:**
- Create: `src/BackupRun/BackupRunTracker.php`, `src/BackupRun/BackupRunState.php`, `src/BackupRun/Exception/BackupAlreadyQueuedException.php`
- Modify: `src/Resources/config/services.xml` (Args: `Doctrine\DBAL\Connection`, `lock.factory`, `Psr\Log\LoggerInterface`, `MuckiFacilityPlugin\Services\Helper`)
- Test: `tests/BackupRun/BackupRunTrackerTest.php`

**Interfaces:**
- Consumes: Enums aus Task 1; `Helper::normalizeUuidToBytes()`.
- Produces (alle Ids hex):
  - `create(string $repositoryId, BackupRunSource $source): ?string` — `waiting`/`queued`, `queued_at = now`; raeumt danach ab (alle abgeschlossenen Laeufe des Repositories ausser den neuesten `KEEP_FINISHED_RUNS`). Fehler → Log, `null`.
  - `queueManual(string $repositoryId): string` — in einer Transaktion: `SELECT id FROM muwa_backup_repository WHERE id = :id FOR UPDATE`, dann aktiver Lauf vorhanden → `BackupAlreadyQueuedException`, sonst Insert wie `create(..., MANUAL)`. **Wirft** DB-Fehler (Web-Request, kein Backup-Pfad).
  - `start(string $runId): void` — erwirbt Lock `RUN_LOCK_PREFIX.$runId` (TTL `null`), haelt ihn als Property, setzt `running`, `started_at`, `step = NULL`, merkt `$runId` als aktiven Lauf.
  - `step(BackupRunStep $step, ?int $current = null, ?int $total = null): void` — nur fuer den aktiven Lauf, sonst No-Op.
  - `pathProgress(int $current, int $total): void` — setzt nur `step_current`/`step_total` des aktiven Laufs.
  - `markWaitingForLock(string $runId): void` — `step = waiting_for_lock`, nur wenn `status = waiting`.
  - `finish(string $runId, BackupRunStatus $status, ?string $error = null): void` — `WHERE status IN ('waiting','running')` (idempotent), `finished_at`, Fehler auf `ERROR_MAX_LENGTH` gekuerzt; gibt den Lauf-Lock frei und loescht den aktiven Lauf im `finally`, wenn es der aktive war.
  - `findRun(string $runId): ?BackupRunState` — `final readonly class BackupRunState { public function __construct(public BackupRunStatus $status, public ?string $error, public \DateTimeImmutable $queuedAt) {} }`, `null` wenn nicht vorhanden.
  - Zeitstempel UTC im Format `Y-m-d H:i:s.v`.

- [ ] **Step 1: Failing tests** (Connection, LockFactory, Logger gemockt, Stil wie `RunScheduledBackupHandlerTest`)

```php
testCreateInsertsWaitingRunWithQueuedStepAndPrunesOldRuns()   // Insert-Params: status 'waiting', step 'queued', source 'manual'; zweites Statement ist DELETE mit LIMIT/OFFSET 50 bzw. NOT IN (... LIMIT 50)
testQueueManualThrowsWhenActiveRunExists()                    // fetchOne liefert aktive Id → BackupAlreadyQueuedException, kein INSERT, rollBack
testQueueManualLocksRepositoryRowBeforeActiveCheck()          // erstes SQL im Transaktionsblock enthaelt 'FOR UPDATE'
testStartAcquiresRunLockAndMarksRunning()                     // createLock('mucki-facility.backup.run.<id>', null), UPDATE status 'running'
testStepWithoutActiveRunDoesNothing()                         // executeStatement never
testFinishTruncatesErrorAndReleasesRunLock()                  // error mit 2000 Zeichen → 1024; lock->release once
testWriteErrorsAreSwallowedAndLogged()                        // executeStatement wirft → step()/finish()/create() werfen nicht, logger->error once je Aufruf, create() liefert null
```

- [ ] **Step 2:** Tests laufen lassen — Expected: FAIL.
- [ ] **Step 3:** Implementieren (Methoden ≤ ~30 Zeilen, Logging mit `PluginDefaults::DEFAULT_LOGGER_CONFIG`). Prune als zwei Statements, weil MySQL kein `LIMIT` in `IN`-Subqueries erlaubt: Ids der neuesten 50 abgeschlossenen per `fetchFirstColumn`, dann `DELETE ... WHERE backup_repository_id = :id AND status NOT IN ('waiting','running') AND id NOT IN (:keep)` (`ArrayParameterType::BINARY`, vorhanden in DBAL 3.6+ und 4 — beide Shopware-Majors liegen darueber).
- [ ] **Step 4:** Tests laufen lassen — Expected: PASS.
- [ ] **Step 5: Commit** — `feat: add backup run tracker`

---

### Task 3: Tracker — Selbstheilung und Status-Map

**Files:**
- Modify: `src/BackupRun/BackupRunTracker.php`
- Test: `tests/BackupRun/BackupRunTrackerHealTest.php`

**Interfaces:**
- Produces:
  - `heal(): void` — (a) jeder `running`-Lauf, dessen Lauf-Lock per `acquire(false)` erworben werden kann (danach sofort `release()`), wird `aborted`; (b) `waiting`-Laeufe mit `queued_at < now - MAX_WAIT_SECONDS` werden `skipped` mit `WAIT_EXPIRED_ERROR`. Der eigene aktive Lauf wird uebersprungen. Wirft nie.
  - `statusMap(): array<string, array{id:string,status:string,step:?string,stepCurrent:?int,stepTotal:?int,queuedAt:?string,startedAt:?string,finishedAt:?string,error:?string}>` — Key = Repository-Id hex. Eine Abfrage: `ROW_NUMBER() OVER (PARTITION BY backup_repository_id ORDER BY (status IN ('waiting','running')) DESC, created_at DESC)`, nur `rn = 1`. Zeiten als ISO 8601 UTC (`Y-m-d\TH:i:s.vP`), `error` auf `ERROR_PREVIEW_LENGTH` gekuerzt, Ints gecastet.

- [ ] **Step 1: Failing tests**

```php
testRunningRunWithFreeRunLockBecomesAborted()      // lock->acquire(false) true → UPDATE status 'aborted', release once
testRunningRunWithHeldRunLockStaysRunning()        // acquire false → kein UPDATE
testWaitingRunOlderThanSixHoursBecomesSkipped()    // UPDATE-Params: status 'skipped', error 'Maximum waiting time exceeded.', Grenze = now - 21600 s (±2 s)
testStatusMapCastsIntsAndFormatsDatesAsIso()       // fetchAllAssociative-Row mit '2' / '2026-11-18 03:12:00.000' → stepCurrent 2, startedAt '2026-11-18T03:12:00.000+00:00'
testStatusMapTruncatesError()                       // 500 Zeichen → 300
testHealNeverThrows()
```

- [ ] **Step 2:** FAIL. **Step 3:** implementieren. **Step 4:** PASS.
- [ ] **Step 5: Commit** — `feat: detect aborted and expired backup runs`

---

### Task 4: BackupExecution fuehrt Laeufe

**Files:**
- Modify: `src/Schedule/BackupExecution.php`, `src/Resources/config/services.xml:493` (4. Arg `BackupRunTracker`)
- Test: `tests/Schedule/BackupExecutionTest.php` (bestehende Tests um Tracker-Mock ergaenzen)

**Interfaces:**
- Consumes: `BackupRunTracker::create/start/finish`, `Backup::getCheckFailure()`, `ErrorSanitizer::sanitize()`.
- Produces:
  - `execute(string $repositoryId, ?string $runId = null): void` — ohne `$runId`: `create($repositoryId, BackupRunSource::CLI)`. Globaler Lock belegt → `BackupAlreadyRunningException`, Lauf bleibt `waiting` (Aufrufer entscheidet). Danach `start($runId)`; Ende: `succeeded`; Exception aus `createBackup()`/`prepareCreateBackup()` → `failed` mit `ErrorSanitizer::sanitize($e, <Passwort falls Settings geladen>)`; `BackupRepositoryInactiveException` → `skipped` mit `DueScheduleDispatcher::INACTIVE_REPOSITORY_ERROR`; `getCheckFailure() !== null` → `failed` mit diesem Text **und** Benachrichtigung `backupFailed` (statt `backupSucceeded`), Parameter `error` = Check-Fehler; Dump-Fehler → `succeeded` mit `error` = Dump-Fehler (Benachrichtigung bleibt `backupDumpFailed`).
  - `notifyWaitExpired(string $repositoryId): void` — `backupFailed` mit `error = BackupRunTracker::WAIT_EXPIRED_ERROR`, Name ueber `prepareCreateBackup()` (Fallback: Repository-Id), wirft nie.

- [ ] **Step 1: Failing tests**

```php
testSuccessfulRunIsStartedAndFinishedAsSucceeded()   // start('run-id') once, finish('run-id', SUCCEEDED, null) once
testRunWithoutRunIdCreatesCliRun()                   // create('repository-id', BackupRunSource::CLI) → 'new-run'
testBusyGlobalLockLeavesRunWaiting()                 // acquire false → BackupAlreadyRunningException, start/finish never
testFailedBackupIsFinishedWithSanitizedError()       // createBackup wirft 'pw secret123 bad', Settings-Passwort 'secret123' → finish(..., FAILED, string ohne 'secret123'); Exception wird weitergeworfen
testRedCheckFinishesRunAsFailedAndNotifiesFailure()  // getCheckFailure 'check failed: x' → finish(FAILED,'check failed: x'), 2. Notification snippet backupFailed
testInactiveRepositoryFinishesRunAsSkipped()
testTrackerFailureDoesNotAbortBackup()               // Tracker-Mock wirft nicht (Vertrag), aber create() liefert null → execute laeuft ohne Lauf durch (start/finish werden mit null nicht aufgerufen)
```

- [ ] **Step 2:** FAIL. **Step 3:** implementieren; `finish` im `finally`-Pfad so, dass jeder Ausgang genau einmal einen Endstatus setzt. **Step 4:** PASS (inkl. bestehender Tests).
- [ ] **Step 5: Commit** — `feat: track backup runs in BackupExecution`

---

### Task 5: Schritte melden (Backup, FilesRunner, Command-Subscriber)

**Files:**
- Modify: `src/Services/Backup.php` (Konstruktor: letzter Param `protected ?BackupRunTracker $runTracker = null`; `createBackup()` Zeilen ~186–213, `runDatabaseBackup()` ~350–356, `runFilesBackup()` ~373–383)
- Modify: `src/Backup/BackupRunnerFactory.php` (letzter Ctor-Param `?BackupRunTracker $runTracker = null`, an `FilesRunner` durchreichen)
- Modify: `src/Backup/Files/FilesRunner.php` (letzter Ctor-Param `protected ?BackupRunTracker $runTracker = null`; in der Pfad-Schleife vor `createBackup()` `pathProgress($index + 1, $totalCounter)`)
- Modify: `src/Subscriber/BackupCommandSubscriber.php` (2. Ctor-Param Tracker; `PRE_COMMAND`/`POST_COMMAND` nur wenn `BackupRepository::isCommandConfigured($type, $command)`)
- Modify: `src/Resources/config/services.xml` (drei Services)
- Test: `tests/Services/LifecycleEventDispatchTest.php` (Helper `new Backup(...)` Zeile ~551), `tests/Backup/Files/FilesRunnerTest.php`, `tests/Subscriber/BackupCommandSubscriberTest.php`

**Interfaces:**
- Consumes: `BackupRunTracker::step()`, `pathProgress()` (No-Op ohne aktiven Lauf — deshalb fuer `muckiware:db:dump`/`backup:check` unschaedlich).
- Reihenfolge der Meldungen in `createBackup()`: `PRE_COMMAND` (Subscriber) → `DB_DUMP` → `DB_UPLOAD` → `FILES` (0/N, N = `count($cachePaths)`) → `CHECK` (vor `createCheckItem()`) → `SNAPSHOTS` (vor `saveSnapshots()`) → `POST_COMMAND` (Subscriber).

- [ ] **Step 1: Failing tests**

```php
// LifecycleEventDispatchTest
testRunReportsStepsInOrder()            // Tracker-Mock sammelt step()-Aufrufe: [db_dump, db_upload, files(0,2), check, snapshots] bei Typ completeDatabaseSingleFile + 2 Pfaden
testFilesOnlyRunSkipsDatabaseSteps()    // Typ noneDatabase → [files(0,1), check, snapshots]
// FilesRunnerTest
testReportsPathProgressPerPath()        // 3 Pfade → pathProgress(1,3), (2,3), (3,3)
// BackupCommandSubscriberTest
testPreCommandStepOnlyWhenConfigured()  // ohne Command: step never; mit Command: step(PRE_COMMAND) once vor execute()
```

- [ ] **Step 2:** FAIL. **Step 3:** implementieren. **Step 4:** PASS (gesamte Unit-Suite, weil `Backup`-Ctor sich aendert).
- [ ] **Step 5: Commit** — `feat: report backup run steps`

---

### Task 6: CreateBackupHandler — Einreihen, Maximalwartezeit, keine Retries

**Files:**
- Modify: `src/MessageQueue/Message/CreateBackupMessage.php` → `__construct(public string $repositoryId, public ?string $runId = null)`
- Modify: `src/MessageQueue/Handler/CreateBackupHandler.php`, `src/Resources/config/services.xml:421`
- Test: `tests/Schedule/CreateBackupHandlerTest.php` (`testOtherFailuresAreStillThrown` entfaellt → durch `testFailedBackupIsNotRedelivered` ersetzen)

**Interfaces:**
- Consumes: `BackupExecution::execute/notifyWaitExpired`, Tracker `heal/findRun/markWaitingForLock/finish/create`, `SettingsInterface::isEnabled()`, `messenger.default_bus`, Logger.
- Ctor: `(BackupExecution $execution, BackupRunTracker $runTracker, MessageBusInterface $messageBus, SettingsInterface $pluginSettings, LoggerInterface $logger)`.
- Ablauf `__invoke`:
  1. `$runId = $message->runId ?? null;` (alte serialisierte Messages: Property evtl. uninitialisiert — nur `??` verwenden). Ohne Id: `execute($repositoryId)` wie bisher (legt CLI-Lauf an), Exceptions loggen, nie werfen.
  2. `heal()`; `findRun($runId)`: `null` → return; `skipped` mit `WAIT_EXPIRED_ERROR` → `notifyWaitExpired()`, return; nicht `waiting` → return.
  3. Plugin deaktiviert → `finish(SKIPPED, DueScheduleDispatcher::INACTIVE_PLUGIN_ERROR)`, return.
  4. `execute($repositoryId, $runId)`; `BackupAlreadyRunningException` → `markWaitingForLock($runId)` und `dispatch($message, [new DelayStamp(BackupRunTracker::REQUEUE_DELAY_MS)])`; `BackupRepositoryInactiveException` → return; sonstige `\Throwable` → Log, return.

- [ ] **Step 1: Failing tests**

```php
testBusyLockRequeuesSameMessageWithDelay()       // bus->dispatch(same $message, [DelayStamp]) mit getDelay() === 30000; markWaitingForLock once
testExpiredRunIsDroppedAndNotified()             // findRun → SKIPPED + WAIT_EXPIRED_ERROR; execute never; notifyWaitExpired once
testMessageOfDeletedRunIsDropped()               // findRun null → execute never, dispatch never
testAbortedRunIsDropped()                        // findRun ABORTED → execute never
testDisabledPluginSkipsRun()                     // finish(run, SKIPPED, INACTIVE_PLUGIN_ERROR)
testFailedBackupIsNotRedelivered()               // execute wirft RuntimeException → kein throw, logger->error once
testLegacyMessageWithoutRunIdStillExecutes()     // new CreateBackupMessage('bb') → execute('bb') ohne runId
```

- [ ] **Step 2:** FAIL. **Step 3:** implementieren. **Step 4:** PASS.
- [ ] **Step 5: Commit** — `feat: queue manual backups while another backup runs`

---

### Task 7: BackupController — Lauf anlegen, 409 bei Doppelstart

**Files:**
- Modify: `src/Controller/BackupController.php`, `src/Resources/config/services.xml:9` (3. Arg Tracker)
- Modify: `src/Resources/app/administration/src/module/muwa-backup-repository/page/muwa-backup-repository-detail/index.js:986` (Fehlercode `MUWA_BACKUP_ALREADY_QUEUED` → Snippet `muwa-backup-repository.create.backupAlreadyQueued`)
- Modify: `snippet/de-DE.json`, `snippet/en-GB.json` (`create.backupAlreadyQueued`: de „Für dieses Repository wartet oder läuft bereits ein Backup.“ / en „A backup of this repository is already waiting or running.“)
- Test: `tests/Controller/BackupControllerTest.php`, `tests/Administration/BackupRunStatusAdministrationTest.php` (neu, nur Detail-Teil hier)

**Interfaces:**
- Consumes: Tracker `heal()`, `queueManual()`, `finish()`.
- Ablauf nach den bestehenden Inactive-/Privileg-Pruefungen: `heal()` → `queueManual($id)` (Exception → 409 `{errors:[{code:'MUWA_BACKUP_ALREADY_QUEUED', detail:'A backup of this repository is already waiting or running.'}]}`) → `dispatch(new CreateBackupMessage($id, $runId))`; scheitert der Dispatch → `finish($runId, FAILED, ErrorSanitizer::sanitize($e))` und weiterwerfen. Antwort bleibt 204.

- [ ] **Step 1: Failing tests**

```php
testStartQueuesRunAndDispatchesRunId()      // dispatch-Arg: CreateBackupMessage mit runId 'run-id'; Response 204
testSecondStartReturnsConflict()            // queueManual wirft → 409, code MUWA_BACKUP_ALREADY_QUEUED, dispatch never
testInactiveRepositoryCreatesNoRun()        // queueManual never
testHealRunsBeforeConflictCheck()           // Aufrufreihenfolge heal → queueManual
// Administration
testDetailPageShowsAlreadyQueuedMessage()   // index.js enthaelt "'MUWA_BACKUP_ALREADY_QUEUED'" und "create.backupAlreadyQueued"; beide Snippet-Dateien enthalten den Key
```

Bestehende Controller-Tests auf den neuen Konstruktor anpassen.
- [ ] **Step 2:** FAIL. **Step 3:** implementieren. **Step 4:** PASS.
- [ ] **Step 5: Commit** — `feat: reject duplicate backup starts with 409`

---

### Task 8: Zeitplan- und CLI-Laeufe

**Files:**
- Modify: `src/Schedule/Handler/RunScheduledBackupHandler.php`, `src/Commands/BackupCreate.php`, `services.xml` (beide +Tracker)
- Test: `tests/Schedule/RunScheduledBackupHandlerTest.php`, `tests/Schedule/BackupCreateCommandTest.php`

**Interfaces:**
- `RunScheduledBackupHandler`: nach erfolgreichem `status = 'running'`-Update `create($repositoryId, BackupRunSource::SCHEDULE)` und `execute($repositoryId, $runId)`; `BackupAlreadyRunningException` → zusaetzlich `finish($runId, SKIPPED, $e->getMessage())`. Fruehe Returns (Plugin/Repository inaktiv) legen keinen Lauf an. Kein Einreihen.
- `BackupCreate`: `create($id, BackupRunSource::CLI)` vor `execute($id, $runId)`; `BackupAlreadyRunningException` → `finish($runId, SKIPPED, msg)`, Ausgabe und `FAILURE` wie bisher.

- [ ] **Step 1: Failing tests**

```php
testScheduledRunCreatesScheduleRun()             // create(repo, SCHEDULE) once, execute(repo, 'run-id')
testLockContentionMarksScheduleRunSkipped()      // finish('run-id', SKIPPED, 'Another backup is already running.')
testInactiveRepositoryCreatesNoRun()
testCliCreatesCliRunAndSkipsOnBusyLock()         // BackupCreateCommandTest
```

- [ ] **Step 2:** FAIL. **Step 3:** implementieren. **Step 4:** PASS.
- [ ] **Step 5: Commit** — `feat: track scheduled and CLI backup runs`

---

### Task 9: Status-Endpoint

**Files:**
- Create: `src/Controller/BackupRunController.php`
- Modify: `services.xml` (public, `setContainer` wie `BackupController`)
- Test: `tests/Controller/BackupRunControllerTest.php`, `tests/Controller/RouteAclTest.php` (Provider-Eintrag `'backup run status' => [BackupRunController::class, 'status', ['muwa_backup_repository:read']]`)

**Interfaces:**
- Consumes: Tracker `heal()`, `statusMap()`.
- Produces: `GET /api/_action/muwa/backup/runs/status`, Name `api.action.muwa.backup.runs.status`, ACL `muwa_backup_repository:read`, Antwort `{"runs": {<repositoryId>: {...}}}`; leere Map als JSON-Objekt (`new \ArrayObject()` bzw. `JSON_FORCE_OBJECT` nur fuer `runs`), damit das Admin nie ein Array bekommt.

- [ ] **Step 1: Failing tests**

```php
testStatusHealsBeforeReadingMap()     // heal vor statusMap
testStatusReturnsRunsKeyedByRepository()
testEmptyMapIsJsonObject()            // Response-Body === '{"runs":{}}'
```

- [ ] **Step 2:** FAIL. **Step 3:** implementieren. **Step 4:** PASS inkl. `testEveryRouteInControllerNamespaceIsCovered`.
- [ ] **Step 5: Commit** — `feat: add backup run status endpoint`

---

### Task 10: Admin — Spalte „Backup-Status“ mit Polling

**Files:**
- Modify: `src/Resources/app/administration/src/module/muwa-backup-repository/page/muwa-backup-repository-list/index.js`, `muwa-backup-repository-list.html.twig`, `.scss`
- Modify: `snippet/de-DE.json`, `snippet/en-GB.json`
- Test: `tests/Administration/BackupRunStatusAdministrationTest.php`

**Interfaces:**
- Consumes: Endpoint aus Task 9.
- Produces (Komponente):
  - data: `runStatus: {}`, `runPollTimer: null`, `httpClient: null`; Konstanten `RUN_POLL_ACTIVE_MS = 5000`, `RUN_POLL_IDLE_MS = 30000`, `ACTIVE_RUN_STATUSES = ['waiting', 'running']`.
  - Spalte `{ property: 'backupRunStatus', label: 'muwa-backup-repository.list.column-backup-run-status', sortable: false, allowResize: true }` direkt nach `active`.
  - Methoden: `loadRunStatus()` (GET mit `getApiHeader()` — Kopie aus Detail-Seite; Ergebnis per Key in `runStatus` gemischt, **nicht** `getList()`), `scheduleRunPoll()`, `stopRunPoll()`, `hasActiveRun()`, `getRun(item)`, `getRunVariant(status)` (`waiting` → `neutral`, `running` → `info`, `succeeded` → `success`, `failed`/`aborted` → `danger`, `skipped` → `warning`), `formatRunStep(run)`.
  - Uebergang aktiv → abgeschlossen bei einem Repository → genau einmal `getList()`.
  - Start in `created()` wenn `tab === 'repositoryList'`; `watch` auf `tab` startet/stoppt; `beforeUnmount()` stoppt; `visibilitychange`-Listener: bei `document.hidden` stoppen, beim Zurueckkehren sofort laden; Listener in `beforeUnmount` entfernen.
- Template `#column-backupRunStatus="{ item }"`: kein Lauf → `–`; Zeile 1 `<sw-label :variant="getRunVariant(run.status)" appearance="pill">` mit `$t('muwa-backup-repository.run.status.' + run.status)`, bei abgeschlossenem Lauf dahinter `dateFilter(run.finishedAt, { hour: '2-digit', minute: '2-digit' })`; Zeile 2 `formatRunStep(run)`, bei `failed` `:title="run.error"`.
- Snippets `muwa-backup-repository.run.status.{waiting,running,succeeded,failed,skipped,aborted}`, `run.step.{queued,waiting_for_lock,pre_command,db_dump,db_upload,files,check,snapshots,post_command}` (de laut Spec-Tabelle; `files`: „Dateien: Pfad {current}/{total}“ / „Files: path {current}/{total}“), `list.column-backup-run-status` („Backup-Status“ / „Backup status“).

- [ ] **Step 1: Failing test** (String-Asserts im Stil `NextScheduledBackupAdministrationTest`)

```php
testListDefinesUnsortableRunStatusColumnAfterActive()  // property 'backupRunStatus' steht zwischen 'active' und 'checkStatus', sortable: false
testPollingUsesStatusEndpointAndAdaptiveInterval()     // '/_action/muwa/backup/runs/status', 'RUN_POLL_ACTIVE_MS = 5000', 'RUN_POLL_IDLE_MS = 30000', 'document.hidden', 'beforeUnmount'
testPollingDoesNotReloadEntityListOnEveryTick()        // loadRunStatus-Body enthaelt kein 'this.getList()'
testTemplateUsesSwLabelPillAndStepLine()               // '#column-backupRunStatus="{ item }"', '<sw-label', 'getRunVariant(', 'formatRunStep('
testRunSnippetsExistInBothLanguages()                  // alle 6 Status- + 9 Step-Keys in de-DE und en-GB, files-Snippet enthaelt '{current}' und '{total}'
testStepSnippetUsesTInsteadOfTc()                      // index.js enthaelt "this.$t('muwa-backup-repository.run.step.files'" und kein "$tc('muwa-backup-repository.run."
```

- [ ] **Step 2:** FAIL. **Step 3:** implementieren; danach `bin/build-administration.sh` (bzw. Plugin-Admin-Build) — Expected: Build ohne Fehler, `npm run eslint` sauber.
- [ ] **Step 4:** Tests PASS.
- [ ] **Step 5: Commit** — `feat: show backup run status in repository list`

---

### Task 11: Doku, Version, Browser-Abnahme

**Files:**
- Modify: `composer.json` (`"version": "v0.12.0"`), `CHANGELOG.md` (`### [0.12.0]` mit Added/Changed: Laufstatus-Spalte, Einreihen, 409, keine Messenger-Retries fuer fehlgeschlagene Backups, roter Check = `failed`), `README.md` (Abschnitt Laufstatus + Voraussetzung gemeinsamer Lock-Store `LOCK_DSN` fuer Web und Worker; Redis-Store ohne TTL ungeeignet fuer die Haenger-Erkennung), `CLAUDE.md` (Entity-Tabelle `muwa_backup_run`, Route-Tabelle, MessageQueue-Abschnitt `CreateBackupHandler` wirft nicht mehr, Version)

- [ ] **Step 1:** Doku schreiben.
- [ ] **Step 2:** Komplette Unit-Suite + PHPStan: `ddev exec "cd custom/static-plugins/MuckiFacilityPlugin && /var/www/html/vendor/bin/phpunit -c phpunit.unit.xml"` und `composer run-script phpstan` — Expected: gruen.
- [ ] **Step 3: Browser-Abnahme** (Worker laeuft: `ddev exec bin/console messenger:consume async -vv`):
  - Zwei Repositories nacheinander starten → eines `running` mit wanderndem Schritt, das andere `waiting` / „Wartet auf laufenden Vorgang“, wechselt danach selbst auf `running`.
  - Gleiches Repository zweimal starten → Benachrichtigung „wartet oder läuft bereits“.
  - Worker waehrend eines Laufs killen → innerhalb eines Polling-Intervalls `aborted`, Neustart moeglich.
  - Nach Abschluss aktualisieren sich „Letzter Check“/„Letztes Backup“ ohne Seiten-Reload; Sortierung/Suche bleiben erhalten.
- [ ] **Step 4: Commit** — `docs: document backup run status, bump to v0.12.0`
