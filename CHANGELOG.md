# Changelog

All notable changes to this project will be documented in this file.

### [0.15.0]
### Added
- External repository locations: a repository can now live on another server via SSH (restic backend
  `sftp`) or in an S3 compatible bucket, chosen on the create page as **Local**, **SSH** or **S3**. restic
  writes directly to the location; backup, schedule, check, snapshots, forget/prune, restore, statistics,
  result mails, dashboard cards and the `muckiware:*` commands work for all locations. New columns
  `muwa_backup_repository.location_type` (`local` | `sftp` | `s3`, existing repositories become `local`),
  `ssh_connection_id`, `s3_connection_id` and `s3_bucket` (`Migration1798303600`).
- New tab **SSH connections** (entity `muwa_ssh_connection`, `Migration1798300000`, ACL
  `muwa_ssh_connection:*`): host, port, user and private key (sources `encrypted`, `env` with prefix
  `MUWA_SSH_`, `file` below `var/secrets/`). The host key is fetched, shown with its SHA256 fingerprint and
  stored only after confirmation; every run checks it strictly. Routes
  `/api/_action/muwa/ssh-connection/save|scan-host-key|test`.
- "Take over existing repository" also for SSH and S3 repositories, e.g. to reconnect the off-site copy after
  setting up a shop again.
- Repository list and dashboard card show the location (e.g. "SSH · nas").
### Changed
- Requires `muckiware/restic` ^1.9 (known_hosts and stats mode for SFTP).
- Every restic call runs through `Services\Remote\RepositoryLocationConfigurator`. Private key and
  known_hosts line exist only during one restic call (`var/muwa-remote/`, 0700/0600) and are masked, like
  the repository password and the S3 secret, in errors, run history, result mails and notifications.
- The S3 mirror stays available for local repositories only; the API and `muckiware:repository:upload`
  reject external repositories. An S3 repository must not overlap with another S3 repository or a mirror
  target, in both directions (`MUWA_REMOTE_TARGET_OVERLAP`, `MUWA_TAKEOVER_TARGET_OVERLAP`).
- Repository statistics of external repositories come from `restic stats --mode raw-data` instead of the file
  system.
### Known limitations
- SSH keys must not have a passphrase (they are still stored encrypted). No password login, no ssh-agent.
- No IPv6 addresses as SSH host.
- The location of an existing repository cannot be changed.

### [0.14.0]
### Added
- Two Flow Builder triggers for backups that differ strongly from the previous one (#56):
  `mucki_facility.backup.runtime_discrepancy` (runtime) and `mucki_facility.backup.storage_discrepancy`
  (snapshot size). They fire when the change, up or down, is above a threshold in percent: 75 by default, set
  for all repositories in the plugin configuration and per repository on the detail page
  (`Migration1798272000`).
- One mail template and one flow per trigger (#57), created on install/update. The flows are **inactive** and
  send to all admin users; existing flows and templates are never changed (`Migration1798275600`). Uninstall
  without "keep user data" removes them.
### Fixed
- The setting "Global settings - Active" is now switched on by default. It had no default value, so
  after a fresh installation every backup (schedule, administration, command line) was skipped until
  the setting was saved once. Updating the plugin switches it on only where it was never saved; an
  explicitly saved "off" stays off.
- Commands no longer report success while the plugin is inactive: `muckiware:backup:create`
  (printed "Backup is done" without a backup), `backup:check`, `backup:forget`, `backup:snapshots`,
  `backup:restore`, `repository:stats` and `db:dump` now print an error and exit with code 1. Cron jobs
  of a deliberately inactive plugin therefore report a failure; remove them or switch the plugin on.
- Folder browser of the backup paths: a folder the web server user cannot read was locked with "no read
  permission", although restic can read it (e.g. with the capability `CAP_DAC_READ_SEARCH`). It is now marked as
  "readable by the backup" and can be selected. restic itself is asked, all other path fields are unchanged.
- The page for creating a backup repository showed raw snippet keys instead of texts after the creation and
  when the password was missing.
### Changed
- The page for creating a backup repository no longer shows the cards "S3 mirror" (#58), pre/post backup
  commands (#59), "Backup paths" and "Delete of snapshots". They are set on the detail page, which opens
  after the creation. A new repository starts without backup paths and with the same retention as before
  (7 daily, 5 weekly, 12 monthly, 35 yearly).

### [0.13.0]
### Added
- Backup result mails: new Flow Builder triggers `mucki_facility.backup.succeeded` and
  `mucki_facility.backup.failed` (`failed` also for runs with status `warning`), dispatched once at
  the end of every backup run (administration, schedule, CLI). Install/update create one mail
  template per trigger (German for `de-*` languages, English for all others) and one flow per trigger
  that sends it to all admin users. The flows are created **inactive**, existing flows and templates
  are never changed (`Migration1796731200`); uninstall without "keep user data" removes them.
- The mails contain a summary of the run: the `restic check` output on success, every error logged
  during the run (command, exit code, output) on failure. The repository password is masked, the
  summary is limited to 20,000 characters.
- `Services\BackupRunLogCollector`: logger of all plugin services, forwards everything to the shop
  logger and collects the errors of the running backup.

### [0.12.2]
### Fixed
- "Start backup" and "Restore" on the repository detail page did nothing for repositories whose
  `exclude_patterns` column is `NULL` (repositories from before 0.12.1, linked or taken over without
  presets): the validation called `find()` on `null`, threw a TypeError and no request was sent.
  The validation now treats a missing list as empty, and `Migration1796403127` sets
  `exclude_patterns = []` where it is `NULL`.

### Changed
- The validation before "Start backup" / "Restore" logs to the browser console: a failed check as
  warning with repository id and reason, an exception as error. An exception no longer stops the
  action silently; it shows a notification and the action is not started.

### [0.12.1]
### Added
- Exclude patterns per repository: a new card "Exclude patterns" in the Configuration tab takes one
  restic pattern per line (e.g. `/host/var/lib/docker`, `*.tmp`). They are passed as `--exclude` to
  every backup path of the repository; blank lines and duplicates are dropped on save, a pattern
  starting with a dash is rejected. The database dump is never affected. New column
  `muwa_backup_repository.exclude_patterns` (`Migration1796295148`).

### Changed
- Requires `muckiware/restic` `^1.7` (exclude support).

### [0.12.0]

### Added
- Database dump reports administration module (Settings → Plugins → **Database dump reports**): read-only
  overview of the objects skipped during the database dump (invalid views, triggers with a missing
  DEFINER, ...) per backup repository, by default only repositories with findings, switch "Show all"
- Hint when the DEFINER check was not possible (`mysql.user` not readable)
- API `GET /api/_action/muwa/backup/dump-reports` (ACL `muwa_backup_repository:read`); shows the latest run with
  a report plus status and finish time of the latest finished run, so a later skipped run does not hide the report
- New setting `skipInvalidObjects` ("Skip invalid database objects", on by default). Invalid views
  (error 1356 or 1449 on `SHOW COLUMNS`), which made the dump fail, are skipped. Triggers, procedures,
  functions and events whose DEFINER does not exist (not in `mysql.user`) are removed from the dump. The
  rest of the database is dumped completely. Routines and events are only checked when the mysqldump
  options `--routines` / `--events` are active.
- Companion file `<dump name>.skipped-objects.sql` next to the dump: it contains the definitions of the
  skipped objects, every line commented out (not meant to be imported). Without skipped objects no
  file is written and the mysqldump call is unchanged.
- New backup run status `warning`: the files are backed up, but the database dump is incomplete
  (skipped objects or a continued dump failure of the default connection). The check list shows
  `database dump incomplete: ...` as warning and a warning notification is sent.
- New flow builder trigger `mucki_facility.database_dump.incomplete` (`DatabaseDumpIncompleteEvent`).
- A structured report per run (skipped objects with kind, name, error code and reason, no definitions)
  is stored in the new column `muwa_backup_run.dump_report` (migration `Migration1795910400`).
- The restore browser can download and delete the companion file `*.skipped-objects.sql`.

### Changed
- **Behaviour change (restore completeness):** with `skipInvalidObjects` on (default)
  - dumps that used to fail because of an invalid view now succeed with a warning, the view is missing;
  - triggers, procedures, functions and events with a missing DEFINER, which mysqldump dumped before
    (it does not fail on them), are now **removed** from the dump. Their definitions are only in
    `<dump name>.skipped-objects.sql`; restore them manually from there (after fixing the DEFINER), or
    switch off `skipInvalidObjects` to keep them in the dump as before.
  - Known consequence: if a removed function is used by a valid view, `CREATE VIEW` fails on restore. Views
    are created at the end of the dump, after the data, so the data is already imported at that point.
- `muckiware:db:dump` prints the warning (and a continued dump failure) on the CLI; the exit code is unchanged.
- A continued dump failure of the default connection (`failOnDumpError` off) now ends the run with
  `warning` instead of `succeeded`.
- mysqldump errors are readable: `Dump failed: mysqldump exit code N: <message>` instead of a generic
  text; the password is masked.
- Repository list, column "Backup status": the message of a finished run (error or warning) and its finish
  time are no longer shown in the grid cell. The cell shows the status label and a "show more" button,
  which opens a modal with the finish time and the full message.
- Dashboard widget "Backup status", column "Check status": shows only a short label (OK, Warning, Error,
  Notice) instead of the full check text, e.g. `database dump incomplete: skipped 1 object: ...`. A status
  that is not OK gets a "show more" button that opens the full text in a modal.
- Dashboard widgets "Backup status" and "S3 transfer status": the grid settings (gear icon at the right of
  the table header) let every admin user show or hide columns and change their order; the settings are
  stored per user.
- The component `muwa-long-text` has a new slot `modal-before` for additional content above the text in
  the modal.

### Added
- Persistent backup run status in the repository list: new column "Backup status" shows a label
  (waiting, running, succeeded, failed, aborted, skipped) and the current step (pre-command, database
  dump, upload, files X/Y, check, snapshots, post-command). The list refreshes itself (every 5 s while
  a run is active, otherwise every 30 s, paused while the browser tab is hidden) and reloads once when
  a run finishes, so "Last check" and "Last backup" update without a page reload.
- New table and read-only entity `muwa_backup_run` (the last 50 finished runs per repository are kept),
  endpoint `GET /api/_action/muwa/backup/runs/status` and ACL `muwa_backup_run:read` for the viewer role.
- Manual backups started while another backup is running are queued and show "Waiting for running
  process"; they start on their own. Scheduled and CLI backups record runs as well (no queueing; a busy
  lock marks the run as skipped).
- Runs that were interrupted (worker killed) are detected and marked as aborted; runs waiting longer
  than 6 hours are marked as skipped. This needs a non-expiring lock store shared by web and worker
  (flock with the same temp directory); separate containers, `PrivateTmp`, database and Redis stores
  (initial TTL 300 s) are not suitable. A run that was aborted by mistake is corrected by the owning
  process when it finishes.
- The list shows the step line only for waiting/running runs; failed, aborted and skipped runs show the
  reason instead (behind a "show more" button, see "Changed"), and the list keeps its sorting and page when it reloads after a run ended.

### Changed
- Starting a backup for a repository that already has a waiting or running run is rejected with HTTP 409
  (`MUWA_BACKUP_ALREADY_QUEUED`); the detail page shows a notification.
- Failed backups are no longer retried by the Messenger: `CreateBackupHandler` does not throw any more.
- A red restic check now marks the run as `failed` and sends the backupFailed notification; a failed
  database dump still lets the run succeed but records the error text.

### [0.11.3]

### Added
- Long messages in the administration can be read in full: a "show more" button opens the complete
  text in a modal. The button is only shown for long texts (more than 80 characters or with a line
  break); the cell shows a shortened text. Used for the check status in the tabs Repository status and
  Checks, the message column of the S3 mirror history and the status of the S3 transfer status
  dashboard widget (there the button is placed below the status label). New component
  `muwa-long-text`.
- Path suggestions of a taken-over repository can be dismissed: next to "Adopt" there is a "Dismiss"
  button. Dismissed paths are stored per repository on save (new column
  `muwa_backup_repository.dismissed_path_suggestions`) and stay hidden; a link below the suggestions
  shows them again.

### Fixed
- In the S3 transfer status dashboard widget the target column shows bucket/prefix and the connection
  name on two lines again instead of running them together.
- The S3 mirror after a backup no longer fails with "Local repository is locked by a running restic
  operation". The mirror message used to be queued before `restic snapshots` and `restic stats` of the
  same backup run, so a fast messenger worker saw their locks. It is now queued after both (and still
  queued when saving the snapshots fails).
- A mirror run that finds the local repository locked re-checks it after 5, 15, 30 and 60 seconds
  before it gives up, instead of failing at once. The check right before the delete phase stays strict.

### [0.11.1]

### Added
- New plugin setting `resticTimeout` (minutes, default 240, 0 = no limit): maximum runtime of every
  restic process (backup, check, forget/prune, snapshots, stats, restore, init).

### Fixed
- The backup duration in the administration (repository detail page and dashboard widget) is shown as
  minutes:seconds (e.g. `18:30 min`) or hours:minutes:seconds instead of a decimal number (`18.5 min`).
- Sizes in the administration (repository status, history chart, dashboard widgets) are shown up to TB.
  From about 0.9 TiB they used to show `undefined` as unit, because Shopware's `fileSize` stops at GB.
- restic processes are no longer stopped after the fixed 3600 seconds of `muckiware/restic`, which
  aborted long backups of large paths with "exceeded the timeout of 3600 seconds".
- A backup schedule no longer starts backups of an inactive repository or while the plugin setting
  `active` is off. A due run is marked `skipped` ("Backup repository is inactive." /
  "MuckiFacilityPlugin is inactive.") and moved to its next occurrence, so reactivating does not catch
  it up immediately. A run that was already queued is skipped as well if the plugin or the repository
  was deactivated in the meantime.
- An inactive repository no longer runs any backup, manual ones included. `BackupExecution` (used by
  the administration, `muckiware:backup:create` and the schedule) aborts with
  `BackupRepositoryInactiveException`, `POST /api/_action/muwa/backup/process` answers 400
  `MUWA_REPOSITORY_INACTIVE`, and the "Start backup" button is disabled. A switched off schedule does
  not block manual backups of an active repository. The administration shows a warning in the schedule
  tab and no next backup in the repository list for an inactive repository.

### [0.11.0]

### Added
- New neutral backup lifecycle event `mucki_facility.backup.finished` (`BackupFinishedEvent`). It is
  dispatched exactly once for every started backup run, after `AfterBackupCreatedEvent` on success and
  also after a before, core or after failure. Its payload contains the unchanged backup settings and
  results, the original primary `Throwable` (if any), and `isCoreSucceeded()`.

### Changed
- Backup lifecycle errors now have deterministic priority: the original backup error wins over a
  failing finished listener, which wins over an error while persisting the backup duration. Lower
  priority errors are logged without replacing the selected exception, and duration persistence is
  still attempted exactly once.

### Fixed
- Reusing the backup service no longer carries `allResults`, `checkFailure` or `dumpFailure` from the
  previous run into the next one. The run-local state is reset before the before-event is dispatched.

### [0.10.1]

### Added
- Schedule tab: live preview of the next 5 runs of the cron expression, shown in the schedule's
  timezone and updated while typing. Invalid expressions or timezones are flagged directly. New API
  route `POST /api/_action/muwa/backup/schedule/preview` (ACL `muwa_backup_repository:read`) uses the
  same `ScheduleCalculator` as the scheduler.
- Repository list and dashboard widget "Backup status": new column "Next backup" with the next
  scheduled run in the same format and timezone as "Last backup run", or "No active schedule" if the
  schedule is switched off.

### Changed
- Schedule tab: "Next execution" is displayed as a localized date in the schedule's timezone instead
  of the raw UTC timestamp.

### [0.10.0]

### Added
- Backup duration: every backup run stores its total runtime in seconds in the new column
  `muwa_backup_repository_stats.backup_duration` (migration `Migration1795093023`), measured from the
  start of the run incl. pre backup command until after the post backup command, successful or not. A
  failed run gets its own stats entry. The administration shows it in the repository status, the
  history table and the dashboard widget "Backup status", scaled automatically to seconds, minutes or
  hours.
- Dashboard widget "S3 transfer status": a separate card with the latest S3 mirror run of every
  active repository with a mirror target (target, status, last run, last successful run,
  uploaded/deleted files, data volume; message as tooltip). New plugin setting
  `showS3MirrorDashboardWidget` (card "Dashboard", default off) switches it on independently of
  `showDashboardWidget`.
- Selectable mysqldump options from a fixed allowlist: `--no-tablespaces` (default on), `--routines`,
  `--events`, `--set-gtid-purged=OFF`, `--column-statistics=0`, `--default-character-set=utf8mb4` and
  `--hex-blob`. Per database connection in the new card "mysqldump options" (new column
  `muwa_database_connection.dump_options`, migration `Migration1794916800`, NULL = defaults), for the
  default connection (`DATABASE_URL`) in the new plugin settings card "mysqldump options". There is no
  free text input, because spatie/db-dumper puts the options into a shell command line.
- Failed database dumps on the default connection are visible: the run saves an extra red check entry
  `database dump failed: …` after the restic check (dashboard and list show red; the S3 mirror of the run
  keeps the healthy restic check and still runs), the administration notification is a warning
  "completed without a complete database" instead of "completed successfully", and the new Flow Builder
  trigger `mucki_facility.database_dump.failed` (`DatabaseDumpFailedEvent`) is dispatched instead of
  `AfterDatabaseDumpCreatedEvent`. New plugin setting `failOnDumpError` (default off) aborts the whole
  backup run in that case, as own connections already do.

### Security
- Database dump: the configured dump path no longer reaches the shell. spatie/db-dumper put the
  output file into the mysqldump command line and only escaped `\` and `"`, so `$(...)` or backticks
  in a dump path were executed on the next backup. mysqldump now writes a generated file name in the
  dump directory. Dump paths with control characters, `$`, backticks, `"` or `\` are additionally
  rejected (fallback to the default path, warning in the administration).

### Fixed
- Database dump: a failed or aborted mysqldump no longer leaves a half dump file that ends up in the
  backup. The dump is written to a hidden `.muwa-dump-*.partial` file and only renamed to its final
  name after mysqldump succeeded, the partial file is removed otherwise.
- Database dump with one file per table on the default connection: when the table list could not be
  read (the database error was only logged), no table was dumped and the run still counted as a
  successful backup. An empty table list now counts as failed dump.
- A hanging mysqldump (no timeout) held the global backup lock forever and blocked every further
  backup. New plugin setting `dbDumpTimeout` (minutes, default 240, 0 = no limit); mysqldump is stopped
  after that time and the dump counts as failed.
- The plain text dump folder is now also cleared when the backup run aborts (failed `restic backup`,
  own connection, `failOnDumpError`). Before, the dump with customer data stayed on disk until the next run.

### Changed
- Database dump: mysqldump now runs with `--no-tablespaces` by default, so backup users without the
  global `PROCESS` privilege (MySQL >= 8.0.21) no longer fail with "Access denied; you need the PROCESS
  privilege". It can be switched off per connection or in the plugin settings.
- Dashboard widget "Backup status": the S3 mirror column was removed, the S3 status is now only
  shown in the new "S3 transfer status" card.

### [0.9.0]

### Added
- Take over an existing local restic repository: the button **Add Repository** opens a dialog with
  the choice **New repository** (unchanged create page) or **Take over existing repository**. The
  takeover reads the repository (`restic snapshots --no-lock`), imports the snapshots, names the
  configuration after the folder, takes the hostname from the most recent snapshot and opens the tab
  **Configuration**. The dialog also asks for the restore path (required, checked with
  `Settings::getRestorePathRejection()`, error code `MUWA_TAKEOVER_INVALID_RESTORE_PATH`). It never calls `init`, `unlock`, `prune`, `forget` or a backup. New route
  `POST /api/_action/muwa/backup/repository/takeover` (privilege `muwa_backup_repository:create`,
  error codes `MUWA_TAKEOVER_*`), services `RepositoryTakeover` and `BackupPathSuggestions`.
- After a takeover a background check runs (`TakeoverRepositoryCheckMessage` /
  `TakeoverRepositoryCheckHandler`: check, repository statistics, administration notification).
  The handler never throws.
- Path suggestions: the tab **Configuration** of a repository lists the paths of the existing
  snapshots with their state on this server (present, file, not found) and can adopt them into the
  backup paths. New route `POST /api/_action/muwa/backup/repository/path-suggestions` (privilege
  `muwa_backup_repository:update`).
- S3 mirror: a repository can be mirrored to an S3 compatible bucket (AWS, MinIO, Ceph, other). After
  a green backup check a separate message (`MirrorRepositoryMessage` / `MirrorRepositoryHandler`)
  uploads new objects and removes objects that restic deleted locally; the handler never throws and
  the backup itself is not affected. The first mirror of a large repository may take several runs
  or hours, and a running message worker (`messenger:consume`) is required for the automatic mirror.
- S3 connections: new tab **S3 connections** (`muwa_s3_connection`) with provider, endpoint, region,
  access key id and secret access key. Secret sources: `encrypted`, `env` (name must start with
  `MUWA_S3_`) and `file` (below `<projectDir>/var/secrets/`). The secret is never sent back.
  Routes `POST /api/_action/muwa/s3-connection/save` and `.../s3-connection/test`.
- Mirror target per repository (connection, bucket, prefix) via
  `PUT /api/_action/muwa/backup/{backupRepositoryId}/mirror` (privilege
  `muwa_backup_repository:update`, error codes `MUWA_INVALID_MIRROR_TARGET`,
  `MUWA_MIRROR_TARGET_OVERLAP`). Targets of different repositories must not overlap.
- Deletion safeguards: remote deletions only touch keys of the restic layout (`data/`, `index/`,
  `keys/`, `snapshots/`); `config` is never deleted. A run aborts without remote changes on local
  restic locks, a different remote `config` or missing local data.
- Upload history (`muwa_backup_repository_uploads`) with a history table in the repository detail
  page and a mirror column in the dashboard widget.
- Flow Builder events `mucki_facility.repository_upload.succeeded` and
  `mucki_facility.repository_upload.failed` (e.g. to send a mail).
- CLI `bin/console muckiware:repository:upload <backupRepositoryId> [--force]` (`--force` mirrors
  even if the last check is not healthy).
- Requires `aws/aws-sdk-php ^3.369`.
- Check gate: when `restic check` fails during a backup (non-zero exit), a red check entry
  (`check failed: <sanitized message>`) is stored instead of nothing, so the dashboard no longer
  shows the previous green check; the queued mirror carries this check id and is skipped. A
  backup-triggered mirror without check id is skipped and never falls back to an older check.
- The first mirror into a target (no remote `config` at the start of the run) only uploads and never
  deletes; deletes are deferred to a later run.
- Dashboard: the S3 cell shows status and date of the newest run, the tooltip the last successful
  run; a succeeded run older than the newest check is shown as warning. The check-status rule matches
  the PHP rule (case-insensitive "no errors were found").
- ACL: the role `muwa_backup_repository.viewer` includes `muwa_backup_repository_uploads:read`.
- S3 hardening: NUL bytes in the secret access key are rejected; non-string request values return
  400 `MUWA_INVALID_S3_CONNECTION`; error messages are scrubbed to valid UTF-8; mirror targets
  compare endpoints without scheme.

### Changed
- Requires `muckiware/restic ^1.6` (was `^1.4`).
- The `shopware/core` constraint is widened from `~6.6.10.14 || ~6.7.6.0` to
  `~6.6.10.14 || ~6.7.6`; the old form only allowed 6.7.6.x.
- The column `paths` of the snapshot table is `LONGTEXT` now (migration `Migration1794614400`), so
  snapshots with many paths fit.
- The snapshot import is tolerant: snapshots with missing or unusual fields no longer abort the
  import.
- Snapshot timestamps ending in `Z` with fractional seconds are parsed now (before, such snapshots
  got the import time).
- Repository takeover: storage errors are reported as `MUWA_TAKEOVER_SAVE_FAILED`; the error
  `MUWA_TAKEOVER_ACCESS_FAILED` shows the restic error text (`meta.detail`); hostnames longer than
  128 characters are truncated (snapshots) or not adopted (repository).

### Fixed
- Deleting a backup repository failed with `SQLSTATE[23000] ... 1451 Cannot delete or update a
  parent row` as soon as the repository had checks, snapshots or statistics. The foreign keys of
  `muwa_backup_repository_checks`, `muwa_backup_repository_snapshots` and
  `muwa_backup_repository_stats` now use `ON DELETE CASCADE` (migration `Migration1794700800`), and
  the associations in `BackupRepositoryDefinition` carry the `CascadeDelete` flag, so these rows are
  deleted together with the repository.


### Added
- Restored database dumps can be browsed and downloaded in the **Snapshots** tab of a backup
  repository. The new panel "Restored database files" shows the restore path as a read-only tree. Only
  database dumps (`*.backup.sql`, `*.backup.sql.gz`, `*.backup.sql.tar.gz`) can be downloaded;
  other files are listed but not downloadable. It requires the `muwa_backup_repository:restore`
  privilege, the restore path must be an allowed path, and the files must have been restored first.
- The restore path of a backup repository is checked against the same rules as the dump path (it must
  not overlap with the database dump path; new rejection `OVERLAPS_DUMP_PATH`, checked by
  `Settings::getRestorePathRejection()`), but only when browsing and downloading restored files.
  Saving the configuration and the restore itself are unchanged.
- Downloads are guarded by a single-use token that is valid for 60 seconds, because the browser
  download cannot send the administration bearer token. The tokens are stored in the new table
  `muwa_restore_download_token` (Symfony `DoctrineDbalAdapter`), so they work in every environment
  and with several app servers; expired tokens are pruned when a new one is issued.
- Database connections: a backup configuration can dump another database than the system
  database. Connections (name, type, host, port, database name, user, password) are managed in the
  new tab **Database connections** of the backup module and are chosen per backup configuration in
  a dropdown. The first entry is always **Default connection (system)**; without a choice the
  backup works exactly as before (`DATABASE_URL`). A connection can be checked with the button
  **Check connection**. New table `muwa_database_connection`, new nullable column
  `muwa_backup_repository.database_connection_id` (migration `Migration1794470400`, existing
  configurations stay on the default connection), new API routes
  `POST /api/_action/muwa/database-connection/save` and `.../test` and the privileges
  `muwa_database_connection:*` inside the existing backup repository roles.
- The database password of a connection uses the password sources `encrypted` (needs
  `MUWA_FACILITY_SECRET`), `env` and `file`. `env` names must start with `MUWA_DB_`, files must be
  inside `<projectDir>/var/secrets/` (relative paths are resolved against the project directory).
  Passwords with line breaks are rejected, as are line breaks and NUL bytes in name, host, user and
  database name. Passwords containing `'` are not supported. The password is never part of an API
  response, log entry or error message. All connection fields are write protected for the generic
  entity API; connections are written only through the save route, which asks for the password
  again when host, port, type, user or password source change.
- New event `mucki_facility.database_connection.resolve` (`ResolveDatabaseConnectionEvent`) and
  interface `DatabaseDumperInterface`: other plugins can provide connection data and a dumper for
  further database types. The built-in `MysqlDatabaseConnectionSubscriber` handles `mysql`.

### Changed
- The database backup runners (`CompleteFileRunner`, `CompleteFilesRunner`) get connection and
  dumper from `DatabaseConnectionResolver` instead of building the dump themselves. The table
  list of `completeDatabaseSeparateFiles` comes from the dumper of the target database. For the
  default connection errors are still only logged, as before. A failing own connection aborts the
  whole backup run with a `DatabaseBackupFailedException` naming the connection (no fallback to the
  system database, no empty dump is pushed to restic).

### [0.8.2]

### Fixed
- Creating a backup repository without pre/post backup commands no longer fails on a database
  error. The columns `pre_backup_command`, `pre_backup_fail_on_error`, `post_backup_command` and
  `post_backup_fail_on_error` were `NOT NULL`; the new migration `Migration1793808551` changes
  them to `NULL DEFAULT NULL`. It checks each column first and only changes it if it is still
  `NOT NULL`, so it does nothing on installations that already have the new column definition.

### [0.8.1]
- Administration notifications of other modules no longer fail to render on Shopware 6.7 with
  `TypeError: can't access property "bind", o.func is null`. The plugin overrode
  `getTranslatedMessage` in `sw-notifications` / `sw-notification-center-item` and fell back to
  `$super`, but since 6.7 that method comes from the core mixin `notification-translation`, which
  `$super` cannot resolve.
- Backup notifications are now translated on Shopware 6.6 as well instead of showing the raw JSON
  payload. Translation moved from the two component overrides (removed) to a decorator on
  `notificationsService`, which is identical in 6.6 and 6.7. Notifications stored before this
  update keep their JSON payload in the notification center.

## [0.8.0]
### Added
- Administration notification when a snapshot restore started from the administration has
  finished: "info" on success, "error" with the restic error message on failure. Like the backup
  notifications, it is stored as a translatable JSON payload and only shown to users with the
  `muwa_backup_repository:restore` privilege. Restores via `muckiware:backup:restore` (CLI) do not
  create a notification.
- Dashboard widget "Backup status": a card on the administration dashboard with the latest
  repository status of every active backup repository — status date, repository size, number of
  snapshots and the last `restic check` result as a coloured label (OK / error / no check). Same
  data source as the "Repository status" tab (`muwa_backup_repository_stats`); the repository name
  links to that tab.
- Plugin setting `showDashboardWidget` (card "Dashboard", default off) to switch the widget on.
  The widget also stays hidden for users without the `muwa_backup_repository.viewer` role.
- Server folder browser for the path fields in the administration: Repository Path (create page
  only; it stays locked on the detail page), Restore Path, Database dump path and Backup Paths
  open a dropdown under the field to pick a folder. Read-only and folders only — it shows what
  the PHP process is allowed to read. The Database dump path additionally shows a live warning
  when the path would be rejected (fallback to the default) or is not writable.
- Two new API routes behind the browser, both requiring `muwa_backup_repository:update`:
  `POST /api/_action/muwa/filesystem/directories` and
  `POST /api/_action/muwa/filesystem/check-dump-path`. Invalid input returns 400
  `MUWA_INVALID_PATH`.

### Changed
- Compressed database dumps (`compressDbBackup`) are now real tar.gz archives named
  `*.backup.sql.tar.gz` instead of a plain gzip stream named `*.backup.sql.gz`. The old file could
  not be unpacked with `tar -xzvf`, because `mysqldump | gzip` never creates a tar container. The
  dump is written as plain sql first and then packed with `tar -czf` (new
  `Backup\Database\DumpArchiver`); if packing fails, the plain dump is kept and backed up instead.
  Old `*.backup.sql.gz` files in existing snapshots still unpack with `gunzip`.

### Fixed
- Administration notifications of other modules no longer fail to render on Shopware 6.7 with
  `TypeError: can't access property "bind", o.func is null`. The plugin overrode
  `getTranslatedMessage` in `sw-notifications` / `sw-notification-center-item` and fell back to
  `$super`, but since 6.7 that method comes from the core mixin `notification-translation`, which
  `$super` cannot resolve.
- Backup notifications are now translated on Shopware 6.6 as well instead of showing the raw JSON
  payload. Translation moved from the two component overrides (removed) to a decorator on
  `notificationsService`, which is identical in 6.6 and 6.7. Notifications stored before this
  update keep their JSON payload in the notification center.

## [0.7.0]

### Security
- All six API routes now require an explicit ACL privilege. Until now they only carried
  `_routeScope: api`, which checks that a request is authenticated but not what the account is
  allowed to do. Any administration user or integration — regardless of how narrow its role was —
  could start backups, restore snapshots over production files and delete snapshots from the
  repository.

  | Route | Required privilege |
  |---|---|
  | `POST /api/_action/muwa/backup/process` | `muwa_backup_repository:backup` |
  | `POST /api/_action/muwa/backup/repository/init` | `muwa_backup_repository:create` |
  | `POST /api/_action/muwa/restore/process` | `muwa_backup_repository:restore` |
  | `POST /api/_action/muwa/manage/snapshots` | `muwa_backup_repository:read` |
  | `POST /api/_action/muwa/remove/snapshots` | `muwa_backup_repository:snapshot_delete` |
  | `GET /api/_action/muwa/repository/stats/{id}` | `muwa_backup_repository:read` |

- The administration module registers an ACL mapping, so the privileges can be assigned in the
  role editor. Restoring a snapshot and deleting snapshots are separate switches under
  "Additional permissions" — both are irreversible and must not come along as a side effect of
  "may edit" or "may delete".

- Repository passwords are no longer stored as plain text. Until now the password that encrypts a
  restic repository sat readable in `muwa_backup_repository`, and the database dump this plugin
  creates contains that very table — so a single leaked dump was enough to decrypt every snapshot
  it was meant to protect.

  Every repository now records where its password comes from:

  | Source      | Content of `repository_password` | Secret in the database |
  |---|---|---|
  | `encrypted` | ciphertext, prefix `v1:`         | yes, encrypted         |
  | `env`       | name of an environment variable  | no                     |
  | `file`      | path of a password file          | no                     |
  | `plain`     | the password itself (legacy)     | yes, readable          |

  Repositories created in the administration use `encrypted` — XSalsa20-Poly1305 via libsodium,
  with a key derived from the new environment variable `MUWA_FACILITY_SECRET`. Deliberately not
  `APP_SECRET`: that is not meant to be an encryption key, and rotating it would render every
  repository password unreadable.

- `repository_password` and the new `password_source` are `WriteProtected` to the system scope.
  Both were previously writable through the generic DAL route by anyone holding
  `muwa_backup_repository:update` — the field was hidden from reads, but not from writes. They are
  now written only by the plugin itself.

- `POST /api/_action/muwa/backup/repository/init` persists the repository itself and only after
  `restic init` succeeded. Previously the administration saved the entity in a `.then()` chained
  behind the `.catch()`, so a failed init still produced a repository entry with no repository
  behind it.

- The database dump path (`db_dump_path` on a repository) can no longer be pointed at the
  repository's own storage or its restore path. That directory gets deleted recursively before
  and after every database backup, and both fields sit on the same admin form, so a
  copy-paste mistake was a realistic way to have a backup delete the very repository it was
  writing to. Verified against a real repository: setting the dump path to a subfolder of the
  repository path made the backup fall back to the default path and log the rejection, instead
  of wiping the repository.
- The dump path can also no longer be pointed at a number of sensitive system or project
  directories — `/etc`, `/var/log`, the project's `public`, `vendor`, `custom` and `.git`
  directories, among others. This is a blocklist of known-dangerous locations, not an
  allowlist: absolute paths outside the project (e.g. an external backup mount) remain
  supported, since that is an existing, deliberately tested capability of this field.
- `Services\Helper::deleteDirectory()` no longer follows symlinks. It used to recurse into a
  symlinked subdirectory as if it were a real one, so a symlink placed inside the dump
  directory could make the cleanup delete files far outside of it; and calling it on a dump
  path that was itself a symlink deleted through the link into its target. Both are refused
  now: the top-level path is rejected outright if it is a symlink, and every entry the walk
  finds is checked to still resolve inside the original directory before anything is removed.
  The method now returns `bool` instead of `void`; both call sites in
  `Services\Backup::runDatabaseBackup()` log an error when a deletion fails, instead of the
  failure passing by unnoticed and a half-cleaned directory ending up in the next snapshot.

**Security advisories:** [github.com/muckiware/MuckiFacilityPlugin/security/advisories](https://github.com/muckiware/MuckiFacilityPlugin/security/advisories)
- [Missing ACL authorization on backup/restore/repository API routes](https://github.com/muckiware/MuckiFacilityPlugin/security/advisories)
- [Restic repository passwords stored in plain text in the database](https://github.com/muckiware/MuckiFacilityPlugin/security/advisories)
- [Repository password and password source writable via generic Admin API despite being hidden from reads](https://github.com/muckiware/MuckiFacilityPlugin/security/advisories)
- [Database dump path could be pointed at the repository storage itself or at sensitive system/project directories](https://github.com/muckiware/MuckiFacilityPlugin/security/advisories)
- [Arbitrary file deletion via symlink following in Services\Helper::deleteDirectory()](https://github.com/muckiware/MuckiFacilityPlugin/security/advisories)

### Upgrade notes
- Roles other than administrator lose access to the module until the new privileges are granted.
  Administrator accounts are unaffected.

- Add `MUWA_FACILITY_SECRET` to your `.env` before creating new repositories:

  ```shell
  echo "MUWA_FACILITY_SECRET=$(openssl rand -hex 32)" >> .env
  ```

  **Keep this value with your disaster recovery notes.** Without it no encrypted repository
  password can be read back, not even from a restored database.

- Existing repositories keep working unchanged — they are marked `plain` and need no secret. Move
  them to encrypted storage when ready:

  ```shell
  bin/console muckiware:backup:encrypt-passwords --dry-run
  bin/console muckiware:backup:encrypt-passwords
  ```

- To keep no secret in the database at all, point a repository at an environment variable or a
  file instead:

  ```shell
  bin/console muckiware:backup:password-source <backupRepositoryId> file /run/secrets/repo-password
  ```

- `repository_password` grows from `varchar(255)` to `varchar(512)` to make room for ciphertext.

### Fixed
- `bin/console muckiware:table:cleanup <cart|log_entry>` no longer has a window where the table
  does not exist at all. The previous strategy copied the remaining rows into a temp table, then
  ran `DROP TABLE` followed by `CREATE TABLE` and a copy back — a process kill, an out-of-memory
  kill or a lost database connection between those two statements left the shop without a `cart`
  (or `log_entry`) table, and every storefront request touching the cart failed until someone
  restored it by hand. The temp table is now swapped in with a single `RENAME TABLE original TO
  original_old, temp TO original` statement, which MySQL executes atomically — there is no
  intermediate state, and a failure leaves the original table untouched.
- Fixed a related latent bug this change would otherwise have made permanent: building the temp
  table's `CREATE TABLE` statement replaced every occurrence of the table name in the source
  schema, including inside index and constraint names such as `idx.cart.created_at`. That was
  harmless as long as the temp table stayed temporary, but the new swap turns it into the live
  table, which would have frozen the corrupted name in place — and since the temp table's own
  name (`cart_temp`) still contains the substring `cart`, every further cleanup run would have
  appended another `_temp`. The rename now targets only the `CREATE TABLE` header.
- A files backup no longer runs `restic unlock` and `restic prune` before every single
  configured backup path. `FilesRunner` reuses one restic client across all paths of a backup
  job, so with N configured paths, prune — the most expensive restic operation — used to run N
  times per job instead of once. Worse, `unlock` removes all locks on the repository
  unconditionally, including one held by a genuinely running concurrent operation, such as
  another backup job or a scheduled `muckiware:backup:forget`. Disk space is already reclaimed
  on its own schedule: `restic forget` always runs with `--prune`, and single-snapshot deletion
  from the administration explicitly prunes afterward.
- `bin/console muckiware:table:cleanup log_entry` deleted expired rows from `cart` instead of
  `log_entry` whenever the `log_entry` table had no `updated_at` column (a copy-paste bug in the
  branch that falls back to a `created_at`-only condition). `log_entry` itself never shrank, and
  `cart` lost rows the cart cleanup job was never asked to remove.
- `numberOfValidDaysInCart` and `numberOfValidDaysInLogEntry` pointed at `LightsOn.Library.config.*`
  instead of `MuckiFacilityPlugin.config.*` — a copy-paste from another plugin's namespace that made
  both settings unreadable, so cleanup always used the 30-day fallback regardless of what was
  configured. Added a regression test on `Core\ConfigPath` so this cannot silently regress again.
- `MuckiFacilityPlugin\Services\SettingsInterface` was aliased in `services.xml` to
  `MuckiLogPlugin\Services\Settings` — another plugin's class, in a different namespace. It never
  surfaced because every consumer takes the concrete `Services\Settings` by argument, so Symfony
  optimized away the unused alias; anything requesting `SettingsInterface` through autowiring would
  have crashed the container. Now aliased to this plugin's own `Services\Settings`, verified against
  the real container (`debug:container --show-hidden`), with a regression test reading the alias
  from `services.xml` directly.
- `bin/console plugin:uninstall MuckiFacilityPlugin` (without `--keep-user-data`) left all four
  `muwa_*` tables in place, repository passwords (or, for `env`/`file` sources, the environment
  variable name or file path pointing at them) included. `UninstallContext::keepUserData()` was
  already checked, but the branch for "don't keep it" was empty. Now drops
  `muwa_backup_repository_stats`, `_snapshots` and `_checks` before `muwa_backup_repository`
  itself, in that order, since the first three carry a foreign key on it. Passing
  `--keep-user-data` is unaffected and still skips this entirely.
- Four column migrations checked `INFORMATION_SCHEMA.COLUMNS` for an existing column without
  filtering by `TABLE_SCHEMA`, which lists columns of every database on the server. On a host
  running more than one shop, that check could find a same-named column in a different shop's
  database and silently skip the `ALTER TABLE` in the current one. Replaced with
  `MigrationStep::columnExists()`, which uses `SHOW COLUMNS` and is always scoped to the active
  connection.

### Added
- New tab "Repository Status" on the backup repository detail page, placed between
  Configuration and Checks.
- New table `muwa_backup_repository_stats` keeping a history of repository statistics per
  backup run.
- New CLI command `muckiware:repository:stats <backupRepositoryId>` to collect and persist the
  status independently of a backup run.

### Changed
- Repository statistics are no longer collected when the detail page is opened. They are
  collected at the end of every backup run, after removing snapshots via the administration, and
  on demand via the new CLI command. Opening the detail page of a large repository is no longer
  slow.

### Notes
- The route `GET /api/_action/muwa/repository/stats/{id}` is unchanged and still performs a live
  `restic stats` call.
- Existing repositories get their first status record with the next backup run or CLI call.
