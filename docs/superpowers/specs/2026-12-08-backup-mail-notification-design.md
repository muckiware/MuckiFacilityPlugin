# Konzept: E-Mail-Benachrichtigung nach Backup (Erfolg / Fehler)

Design-Dokument, 08.12.2026. Plugin `muckiware/facility-plugin` (aktuell `v0.12.2`).
Ziel-Umgebung wie gehabt: Shopware `~6.6.10.14 || ~6.7.6`, PHP 8.3 – 8.5.

## Absicht

Shopbetreiber sollen sich bei Bedarf per Mail ueber das Ergebnis jedes Backups informieren lassen koennen —
eine Mail bei Erfolg, eine bei Fehler. Umgesetzt mit Shopware-Bordmitteln (Mail-Template + Flow), damit
Empfaenger, Text und Aktivierung im Admin anpassbar sind. Das Plugin liefert beides fertig aus, aber
**ausgeschaltet**: der Nutzer entscheidet selbst, ob und welche Benachrichtigung er will.

## Ziele

- Zwei neue Flow-Trigger: `mucki_facility.backup.succeeded` und `mucki_facility.backup.failed`.
- Zwei Mail-Template-Typen + Templates (de-DE, en-GB, Fallback Systemsprache).
- Zwei Flows („Mucki Facility: Backup erfolgreich“ / „… fehlgeschlagen“), Aktion „Mail senden“ an
  `recipient.type = admin` = **alle Admin-Benutzer** (`user.admin = 1`, so loest `SendMailAction` das auf),
  **`active = 0`**. Andere Empfaenger (eigene Adresse) stellt der Nutzer im Flow um.
- Anlage per Plugin-Migration → laeuft bei Install und Update genau einmal.

## Nicht-Ziele

- Keine Mail fuer `skipped` (Repository inaktiv, Lock belegt, Wartezeit abgelaufen).
- Keine Mail fuer den S3-Upload — dafuer existieren bereits die Trigger `repository_upload.*`.
- Keine eigene Plugin-Konfiguration fuer Empfaenger o. ae. — das regelt der Flow.

## Anti-Ziele

- Ein Update darf nie einen vom Nutzer eingeschalteten, geaenderten oder geloeschten Flow/Template
  wiederherstellen, ueberschreiben oder deaktivieren.
- Ein Fehler beim Event-Dispatch / Mailversand darf nie das Backup oder den Run-Status beeinflussen.

## Status-Zuordnung (entschieden)

| Run-Status | Event |
|---|---|
| `succeeded` | `mucki_facility.backup.succeeded` |
| `warning` (Dump unvollstaendig/fehlgeschlagen, Backup lief weiter) | `mucki_facility.backup.failed` |
| `failed` | `mucki_facility.backup.failed` |
| `skipped`, `aborted`, `waiting` | kein Event |

## Ansaetze

1. **Migration (gewaehlt)** — SQL-Anlage wie im Core (Referenz:
   `Migration1786967900AddFailedPaymentMailTemplateAndFlow`). Laeuft einmal; geloeschte/geaenderte
   Datensaetze bleiben, wie der Nutzer sie hinterlassen hat. Konsistent mit dem Rest des Plugins.
2. Plugin-Lifecycle mit DAL bei jedem Install/Update — verworfen: ein vom Nutzer geloeschter Flow kaeme
   beim naechsten Update zurueck.

## Design

### Events

- `BackupSucceededEvent` / `BackupFailedEvent` auf gemeinsamer Basis `AbstractBackupFinishedFlowEvent`
  (`FlowEventAware`, `MailAware`, `ScalarValuesAware`), Muster wie `AbstractRepositoryUploadEvent`.
  `getName()`/`getAvailableData()` unabhaengig vom Konstruktor.
- Daten: `backupRepositoryId`, `backupRepositoryName`, `status`, `source` (manual/schedule/cli),
  `startedAt`, `finishedAt` (ISO 8601), `message` (bereinigte Fehlermeldung bzw. Dump-Warnung, sonst leer),
  `summary` (siehe „Zusammenfassung in der Mail“).
- `getMailStruct()` leer (Empfaenger kommt aus der Flow-Aktion), `getSalesChannelId()` = `null`.
- Registrierung im Flow Builder ueber den bestehenden `RepositoryUploadBusinessEventSubscriber`
  (Liste erweitern).

### Dispatch

- In `BackupExecution::executeTracked()` im `finally`, nach `tracker->finish()`, nur wenn ein Status
  gemaess Tabelle oben vorliegt. Damit sind Administration, CLI und Zeitplan abgedeckt.
- Quelle und Startzeit aus dem Run (`tracker->findRun($runId)`); ohne Run (`runId === null`) `source`
  leer, `startedAt` = Beginn von `executeTracked`.
- Dispatch in `try/catch(\Throwable)` — Fehler wird geloggt, nie weitergereicht.
- Dispatch ueber den Symfony-`EventDispatcher` (Shopware haengt die Flow-Ausfuehrung daran).

### Migration

- Neue Migration `MigrationXXXXXXXXXXAddBackupNotificationMailTemplatesAndFlows`:
  - je Typ: `mail_template_type` (technical_name `mucki_facility.backup.succeeded` / `.failed`,
    `available_entities` leer) + Uebersetzungen.
  - je Typ: `mail_template` (`system_default = 1`) + Uebersetzungen (subject, description, content_html,
    content_plain, sender_name `Mucki Facility`, kein Sales Channel im Event) fuer de-DE, en-GB und — falls abweichend — die Systemsprache (englischer Text).
  - je Typ: `flow` (`event_name` = Eventname, `active = 0`, `priority = 1`) + `flow_sequence` mit
    `action_name = action.mail.send`, `config = {"mailTemplateId": …, "documentTypeIds": [],
    "recipient": {"type": "admin", "data": []}}`.
- Idempotent: nur anlegen, wenn kein `mail_template_type` mit dem technical_name bzw. kein `flow` mit
  diesem `event_name` existiert (schuetzt bei manueller Wiederholung / Neuinstallation mit
  `keepUserData`).
- `flow.payload` bleibt leer: der Flow ist inaktiv; beim Aktivieren im Admin baut der Flow-Indexer das
  Payload neu. (Builder pruefen: ggf. Flow-Indexer per `registerIndexer` anstossen, wie Core-Migration
  `Migration1776674347…`.)

### Zusammenfassung in der Mail (Nachtrag 08.12.2026)

Jede Mail enthaelt eine Zusammenfassung des Laufs als Feld `summary` (vorformatierter Text, `<pre>` im HTML):

- **Erfolg:** die vollstaendige Ausgabe von `restic check` des Laufs, z. B.
  `create exclusive lock for repository … no errors were found`. Quelle: neuer Getter
  `Backup::getCheckOutput()` (Rohausgabe des `checkBackupData()`-Ergebnisses).
- **Fehler/Warnung:** **alle** Fehler, die waehrend des Laufs geloggt wurden (Level `error` und hoeher), je mit
  Zeitstempel und vollem Text (Kommando, Exit-Code, Output, Error Output), z. B. erst das gescheiterte
  `restic backup`, dann das gescheiterte `restic stats`. Quelle: neuer Logger-Decorator
  `Services\BackupRunLogCollector` (implementiert `LoggerInterface`, leitet alles an `logger` weiter, sammelt nur
  zwischen `start()` und `stop()`); alle Plugin-Services bekommen ihn statt `logger` /
  `Psr\Log\LoggerInterface` injiziert. Wurde nichts geloggt (z. B. Fehler vor dem Backup), ist die
  Zusammenfassung die sanitisierte Fehlermeldung des Laufs; bei `warning` zusaetzlich die Dump-Warnung.
- Repository-Passwort wird in der Zusammenfassung durch `***` ersetzt, ungueltiges UTF-8 bereinigt, Laenge
  auf 20 000 Zeichen begrenzt (Hinweis `[gekuerzt]` / `[truncated]`).
- `message` bleibt die kurze Meldung (1000 Zeichen) fuer Betreff/Ueberblick.

### Uninstall

- Ohne `keepUserData`: Flows (per `event_name`), Mail-Templates und -Typen (per technical_name) loeschen,
  vor dem Drop der Plugin-Tabellen.

### Mail-Inhalt (Vorschlag)

- Betreff Erfolg: „Backup erfolgreich: {{ backupRepositoryName }}“ /
  „Backup succeeded: {{ backupRepositoryName }}“
- Betreff Fehler: „Backup fehlgeschlagen: {{ backupRepositoryName }}“ (bei `warning`:
  „Backup mit Warnung: …“ ueber `{% if status == 'warning' %}`)
- Body: Repository, Status, Quelle, Start/Ende, bei Fehler die Meldung. Schlichtes HTML + Plaintext.

### Tests & Doku

- Unit: Events (Name, Daten, Werte), Status→Event-Zuordnung in `BackupExecution`, Dispatch-Fehler
  bricht nichts.
- Integration: Migration legt 2 Typen/Templates/Flows an, Flows inaktiv; zweiter Lauf legt nichts doppelt
  an; Uninstall raeumt auf.
- README (Abschnitt Flow-Builder-Events) + CHANGELOG.

## Dem Builder ueberlassen

- Exakter Template-Text und HTML-Layout.
- Uebersetzungen per eigenem SQL, nicht per Core-`CreateMailTemplateTrait` (Verfuegbarkeit in 6.6.10 nicht
  gesichert); Sprachzuordnung wie dort: Locale `de-*` deutsch, alle anderen inkl. Systemsprache englisch.
- Versionsnummer (Vorschlag: `v0.13.0`) — siehe Memory „Versionssprung static-plugin“.
