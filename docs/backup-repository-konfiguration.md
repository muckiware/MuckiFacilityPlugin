# Backup-Repository – Tab „Konfiguration“

Admin-Pfad: **Einstellungen → Erweiterungen → Backup Repositories → (Repository) → Tab „Konfiguration“**
(Route `muwa.backup.repository.detail`, Tab `backupRepositoryConfig`).

Der Tab besteht aus sechs Karten. Alle Felder außer der S3-Spiegelung werden über den Button
**„Speichern“** oben rechts gespeichert. Die S3-Spiegelung hat einen eigenen Button.

Bearbeiten darf nur, wer die Rolle `muwa_backup_repository.editor` hat. Die Karte „Kommandos“
sehen nur Benutzer mit dem Recht `muwa_backup_repository:execute_commands`.

---

## 1. Karte „Allgemein“

| Feld | Pflicht | Wozu | Übliche Eingabe |
|---|---|---|---|
| **Aktiv** | – | Schaltet das Repository ein oder aus. Inaktive Repositories werden vom Zeitplan nicht gesichert und erscheinen nicht in den Dashboard-Widgets. | An |
| **Technischer Name** | ja, max. 70 Zeichen | Name, unter dem das Repository in Liste, Dashboard, Benachrichtigungen und Mails erscheint. | Sprechender Name, z. B. `shop-prod-taeglich` oder `Live-Shop Dateien + DB` |
| **Typ** | ja | Legt fest, ob und wie die Datenbank gesichert wird. Die Backup-Pfade (Karte 4) werden in jedem Fall gesichert. | siehe Tabelle unten |
| **Repository Pfad** | – (gesperrt) | Ort des restic-Repositorys. Er wird beim Anlegen festgelegt und kann danach nicht mehr geändert werden. | nur Anzeige, z. B. `/var/backups/restic/shop` |
| **Wiederherstellungspfad** | empfohlen, max. 255 | Zielordner, in den ein Snapshot beim „Wiederherstellen“ entpackt wird. Er darf sich nicht mit dem Repository- oder dem Dump-Pfad überschneiden. | Eigener, leerer Ordner, z. B. `var/restore` oder `/var/backups/restore/shop` |
| **Pfad für Datenbank-Dump** | – (max. 255) | Zwischenablage für den SQL-Dump, bevor er ins Repository geschrieben wird. Ein Pfad mit führendem `/` gilt absolut, jeder andere relativ zum Shop-Verzeichnis. Leer = `var/db/backup`. | Leer lassen oder einen eigenen Ordner wie `var/db/backup` bzw. `/mnt/backup-tmp/shop` |
| **Datenbankverbindung** | – | Datenbank, von der der Dump erstellt wird. „Standardverbindung“ ist die Datenbank dieses Shops (`DATABASE_URL`). | Standardverbindung. Eine eigene Verbindung nur, wenn eine andere DB gesichert werden soll (anlegen im Tab „Datenbankverbindungen“). |
| **Hostname** | – (max. 128) | Hostname, mit dem restic die Snapshots kennzeichnet (`restic backup --host`). Er hilft, Snapshots mehrerer Server im selben Repository auseinanderzuhalten. | Servername, z. B. `web01` oder `shop-prod` |

**Typ – mögliche Werte**

| Option | Bedeutung | Wann nehmen |
|---|---|---|
| Komplette Datenbank (eine Datei) | `mysqldump` der ganzen DB in eine Datei | Standardfall für Shops |
| Komplette Datenbank (separate Dateien) | eine Dump-Datei pro Tabelle | Große DBs, wenn einzelne Tabellen gezielt zurückgespielt werden sollen |
| Dateien | nur die Backup-Pfade, kein DB-Dump | Reine Datei-Sicherung |
| Keine Datenbank | DB-Dump wird übersprungen | wie „Dateien“, z. B. für Server ohne eigene DB |

**Achtung beim Dump-Pfad:** Der Ordner wird vor **und** nach jedem DB-Backup vollständig geleert.
Er muss deshalb ein eigener Ordner sein, in dem sonst nichts liegt. Die Administration warnt sofort,
und das Backup nimmt stattdessen den Standardpfad, wenn der Pfad:

- leer oder `/` ist oder `.`/`..` enthält,
- das Shop-Verzeichnis selbst oder eines seiner Elternverzeichnisse ist,
- sich mit Repository- oder Wiederherstellungspfad überschneidet,
- ein geschütztes Verzeichnis ist (z. B. `/etc`, `/var/log`, `public`, `vendor`, `custom`, `.git`, `var/cache`),
- die Zeichen `$`, `` ` ``, `"`, `\` oder Steuerzeichen enthält,
- für den Webserver-User nicht beschreibbar ist.

Ein absoluter Pfad außerhalb des Projekts (z. B. ein Backup-Mount) ist erlaubt.

Alle Pfadfelder haben einen **Ordner-Browser** („Ordner auf dem Server durchsuchen“), mit dem man
einen Ordner auf dem Server auswählen kann, statt ihn abzutippen.

---

## 2. Karte „S3-Spiegelung“

Optional. Nach jedem Backup wird das lokale restic-Repository in einen S3-Bucket kopiert
(Offsite-Kopie). Gespeichert wird mit **„Spiegelziel speichern“**, nicht mit dem Speichern-Button
der Seite.

| Feld | Wozu | Übliche Eingabe |
|---|---|---|
| **S3-Verbindung für die Spiegelung** | Zugangsdaten und Endpoint (AWS, MinIO, Ceph …). Leer = keine Spiegelung. | Eine im Tab „S3-Verbindungen“ angelegte Verbindung |
| **Bucket** | Name des Ziel-Buckets | z. B. `firma-backups` |
| **Präfix (optional)** | Ordner innerhalb des Buckets | z. B. `shop-prod/` oder `kunde-x/live` |

Wichtig:

- Jedes Repository braucht ein **eigenes Ziel**. Bucket und Präfix dürfen sich nicht mit dem Ziel
  eines anderen Repositorys überschneiden, sonst lehnt das Speichern ab.
- Die Spiegelung **löscht** im Ziel Dateien, die lokal nicht mehr existieren (z. B. nach
  „forget“). Deshalb nie ein Ziel verwenden, in dem noch andere Daten liegen.
- Der erste Lauf in ein neues Ziel lädt nur hoch und löscht nichts. Bei großen Repositories kann er
  mehrere Stunden dauern und braucht einen laufenden Messenger-Worker.
- Gespiegelt wird nur, wenn der letzte `restic check` fehlerfrei war.

---

## 3. Karte „Kommandos vor und nach dem Backup“

Optional. Hier können Befehle laufen, **vor** dem Backup (z. B. Wartungsmodus an) und **nach**
Check, Snapshot-Abgleich und Statistik (z. B. Wartungsmodus aus, Benachrichtigung). Beide Spalten
(„Vor dem Backup“, „Nach dem Backup“) haben dieselben Felder:

| Feld | Wozu | Übliche Eingabe |
|---|---|---|
| **Kommando-Typ** | Art der Ausführung | `Keine Ausführung` (Standard), `Batch / Shell-Skript` oder `PHP / Shopware-CLI-Kommando` |
| **Shell-Skript** *(nur bei Batch)* | Pfad zu einer `.sh`-Datei, die mit `/bin/bash` ausgeführt wird. Über „Shell-Skript hochladen“ kann eine Datei hochgeladen werden, sie landet in `files/private/mucki-facility/batch/`. | z. B. `/var/www/html/bin/pre-backup.sh` |
| **Parameter** *(nur bei Batch)* | Argumente an das Skript, getrennt vom Pfad. Werte mit Leerzeichen in `'…'` oder `"…"`. | z. B. `/var/www/html --mode "vollständig"` |
| **Shopware-CLI-Kommando** *(nur bei PHP)* | Name eines `bin/console`-Befehls. Erlaubt sind nur Buchstaben, Ziffern, `:`, `_` und `-`, also **keine Argumente**. Es läuft mit `--no-interaction`. | z. B. `cache:clear`, `sales-channel:maintenance:enable` |
| **Bei Fehler Backup fehlschlagen lassen** | An: Schlägt das Kommando fehl, gilt der ganze Backup-Lauf als fehlgeschlagen (vorher: Backup startet gar nicht). Aus: Der Fehler wird nur protokolliert. | Vorher meist an, nachher meist aus |

Hinweise: Shell-Skripte laufen ohne Zeitlimit. Sie bekommen keine geheimen Umgebungsvariablen
(Passwörter, Tokens, `DATABASE_URL` …) des Shops mit.

---

## 4. Karte „Backup Pfade“

Liste der Ordner, die zusätzlich zur Datenbank gesichert werden. Mit **„Backup Pfad hinzufügen“**
kommt eine neue Zeile dazu. Über das Kontextmenü der Zeile wird sie entfernt.

| Feld | Wozu | Übliche Eingabe |
|---|---|---|
| **Backup Pfad** | Ordner (oder Datei), die restic sichert | z. B. `/var/www/html/public/media`, `/var/www/html/files`, `/var/www/html/config/jwt`, `/var/www/html/.env.local` |
| **Komprimieren** | Komprimierung für diesen Pfad | An für Text/Code, aus lohnt sich bei bereits komprimierten Daten (Bilder, Videos, Archive) |

**Pfade aus vorhandenen Snapshots:** Wurde ein bestehendes Repository übernommen, schlägt die Karte
die Pfade vor, die in den Snapshots bereits vorkommen. Angezeigt wird jeweils, ob der Pfad auf
diesem Server existiert, wann er zuletzt gesichert wurde und von welchem Host.

- „Übernehmen“ fügt den Pfad in die Liste ein.
- „Verwerfen“ blendet ihn dauerhaft aus.
- „Ausgeblendete Vorschläge wieder anzeigen“ holt verworfene Vorschläge zurück.

Beides wird erst mit „Speichern“ wirksam.

Leere Liste = es werden keine Dateien gesichert, nur die Datenbank (je nach Typ).

---

## 5. Karte „Ausschlussmuster“

Pfade und Muster, die bei **allen** Backup-Pfaden dieses Repositorys übersprungen werden
(restic `--exclude`). Ein Muster pro Zeile. Der Datenbank-Dump ist davon nie betroffen, auch nicht
bei `*.sql`.

| Feld | Übliche Eingabe |
|---|---|
| **Muster (eins pro Zeile)** | `/var/www/html/var/cache`<br>`/var/www/html/var/log`<br>`/var/www/html/public/thumbnail`<br>`node_modules`<br>`*.tmp` |

Regeln: Leerzeilen und doppelte Einträge werden verworfen. Ein Muster darf **nicht mit `-`
beginnen**, sonst lässt sich nicht speichern. Syntax wie bei restic: `*` und `**` als Platzhalter,
ein absoluter Pfad trifft genau diesen Pfad.

---

## 6. Karte „Löschen von Snapshots“

Hier steht die Aufbewahrungsregel für `restic forget --prune`. Trotz der Beschriftung
„… löschen“ gibt jede Zahl an, **wie viele Snapshots behalten** werden. Alles, was keine Regel
schützt, wird gelöscht, und `--prune` gibt den Speicherplatz frei.

| Feld | restic-Option | Bedeutung | Üblicher Wert |
|---|---|---|---|
| **Tägliche Sicherungen löschen** | `--keep-daily` | für die letzten *n* Tage **mit** Backup den jeweils neuesten Snapshot des Tages | `7`–`14` |
| **Wöchentliche Sicherungen löschen** | `--keep-weekly` | für die letzten *n* Kalenderwochen (Mo–So) den jeweils neuesten Snapshot der Woche | `4`–`8` |
| **Monatliche Sicherungen löschen** | `--keep-monthly` | für die letzten *n* Monate den jeweils neuesten Snapshot des Monats | `6`–`12` |
| **Jährliche Sicherungen löschen** | `--keep-yearly` | für die letzten *n* Jahre den jeweils neuesten Snapshot des Jahres | `1`–`3` |

`0` heißt: Diese Regel gilt nicht. Sind **alle** Werte `0`, löscht restic nichts.

### Wann wird gelöscht?

**Nicht** automatisch nach dem Backup. Gelöscht wird nur, wenn der CLI-Befehl läuft:

```bash
bin/console muckiware:backup:forget <backupRepositoryId>
```

Dafür braucht es einen eigenen Cronjob, z. B. täglich um 03:00 nach dem nächtlichen Backup:

```cron
0 3 * * * cd /var/www/html && bin/console muckiware:backup:forget 01a1cf36bc2978dcb40c0a6df40b0097
```

Ohne diesen Cronjob wächst das Repository unbegrenzt, egal was in der Karte eingetragen ist.

### So zählt restic

1. **Pro Gruppe.** Die Regeln gelten getrennt für jede Kombination aus Hostname und gesichertem
   Pfad. Ein Backup-Lauf erzeugt einen Snapshot pro Backup-Pfad und einen für den
   Datenbank-Dump-Ordner. Bei 3 Backup-Pfaden mit Datenbank sind das 4 Gruppen, und jede wird
   für sich ausgedünnt.
2. **Der neueste Snapshot eines Zeitraums gewinnt.** Gibt es an einem Tag mehrere Snapshots
   (nächtliches Backup und ein manuelles am Nachmittag), behält die Tagesregel nur den späteren.
3. **Regeln überlappen.** Ein Snapshot kann gleichzeitig der Tages-, Wochen-, Monats- und
   Jahres-Snapshot sein. Er bleibt dann einmal erhalten, zählt aber für jede Regel.
4. **Gezählt werden Zeiträume mit Backup, nicht Kalendertage.** Fällt das Backup drei Tage aus,
   reichen 7 „Tages-Snapshots“ entsprechend weiter in die Vergangenheit zurück. Ein Ausfall
   verliert also keine Sicherungen.

### Konkretes Beispiel

**Ausgangslage:**

- Das Backup läuft seit dem **01.01.2025** jede Nacht um **02:00**.
- Am **Dienstag, 22.12.2026, um 15:30** wurde zusätzlich ein Backup per Hand gestartet,
  vor einem Plugin-Update.
- Heute ist **Mittwoch, 23.12.2026**. Um **03:00** läuft `muckiware:backup:forget`.
- Einstellung: **Täglich 7 · Wöchentlich 4 · Monatlich 12 · Jährlich 2**.

Pro Gruppe (z. B. der Pfad `/var/www/html/public/media`) liegen damit
722 nächtliche + 1 manueller = **723 Snapshots** im Repository.

**Was bleibt übrig:**

| Regel | Behaltene Snapshots | davon neu (nicht schon durch eine andere Regel behalten) |
|---|---|---|
| Täglich 7 | Mi 23.12. 02:00 · **Di 22.12. 15:30** · Mo 21.12. · So 20.12. · Sa 19.12. · Fr 18.12. · Do 17.12. | 7 |
| Wöchentlich 4 | KW 52: 23.12. ✓ · KW 51: So 20.12. ✓ · KW 50: **So 13.12.** · KW 49: **So 06.12.** | 2 |
| Monatlich 12 | Dez: 23.12. ✓ · **30.11. · 31.10. · 30.09. · 31.08. · 31.07. · 30.06. · 31.05. · 30.04. · 31.03. · 28.02. · 31.01.2026** | 11 |
| Jährlich 2 | 2026: 23.12. ✓ · 2025: **31.12.2025** | 1 |
| **Summe** | | **21** |

✓ = ist schon durch eine Regel weiter oben behalten.

Die neuen Monats-, Wochen- und Jahres-Snapshots sind immer der **letzte** Snapshot im Zeitraum,
also z. B. der 30.11. und nicht der 01.11.

**Was wird gelöscht:**

- **Di 22.12. 02:00.** Das manuelle Backup um 15:30 ist am selben Tag neuer und verdrängt es.
- **07.12.–16.12.2026** außer So 13.12.: zu alt für die Tagesregel und nicht der letzte Tag
  ihrer Woche.
- **01.01.–29.11.2026** außer dem jeweils letzten Tag eines Monats.
- **Das ganze Jahr 2025** außer dem 31.12.2025. Der 31.01.2025, der 28.02.2025 usw. fallen weg:
  Die 12 Monatsplätze sind schon mit Januar bis Dezember 2026 belegt.

Ergebnis: **723 → 21 Snapshots pro Gruppe.** 702 werden gelöscht. Bei 4 Gruppen bleiben
84 Snapshots im Repository.

**Was das für eine Wiederherstellung heißt:**

| Gesuchter Stand | Verfügbar? |
|---|---|
| gestern, vor dem Plugin-Update | ja, 22.12. 15:30 |
| gestern Nacht, 22.12. 02:00 | nein, nächster Stand: 21.12. 02:00 |
| ein beliebiger Tag der letzten Woche | ja, jeder Tag vom 17.12. bis heute |
| 10.12.2026 | nein, nächste Stände: 06.12. oder 13.12. |
| Mitte August 2026 | nein, nächster Stand: 31.08.2026 (Monatsende) bzw. 31.07.2026 |
| Sommer 2025 | nein, ältester Stand: 31.12.2025 |

### Wie es weitergeht

Ein Tag später, am **24.12.2026** um 03:00:

- **Do 17.12.** fällt aus der Tagesregel. Er ist nicht der letzte Tag von KW 51 (das ist So 20.12.)
  und wird **gelöscht**.
- **31.01.2026 bleibt** noch: Dezember 2026 bis Januar 2026 sind weiterhin genau 12 Monate.

Am **01.01.2027** ändert sich mehr:

- Januar 2027 belegt einen Monatsplatz. Damit fällt der **31.01.2026** aus der Monatsregel und
  wird gelöscht.
- **31.12.2026** ist jetzt Monats- und Jahres-Snapshot für 2026. Die 2 Jahresplätze heißen nun
  2027 und 2026, deshalb wird der **31.12.2025** gelöscht. Wer weiter zurückgreifen will, stellt
  „Jährlich“ höher.

So hält sich das Repository auf Dauer bei etwa **20–25 Snapshots pro Gruppe**, egal wie lange
die Backups laufen.

### Typische Profile

| Profil | Täglich / Wöchentlich / Monatlich / Jährlich | Snapshots pro Gruppe (ca.) | Weitester Rückgriff |
|---|---|---|---|
| Sparsam (wenig Platz) | 7 / 4 / 3 / 0 | 11 | 2–3 Monate (Monatsenden) |
| Standard Shop | 7 / 4 / 12 / 2 | 21 | ca. 1 Jahr (Ende des Vorjahres) |
| Aufbewahrungspflicht | 14 / 8 / 24 / 10 | 50 | ca. 9 Jahre (Jahresenden) |

Hinweis zum **Hostnamen**: Ändert man ihn, bilden neue Snapshots eine neue Gruppe. Die
Snapshots unter dem alten Hostnamen werden dann nach denselben Regeln weiter ausgedünnt, aber nie
ganz entfernt. Die letzten von ihnen bleiben dauerhaft liegen, bis man sie im Tab „Snapshots“ von
Hand löscht.

---

## Typische Konfiguration für einen Shop

| Feld | Wert |
|---|---|
| Aktiv | an |
| Typ | Komplette Datenbank (eine Datei) |
| Wiederherstellungspfad | `var/restore` |
| Pfad für Datenbank-Dump | leer (= `var/db/backup`) |
| Datenbankverbindung | Standardverbindung |
| Hostname | `shop-prod` |
| Backup Pfade | `/var/www/html/public/media` (Komprimieren aus), `/var/www/html/files` (an), `/var/www/html/config/jwt` (an) |
| Ausschlussmuster | `/var/www/html/var/cache`, `/var/www/html/public/thumbnail` |
| Snapshots behalten | 7 / 4 / 12 / 1 |
| S3-Spiegelung | eigener Bucket bzw. eigenes Präfix pro Shop |
