# Backup-Mail-Benachrichtigung Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Nach jedem Backup-Lauf einen Flow-Builder-Trigger (Erfolg / Fehler) ausloesen und per Migration je ein Mail-Template plus einen **inaktiven** Flow mitliefern.

**Architecture:** `BackupExecution::executeTracked()` kennt am Ende den Run-Status; waehrend des Laufs sammelt ein Logger-Decorator (`BackupRunLogCollector`) alle geloggten Fehler, `Backup` merkt sich die `restic check`-Ausgabe. Ein neuer `BackupResultEventDispatcher` baut daraus samt Zusammenfassung (`summary`) `BackupSucceededEvent` / `BackupFailedEvent` (Flow-Events, `MailAware`) und dispatcht sie fehlertolerant. Eine Plugin-Migration legt einmalig Mail-Template-Typen, Templates (alle Sprachen) und Flows (`active = 0`, `action.mail.send` an Admin-User) per SQL an; Uninstall ohne `keepUserData` raeumt sie ab.

**Tech Stack:** PHP 8.3–8.5, Shopware 6.6.10 / 6.7 (DBAL 3 + 4), PHPUnit 11.

**Spec:** `docs/superpowers/specs/2026-12-08-backup-mail-notification-design.md`

## Global Constraints

- Muss in Shopware `~6.6.10.14 || ~6.7.6` laufen; keine Core-Helper nutzen, die es in 6.6.10 evtl. nicht gibt (`CreateMailTemplateTrait`, `MailTemplateCreateStruct`).
- Plugin-Stil (CLAUDE.md des Plugins): Namespace `MuckiFacilityPlugin\`, `declare(strict_types=1)`, Datei-Kopfkommentar wie bestehende Dateien, Properties `protected`, **kein** Autowiring — jeder Service in `src/Resources/config/services.xml`.
- Event-Namen exakt: `mucki_facility.backup.succeeded`, `mucki_facility.backup.failed` (zugleich `technical_name` der Mail-Template-Typen).
- Status-Zuordnung: `succeeded` → succeeded-Event; `warning` und `failed` → failed-Event; `skipped`/`aborted`/`waiting` → kein Event.
- Flows werden mit `active = 0` angelegt und von der Migration nie wieder angefasst, wenn sie existieren.
- Event-Daten nie mit Secrets: `message` ist immer der bereits sanitisierte `$error` aus `executeTracked()`; `summary` wird mit dem Repository-Passwort maskiert (`***`), per `mb_scrub` bereinigt und auf `BackupRunLogCollector::MAX_SUMMARY_LENGTH = 20000` Zeichen gekuerzt (Suffix `\n[truncated]`).
- Zusammenfassung: Erfolg = vollstaendige `restic check`-Ausgabe; Fehler/Warnung = alle waehrend des Laufs geloggten Eintraege ab Level `error`, Format je Eintrag `[Y-m-d H:i:s] ERROR: <message>`, Eintraege durch Leerzeile getrennt; leer → sanitisierte Fehlermeldung, bei `warning` mit vorangestellter Dump-Warnung.
- Kein Commit (Memory „Git-Workflow Mucki-Plugins“): Aenderungen bleiben uncommitted; nach jedem Task Zusammenfassung + auf Freigabe warten.
- Tests nur per `ddev exec` im Container; vorher `ddev mutagen sync`. Unit: `-c phpunit.unit.xml` (neue Dateien dort eintragen), Integration: `-c phpunit.xml`.

## Review Focus

1. **Event-Dispatch wirft** (Flow-Executor, Mailer, DB weg) → Backup-Status und Exception-Weitergabe von `executeTracked()` bleiben unveraendert, Fehler wird geloggt. → Test in Task 3.
2. **Settings nicht ladbar** (`prepareCreateBackup()` wirft, z. B. Repository geloescht) → failed-Event mit `backupRepositoryName` = Repository-Id, kein Folgefehler. → Test in Task 3.
3. **Shop mit dritter Sprache als Systemsprache** (z. B. `fr-FR`) und zusaetzlicher `de-CH` → jede Sprache bekommt eine Template-/Typ-Uebersetzung, de-* deutsch, Rest englisch; sonst zeigt der Admin leere Templates. → Test in Task 4.
4. **Migration zweimal / Flow vom Nutzer aktiviert oder geaendert** → zweiter Lauf aendert weder `active` noch Sequenz noch Template-Text, legt nichts doppelt an. → Test in Task 4.
5. **Run ohne Run-Id oder `findRun()` wirft** → Event trotzdem, `source` leer. → Test in Task 3.
6. **Langlebiger Messenger-Worker** → Collector-Puffer eines Laufs taucht nie in der Mail des naechsten Laufs auf; ein Fehler ausserhalb eines Laufs (z. B. Mirror-Handler danach) wird nicht gesammelt. → Test in Task 3a.
7. **Riesige Fehlerausgabe / ungueltiges UTF-8 / Passwort im Kommando** → Mail bleibt versendbar, Passwort maskiert. → Test in Task 3a.

---

### Task 0: Branch

- [ ] **Step 1:** Mit dem User klaeren, ob von `main` oder vom aktuellen Branch `fix/backup-start-null-exclude-patterns` abgezweigt wird; dann `git switch -c feat/backup-mail-notification`. Spec + Plan (untracked) wandern mit.

### Task 1: Ergebnis-Struct und Flow-Events

**Files:**
- Create: `src/Entity/BackupResult.php`
- Create: `src/Events/AbstractBackupResultEvent.php`, `src/Events/BackupSucceededEvent.php`, `src/Events/BackupFailedEvent.php`
- Modify: `src/Subscriber/RepositoryUploadBusinessEventSubscriber.php` (Klassenliste um beide Events erweitern, Docblock anpassen)
- Test: `tests/Events/BackupResultEventTest.php`, `tests/Subscriber/RepositoryUploadBusinessEventSubscriberTest.php` (erweitern), `phpunit.unit.xml` (neue Datei eintragen)

**Interfaces:**
- Produces:
  - `final readonly class BackupResult` mit Konstruktor `(string $backupRepositoryId, string $backupRepositoryName, BackupRunStatus $status, ?BackupRunSource $source, \DateTimeImmutable $startedAt, \DateTimeImmutable $finishedAt, ?string $message, string $summary = '')` und gleichnamigen public Properties.
  - `abstract class AbstractBackupResultEvent extends Event implements FlowEventAware, MailAware, ScalarValuesAware`, Konstruktor `(protected BackupResult $result, protected Context $context)`, `getResult(): BackupResult`. Muster: `AbstractRepositoryUploadEvent`.
  - `BackupSucceededEvent::EVENT_NAME = 'mucki_facility.backup.succeeded'`, `BackupFailedEvent::EVENT_NAME = 'mucki_facility.backup.failed'`.

- [ ] **Step 1: Failing tests** in `BackupResultEventTest`:
  - `testEventNames`: `getName()` liefert die beiden Konstanten; `BusinessEventCollector`-tauglich: `(new \ReflectionClass(BackupFailedEvent::class))->newInstanceWithoutConstructor()->getName()` funktioniert.
  - `testAvailableDataMatchesValueKeys`: `array_keys(getAvailableData()->toArray())` === `array_keys(getValues())` === `['backupRepositoryId','backupRepositoryName','status','source','startedAt','finishedAt','message','summary']`.
  - `testValues`: Result mit `WARNING`, `BackupRunSource::SCHEDULE`, Zeiten `2026-12-08T10:00:00+00:00` / `…10:05:00+00:00`, message `'dump incomplete'` → `status` `'warning'`, `source` `'schedule'`, Zeiten `DATE_ATOM`, `message` und `summary` unveraendert.
  - `testNullSourceAndMessageBecomeEmptyStrings`: `source` `''`, `message` `''`.
  - `testMailStructIsEmptyAndNoSalesChannel`: `getMailStruct()->getRecipients()` === `[]`, `getSalesChannelId()` === `null`.
  - Subscriber-Test: gesammelte Definitionen enthalten zusaetzlich beide neuen Namen.
- [ ] **Step 2:** `ddev exec "cd custom/static-plugins/MuckiFacilityPlugin && /var/www/html/vendor/bin/phpunit -c phpunit.unit.xml --filter 'BackupResultEventTest|RepositoryUploadBusinessEventSubscriberTest'"` → FAIL (Klassen fehlen).
- [ ] **Step 3:** Klassen implementieren; `getAvailableData()` statisch, alles `ScalarValueType::TYPE_STRING`.
- [ ] **Step 4:** Gleicher Befehl → PASS.
- [ ] **Step 5:** Zusammenfassung, auf Freigabe warten.

### Task 2: Run-Quelle aus dem Tracker lesen

**Files:**
- Modify: `src/BackupRun/BackupRunState.php` (4. Parameter `public ?BackupRunSource $source = null`)
- Modify: `src/BackupRun/BackupRunTracker.php:204-220` (`findRun()` selektiert zusaetzlich `source`, `BackupRunSource::tryFrom()`)
- Test: `tests/BackupRun/BackupRunTrackerTest.php`

**Interfaces:**
- Produces: `BackupRunState::$source: ?BackupRunSource` (bestehende Aufrufer bleiben kompatibel).

- [ ] **Step 1: Failing test** `testFindRunReturnsSource`: Run per `create($repositoryId, BackupRunSource::SCHEDULE)` anlegen → `findRun($id)->source === BackupRunSource::SCHEDULE`. (Testart wie bestehende Tests der Datei.)
- [ ] **Step 2:** Test laufen lassen → FAIL.
- [ ] **Step 3:** Implementieren.
- [ ] **Step 4:** `BackupRunTrackerTest` und `CreateBackupHandlerTest` → PASS.
- [ ] **Step 5:** Zusammenfassung, auf Freigabe warten.

### Task 3a: Laufprotokoll sammeln und Check-Ausgabe merken

**Files:**
- Create: `src/Services/BackupRunLogCollector.php`
- Modify: `src/Resources/config/services.xml` (neuer Service mit Argument `logger`; in **allen** Plugin-Services Argumente `Psr\Log\LoggerInterface` und `logger` durch `MuckiFacilityPlugin\Services\BackupRunLogCollector` ersetzen, ausser beim Collector selbst)
- Modify: `src/Services/Backup.php` (`checkBackup()` merkt sich die Rohausgabe; zu Beginn von `createBackup()` zuruecksetzen)
- Test: `tests/Services/BackupRunLogCollectorTest.php` (neu, in `phpunit.unit.xml`), `tests/Services/BackupTest.php` (erweitern)

**Interfaces:**
- Produces:
  - `class BackupRunLogCollector implements LoggerInterface, ResetInterface` (Symfony `Contracts\Service\ResetInterface`), Konstruktor `(protected LoggerInterface $inner)`; `LoggerTrait`-artig: jeder Aufruf geht unveraendert an `$inner`.
  - `public const MAX_SUMMARY_LENGTH = 20000;`
  - `public function start(): void` (leert Puffer, aktiviert Sammeln), `public function stop(): void` (deaktiviert, Puffer bleibt lesbar), `public function reset(): void` (deaktiviert + leert).
  - `public function getCollectedErrors(string ...$secrets): string` — Eintraege ab `LogLevel::ERROR` (error, critical, alert, emergency) im Format `[Y-m-d H:i:s] ERROR: <message>` (Level gross), getrennt durch `"\n\n"`, Secrets → `***`, `mb_scrub`, gekuerzt auf `MAX_SUMMARY_LENGTH` mit Suffix `"\n[truncated]"`.
  - `public static function limit(string $text, string ...$secrets): string` — dieselbe Maskierung/Kuerzung, fuer die Check-Ausgabe.
  - `Backup::getCheckOutput(): ?string` — Rohausgabe (`ResultEntity::getOutput()`) des letzten erfolgreichen `checkBackupData()` dieses Laufs, sonst `null`.

- [ ] **Step 1: Failing tests** in `BackupRunLogCollectorTest`:
  - `testForwardsEverythingToInnerLogger` (auch `info`, auch ausserhalb von `start()`).
  - `testCollectsOnlyErrorsAndAboveWhileStarted`: `warning` + `info` nicht im Ergebnis, `error` + `critical` schon, in Reihenfolge, Format per Regex `/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] ERROR: /`.
  - `testNothingIsCollectedOutsideARun` (Log vor `start()` und nach `stop()` fehlt).
  - `testStartClearsPreviousRun` (zwei Laeufe nacheinander, zweiter enthaelt nur eigene Fehler).
  - `testSecretsAreMasked`, `testInvalidUtf8IsScrubbed`, `testLongOutputIsTruncatedWithMarker` (25 000 Zeichen → Laenge `MAX_SUMMARY_LENGTH + strlen("\n[truncated]")`, endet auf `[truncated]`).
  - `testMultiLineProcessErrorIsKeptVerbatim`: Message mit `Exit Code: 11`, `Error Output:` und Zeilenumbruechen bleibt vollstaendig erhalten.
- [ ] **Step 2: Failing test** in `BackupTest`: `testCheckOutputIsKeptForTheRun` (Runner-Result mit Output `"…\nno errors were found"` → `getCheckOutput()` liefert ihn; nach gescheitertem Check `null`).
- [ ] **Step 3:** Beide laufen lassen → FAIL.
- [ ] **Step 4:** Implementieren, services.xml umstellen (`grep -c 'id="logger"\|Psr\\Log\\LoggerInterface' src/Resources/config/services.xml` danach = 1, nur am Collector).
- [ ] **Step 5:** `phpunit.unit.xml` komplett → PASS; `ddev exec bin/console debug:container 'MuckiFacilityPlugin\Services\Backup' --show-arguments` zeigt den Collector.
- [ ] **Step 6:** Zusammenfassung, auf Freigabe warten.

### Task 3: Dispatch aus `BackupExecution`

**Files:**
- Create: `src/Schedule/BackupResultEventDispatcher.php`
- Modify: `src/Schedule/BackupExecution.php` (neuer optionaler 5. Konstruktor-Parameter, Aufruf im `finally` von `executeTracked()`)
- Modify: `src/Resources/config/services.xml` (neuer Service; `BackupExecution` bekommt ihn als 5. Argument)
- Test: `tests/Schedule/BackupResultEventDispatcherTest.php` (neu, in `phpunit.unit.xml`), `tests/Schedule/BackupExecutionTest.php` (erweitern)

**Interfaces:**
- Consumes: `BackupResult`, `BackupSucceededEvent`, `BackupFailedEvent` (Task 1), `BackupRunState::$source` (Task 2), `BackupRunLogCollector`, `Backup::getCheckOutput()` (Task 3a).
- Produces:
  - `class BackupResultEventDispatcher`, Konstruktor `(protected EventDispatcherInterface $eventDispatcher, protected BackupRunTracker $tracker, protected LoggerInterface $logger)`.
  - `public function dispatch(string $repositoryId, string $repositoryName, BackupRunStatus $status, ?string $runId, \DateTimeImmutable $startedAt, ?string $message, string $summary): void` — wirft nie; ignoriert alle Status ausser `SUCCEEDED`/`WARNING`/`FAILED`; Quelle per `tracker->findRun($runId)?->source` (Fehler dort → `null`); `finishedAt` = jetzt (UTC); dispatcht mit `Context::createDefaultContext()` und dem Eventnamen als 2. Argument.
  - `BackupExecution::__construct(..., ?BackupResultEventDispatcher $resultEvents = null, ?BackupRunLogCollector $runLog = null)`.
  - `BackupExecution` baut `summary`: `start()` zu Beginn von `executeTracked()`, `stop()` im `finally`; `SUCCEEDED` → `BackupRunLogCollector::limit($backup->getCheckOutput() ?? '', $password)`; `WARNING`/`FAILED` → `getCollectedErrors($password)`, leer → `$error`; bei `WARNING` die Dump-Warnung/-Fehler (`$error`) vorangestellt, falls nicht schon enthalten.

- [ ] **Step 1: Failing tests** in `BackupResultEventDispatcherTest` (EventDispatcher + Tracker gemockt):
  - `testSucceededDispatchesSucceededEvent`, `testWarningDispatchesFailedEvent`, `testFailedDispatchesFailedEvent` (je Klasse + Eventname + `status`).
  - `#[DataProvider('silentStatuses')] testSilentStatusesDispatchNothing` fuer `SKIPPED`, `ABORTED`, `WAITING`, `RUNNING`.
  - `testSourceComesFromRun` (`findRun` liefert `SCHEDULE` → `source` `'schedule'`).
  - `testMissingRunIdLeavesSourceEmpty`, `testFindRunFailureLeavesSourceEmpty` (`findRun` wirft → Event mit `source` `''`).
  - `testDispatchFailureIsLoggedAndSwallowed` (`dispatch` wirft `\RuntimeException` → kein Throw, `logger->error` einmal).
- [ ] **Step 2: Failing tests** in `BackupExecutionTest` (Dispatcher als Mock, 5. Argument):
  - `testSuccessfulRunReportsSucceededResult`: `dispatch('repository-id', 'Daily backup', SUCCEEDED, $runId, <DateTimeImmutable>, null, <summary>)`.
  - `testDumpFailureReportsWarningResult`: Status `WARNING`, message = Dump-Fehlertext.
  - `testRedCheckReportsFailedResult`, `testExceptionReportsFailedResultAndRethrows` (message = sanitisierter Fehler, Exception kommt weiter durch).
  - `testInactiveRepositoryReportsSkipped` (Dispatcher bekommt `SKIPPED`; die Filterung liegt im Dispatcher).
  - `testPrepareFailureUsesRepositoryIdAsName`: `prepareCreateBackup` wirft → `dispatch('repository-id', 'repository-id', FAILED, …)`.
  - `testSucceededSummaryIsCheckOutput`: `getCheckOutput()` = `"create exclusive lock for repository\n…\nno errors were found"` → `summary` identisch.
  - `testFailedSummaryContainsAllLoggedErrors`: echter `BackupRunLogCollector` (inner = NullLogger), `createBackup`-Mock loggt zwei Fehler (backup, stats) ueber den Collector und wirft → `summary` enthaelt beide in Reihenfolge.
  - `testFailedSummaryFallsBackToError`: nichts geloggt, `prepareCreateBackup` wirft → `summary` = sanitisierte Fehlermeldung.
  - `testCollectorIsStoppedEvenWhenBackupThrows`.
  - `testDispatchIsCalledAfterRunIsFinished`: Reihenfolge `tracker->finish` vor `resultEvents->dispatch` (gemeinsames Aufruf-Log).
- [ ] **Step 3:** Beide Testdateien laufen lassen → FAIL.
- [ ] **Step 4:** Implementieren. In `executeTracked()`: `$startedAt` zu Beginn setzen, `$name` mit Repository-Id vorbelegen und nach `prepareCreateBackup()` ueberschreiben; im `finally` nach dem `tracker->finish()`-Block `$runLog?->stop()`, Summary bauen (private Methode `buildSummary()`), `$this->resultEvents?->dispatch(...)`. services.xml: `BackupExecution` bekommt Dispatcher und Collector als 5./6. Argument.
- [ ] **Step 5:** `ddev exec "… phpunit -c phpunit.unit.xml"` (komplett) → PASS; bestehende `BackupExecutionTest`-Faelle mit 4 Argumenten bleiben gruen.
- [ ] **Step 6:** Zusammenfassung, auf Freigabe warten.

### Task 4: Migration — Mail-Templates und inaktive Flows

**Files:**
- Create: `src/Migration/Migration1796731200.php`
- Create: `src/Migration/Mail/BackupNotificationMails.php` (Texte: Typnamen, Betreff, Beschreibung, HTML, Plain je de/en und je Event)
- Test: `tests/Migration/Migration1796731200Test.php` (Integration, Muster `Migration1796403127Test`: `KernelTestBehaviour` + `DatabaseTransactionBehaviour`)

**Interfaces:**
- Produces (fuer Task 5):
  - `Migration1796731200::FLOW_ID_SUCCEEDED = '<feste 32-hex-Id>'`, `FLOW_ID_FAILED = '<feste 32-hex-Id>'` (einmal per `Uuid::randomHex()` erzeugen und fest eintragen).
  - `Migration1796731200::MAIL_TEMPLATE_TYPES = [BackupSucceededEvent::EVENT_NAME, BackupFailedEvent::EVENT_NAME]`.
- Tabellen/Spalten:
  - `mail_template_type` (`id`, `technical_name`, `available_entities` = `'[]'`, `created_at`) + `mail_template_type_translation` (`mail_template_type_id`, `language_id`, `name`, `created_at`).
  - `mail_template` (`id`, `mail_template_type_id`, `system_default` = 1, `created_at`) + `mail_template_translation` (`mail_template_id`, `language_id`, `sender_name` = `Mucki Facility`, `subject`, `description`, `content_html`, `content_plain`, `created_at`).
  - `flow` (`id` = FLOW_ID_*, `name`, `event_name`, `priority` = 1, `invalid` = 0, `active` = 0, `created_at`) + `flow_sequence` (`id`, `flow_id`, `action_name` = `action.mail.send`, `config` = `{"replyTo":null,"mailTemplateId":"<hex>","documentTypeIds":[],"recipient":{"type":"admin","data":[]}}`, `position` = 1, `display_group` = 1, `true_case` = 0, `created_at`).
  - Flow-Namen: `Mucki Facility: Backup succeeded` / `Mucki Facility: Backup failed`.
- Sprachzuordnung: alle `language`-Ids; Locale-Code beginnt mit `de` → deutsch, alle anderen (inkl. `Defaults::LANGUAGE_SYSTEM`) → englisch.
- Inhalt (verbindlich): Betreff de `Backup erfolgreich: {{ backupRepositoryName }}` / en `Backup succeeded: {{ backupRepositoryName }}`; Fehler de `{% if status == 'warning' %}Backup mit Warnung{% else %}Backup fehlgeschlagen{% endif %}: {{ backupRepositoryName }}` / en analog `Backup finished with warning` / `Backup failed`. Body listet Repository, Status, Quelle, Start, Ende, danach Abschnitt „Zusammenfassung“ / „Summary“: HTML `<pre style="white-space:pre-wrap;font-family:monospace">{{ summary|e('html') }}</pre>`, Plain `{{ summary }}`; Erfolgs-Mail mit Ueberschrift „Ergebnis der Repository-Pruefung“ / „Repository check result“, Fehler-Mail „Fehlerprotokoll“ / „Error log“. Layout sonst dem Builder ueberlassen.
- Idempotenz: Typ nur anlegen, wenn `technical_name` fehlt; Template nur, wenn zum Typ keins existiert; fehlende Uebersetzungen je Sprache nachtragen, vorhandene nie ueberschreiben; Flow nur, wenn `flow.id` fehlt; Sequenz nur, wenn zum Flow keine `action.mail.send`-Sequenz existiert. Kein `registerIndexer` (Flow ist inaktiv, der Admin-Speichervorgang indexiert).

- [ ] **Step 1: Failing tests:**
  - `testCreatesMailTemplateTypesAndTemplates`: nach `update()` je technical_name genau ein Typ und ein Template mit `system_default = 1`.
  - `testTranslationsForEveryLanguage`: zusaetzliche Sprache mit Locale `de-CH` und eine mit `fr-FR` anlegen → je Template so viele Uebersetzungen wie Sprachen; `de-CH`-Betreff beginnt mit `Backup erfolgreich`, `fr-FR` und Systemsprache mit `Backup succeeded`.
  - `testTemplatesRenderSummary`: `content_html` aller Uebersetzungen enthaelt `{{ summary|e('html') }}`, `content_plain` enthaelt `{{ summary }}`.
  - `testFlowsAreInactiveAndSendMailToAdmins`: beide Flows mit `active = 0`, `event_name` korrekt, eine Sequenz `action.mail.send`, `config.recipient.type === 'admin'`, `config.mailTemplateId` zeigt auf das Template des passenden Typs.
  - `testSecondRunCreatesNothingAndKeepsUserChanges`: nach 1. Lauf `flow.active = 1` und Template-Betreff aendern; 2. Lauf → Zeilenzahlen unveraendert, `active` bleibt 1, Betreff bleibt geaendert.
  - `testDeletedFlowIsRecreatedOnlyByExplicitRerun`: dokumentiert bewusst: wird `update()` nach Loeschen des Flows erneut aufgerufen, legt es ihn neu an (Shopware ruft die Migration aber nur einmal auf) — Test haelt das Verhalten fest.
- [ ] **Step 2:** `ddev exec "… phpunit -c phpunit.xml --filter Migration1796731200Test"` → FAIL.
- [ ] **Step 3:** Implementieren; Ids binaer per `Uuid::fromHexToBytes()`, `created_at` per `Defaults::STORAGE_DATE_TIME_FORMAT`, DBAL-Rueckgaben vor Vergleichen casten (6.6/6.7).
- [ ] **Step 4:** Gleicher Befehl → PASS.
- [ ] **Step 5:** Im Dev-Shop: `ddev exec bin/console plugin:update MuckiFacilityPlugin` (nach Version-Bump aus Task 6 bzw. `database:migrate MuckiFacilityPlugin --all`), danach Admin → Flow Builder: beide Flows sichtbar, inaktiv; Einstellungen → E-Mail-Templates: beide Templates mit Vorschau.
- [ ] **Step 6:** Zusammenfassung, auf Freigabe warten.

### Task 5: Uninstall raeumt Flows und Templates ab

**Files:**
- Modify: `src/MuckiFacilityPlugin.php` (neue private Methode `removeMailNotifications()`, aufgerufen in `uninstall()` ohne `keepUserData` vor `dropPluginTables()`)
- Test: `tests/MuckiFacilityPluginUninstallTest.php`

**Interfaces:**
- Consumes: `Migration1796731200::FLOW_ID_SUCCEEDED`, `FLOW_ID_FAILED`, `MAIL_TEMPLATE_TYPES` (Task 4).
- Loeschreihenfolge: `flow` per Id (Sequenzen via FK-Cascade); `mail_template` per `mail_template_type_id IN (SELECT id FROM mail_template_type WHERE technical_name IN (...))`; `mail_template_type` per `technical_name`. Uebersetzungen haengen per FK-Cascade.

- [ ] **Step 1: Failing test** `testUninstallRemovesFlowsAndMailTemplates` (gemockte Connection wie bestehender Test): die drei DELETE-Statements werden mit den Ids / technical_names aus Task 4 ausgefuehrt, und zwar vor dem ersten `DROP TABLE`. Bestehender Test zaehlt `executeStatement` → auf die DROP-Statements filtern oder Zaehler anpassen.
- [ ] **Step 2:** Test laufen lassen → FAIL.
- [ ] **Step 3:** Implementieren.
- [ ] **Step 4:** `phpunit.unit.xml` komplett → PASS.
- [ ] **Step 5:** Zusammenfassung, auf Freigabe warten.

### Task 6: Doku, Version, Ende-zu-Ende

**Files:**
- Modify: `README.md` (Abschnitt „Flow Builder events“: beide Trigger, Daten inkl. `summary`, mitgelieferte inaktive Flows, Empfaenger = alle Admin-User, Aktivieren unter Einstellungen → Flow Builder)
- Modify: `CHANGELOG.md` (`### [0.13.0]` / `### Added`)
- Modify: `composer.json` (`"version": "v0.13.0"`)
- Modify: `CLAUDE.md` des Plugins (kurzer Absatz unter Architektur: Ergebnis-Events, `BackupRunLogCollector` als Logger aller Plugin-Services, Migration, Uninstall)

- [ ] **Step 1:** Doku + Version anpassen.
- [ ] **Step 2:** Versionssprung im Shop nachziehen (Memory „Versionssprung static-plugin“): `ddev composer update muckiware/facility-plugin`, `plugin:refresh`, `plugin:update MuckiFacilityPlugin` fuer `db` und `db_test`, `APP_ENV=test bin/console cache:clear`.
- [ ] **Step 3:** `composer run-script phpstan` (im Plugin, per `ddev exec`) → keine neuen Fehler.
- [ ] **Step 4:** Beide Suiten: `phpunit -c phpunit.unit.xml` und `phpunit -c phpunit.xml` → PASS (Hinweis Memory: Agent-Plugin in `db_test` vor Facility-Suite deaktivieren).
- [ ] **Step 5: E2E im Dev-Shop:** Flow „Backup succeeded“ aktivieren, Backup aus der Administration starten → Mail im Mailpit (`ddev launch -m`) zeigt die `restic check`-Ausgabe bis `no errors were found`; Repository per `restic` von Hand sperren (`ddev exec restic -r <repo> … ` mit laufendem Lock, oder falsches Passwort) → Fehler-Mail mit vollem Fehlerprotokoll (Exit Code, Error Output, ggf. mehrere Eintraege), Passwort nicht enthalten; Flow wieder deaktivieren → keine Mail.
- [ ] **Step 6:** Abschlussbericht: geaenderte Dateien, Testergebnisse, offene Punkte; nichts committen.
