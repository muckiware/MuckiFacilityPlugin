# Externe Repository-Ziele (SSH/SFTP und S3)

Design-Dokument, 30.12.2026. Plugin `muckiware/facility-plugin` (aktuell v0.14.0), Library
`muckiware/restic` (installiert v1.7.0, verfuegbar v1.8.0).

## Warum

Bisher ist jedes Backup-Repository ein Ordner auf der Festplatte des Shop-Servers. Eine externe Kopie
gibt es nur ueber die S3-Spiegelung des lokalen Repositories. Fuer eine konfigurierbare
**3-2-1-Strategie** (drei Kopien, zwei Medien, eine ausser Haus) soll ein Repository kuenftig auch
direkt auf einem externen System liegen koennen: per SSH (restic-Backend `sftp`) auf einem anderen
Server oder in einem S3-Bucket. restic schreibt dann direkt dorthin.

Beispiel einer 3-2-1-Konfiguration nach diesem Design:

```
Repository A  Lokal  /var/backups/shop   + S3-Spiegelung -> Bucket "shop-mirror"   (Kopie 1 + 2)
Repository B  SSH    backup@nas:/srv/restic/shop  (gleiche Sicherungspfade)        (Kopie 3)
```

## Entscheidungen aus dem Gespraech

- **Ein externes Ziel ist ein eigenstaendiges Repository**, kein zweiter Ort eines lokalen
  Repositories. Wer lokal und extern sichern will, legt zwei Repositories mit denselben
  Sicherungspfaden an. Jedes Repository hat eigenen Zeitplan, eigene Snapshots und einen eigenen
  restic-Lauf. (Verworfen: `restic copy` vom lokalen in ein zweites Repository, siehe Ansaetze.)
- **Die S3-Spiegelung bleibt unveraendert.** Sie gilt weiterhin nur fuer lokale Repositories.
- **SSH-Zugangsdaten werden im Plugin verwaltet** (Variante A), nicht ueber `~/.ssh` des PHP-Users:
  neuer Tab *SSH-Verbindungen* analog zu den S3-Verbindungen, privater Schluessel als Secret.
- **Basis ist `muckiware/restic` v1.8.0**, die SFTP bereits mitbringt, plus eine kleine
  Library-Erweiterung fuer known_hosts (Release 1.9.0, siehe unten).

## Ziele

- Beim Anlegen eines Repositories den Ort waehlen: **Lokal**, **SSH** oder **S3**.
- Auf einem externen Repository funktionieren dieselben Funktionen wie lokal: Backup (Dateien und
  Datenbank), Zeitplan, Pre-/Post-Commands, Check, Snapshots anzeigen und loeschen, `forget`/`prune`,
  Restore in den lokalen Restore-Pfad inklusive Verzeichnisbaum und Download, Stats,
  Ergebnis-Mails (Flow Builder), Dashboard-Widgets, CLI-Befehle `muckiware:*`.
- **Bestehendes Repository uebernehmen** auch fuer SSH und S3, damit nach einem Neuaufsetzen des
  Shops die externe Kopie wieder angebunden werden kann.
- Neuer Tab **SSH-Verbindungen**: Name, Host, Port (Standard 22), Benutzer, privater Schluessel,
  Host-Fingerprint. Button **Verbindung pruefen**.
- Host-Fingerprint wird beim ersten Pruefen abgefragt, angezeigt und erst nach Bestaetigung
  gespeichert. Danach strikte Pruefung bei jedem Lauf. Eine Aenderung bricht den Lauf mit einer
  klaren Meldung ab.
- Bestehende Repositories werden per Migration zu „Lokal“, sonst aendert sich fuer sie nichts.

## Nicht-Ziele

- Kein `restic copy` / kein zweites Ziel desselben Repositories.
- Keine Aenderung an der S3-Spiegelung, keine Spiegelung externer Repositories.
- Kein rest-server-Ziel (`RepositoryLocationTypes::REST`).
- Kein Passwort-Login per SSH (restic kann ssh kein Passwort uebergeben).
- **Keine Passphrase am SSH-Schluessel**: ssh laeuft in der Library mit `BatchMode=yes` und kann nicht
  nach ihr fragen. Der Schluessel muss ohne Passphrase sein; im Plugin liegt er trotzdem verschluesselt.
- Kein ssh-agent, keine Nutzung von `~/.ssh/config` oder `~/.ssh/known_hosts` des PHP-Users.
- Kein Wechsel des Orts bei einem bestehenden Repository (dafuer ein neues anlegen).
- Keine IPv6-Adressen als SSH-Host (das Host-Muster der Library laesst sie nicht zu). Hostnamen und
  IPv4 gehen. Als bekannte Einschraenkung dokumentieren.

## Anti-Ziele (waere ein Fehlschlag, auch wenn es technisch laeuft)

- Ein externes Repository, das von der S3-Spiegelung eines anderen Repositories ueberschrieben
  oder geloescht wird.
- Secrets (Schluessel, S3-Secret, Repository-Passwort) in Logs, Ergebnis-Mails, Admin-Antworten,
  Message-Queue-Payloads oder dauerhaft auf der Platte.
- Ein SSH-Lauf, der stillschweigend einem unbekannten oder geaenderten Host vertraut.
- Ein Lauf, der haengt, weil ssh auf eine Eingabe wartet.
- Lokale Repositories verhalten sich nach dem Update anders als vorher.

## Ansaetze

1. **Externes Ziel als eigenes Repository** (gewaehlt). Einfach, passt zum Modell „ein Repository =
   ein Ort“, 3-2-1 zusammen mit der Spiegelung sofort moeglich. Nachteil: restic laeuft fuer lokales
   und externes Repository je einmal.
2. **Externes Ziel als zweiter Ort eines lokalen Repositories** per `restic copy`. Nur ein
   Backup-Lauf, aber eigener Status, eigene Fehlerfaelle, offene Fragen zu Restore/`forget` der
   Zweitkopie. Verworfen fuer jetzt, laesst sich spaeter auf Ansatz 1 aufbauen.

Fuer die Library-Anbindung:

- **Muster der Library pro Ortstyp nutzen** (gewaehlt). v1.8.0 hat `RepositoryLocationTypes::SFTP`
  mit allen Operationen; die `*Sftp`-Kommandoklassen sind duenne Huellen um die lokalen Befehle
  (`SftpRepository::createCommandLine`), es gibt also keine dreifache Logik.
- Allgemeiner Mechanismus „zusaetzliche Env-Variablen/Optionen“ in der `Configuration`: verworfen,
  weil v1.8.0 SFTP bereits nach dem Typ-Muster loest.
- Ohne Library-Aenderung (`putenv()` im Worker): verworfen, Secrets wuerden im Prozess haengen
  bleiben.

## Library: `muckiware/restic`

### Stand v1.8.0 (Basis)

- SFTP: `setSftpHost()`, `setSftpPort()`, `setSftpUsername()`, `setSftpRepositoryPath()`,
  `setSftpPrivateKeyPath()` (`ssh -i`). ssh immer mit `-o BatchMode=yes -o ServerAliveInterval=60
  -o ServerAliveCountMax=240`. Host und User werden streng validiert.
  `createRepository(true, SFTP)` wirft, ein bestehendes Remote-Repository wird nie geloescht.
- S3: nur `RepositoryLocationTypes::AMAZON_S3` (`AmazonS3`-Klassen) ist implementiert.
  `S3CompatibleStorage` steht im Enum, hat aber **keine** Implementierung (Factory baut den
  Klassennamen aus dem Enum-Wert, das wuerde fehlschlagen). Die Repository-Adresse kommt komplett
  aus `awsS3Endpoint` (`--repo=<awsS3Endpoint>`), Zugangsdaten als `AWS_ACCESS_KEY_ID`,
  `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`. `awsS3BucketName` wird nur von
  `removeOldRepository()` (Init mit `$overwrite=true`) ueber das AWS-SDK genutzt.

### Erweiterung fuer 1.9.0

- `setSftpKnownHostsPath(?string)`: Ist sie gesetzt, haengt `SftpRepository::createSshArgsOption()`
  `-o UserKnownHostsFile="<pfad>" -o StrictHostKeyChecking=yes` an (gleiche Quoting-Regeln wie beim
  Schluesselpfad, `"` im Pfad verboten). Ohne Wert bleibt das Verhalten wie in 1.8.0.
- Host-Keys eines Servers ermitteln (fuer die Bestaetigung in der Administration), z. B.
  `Sftp::scanHostKeys(host, port)` ueber `ssh-keyscan` mit Argumentliste und Timeout, liefert die
  known_hosts-Zeilen. Gehoert in die Library, weil das Plugin keine eigenen `Process`-Aufrufe macht
  (Arbeitsregel in der CLAUDE.md des Plugins).
- `setStatsMode()` fuer `restic stats --mode=<restore-size|raw-data|...>` (v1.8.0 kennt nur den
  Standardmodus). Das Plugin nutzt `raw-data` als Repository-Groesse externer Repositories, damit
  sie mit der Ordnergroesse lokaler Repositories vergleichbar bleiben. *(Entscheidung des Designs.)*
- Verbindungstest ohne Repository, z. B. `Sftp::testConnection()`: Login mit Schluessel und
  strikter known_hosts-Pruefung, liefert Erfolg oder bereinigte Fehlermeldung.
- Tests in `SftpCommandBuilderTest` und `IntegrationSftpTest` (bekannter, unbekannter, geaenderter
  Host-Key, Scan, Verbindungstest).
- Release 1.9.0 **vor** dem Plugin-Release; das Plugin hebt auf `muckiware/restic ^1.9`.

## Plugin

### Datenmodell

- `muwa_backup_repository` bekommt (alles `WriteProtected(SYSTEM_SCOPE)`, geschrieben nur ueber die
  Controller wie bei den `mirror_s3_*`-Feldern):
  - `location_type` (`local` | `sftp` | `s3`, NOT NULL, Default `local`). Neues Enum
    `Core\RepositoryLocation` mit Mapping auf `MuckiRestic\Core\RepositoryLocationTypes`
    (`local`→`LOCAL`, `sftp`→`SFTP`, `s3`→`AMAZON_S3` fuer alle Provider).
  - `ssh_connection_id` (FK auf `muwa_ssh_connection`, `ON DELETE RESTRICT`), nur bei `sftp`.
  - `s3_connection_id` (FK auf `muwa_s3_connection`, `ON DELETE RESTRICT`), nur bei `s3`. Bewusst
    getrennt von `mirror_s3_connection_id`.
  - `s3_bucket`, nur bei `s3`.
  - `repository_path` bleibt Pflicht und bedeutet je nach Ort: lokaler Pfad, Pfad auf dem SSH-Server
    oder Prefix im Bucket (bei S3 darf er leer sein → Bucket-Wurzel; die Pflicht-Pruefung im
    Controller entsprechend anpassen, z. B. `/` speichern).
- Neue Entity `muwa_ssh_connection`: `name`, `host`, `port`, `username`, `private_key`
  (`LongTextField`, nicht ApiAware), `private_key_source` (`PasswordSource`: encrypted/env/file mit
  denselben Regeln wie bei S3/DB: `env` nur mit Praefix `MUWA_SSH_`, `file` nur unterhalb
  `<projectDir>/var/secrets/`, kein `plain`), `host_key`
  (bestaetigte known_hosts-Zeile(n)), `host_key_fingerprint` (SHA256, nur Anzeige), Timestamps.
  1:n Backup-Repositories. ACL `muwa_ssh_connection:read|update|create|delete` analog zu
  `muwa_s3_connection`.
- Migration setzt alle bestehenden Repositories auf `location_type = local`.

### Ein Baustein, der den Ort aufloest

Neuer Service (Arbeitsname `RepositoryLocationConfigurator`): bekommt ein Repository und einen
Library-Client (`Backup`, `Manage`, `Restore`) und setzt darauf den Ort.

- `local`: wie bisher `setRepositoryPath()`.
- `sftp`: Host, Port, User, Pfad; Schluessel ueber einen neuen `SshKeyResolver` (analog
  `S3SecretResolver`) aufloesen und zusammen mit der known_hosts-Zeile in **temporaere Dateien mit
  0600** schreiben (eigenes Verzeichnis 0700 unter `var/`), `setSftpPrivateKeyPath()` und
  `setSftpKnownHostsPath()` setzen.
- `s3`: Secret ueber `S3SecretResolver`, `awsS3Endpoint` auf die restic-Adresse
  `s3:<endpoint>/<bucket>/<prefix>` setzen (AWS: `s3:s3.<region>.amazonaws.com/<bucket>/<prefix>`),
  Access Key, Secret, Region.
- Liefert den passenden `RepositoryLocationTypes`-Wert, den die Aufrufer an die Library-Methoden
  durchreichen.
- Raeumt temporaere Dateien in jedem Fall wieder ab (`try/finally`), auch bei Exceptions und
  Abbruch eines Messenger-Handlers. Verwaiste Dateien (Prozess gekillt) werden beim naechsten Lauf
  bzw. per Aufraeumschritt geloescht, wenn sie aelter als die maximale Laufzeit sind.

Alle Stellen, die heute `Backup::create()`, `Manage::create()`, `Restore::create()` oder
`new LocalBackupClient()` nutzen und `setRepositoryPath()` setzen, gehen kuenftig ueber diesen
Baustein (u. a. `Backup\Files\FilesRunner`, `Services\RestoreSnapshot`, `Services\ManageRepository`,
`Services\Content\BackupRepository::init`, `Services\RepositoryTakeover`,
`Services\RestoreDirectoryBrowser`).

### Stellen, die einen lokalen Ordner voraussetzen

Fuer `sftp`/`s3` jeweils ueberspringen oder ersetzen:

| Stelle | Heute | Extern |
|---|---|---|
| `ManageRepository` (`is_dir`-Pruefung, `getDirectorySize`) | Ordner muss existieren, Groesse per Dateisystem | entfaellt; Groesse aus `restic stats --mode raw-data` |
| `RepositoryStats` (`getDirectorySize`) | Ordnergroesse | `restic stats` (raw-data) |
| `Settings::getOwnDumpPathRejection` / `getRestorePathRejection` | Dump-/Restore-Pfad darf nicht im Repository liegen | Repository nicht als geschuetzter Pfad beruecksichtigen |
| `DirectoryBrowser` / Ordner-Browser beim Anlegen | lokaler Pfad | ausblenden, Freitextfeld fuer Remote-Pfad bzw. Prefix |
| `ResticReadAccess` (Leserechte) | lokaler Ordner | nur fuer Sicherungspfade, nicht fuer das Repository |
| `RepositoryTakeover::assertUsableRepositoryFolder` | lokaler Ordner | entfaellt; Zugriff ueber `restic snapshots` pruefen |
| `RepositoryTakeover::assertNotYetManaged` / `BackupRepository::getBackupRepositoryByPath` | gleicher Pfad | gleicher Ort (Typ + Verbindung + Bucket + Pfad) |
| S3-Spiegelung (`MirrorRun`, `LocalRepositoryScanner`, `dispatchMirror`) | lokaler Ordner | Spiegelung fuer externe Repositories nicht moeglich: UI ausblenden, `BackupRepositoryMirrorController::update` lehnt ab, `dispatchMirror` ueberspringt |
| `BackupPathSuggestions` | schlaegt keine Pfade im Repository vor | Repository-Pfad nicht als lokalen Pfad werten |

### Ueberschneidungsschutz S3

Ein `s3`-Repository darf nicht im selben Bucket/Prefix liegen wie das **Spiegelziel** eines anderen
Repositories oder ein anderes `s3`-Repository, auch nicht ueber- oder untergeordnet (gleiche
S3-Verbindung bzw. gleicher Endpoint + gleicher Bucket). Umgekehrt darf ein neues Spiegelziel kein
`s3`-Repository ueberdecken. Die vorhandene Pruefung `MUWA_MIRROR_TARGET_OVERLAP` wird auf beide
Richtungen erweitert. Grund: Die Spiegelung loescht remote alles, was lokal fehlt.

### Nie `overwrite` bei S3

`createRepository($overwrite=true, AMAZON_S3)` loescht ueber das AWS-SDK den Bucket-Inhalt. Das
Plugin ruft Init fuer externe Repositories **immer** mit `overwrite=false` auf. Existiert am Ziel
schon ein Repository, schlaegt Init fehl, und die Meldung verweist auf „Bestehendes Repository
uebernehmen“.

### SSH-Verbindung pruefen und Host-Key bestaetigen

- `POST /api/_action/muwa/ssh-connection/scan-host-key` liefert die Host-Keys des Servers (ueber
  die neue Library-Methode, kein eigener `Process` im Plugin) mit SHA256-Fingerprints zur Anzeige.
  Nichts wird gespeichert.
- Der Admin bestaetigt in der Administration; erst `save` speichert die bestaetigte Zeile.
- `POST /api/_action/muwa/ssh-connection/test` prueft den Login mit dem gespeicherten Host-Key
  (strict) ueber die neue Library-Methode;
  Fehler als HTTP 200 mit `success=false` und bereinigter Meldung (wie S3-Test).
- Aendert sich der Host-Key, schlagen alle Laeufe fehl; die Meldung nennt „Host-Key hat sich
  geaendert“ und verweist auf die SSH-Verbindung. Neu bestaetigen ist nur im Tab moeglich.

### Administration

- Create-Seite: Auswahl **Ort** (Lokal / SSH / S3) vor dem Pfad. Je nach Ort:
  - Lokal: unveraendert (Pfad-Feld mit Browser, S3-Spiegelung optional).
  - SSH: SSH-Verbindung waehlen, Pfad auf dem Server.
  - S3: S3-Verbindung waehlen, Bucket, Prefix.
- Detail-Seite: Ort und Ziel nur lesend anzeigen; Abschnitt S3-Spiegelung bei externen
  Repositories ausgeblendet.
- „Bestehendes Repository uebernehmen“ bekommt dieselbe Ortsauswahl.
- Neuer Tab **SSH-Verbindungen** (Liste + Detail) analog zu den S3-Verbindungen, inkl. Dialog zur
  Fingerprint-Bestaetigung. Hinweise als `<p>` statt `:help-text` in Modals (6.7-Admin-Bug).
- Repository-Liste/Dashboard: Ort als kleine Kennzeichnung (z. B. „SSH · nas“), damit 3-2-1 auf
  einen Blick erkennbar ist.

### CLI

`muckiware:*`-Befehle arbeiten ueber die Repository-Id und damit automatisch mit dem Ort.
`muckiware:repository:upload` (Spiegelung) lehnt externe Repositories mit klarer Meldung ab.

### Abwaertskompatibilitaet fuer das MuckiSafe-Agent-Plugin

`MuckiSafeAgentPlugin` (eigenes Repo unter `custom/static-plugins/`) nutzt Facility-Interna:
`Services\RepositoryTakeover::takeover()` mit lokalem Pfad (`SystemBackupProvisioner`),
`Services\Content\BackupRepository`, das Verknuepfen bestehender Repositories (`linkRepositoryId`)
und `SystemBackupHostSourceGuardSubscriber`, der jeden `repository_path` unter `/host` ablehnt.

- Facility haelt die oeffentlichen Signaturen von `takeover()` und der Repository-Initialisierung
  abwaertskompatibel: der Ort kommt als **optionaler** Parameter mit Default „lokal“ dazu.
- Agent wird im selben Vorhaben angepasst:
  - Der Guard prueft `/host` nur noch fuer `location_type = local`; ein SSH-Pfad `/host/...` auf
    einem fremden Server ist kein Host-Pfad.
  - Beim Verknuepfen einer Host-Systemsicherung (`linkRepositoryId`, Auswahl in
    `muwa-agent-system-backup-set`, `SystemBackupController`) werden externe Repositories
    ausgeschlossen (Liste filtert, Backend lehnt ab).
- Release: Agent **nach** Facility, mit angehobener Mindestversion von `muckiware/facility-plugin`.

## Sicherheit

- Schluessel und known_hosts liegen nur fuer die Dauer eines restic-Laufs auf der Platte (0600 in
  einem 0700-Verzeichnis), danach geloescht.
- `ErrorSanitizer` bzw. die bestehende Maskierung muss Schluesselpfade, S3-Secrets und
  Repository-Passwort aus allen Meldungen entfernen (Logs, Run-Historie, Ergebnis-Mails).
- Messages tragen nur Ids, nie Secrets (wie heute).
- Eingaben (Host, User, Pfad, Bucket, Prefix) werden im Controller validiert; die Library
  validiert Host und User zusaetzlich.

## Tests

- Library: Unit- und Integrationstests fuer known_hosts (siehe oben).
- Plugin Unit: `RepositoryLocationConfigurator` je Ort (Adresse, Env, Optionen, Aufraeumen auch bei
  Exception), Ueberschneidungspruefung beide Richtungen, Init nie mit overwrite.
- Plugin Integration: Anlegen/Backup/Snapshots/Restore gegen einen SFTP-Testserver und MinIO
  (Docker), soweit in der CI machbar; sonst manuelle E2E-Checkliste.
- Regressionen: bestehende lokale Repositories unveraendert (komplette bestehende Suite).

## Entwicklungsablauf ueber drei Repos

- Library-Aenderungen (1.9.0) in einem lokalen Checkout von `muckiware/restic` auf Basis v1.8.0
  (der vorhandene Checkout `~/shopdev/restic` steht auf v1.6.0-13 und muss erst aktualisiert werden).
- sw67 bindet den Library-Branch waehrend der Entwicklung per **path-Repository** in der
  Root-`composer.json` ein, damit Plugin-Tests gegen echte SFTP-/S3-Aufrufe laufen.
- Vor dem Plugin-Release: path-Repository entfernen, auf `muckiware/restic ^1.9` umstellen,
  `composer.lock` aktualisieren, `plugin:update` in db und db_test.
- Taggen/Veroeffentlichen der Library macht der Maintainer selbst.
- Im Tag v1.8.0 steht der SFTP-Teil im CHANGELOG noch unter `[Unreleased]`; beim 1.9.0-Release
  mit korrigieren.

## Release-Reihenfolge

1. `muckiware/restic` 1.9.0 (known_hosts, Host-Key-Scan, Verbindungstest, Stats-Modus) releasen.
2. Plugin auf `muckiware/restic ^1.9`, Minor-Version des Plugins (0.15.0), `CHANGELOG.md`,
   README (inkl. Hinweis „Schluessel ohne Passphrase“, „kein IPv6-Host“, 3-2-1-Beispiel), CLAUDE.md.
3. `MuckiSafeAgentPlugin` mit Guard-/Verknuepfungs-Anpassung und neuer Facility-Mindestversion.

## Dem Umsetzer ueberlassen

- Namen von Klassen, Services, Snippets und Routen (Vorschlaege oben sind Arbeitsnamen).
- Genaue Aufteilung der Migrationen.
- Wie Host-Key-Scan und Verbindungstest in der Library intern laufen, solange nichts automatisch
  vertraut wird und ssh nie auf Eingaben wartet.
- Wie die Ortskennzeichnung in Liste und Dashboard genau aussieht.
