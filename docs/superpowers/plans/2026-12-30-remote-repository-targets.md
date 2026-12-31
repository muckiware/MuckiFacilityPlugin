# Externe Repository-Ziele (SSH/S3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Backup-Repositories koennen neben einem lokalen Pfad auch direkt auf einem SSH-Server (restic `sftp`) oder in einem S3-Bucket liegen, mit allen Funktionen eines lokalen Repositories.

**Architecture:** Library `muckiware/restic` 1.9.0 ergaenzt v1.8.0 (SFTP schon vorhanden) um known_hosts, Host-Key-Scan, Verbindungstest und Stats-Modus. Im Plugin loest ein zentraler `RepositoryLocationConfigurator` Ort, Zugangsdaten und temporaere Schluesseldateien auf und liefert den `RepositoryLocationTypes`-Wert; alle Library-Aufrufer gehen ueber ihn. `MuckiSafeAgentPlugin` behandelt externe Repositories nicht als Host-Pfade.

**Tech Stack:** PHP 8.3–8.5, Shopware 6.6 + 6.7 (DAL, Admin Vue), restic, `muckiware/restic`, PHPUnit 11, ddev.

**Spec:** `docs/superpowers/specs/2026-12-30-remote-repository-targets-design.md`

## Global Constraints

- Drei Repos: Library `~/shopdev/restic`, Facility `custom/static-plugins/MuckiFacilityPlugin`, Agent `custom/static-plugins/MuckiSafeAgentPlugin`.
- Branch `feat/remote-repository-targets` in allen drei Repos. **Nach jedem fertigen Task ein Commit** im betroffenen Repo (Format `feat:`/`fix:`/`test:`/`docs:`/`chore:`, Trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`). Am Ende je Repo ein PR.
- Library-Branch-Basis: `main` (enthaelt den SFTP-Code von v1.8.0; der Tag selbst liegt auf `release`, `src` identisch). Library-Release taggt der User selbst.
- Plugin: keine eigenen `Process`/`exec`-Aufrufe. restic und ssh nur ueber `muckiware/restic`.
- Neue Plugin-Services in `src/Resources/config/services.xml`, kein Autowiring. Logger = `Services\BackupRunLogCollector`.
- Jeder Library-Client bekommt `setProcessTimeout($settings->getResticTimeout())`.
- Secrets (Schluessel, S3-Secret, Repository-Passwort) nie in Logs, Exceptions, API-Antworten, Messages, Historie oder Event-Daten (`ErrorSanitizer::sanitize($e, ...$secrets)`). Messages tragen nur Ids.
- SSH-Schluesselquellen: `encrypted` | `env` (nur Praefix `MUWA_SSH_`) | `file` (nur unter `<projectDir>/var/secrets/`). Kein `plain`. Kein Schluessel mit Passphrase.
- Neue Entity-Felder `WriteProtected(SYSTEM_SCOPE)`; `private_key` nie `ApiAware`.
- Init externer Repositories immer mit `overwrite=false`.
- Admin: Snippets mit Platzhaltern per `$t(key, {...})`; in Modals Hinweis-`<p>` statt `:help-text`; `sw-select-field` mit zwei Zweigen (6.7 `v-model`, 6.6 `v-model:value`), Optionen nur per `:options` mit `id/name` **und** `value/label`.
- Migrationen: Spalten-Checks per `$this->columnExists()`. DBAL 3 + 4 kompatibel.
- PHPUnit 11: Provider nur per `#[DataProvider]` mit `static`-Methode. Neue Facility-Unit-Tests in `phpunit.unit.xml` eintragen.
- Tests nur per `ddev`:
  - Library: `cd ~/shopdev/restic && ddev exec ./vendor/bin/phpunit --configuration=phpunit.xml <datei>`
  - Facility Unit: `ddev exec "cd custom/static-plugins/MuckiFacilityPlugin && /var/www/html/vendor/bin/phpunit -c phpunit.unit.xml --filter <Name>"`
  - Facility komplett: wie oben mit `-c phpunit.xml` (vorher Agent in db_test deaktivieren, danach aktivieren)
  - Agent: `ddev exec "vendor/bin/phpunit --configuration=custom/static-plugins/MuckiSafeAgentPlugin/phpunit.xml.dist --filter <Name>"`
  - Vor Tests `ddev mutagen sync`.
- Versionen: Library `1.9.0`, Facility `v0.15.0`, Agent `v0.10.0` mit `muckiware/facility-plugin >=0.15.0 <1.0`.

## Review Focus

1. **Host-Key geaendert oder SSH-Verbindung unerreichbar mitten im Zeitplan:** Der Lauf endet schnell mit „Host-Key hat sich geaendert“ bzw. Verbindungsfehler im Run-Status und in der Ergebnis-Mail. Kein Haengen, keine Rueckfrage. → Test in Task 6.
2. **Prozess wird waehrend eines Laufs gekillt:** Die temporaere Schluesseldatei bleibt liegen und wird beim naechsten Lauf entfernt. Ihr Pfad und Inhalt tauchen nie in Meldungen auf. → Tests in Task 6.
3. **S3-Prefix leer, `/` oder mit Schraegstrichen:** Normalisierung auf eine Form. Ein Repository in der Bucket-Wurzel ueberschneidet sich mit jedem Spiegelziel im selben Bucket. → Test in Task 9.
4. **Externes Ziel bei Stats/Dashboard nicht erreichbar:** Die Groesse ist `null`, das Backup-Ergebnis und die Stats-Historie werden trotzdem geschrieben. → Test in Task 8.
5. **Bestehende lokale Repositories nach dem Update:** Die restic-Kommandozeilen sind byte-gleich zu vorher. Kein Ordner-Browser oder Spiegel-Feature verschwindet. → Test in Task 7.

---

## Teil A: Library `muckiware/restic` 1.9.0

### Task 1: known_hosts fuer SFTP

**Files:**
- Modify: `src/Library/Configuration.php`, `src/Library/CommandLine/SftpRepository.php`, `CHANGELOG.md`
- Test: `tests/Library/CommandLine/SftpCommandBuilderTest.php`

**Interfaces:**
- Produces: `Configuration::setSftpKnownHostsPath(?string $path): void`, `getSftpKnownHostsPath(): ?string`

- [ ] **Step 1:** Im Library-Checkout ist Branch `feat/remote-repository-targets` (von `main`) bereits angelegt; `ddev start` falls noetig, dann `ddev composer install`.
- [ ] **Step 2: Failing tests** in `SftpCommandBuilderTest`:
  - `testKnownHostsPathAddsStrictHostKeyChecking`: nach `setSftpKnownHostsPath('/tmp/muwa/kh')` ist das Element mit `--option=` gleich `'--option="sftp.args=-o UserKnownHostsFile=""/tmp/muwa/kh"" -o StrictHostKeyChecking=yes -o BatchMode=yes -o ServerAliveInterval=60 -o ServerAliveCountMax=240"'`.
  - `testKnownHostsWithPrivateKey`: mit Schluessel steht `-i ""<key>""` vor `-o UserKnownHostsFile`.
  - `testKnownHostsPathRejectsQuoteAndControlChars`: `'/tmp/a"b'`, `"/tmp/a\nb"` und `'-x'` werfen `InvalidConfigurationException`.
  - `testWithoutKnownHostsUnchanged`: Der bisherige `BATCH_MODE_OPTION` bleibt unveraendert.
- [ ] **Step 3:** Laufen lassen → FAIL (Methode fehlt).
- [ ] **Step 4:** Setter mit derselben Validierung wie `setSftpPrivateKeyPath()` implementieren. `createSshArgsOption()` haengt nach `-i` `-o UserKnownHostsFile="<pfad>" -o StrictHostKeyChecking=yes` an.
- [ ] **Step 5:** Laufen lassen → PASS. Danach den kompletten `SftpCommandBuilderTest` und `IntegrationSftpTest` laufen lassen → PASS bzw. skipped ohne sftp-server.
- [ ] **Step 6:** CHANGELOG `[Unreleased] → Added` ergaenzen. Commit.

### Task 2: Stats-Modus

**Files:**
- Create: `src/Core/StatsModes.php`
- Modify: `src/Library/Configuration.php`, `src/Library/CommandLine/Commands/Stats.php`, `StatsAmazonS3.php` (StatsSftp erbt ueber `Stats`), `CHANGELOG.md`
- Test: `tests/Library/CommandLine/StatsModeTest.php` (neu)

**Interfaces:**
- Produces: `enum StatsModes: string { RESTORE_SIZE='restore-size'; FILES_BY_CONTENTS='files-by-contents'; RAW_DATA='raw-data'; BLOBS_PER_FILE='blobs-per-file'; }`, `Configuration::setStatsMode(?StatsModes $mode): void`, `getStatsMode(): ?StatsModes`

- [ ] **Step 1: Failing tests:**
  - `testStatsWithoutModeUnchanged`: `[binary, 'stats', '--json']`.
  - `testStatsRawData` fuer Local, AmazonS3 und Sftp (DataProvider): Die Kommandozeile enthaelt `'--mode=raw-data'` direkt nach `'stats'`.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementieren, Default `null` = kein `--mode`. **Step 4:** → PASS.
- [ ] **Step 5:** CHANGELOG ergaenzen. Commit.

### Task 3: SSH-Probe (Host-Keys scannen, Verbindung testen) und Release-Vorbereitung

**Files:**
- Create: `src/Service/SshProbe.php`, `src/Entity/Result/SshProbeResult.php`
- Modify: `CHANGELOG.md` (Abschnitt `[1.8.0]` mit SFTP-Eintraegen aus `[Unreleased]` korrigieren, neuer Abschnitt `[1.9.0]`), `README.md` (known_hosts, Stats-Modus, SshProbe)
- Test: `tests/Service/SshProbeTest.php`, `tests/Integration/IntegrationSshProbeTest.php`

**Interfaces:**
- Produces:
  - `SshProbe::scanHostKeys(string $host, ?int $port, float $timeout = 10.0): list<string>`: known_hosts-Zeilen ohne Kommentare, ueber `ssh-keyscan` (Argumentliste, `-T`-Timeout). Wirft `ActionException` bei leerem Ergebnis.
  - `SshProbe::fingerprint(string $knownHostsLine): string`: `SHA256:<base64 ohne Padding>` des Key-Blobs.
  - `SshProbe::testConnection(string $host, ?int $port, string $username, string $privateKeyPath, string $knownHostsPath, float $timeout = 15.0): SshProbeResult`
  - `SshProbeResult::isSuccess(): bool`, `getMessage(): string`, `isHostKeyMismatch(): bool`
  - Host und User werden mit den Mustern aus `Configuration` validiert (`SFTP_HOST_PATTERN`/`SFTP_USERNAME_PATTERN` als `public const` freigeben).
- [ ] **Step 1: Failing unit tests:**
  - `testFingerprintOfKnownLine`: fuer eine feste ed25519-Zeile aus `tests/Fixtures/sftp/` den erwarteten `SHA256:`-Wert (mit `ssh-keygen -lf` einmalig ermitteln und als Konstante eintragen).
  - `testScanRejectsInvalidHost` (`'-oProxyCommand=x'`, `'a b'`) → `InvalidConfigurationException`.
  - `testParseKeyscanOutputDropsComments`: `# host:22 SSH-2.0` wird verworfen, gueltige Zeilen bleiben.
  - `testConnectionCommandIsStrict`: Die gebaute Argumentliste enthaelt `BatchMode=yes`, `StrictHostKeyChecking=yes`, `UserKnownHostsFile=<pfad>`, `ConnectTimeout`, `-i <key>`, `-p <port>`.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementieren. Der Verbindungstest laeuft ueber den ssh-Client (z. B. sftp-Subsystem mit geschlossenem stdin). Die Erkennung von „REMOTE HOST IDENTIFICATION HAS CHANGED“ bzw. „Host key verification failed“ setzt `isHostKeyMismatch()`. **Step 4:** → PASS.
- [ ] **Step 5: Integration** (`IntegrationSshProbeTest`, mit dem Fake-ssh aus `tests/Fixtures/sftp`; skip ohne sftp-server): Erfolg mit passendem known_hosts, `isHostKeyMismatch()` mit falschem Key.
- [ ] **Step 6:** Komplette Suite `phpunit.xml` und `composer run-script phpstan` → gruen. Version in Doku `1.9.0`, CHANGELOG-Abschnitt `[1.9.0]` ohne Datum (das Datum setzt der User beim Taggen). Commit.

---

## Teil B: Facility-Plugin

### Task 4: Entwicklungs-Setup mit path-Repository

**Files:**
- Modify: Root `composer.json` und `composer.lock` von sw67, `custom/static-plugins/MuckiFacilityPlugin/composer.json` (`"muckiware/restic": "^1.9"`, Version `v0.15.0`)

- [ ] **Step 1:** In der Root-`composer.json` ein path-Repository auf den Library-Checkout eintragen. Im ddev-Container muss es erreichbar sein, also den Checkout per ddev-Mount einbinden oder nach `custom/packages/restic` symlinken/kopieren; welcher Weg, ist dem Umsetzer ueberlassen. Mit `"options": {"symlink": true, "versions": {"muckiware/restic": "1.9.0"}}`, damit `^1.9` aufloest.
- [ ] **Step 2:** `ddev composer update muckiware/restic muckiware/facility-plugin`, dann `plugin:refresh` und `plugin:update MuckiFacilityPlugin` fuer db und db_test, danach `APP_ENV=test bin/console cache:clear` (siehe Versionssprung-Notiz).
- [ ] **Step 3:** Pruefen: `ddev exec "php -r 'require \"vendor/autoload.php\"; var_dump(method_exists(MuckiRestic\\Library\\Configuration::class, \"setSftpKnownHostsPath\"));'"` → `bool(true)`.
- [ ] **Step 4:** Facility-Unit-Suite und komplette Suite laufen lassen → gruen wie vor dem Sprung. Das ist die Regressionsbasis.
- [ ] **Step 5:** Commit.

### Task 5: Datenmodell (Ort, SSH-Verbindung)

**Files:**
- Create: `src/Core/RepositoryLocation.php`, `src/Core/Content/SshConnection/{SshConnectionDefinition,SshConnectionEntity,SshConnectionCollection}.php`, `src/Migration/Migration1798300000.php` (Tabelle `muwa_ssh_connection`), `src/Migration/Migration1798303600.php` (Spalten am Repository)
- Modify: `src/Core/Content/BackupRepository/BackupRepositoryDefinition.php`, `BackupRepositoryEntity.php`, `src/Entity/BackupRepositorySettings.php`, `src/MuckiFacilityPlugin.php` (Uninstall: `muwa_ssh_connection` nach `muwa_backup_repository` droppen), `src/Resources/config/services.xml`, Admin `acl/index.js` (Rechte `muwa_ssh_connection:*` in den bestehenden Rollen, Viewer bekommt `:read`)
- Test: `tests/Migration/Migration1798300000Test.php`, `tests/Migration/Migration1798303600Test.php`, `tests/Core/RepositoryLocationTest.php`, `tests/Core/Content/SshConnectionDefinitionTest.php`

**Interfaces:**
- Produces:
  - `enum RepositoryLocation: string { LOCAL='local'; SFTP='sftp'; S3='s3'; public function toLibraryType(): RepositoryLocationTypes; public function isRemote(): bool; }` (`S3 → AMAZON_S3`)
  - `muwa_ssh_connection`: `id`, `name` (Pflicht), `host` (Pflicht, 255), `port` (int, Default 22), `username` (Pflicht, 64), `private_key` (LONGTEXT, nicht ApiAware), `private_key_source` (16), `host_key` (LONGTEXT), `host_key_fingerprint` (255), `custom_fields`, Timestamps. 1:n Repositories (`ON DELETE RESTRICT`, `RestrictDelete`)
  - `muwa_backup_repository`: `location_type` VARCHAR(16) NOT NULL DEFAULT 'local', `ssh_connection_id` (FK RESTRICT), `s3_connection_id` (FK auf `muwa_s3_connection` RESTRICT), `s3_bucket` (255). DAL-Properties `locationType`, `sshConnectionId`, `sshConnection`, `s3ConnectionId`, `s3Connection`, `s3Bucket`. Alle `WriteProtected(SYSTEM_SCOPE)`
  - `BackupRepositorySettings::getLocation(): RepositoryLocation` (Default LOCAL), `setLocation()`, `getSshConnectionId(): ?string`, `getS3ConnectionId(): ?string`, `getS3Bucket(): ?string` + Setter
- [ ] **Step 1: Failing tests:** Die Migration legt Tabelle/Spalten an und ist idempotent. Bestehende Zeilen haben danach `location_type='local'`. Die Definition: `private_key` ohne `ApiAware`, alle Felder `WriteProtected`. Das Enum-Mapping fuer alle drei Faelle stimmt.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementieren. **Step 4:** Unit- und Migrationstests → PASS. `MuckiFacilityPluginUninstallTest` → PASS.
- [ ] **Step 5:** Commit.

### Task 6: SSH-Verbindungen (Repository, Schluessel, Temp-Dateien, Controller)

**Files:**
- Create: `src/Services/Content/SshConnectionRepository.php`, `src/Services/Content/SshKeyResolver.php`, `src/Services/Remote/RemoteCredentialFiles.php`, `src/Controller/SshConnectionController.php`, `src/Exception/InvalidSshConnectionException.php`, `src/Exception/UnresolvableSshKeyException.php`
- Modify: `services.xml`, `tests/Controller/RouteAclTest.php` (neue Routen)
- Test: `tests/Services/Content/SshConnectionRepositoryTest.php`, `tests/Services/Content/SshKeyResolverTest.php`, `tests/Services/Remote/RemoteCredentialFilesTest.php`, `tests/Controller/SshConnectionControllerTest.php`

**Interfaces:**
- Consumes: Task 5 Entity, Library `SshProbe`
- Produces:
  - `SshKeyResolver::resolve(string $stored, PasswordSource $source): string`, `prepareForStorage(string $input, PasswordSource $source): string` (analog `S3SecretResolver`. `env` nur `MUWA_SSH_*`, `file` nur `var/secrets/`, `realpath()`. Der Schluessel muss mit `-----BEGIN` beginnen und mit `PRIVATE KEY-----` enden. Ein verschluesselter OpenSSH-Key mit Passphrase wird abgelehnt.)
  - `SshConnectionRepository::getById(string $id): ?SshConnectionEntity`, `save(array $input, Context $context): string`, `resolvePrivateKey(SshConnectionEntity $c): string`. Bei Aenderung von Host/Port/User muss der Host-Key neu bestaetigt werden: `host_key` wird geleert, solange er nicht mitgeschickt wird.
  - `RemoteCredentialFiles::write(string $content): string` (Datei 0600 in `<projectDir>/var/muwa-remote/` mit 0700, Name `key-<random>`), `release(): void` (loescht alle von dieser Instanz geschriebenen Dateien), `pruneStale(int $maxAgeSeconds): int`. Wird vor jedem `write()`-Lauf mit `resticTimeout` + 3600 s aufgerufen; ist `resticTimeout` = 0, gelten 24 h.
  - Routen (ACL wie S3, Fehlercode `MUWA_INVALID_SSH_CONNECTION`):
    - `POST /api/_action/muwa/ssh-connection/save`: `muwa_ssh_connection:update`, Neuanlage zusaetzlich `:create`
    - `POST /api/_action/muwa/ssh-connection/scan-host-key`: `{host, port}` → `{keys: [{line, fingerprint, type}]}`, speichert nichts
    - `POST /api/_action/muwa/ssh-connection/test`: HTTP 200 `{success, message, hostKeyMismatch}`
- [ ] **Step 1: Failing tests:**
  - Resolver: `env` ohne Praefix → Exception. `file` ausserhalb `var/secrets` → Exception. Ein Key mit `ENCRYPTED`/bcrypt-KDF → Exception mit Hinweis „ohne Passphrase“. Roundtrip `encrypted`.
  - `RemoteCredentialFiles`: Rechte 0600/0700. `release()` loescht. `pruneStale()` loescht nur aeltere Dateien. **(Review Focus 2)** `testStaleKeyFromKilledRunIsPruned`: Eine Datei mit mtime −2 Tage wird beim naechsten `write()` entfernt.
  - Controller: Save ohne Recht → 403 `MUWA_MISSING_PRIVILEGE`. Ungueltiger Host `'a;b'` → 400. Die Antwort enthaelt nie `privateKey`. Test mit Mismatch → `hostKeyMismatch: true`, und `message` enthaelt keinen Temp-Pfad. **(Review Focus 1)**
- [ ] **Step 2:** → FAIL. **Step 3:** Implementieren. **Step 4:** → PASS.
- [ ] **Step 5:** Commit.

### Task 7: RepositoryLocationConfigurator und Verdrahtung aller restic-Aufrufer

**Files:**
- Create: `src/Services/Remote/RepositoryLocationConfigurator.php`, `src/Services/Remote/S3RepositoryUrl.php`
- Modify: `src/Backup/Files/FilesRunner.php` (`prepareBackupClient`, `createBackupData`, `checkBackupData`), `src/Services/RestoreSnapshot.php`, `src/Services/ManageRepository.php` (alle Methoden mit Client; `createUnlockClient()` waehlt die Library-Klasse `Backup\Local|Sftp|AmazonS3` nach Ort), `src/Services/Content/BackupRepository.php` (`initRepository`), `src/Services/BackupPathSuggestions.php`, `src/Services/RestoreDirectoryBrowser.php` (nur Ort-Weitergabe, wo Snapshot-Dateien gelesen werden), `src/MessageQueue/Handler/*` falls sie Settings bauen, `services.xml`
- Test: `tests/Services/Remote/RepositoryLocationConfiguratorTest.php`, `tests/Services/Remote/S3RepositoryUrlTest.php`, Anpassung `tests/Backup/Files/FilesRunnerTest.php`, `tests/Services/ManageRepositoryTest.php`, `tests/Services/RestoreSnapshotTest.php` (falls vorhanden)

**Interfaces:**
- Consumes: Task 5, Task 6 (`SshConnectionRepository`, `RemoteCredentialFiles`), `S3ConnectionRepository::resolveSecret()`
- Produces:
  - `RepositoryLocationConfigurator::configure(Configuration $client, BackupRepositorySettings|BackupRepositoryEntity $repository, RemoteCredentialFiles $files): RepositoryLocationTypes`
    - LOCAL: `setRepositoryPath()`
    - SFTP: Host, Port, User, `setSftpRepositoryPath(repositoryPath)`, Schluessel und `host_key` per `$files->write()`, `setSftpPrivateKeyPath()`, `setSftpKnownHostsPath()`. Ohne bestaetigten Host-Key wirft er `RemoteLocationException('SSH host key not confirmed')`.
    - S3: `setAwsS3Endpoint(S3RepositoryUrl::build(...))`, `setAwsS3BucketName`, Key, Secret, Region
  - `RepositoryLocationConfigurator::createFiles(): RemoteCredentialFiles` (neue Instanz pro Lauf; der Aufrufer ruft im `finally` `release()`)
  - `S3RepositoryUrl::build(S3ConnectionEntity $c, string $bucket, string $prefix): string`. AWS: `s3:https://s3.<region>.amazonaws.com/<bucket>[/<prefix>]`, sonst `s3:<endpoint ohne trailing slash>/<bucket>[/<prefix>]`. Der Prefix wird getrimmt, ohne fuehrende/abschliessende `/`; leer oder `/` ergibt die Bucket-Wurzel.
  - `src/Exception/RemoteLocationException.php`
  - Alle Library-Methoden bekommen den zurueckgegebenen Typ, z. B. `$client->createBackup($type)`, `createRepository(false, $type)`, `createRestore($type)`, `checkBackup($type)`; bei `Manage` jede Methode mit `$type` (`getSnapshots`, `removeSnapshots`, `removeSnapshotById`, `executePrune`, `getRepositoryStats`, `repairRepository`, `listSnapshotFiles`, `findFiles` — alle Fassaden-Methoden in v1.8.0 nehmen `RepositoryLocationTypes` als Parameter).
- [ ] **Step 1: Failing tests:**
  - Configurator LOCAL: identische Setter-Aufrufe wie bisher.
  - SFTP: setzt Host/Port/User/Pfad. Schluessel- und known_hosts-Datei existieren waehrend des Laufs und sind nach `release()` weg, auch wenn der Aufrufer wirft (`try/finally` im Aufrufer testen ueber `FilesRunnerTest`).
  - S3: URL fuer AWS und MinIO (DataProvider mit Prefix `''`, `'/'`, `'/shop/'`, `'a/b'`).
  - **(Review Focus 5)** `testLocalCommandLineUnchanged` in `FilesRunnerTest`/`ManageRepositoryTest`: Fuer ein lokales Repository ist `getCommandArgumentsByCommand()` gleich dem Snapshot vor der Aenderung (Erwartungswerte als Literale).
  - `BackupRepository::initRepository` ruft fuer SFTP/S3 `createRepository(false, …)` auf, nie `true`.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementieren und alle Aufrufer umstellen (Liste oben; per `grep -rn "Backup::create\|Manage::create\|Restore::create\|LocalBackupClient" src` gegenpruefen, `ResticBinaryInfo` bleibt ohne Repository).
- [ ] **Step 4:** Unit-Tests → PASS. Komplette Facility-Suite → gruen.
- [ ] **Step 5:** Commit.

### Task 8: Stellen ohne lokalen Ordner (Stats, Pfadregeln, Leserechte)

**Files:**
- Modify: `src/Services/RepositoryStats.php` (`collectFileSystemSize`), `src/Services/ManageRepository.php` (`getRepositoryStatsById`: `is_dir`-Pruefung und `getDirectorySize` nur fuer LOCAL), `src/Services/Settings.php` (`resolveOwnDumpPath`, `getOwnDumpPathRejection`, `getRestorePathRejection`: Repository-Pfad nur als geschuetzter Pfad bei LOCAL), Aufrufer, die `repositoryPath` an diese Regeln geben (`CompleteFileRunner`, `CompleteFilesRunner`, `Services\Backup`, `DirectoryBrowser::checkDumpPath`, `RepositoryTakeover::validateRestorePath`, `RestoreDirectoryBrowser`), `src/Services/BackupPathSuggestions.php`
- Test: `tests/Services/RepositoryStatsTest.php`, `tests/Services/SettingsTest.php`, `tests/Services/ManageRepositoryTest.php`

**Interfaces:**
- Consumes: Task 7 Configurator, Library `setStatsMode(StatsModes::RAW_DATA)`
- Produces: `RepositoryStats::collectFileSystemSize()` liefert fuer externe Repositories `total_size` aus `restic stats --mode=raw-data --json`, bei Fehler `null`.
- [ ] **Step 1: Failing tests:**
  - Stats: Fuer SFTP wird `Manage::getRepositoryStats()` mit `RAW_DATA` aufgerufen und kein Dateisystemzugriff gemacht. **(Review Focus 4)** `testUnreachableRemoteYieldsNullSizeButSavesStats`: Wirft die Library, ist `fileSystemSize` gleich `null`, und `collectAndSaveForBackup()` liefert trotzdem eine Id.
  - Settings: Bei einem Dump-Pfad gleich dem Remote-Pfad `/srv/restic` eines SFTP-Repositories gibt es keine `OVERLAPS_REPOSITORY_OR_RESTORE_PATH`-Ablehnung, fuer LOCAL weiterhin schon.
  - `getRepositoryStatsById` fuer SFTP wirft nicht „Repository path does not exist“.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementieren. Die Regelquelle bleibt `Settings`: Sie bekommt das `repositoryPath`-Argument nur bei LOCAL; die Aufrufer uebergeben bei Remote `null`. **Step 4:** → PASS.
- [ ] **Step 5:** Commit.

### Task 9: Anlegen externer Repositories, Ueberschneidungsschutz, Spiegelung sperren

**Files:**
- Modify: `src/Controller/InitBackupRepositoryController.php` (`assertValidInput`, `checkInputPaths`, `createRepositoryInitInputs`), `src/Services/Content/BackupRepository.php` (`createPayload`, `findRemoteS3Configured()`), `src/Services/Mirror/MirrorTargetValidator.php`, `src/Controller/BackupRepositoryMirrorController.php`, `src/Services/Backup.php` (`dispatchMirror`), `src/Services/RepositoryMirror.php`, `src/Commands/RepositoryUpload.php`
- Test: `tests/Controller/InitBackupRepositoryControllerTest.php`, `tests/Services/Mirror/MirrorTargetValidatorTest.php`, `tests/Controller/BackupRepositoryMirrorControllerTest.php`, `tests/Services/RepositoryMirrorTest.php`

**Interfaces:**
- Consumes: Tasks 5–7
- Produces:
  - Init-Request zusaetzlich: `locationType` (`local` Default), `sshConnectionId`, `s3ConnectionId`, `s3Bucket`. `repositoryPath` ist bei S3 optional, gespeichert wird dann `/`. Neue Fehlercodes: `MUWA_INVALID_REPOSITORY_LOCATION` (400) und `MUWA_REMOTE_TARGET_OVERLAP` (400, mit `meta.repositoryName`).
  - `MirrorTargetValidator::findOverlap()` prueft zusaetzlich `findRemoteS3Configured()`. Neu: `findRemoteOverlap(string $repositoryId, string $connectionId, string $bucket, string $prefix): ?string` prueft gegen Spiegelziele **und** andere S3-Repositories. Beide nutzen eine gemeinsame Prefix-Normalisierung (ohne fuehrende/abschliessende `/`; leer = Wurzel ueberdeckt alles).
  - `BackupRepositoryMirrorController::update` gibt fuer externe Repositories 400 `MUWA_INVALID_MIRROR_TARGET` zurueck. `Backup::dispatchMirror()` ueberspringt sie still. `RepositoryUpload` endet mit Exit 1 und der Meldung „Spiegelung ist nur fuer lokale Repositories moeglich“.
- [ ] **Step 1: Failing tests:**
  - Init SFTP ohne Verbindung → 400. Init SFTP mit Verbindung ohne bestaetigten Host-Key → 400 `MUWA_INVALID_REPOSITORY_LOCATION`. Init S3 → `createRepository(false, AMAZON_S3)`.
  - **(Review Focus 3)** `testBucketRootOverlapsEveryMirrorPrefix` (DataProvider): Remote-Prefix `''`/`'/'` gegen Spiegelziel `shop/` im selben Bucket und Endpoint → Ueberschneidung. `shop` gegen `shop/sub` → Ueberschneidung. Anderer Bucket → keine. Gleicher Bucket, anderer MinIO-Endpoint → keine.
  - Ein Spiegelziel ueber ein bestehendes S3-Repository → `MUWA_MIRROR_TARGET_OVERLAP`.
  - Mirror-Update fuer ein SFTP-Repository → 400. `dispatchMirror` fuer S3-Repository dispatcht nichts.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementieren. **Step 4:** → PASS.
- [ ] **Step 5:** Commit.

### Task 10: Bestehendes externes Repository uebernehmen

**Files:**
- Modify: `src/Services/RepositoryTakeover.php`, `src/Controller/TakeoverBackupRepositoryController.php`, `src/Services/Content/BackupRepository.php` (`findByLocation()`), `src/Services/ManageRepository.php` (`readSnapshots`)
- Test: `tests/Services/RepositoryTakeoverTest.php`, `tests/Controller/TakeoverBackupRepositoryControllerTest.php`

**Interfaces:**
- Consumes: Tasks 7, 9
- Produces:
  - `RepositoryTakeover::takeover(string $backupRepositoryId, string $repositoryPath, string $repositoryPassword, string $restorePath, ?RemoteTarget $remote = null): int`. Die Signatur bleibt abwaertskompatibel; ohne `$remote` gilt LOCAL wie bisher.
  - `src/Entity/RemoteTarget.php`: `__construct(RepositoryLocation $location, ?string $sshConnectionId, ?string $s3ConnectionId, ?string $s3Bucket)`
  - `ManageRepository::readSnapshots(string $repositoryPath, string $repositoryPassword, ?RemoteTarget $remote = null): array`
  - Bei Remote: `assertUsableRepositoryFolder` entfaellt. `assertNotYetManaged` vergleicht Typ + Verbindung + Bucket + normalisierten Pfad. Bei S3 gilt zusaetzlich `findRemoteOverlap()`. Der Name ist `basename(path)` bzw. der Bucket bei leerem Prefix.
  - Controller nimmt `locationType`, `sshConnectionId`, `s3ConnectionId`, `s3Bucket` an.
- [ ] **Step 1: Failing tests:** Takeover SFTP ruft `readSnapshots` mit Remote auf und macht keinen `is_dir`. Doppelte Uebernahme desselben SFTP-Ziels → `MUWA_TAKEOVER_*`-Fehler „bereits verwaltet“. Der bestehende lokale Aufruf mit 4 Argumenten bleibt gruen (Regressionstest).
- [ ] **Step 2:** → FAIL. **Step 3:** Implementieren. **Step 4:** → PASS.
- [ ] **Step 5:** Commit.

### Task 11: Administration – Tab SSH-Verbindungen

**Files:**
- Create: `module/muwa-backup-repository/page/muwa-ssh-connection-list/{index.js,*.html.twig}`, `page/muwa-ssh-connection-detail/{index.js,*.html.twig}`, `component/muwa-ssh-connection-select/{index.js,*.html.twig}`
- Modify: `module/muwa-backup-repository/index.js` (Komponenten, Routen `sshConnectionCreate`/`sshConnectionDetail`, Tab), `snippet/de-DE.json`, `snippet/en-GB.json`, Admin-Build `src/Resources/public/administration/`
- Test: `tests/Administration/SshConnectionAdministrationTest.php` (Muster wie `S3MirrorDashboardWidgetAdministrationTest`)

**Interfaces:**
- Consumes: Routen aus Task 6
- Produces: Komponente `muwa-ssh-connection-select` (Props `modelValue`, `disabled`; Event `update:modelValue`) fuer Task 12

- [ ] **Step 1: Failing test:** Routen und Komponenten sind registriert. Snippet-Keys `muwa-backup-repository.sshConnection.*` gibt es in de und en mit gleicher Menge. Das Detail-Template nutzt kein `:help-text` innerhalb von `sw-modal`. Fuer die Quellenauswahl gibt es `sw-select-field` mit beiden Zweigen (6.6/6.7).
- [ ] **Step 2:** → FAIL. **Step 3:** Implementieren:
  - Detailseite mit den Feldern Name, Host, Port, Benutzer, Quelle, Schluessel (Textarea, nach dem Speichern leer mit Hinweis „gespeichert“).
  - Button „Host-Key abrufen“ oeffnet ein Modal mit Fingerprints (Typ + `SHA256:`) und „Bestaetigen“.
  - Button „Verbindung pruefen“ zeigt Erfolg, Fehler oder eine Mismatch-Meldung.
- [ ] **Step 4:** Test → PASS. `bin/build-administration.sh`, `cache:clear`, manuell im Browser: anlegen, Host-Key bestaetigen, pruefen.
- [ ] **Step 5:** Commit.

### Task 12: Administration – Ortsauswahl, Uebernahme, Detail, Liste, Dashboard

**Files:**
- Modify: `page/muwa-backup-repository-create/*`, `component/muwa-backup-repository-add-modal/*`, `page/muwa-backup-repository-detail/*` (Ort read-only; Spiegel-Abschnitt nur bei `locationType === 'local'`), `page/muwa-backup-repository-list/*`, `component/muwa-backup-status-dashboard-widget/*`, `component/muwa-s3-connection-select` (wiederverwendet), Snippets, Admin-Build
- Test: `tests/Administration/RemoteRepositoryLocationAdministrationTest.php`

**Interfaces:**
- Consumes: Tasks 9–11
- Produces: Ortskennzeichnung `locationLabel(repository)`: `'Lokal'` | `'SSH · <host>'` | `'S3 · <bucket>'`, als Helper `helper/format-location.js`, genutzt in Liste und Dashboard
- [ ] **Step 1: Failing test:** Create-Seite und Add-Modal haben die Ortsauswahl (`local|sftp|s3`) vor dem Pfad. Der Ordner-Browser wird nur bei `local` gerendert. Der Spiegel-Abschnitt im Detail steht unter `v-if` auf `local`. `format-location.js` existiert und wird in Liste und Widget importiert.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementieren. Die Payloads senden `locationType`, `sshConnectionId`, `s3ConnectionId`, `s3Bucket`. Fehlercodes `MUWA_INVALID_REPOSITORY_LOCATION`/`MUWA_REMOTE_TARGET_OVERLAP` per Snippet anzeigen.
- [ ] **Step 4:** Test → PASS. Build, `cache:clear`, Browser in 6.7: lokales Repository unveraendert (Regression), SFTP-Repository anlegen und sichern, S3-Repository anlegen.
- [ ] **Step 5:** Commit.

### Task 13: Ende-zu-Ende, Sicherheit der Meldungen, Doku

**Files:**
- Create: `tests/Integration/RemoteSftpRepositoryTest.php`
- Modify: `CHANGELOG.md` (`v0.15.0`), `README.md` (Ortsauswahl, SSH-Verbindungen, Schluessel ohne Passphrase, kein IPv6-Host, 3-2-1-Beispiel aus der Spec), `CLAUDE.md` (Entities, Routen, Configurator-Regel „alle restic-Clients ueber `RepositoryLocationConfigurator`“, Version, Runtime-Dep `muckiware/restic ^1.9`)
- [ ] **Step 1: Integrationstest** (skip ohne `sftp-server`; das Fake-ssh `tests/Fixtures/sftp/ssh` der Library liegt im vendor bzw. path-Repo und kommt per `PATH` davor): Init → Backup → Snapshots → Restore → forget eines SFTP-Repositories. Ein Lauf mit falschem Host-Key schlaegt fehl. Die gespeicherte Run-Meldung und die Ergebnis-Mail-`summary` enthalten weder den Schluesselinhalt noch `var/muwa-remote/`. **(Review Focus 1, 2)**
- [ ] **Step 2:** `sftp-server` im ddev-Web-Image bereitstellen (`webimage_extra_packages: [openssh-sftp-server]` in `.ddev/config.yaml` von sw67 nach Rueckfrage beim User, sonst Test skippt) und den Test laufen lassen → PASS.
- [ ] **Step 3:** Komplette Facility-Suite (Agent in db_test deaktiviert), `composer run-script phpstan` → gruen.
- [ ] **Step 4:** Doku aktualisieren. Manuelle E2E-Checkliste fuer den User in die Zusammenfassung: S3 gegen echtes MinIO/AWS, SSH gegen echten Server, 3-2-1-Konstellation (A lokal + Spiegel, B SSH).
- [ ] **Step 5:** Commit.

---

## Teil C: MuckiSafeAgentPlugin

### Task 14: Guard und Verknuepfung nur fuer lokale Repositories

**Files:**
- Modify: `src/Subscriber/SystemBackupHostSourceGuardSubscriber.php` (`forbiddenPathFields`), `src/Service/SystemBackup/SystemBackupProvisioner.php` (`setup`, MODE_LINK), `src/Resources/app/administration/src/module/muwa-agent/page/muwa-agent-system-backup/index.js` (Criteria-Filter `locationType = local`), `composer.json` (`muckiware/facility-plugin: ">=0.15.0 <1.0"`, Version `v0.10.0`), `CHANGELOG.md`, `README.md`, Admin-Build
- Test: `tests/Unit/Subscriber/SystemBackupHostSourceGuardSubscriberTest.php`, `tests/Integration/Subscriber/SystemBackupHostSourceGuardSubscriberTest.php`, `tests/Integration/Service/SystemBackup/SystemBackupProvisionerLinkTest.php`

**Interfaces:**
- Consumes: Facility `muwa_backup_repository.location_type`, `RepositoryLocation`
- Produces: neuer Fehlercode `SystemBackupException::LINK_REMOTE_REPOSITORY`
- [ ] **Step 1: Failing tests:**
  - Ein Insert mit `location_type='sftp'` und `repository_path='/host/backups'` wird **nicht** abgelehnt; mit `location_type='local'` weiterhin schon.
  - Bei einem Update ohne `location_type` im Payload wird der gespeicherte Wert per DB-Abfrage gelesen: ein SFTP-Repository mit `/host/...` ist erlaubt.
  - `restore_path`/`db_dump_path` unter `/host` bleiben fuer **alle** Orte verboten.
  - Link auf ein SFTP-Repository → `LINK_REMOTE_REPOSITORY`.
- [ ] **Step 2:** → FAIL. **Step 3:** Implementieren. **Step 4:** Agent-Unit- und Integrationstests → PASS.
- [ ] **Step 5:** Versionssprung in sw67 nachziehen (`ddev composer update muckiware/mucki-safe-agent-plugin`, `plugin:update` in db und db_test). Agent-Suite komplett → gruen. Commit.

---

## Abschluss (nach Freigabe aller Tasks, Schritte des Users)

1. Der User taggt `muckiware/restic` 1.9.0.
2. path-Repository aus der Root-`composer.json` entfernen, `ddev composer update muckiware/restic`, `plugin:update` in db und db_test, Suiten erneut gruen.
3. PRs je Repo; der User merged und released Facility 0.15.0, danach Agent 0.10.0.
