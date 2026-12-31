# Vertrauensmodell des Updatekanals (Fassung 2)

Stand: 31.12.2026. Das Root-Modell ist im Code angelegt (`src/Library/SelfUpdate/`, `scripts/fork/release/`), die beiden öffentlichen Root-Schlüssel stehen in `TrustAnchor.php`. Der Text wurde nicht Punkt für Punkt gegen den Code abgeglichen. Connector-Updates und Joomla-Prüfsummen: 32_CONNECTOR_UPDATES.md.

Basisadresse: `https://updates.luluksa.de/panopticon/v1/`, nur statische Dateien.

| Pfad unter der Basisadresse | Inhalt | Signiert mit |
|---|---|---|
| `keys.json`, `keys.json.minisig` | welcher Release-Schlüssel gilt | Root |
| `central/update.json`, `central/update.json.minisig` | Releases der Zentrale | Release |
| `connector/...`, `checksums/...` | siehe 32_CONNECTOR_UPDATES.md | |

Installationspakete liegen an GitHub Releases, nie auf diesem Server.

**Kurzfassung.** Im Programm sind nur zwei öffentliche Root-Schlüssel eingebaut: Haupt-Root und Reserve-Root. Der Root signiert etwa einmal im Jahr die kurze Datei `keys.json`, die den gültigen Release-Schlüssel nennt. Der Release-Schlüssel signiert `update.json`, spätestens alle 60 Tage. Ein Release-Schlüssel wird durch eine neue `keys.json` gewechselt oder widerrufen, ohne neue Programmversion. Ohne gültige Kette gibt es kein Update; die Anwendung läuft weiter.

**Warum kein volles TUF.** TUF trennt vier Rollen (root, targets, snapshot, timestamp) und verlangt häufige Signaturen, meist durch einen Dienst mit Online-Schlüssel. Hier signiert eine Person offline, und eine einzige Datei nennt alle Pakete. Dann fallen snapshot und timestamp mit `update.json` zusammen. Übernommen sind die Teile, die Schutz bringen: getrennter Root, Versionszähler, Ablauf, Größe und Hash in den signierten Daten. Es fehlen Schwellwerte (mehrere Unterschriften) und das Austauschen des Root ohne Programmversion.

## 1. Bedrohungen

| Bedrohung | Zentrale |
|---|---|
| Update-Host oder DNS übernommen | Kein gefälschtes Update möglich. Der Angreifer kann Updates verhindern und alte, noch gültige Dateien ausliefern |
| GitHub-Konto oder Paket verändert | Abgedeckt: Größe und SHA-256 sind signiert |
| Rückstufung | Abgedeckt: nur höhere Versionen; `keys.json` hat einen Zähler, `update.json` ein nie sinkendes `issued` |
| Wiederholen alter Dateien | Abgedeckt für Installationen, die Neueres gesehen haben. Sonst bis zum Ablauf möglich |
| Einfrieren | Begrenzt: nach Ablauf Fehlerzustand statt "aktuell" |
| Release-Schlüssel gestohlen | Über den Kanal braucht der Angreifer zusätzlich den Host. **Bei Handinstallation genügt statt des Hosts die Bezugsquelle des ZIP**, z. B. das GitHub-Konto: Die Signatur ist dann echt. Dagegen hilft nur, die aktuelle `keys.json` zu prüfen (Abschnitt 5). Widerruf durch neue `keys.json`; wer sie noch nicht gesehen hat, ist bis zum Ablauf der alten angreifbar, solange der Angreifer den Host kontrolliert |
| Haupt-Root gestohlen | Wie oben, zusätzlich kann der Angreifer eigene Release-Schlüssel bestätigen. Abhilfe: Reserve-Root (Abschnitt 3.6) |
| Reserve-Root gestohlen | Nur durch eine neue Programmversion heilbar (Abschnitt 3.7) |
| Falscher Kanal | Abgedeckt: Der Kanal ist signiert und wird gegen die Version geprüft |

Nicht abgedeckt: kompromittierter Bau- oder Signierrechner (Gegenmittel: Doppelbau und Hashvergleich, 15_FORK_BUILD.md), beide Root-Schlüssel gestohlen, Schreibzugriff auf die Installation. Wer einmal ein bösartiges Paket installiert hat, dem hilft kein Schlüsselwechsel: Das Paket kontrolliert dann auch die eingebauten Schlüssel. Docker-Images werden per Image getauscht, nicht über diesen Kanal. Der Connector ist nicht durch diese Kette geschützt (32_CONNECTOR_UPDATES.md).

## 2. Dateien und Prüfung

### 2.1 `keys.json` (Root signiert)

```json
{
  "schema": 1,
  "product": "panopticon-community-keys",
  "version": 3,
  "issued": "2027-01-10T12:00:00Z",
  "expires": "2028-01-10T12:00:00Z",
  "keys": ["RWQYhWLG+YBu/GeHfMAe7dSX3HkJNQRkLmvURaswHF7tIW6aFduVBMkJ"]
}
```

- `version`: ganze Zahl von 1 bis 999999999, bei jeder Ausgabe um 1 höher.
- `keys`: ein oder zwei öffentliche Release-Schlüssel (zweite Zeile der `.pub`). Normal ist genau einer. **Was nicht in der Liste steht, ist widerrufen.** Eine eigene Widerrufsliste gibt es nicht.
- Höchstens 4 KiB, Signatur höchstens 4 KiB. Unbekannte Felder werden ignoriert.
- `product` unterscheidet sich von dem in `update.json`. Eine Datei kann nicht als die andere ausgegeben werden.
- Der Schlüssel im Beispiel ist ein Wegwerfschlüssel.

### 2.2 `update.json` (Release-Schlüssel signiert)

```json
{
  "schema": 1,
  "product": "panopticon-community-central",
  "issued": "2027-01-10T12:00:00Z",
  "expires": "2027-04-10T12:00:00Z",
  "releases": [
    {
      "channel": "beta",
      "version": "3.0.0-beta.2",
      "download": "https://github.com/<owner>/<repo>/releases/download/v3.0.0-beta.2/panopticon-3.0.0-beta.2.zip",
      "sha256": "<64 Hexzeichen>",
      "size": 12345678,
      "php_min": "8.3.0",
      "upgrade_from": "3.0.0-beta.1",
      "info_url": "https://github.com/<owner>/<repo>/releases/tag/v3.0.0-beta.2",
      "notes": "Markdown"
    }
  ]
}
```

Weitere Felder je Eintrag:

| Feld | Regel |
|---|---|
| `upgrade_from` | optional: kleinste installierte Version, die direkt aktualisieren darf. Muster wie eine installierte Version (Abschnitt 4), kleiner als `version` |
| `db_min` | optional: Objekt mit **beiden** Werten `mysql` und `mariadb`, je `X.Y.Z`. Es wird erst gesetzt, wenn ein Mindestwert belegt ist; bisher gibt es nur getestete Versionen |
| mehrere Einträge je Kanal | erlaubt, jede Version in der ganzen Datei nur einmal. Nötig, damit ein Zwischenrelease angeboten werden kann |

Fehlt ein optionales Feld, gibt es diese Grenze nicht. Ist es vorhanden, aber ungültig (auch `null`), ist die **ganze Datei** ungültig. Alle drei Regeln werden ab der ersten Beta ausgewertet: Alte Installationen ignorieren unbekannte Felder und lehnen doppelte Kanäle ab, eine spätere Einführung käme also zu spät. Die übrigen Regeln bleiben (Pflichtfelder außer `info_url`, `releases` darf leer sein, höchstens 64 KiB).

Weitere Abschnitte für Connector und Joomla-Prüfsummen sind für Stable vorgesehen (32_CONNECTOR_UPDATES.md). Unbekannte Felder werden ignoriert, die Nachrüstung ist daher gefahrlos.

### 2.3 Prüfreihenfolge

Jeder Fehler bricht ab. Kein Schritt hat einen Ersatzweg.

1. Kanal nicht `off`, beide Adressen HTTPS, Root-Schlüssel brauchbar, installierte Version unterstützt, `sodium` geladen.
2. Die vier Dateien laden, `keys.json` zuerst: nur HTTPS, Größenlimit während der Übertragung, ohne Zugangsdaten.
3. Signatur von `keys.json` gegen die **Root-Schlüssel**. Danach erst JSON lesen: `schema`, `product`, Typen, `version`, Schlüsselformat, Zeitformat.
4. **Root-Rang**: Gibt es für einen ranghöheren Root der eingebauten Liste (Reserve vor Haupt) schon einen gespeicherten Zähler, wird die Datei abgelehnt. Dann `version` nicht kleiner als der gespeicherte Zähler dieses Root. Gleich ist erlaubt.
5. Zeiten von `keys.json`: `issued` höchstens 24 Stunden in der Zukunft, `expires` nach `issued`, höchstens 400 Tage danach, nicht erreicht.
6. Zähler dieses Root **sofort speichern**, vor jeder Prüfung von `update.json`, auch wenn `update.json` fehlt. Sonst könnte eine kaputte `update.json` einen Widerruf unterdrücken. **Danach die Zähler aller eingebauten Roots erneut lesen** und Schritt 4 wiederholen: Eine gleichzeitige Anfrage kann inzwischen eine neuere Datei angenommen haben (`keys_rollback`). Scheitert Schreiben oder Lesen: `storage_error`, Abbruch.
7. Signatur von `update.json` **nur** gegen die Schlüssel aus `keys.json`. Root-Schlüssel gelten hier nicht.
8. Format, Zeiten (höchstens 120 Tage), `issued` nicht kleiner als gespeichert, Kanal passt zur Version. Danach `issued` speichern und ebenso **erneut lesen**: Ist der gespeicherte Wert inzwischen höher, `rollback`.
9. Auswahl: Einträge des Kanals (Abschnitt 4), die höher als die installierte Version sind. Angeboten wird die höchste, bei der `upgrade_from`, `php_min` und `db_min` erfüllt sind. Passt keine, nennt der Fehler den Grund der höchsten.
10. Paket: Größe und SHA-256 nach dem Download und erneut direkt vor dem Entpacken. Vor Download und Installation werden alle vier Dateien neu geladen; schlägt das fehl, wird nicht installiert.

Datenbankversion: `SELECT VERSION()`, nur wenn ein höherer Eintrag `db_min` hat. Enthält der Text `MariaDB`, zählt die Versionsnummer direkt davor (manche Server stellen `5.5.5-` voran), sonst die erste Nummer als MySQL. Nicht lesbar: kein Update (`storage_error`). PHP wird in dem Prozess geprüft, der installiert; Web und CLI können verschieden sein.

### 2.4 Gespeicherter Zustand

| Ort | Schlüssel | Inhalt |
|---|---|---|
| `#__akeeba_common` | `selfupdate.keys.<Key-ID des Root, 16 Hexzeichen>` | höchster angenommener Zähler, **zehnstellig mit führenden Nullen** |
| `#__akeeba_common` | `selfupdate.issued`  | höchstes angenommenes `issued` |
| Cache `system` | gebunden an Format, Adressen und Root-Schlüssel | die vier Dateien im Original aus einem Abruf, dazu Abrufzeit |

- **Key-ID**: die acht Bytes in der Reihenfolge, in der sie in der Schlüsseldatei stehen, klein geschrieben (`bin2hex`). minisign zeigt dieselbe ID in umgekehrter Bytefolge an.
- Beide Werte steigen nur, mit derselben einen SQL-Anweisung wie heute (`GREATEST`). Die führenden Nullen sind nötig, weil dort Text verglichen wird: ohne sie wäre `9` größer als `10`.
- Ein Zähler je Root: Wer den Haupt-Root stiehlt und einen riesigen Zähler setzt, kann den Reserve-Root damit nicht aussperren.
- Der Cache wird bei jeder Nutzung vollständig neu geprüft. Rang, Widerruf und Kanalwechsel wirken dadurch auch auf alte Cacheeinträge.
- Cacheeinträge der Fassung 1 zählen als nicht vorhanden: Es wird neu geladen.
- Eine Neuinstallation oder ein zurückgespieltes Datenbank-Backup kennt keine oder ältere Zähler. Bis zum nächsten Abruf schützt dann nur der Ablauf.

**Beschädigter Zustand.** Ein unlesbarer Zähler oder `issued`-Wert ergibt immer `storage_error`; das Protokoll nennt die Zeile. Es gibt absichtlich keine Schaltfläche zum Zurücksetzen. Der Betreiber behebt es so:

1. Datenbank sichern.
2. Aktuelle `keys.json` von Hand prüfen und den Zähler mit der Produktwebsite vergleichen (Abschnitt 5, Schritte 1 bis 3). Stimmt etwas nicht, nichts löschen.
3. Nur die im Protokoll genannte Zeile löschen, Tabellenpräfix anpassen:

   ```sql
   DELETE FROM pnptc_akeeba_common WHERE `key` = 'selfupdate.issued';
   -- oder: 'selfupdate.keys.<Key-ID>'
   ```

4. Sofort neu prüfen lassen (Updateseite, "Neu laden"), damit der Schutz wieder gesetzt ist. Bis dahin fehlt er; bei der Zeile des Reserve-Root fehlt auch dessen Vorrang.

### 2.5 Fehlercodes

| Code | Bedeutung | Text `PANOPTICON_SELFUPDATE_ERR_...` |
|---|---|---|
| `keys_invalid` | `keys.json`: Signatur, Root oder Format ungültig | `REJECTED` |
| `keys_rollback` | älterer Zähler oder abgelöster Haupt-Root | `REJECTED` |
| `keys_expired` | `keys.json` abgelaufen | `EXPIRED` |
| `upgrade_step_required` | Zwischenversion nötig | `UPGRADE_STEP` |
| `db_too_old` | Datenbank zu alt | `DB_TOO_OLD` |
| `unknown_key` | `update.json` mit unbekanntem oder **widerrufenem** Release-Schlüssel | wie heute |
| `invalid_signature`, `invalid_metadata`, `wrong_channel`, `rollback`, `expired`, `issued_in_future`, `unreachable`, `storage_error`, `php_too_old`, `sodium_missing`, `unsupported_version` | wie heute; `issued_in_future`, `unreachable` und `storage_error` gelten für beide Dateien | wie heute |

Es gibt keine eigenen Ansichten: Die vorhandene Fehleransicht zeigt den Text und den Code.

**Server nicht erreichbar:** kein Update, Zustand `unreachable`, erneuter Versuch nach 5 Minuten. Es wird nichts gelöscht, und die Anwendung läuft weiter. Ein noch gültiger Cacheeintrag darf angezeigt, aber nicht zum Installieren benutzt werden. Kein Fehler führt zu "aktuell".

### 2.6 Eigener Updateserver

`user_code/bootstrap.php` darf wie heute überschreiben: `primaryUpdateUrl`, neu `updateKeysUrl` und `updateRootKeys` (ersetzt `updatePublicKeys`; der alte Name wird nicht weiter gelesen, weil er etwas anderes bedeutete). `updateRootKeys` ist eine geordnete Liste mit einem oder zwei Schlüsseln, Haupt-Root zuerst. Sobald einer der drei Werte gesetzt ist, müssen alle drei gesetzt sein; sonst ist Selfupdate aus. Nichts wird aus einem anderen Wert abgeleitet. Ein ungültiger Wert schaltet Selfupdate ab, ohne Rückfall auf die eingebauten Werte.

## 3. Schlüssel: Anleitung für den Eigentümer

### 3.1 Welche Schlüssel es gibt

| Schlüssel | Wozu | Wie oft | Verlust | Diebstahl |
|---|---|---|---|---|
| **R1** Haupt-Root | signiert nur `keys.json` | einmal im Jahr | R2 übernimmt | R2 übernimmt, 3.6 |
| **R2** Reserve-Root | nur, wenn R1 ausfällt | nie, außer Probe | neue Reserve mit dem nächsten Release | 3.7 |
| **L** Release-Schlüssel | signiert `update.json` und ZIPs | mindestens alle 60 Tage | neuer Schlüssel, 3.5 | Widerruf, 3.5 |

**Aufbewahrung.** Private Schlüssel liegen offline auf getrennten Datenträgern, jeder mit einem eigenen langen Passwort. Haupt- und Reserve-Root werden an getrennten Orten aufbewahrt und nie zusammen transportiert. Private Schlüssel kommen nie auf Webspace, in Git, in CI, in einen Chat oder auf einen Rechner mit Netz. Signiert wird auf einem Rechner ohne Netz; Dateien wandern über einen getrennten Datenträger, auf dem nie ein privater Schlüssel liegt.

### 3.2 Erzeugen (einmalig)

1. minisign aus der offiziellen Quelle laden, auf den Offline-Rechner bringen, Netz trennen.
2. `minisign -G -E -p r1.pub -s <Datenträger>/r1.key`, Passwort vergeben. Ebenso `r2` und `l1`, jeweils getrennt. Das `-E` ist nötig, sonst entsteht ein Schlüsseltyp, den PHP nicht prüfen kann. Die zweite Zeile jeder `.pub` muss mit `RW` beginnen.
3. Probe nach 3.3.
4. Nur die `.pub`-Dateien weitergeben. R1 und R2 werden ins Programm eingebaut und zusätzlich an zwei unabhängigen Stellen veröffentlicht: im Repository und auf der Produktwebsite. Die Produktwebsite sollte einen anderen Zugang haben als der Update-Host.
5. Die erste `keys.json` (Zähler 1) mit R1 signieren. Der aktuelle Zähler steht immer auch auf der Produktwebsite.

### 3.3 Wiederherstellungsprobe (einmal im Jahr, zusammen mit 3.4)

Mit **jedem** privaten Schlüssel und jeder Sicherung eine Testdatei signieren und mit der veröffentlichten `.pub` prüfen. R1 und R2 werden gegen den Wert geprüft, der **im ausgelieferten ZIP** in `src/Library/SelfUpdate/TrustAnchor.php` steht: `minisign -Vm probe.txt -P RW...`. Sonst fällt ein falsch eingebauter Reserve-Root erst im Notfall auf. Dieselbe Prüfung ist vor der ersten Beta Pflicht. Die Probedateien löschen und nicht veröffentlichen.

### 3.4 Jährliche Erneuerung von `keys.json`

1. Spätestens **neun Monate** nach der letzten Ausgabe. Gültigkeit 365 Tage. Danach reicht der Rest nicht mehr für eine `update.json` mit 90 Tagen: Das Skript kürzt deren Ablauf auf den von `keys.json` und warnt. Ein Sicherheitsrelease bleibt so möglich. Erst bei weniger als 30 Tagen Rest bricht es ab.
2. Skript erzeugt `keys.json` mit Zähler + 1. Auf dem Offline-Rechner Inhalt lesen: Zähler, Ablauf, richtiger Release-Schlüssel.
3. Mit R1 signieren, prüfen, hochladen, nachprüfen.
4. Bei dieser Gelegenheit die Probe machen (3.3). Der Release-Schlüssel bleibt; einen planmäßigen Wechsel gibt es nicht.

### 3.5 Release-Schlüssel wechseln oder widerrufen

Nur nach Verlust, Diebstahl oder bei Verdacht. **Keine neue Programmversion nötig.**

1. Bei Diebstahl zuerst: Zugänge zu Update-Host, DNS und GitHub sichern (Passwort, Zwei-Faktor, fremde Sitzungen beenden). Solange der Angreifer den Host kontrolliert, wirkt kein Widerruf.
2. Neues Paar `l2` auf dem Offline-Rechner erzeugen, Probe.
3. `keys.json` mit Zähler + 1 erzeugen, **nur** `l2` in der Liste. Mit R1 signieren.
4. `update.json` neu ausstellen und mit `l2` signieren. Hat der Angreifer schon etwas signiert, `issued` bis zu 23 Stunden in die Zukunft setzen, sonst lehnen betroffene Installationen die Fassung bis dahin ab.
5. Die SHA-256 der noch angebotenen ZIPs mit dem eigenen Archiv vergleichen, die ZIPs mit `l2` neu signieren und nur die `.minisig` am GitHub Release ersetzen. Die ZIPs bleiben unverändert.
6. Alle vier Dateien direkt nacheinander hochladen, `keys.json` zuerst. Dazwischen lehnen Installationen kurz ab; das löst sich nach 5 Minuten.
7. Bei Diebstahl: warnen nach 3.8.

### 3.6 Haupt-Root R1 verloren oder gestohlen

Für beide Fälle derselbe Weg. **Nur dann mit R2 signieren:** Eine versehentlich mit R2 signierte und hochgeladene `keys.json` setzt R1 auf allen Installationen dauerhaft außer Kraft. Das Prüfskript verlangt deshalb den Schalter `--reserve-root`.

1. Bei Diebstahl zuerst die Zugänge sichern wie in 3.5.
2. `keys.json` mit **R2** signieren, bei Diebstahl mit neuem Release-Schlüssel. Sobald eine Installation sie annimmt, lehnt sie R1 dauerhaft ab, egal welchen Zähler der Angreifer setzt.
3. Neuen Root **R3** erzeugen und getrennt von R2 aufbewahren.
4. Nächstes Release mit eingebauten `[R2, R3]` bauen, bei Diebstahl sofort. R2 ist jetzt Haupt-Root, R3 Reserve.
5. `keys.json` weiter mit R2 signieren: Alte Installationen `[R1, R2]` und neue `[R2, R3]` nehmen sie beide an. Mit R3 erst signieren, wenn R2 ausfällt; wer bis dahin das Release aus Schritt 4 nicht installiert hat, muss dann von Hand aktualisieren.
6. Den veröffentlichten Root im Repository, auf der Produktwebsite und in der Anleitung auf R2 ändern, R1 als ungültig kennzeichnen. Sonst scheitert jede neue Handinstallation.

### 3.7 Reserve-Root R2 verloren oder gestohlen

- **Verloren:** nicht eilig. R3 erzeugen, nächstes Release mit `[R1, R3]`, veröffentlichten Reserve-Root austauschen.
- **Gestohlen:** ernst, weil R2 Vorrang hat. Zugänge sichern, sofort ein Release mit `[R1, R3]` veröffentlichen, warnen. Installationen, die schon eine Datei des Angreifers angenommen haben, folgen R1 nicht mehr und müssen von Hand aktualisiert werden.
- **R1 und R2 verloren oder gestohlen:** Es gibt keinen Weg über den Kanal. Neue Schlüssel, Handinstallation für alle, öffentliche Warnung. `update.json` läuft nach spätestens 90 Tagen ab, danach bietet nichts mehr Updates an.

### 3.8 Notfall und Warnung

- Signierrechner kompromittiert: jeden Schlüssel, der dort mit Passwort benutzt wurde, als gestohlen behandeln. War dort nur L, genügt 3.5. Schlimmster Fall sind R1 und R2 auf demselben kompromittierten System, daher die getrennte Aufbewahrung in 3.1.
- Warnung als GitHub Security Advisory **und** auf der Produktwebsite. Den Updatekanal selbst nicht als Warnkanal benutzen.
- Text vorab bereithalten: was betroffen ist, ab wann, woran man es erkennt, was zu tun ist, neuer öffentlicher Schlüssel, Bezugsquelle des geprüften ZIP.
- Update-Host verloren: Dateien aus dem Archiv neu hochladen. Dafür jede veröffentlichte Fassung von `keys.json`, `update.json` und Signaturen beim Release ablegen.
- Domain verloren: Die Signatur schützt die Zentrale weiter, Updates fallen aus. Eine neue Adresse braucht eine Handinstallation.

Schlüsselwechsel und Widerruf entscheidet immer der Eigentümer.

### 3.9 Fristen und Aufwand im Jahr

| Datei | Gültig | Höchstens laut Code | Erneuern | Signiertermine im Jahr |
|---|---|---|---|---|
| `keys.json` | 365 Tage | 400 Tage | nach 9 Monaten | 1 bis 2, mit Root, zugleich Probe |
| `update.json` | 90 Tage | 120 Tage | spätestens alle 60 Tage | mindestens 6 bis 7; ein Release zählt als Erneuerung |

`update.json` gilt nie länger als `keys.json`: Das Skript kürzt mit Warnung und bricht unter 30 Tagen Rest ab. Versäumte Fristen stoppen nur die Updates, nicht die Anwendung.

## 4. Kanäle und Versionen

Neue Einstellung `update_channel` in der Systemkonfiguration (nur Super User, auch CLI und Umgebungsvariable):

| Wert | Installiert ist Stable | Installiert ist Alpha, Beta oder RC |
|---|---|---|
| nicht gesetzt (Standard, `''`) | nur Stable | Beta und Stable |
| `off` | **keine Updateabfrage** | **keine Updateabfrage** |
| `stable` | nur Stable | nur Stable |
| `beta` | Beta und Stable | Beta und Stable |

- **Stable bekommt Betas nur mit ausdrücklich gesetztem `beta`.** Die Oberfläche warnt dabei: Vorabversion, Sicherung nötig, kein Weg zurück ohne Sicherung.
- Neben den drei Werten bleibt "nicht gesetzt" als Standard sichtbar. Sonst würde schon das Speichern der Einstellungsseite auf einer Beta den Wert `beta` festschreiben, und die Installation bekäme nach dem Wechsel auf Stable weiter Betas, ohne dass jemand das gewählt hat.
- Eine Beta installiert man das erste Mal von Hand; das gilt als ausdrückliche Entscheidung. Würde sie ohne Einstellung nur Stable sehen, bekämen Tester keine Korrekturen. Mit dem Update auf Stable endet der Beta-Bezug von selbst, außer `beta` ist gesetzt.
- **`off`** heißt: kein Abruf, auch nicht durch "Neu laden", CLI, API oder Aufgabe, und keine Installation über den Kanal. `selfupdate:cleanup` und der Nachlauf eines schon installierten Pakets laufen weiter. Die Oberfläche sagt dazu, dass man dann auch von Sicherheitsupdates nichts erfährt.
- Die Oberfläche zeigt immer den **wirksamen** Kanal.
- **Zurück zu Stable:** `stable` wählen. Es gibt keine Rückstufung: Die Installation bleibt auf ihrer Beta, bis eine höhere Stable erscheint, und sagt das an. Wer sofort zurück will, spielt die Sicherung ein.
- Folge für den Eigentümer: Eine Sicherheitskorrektur in Stable braucht auch eine höhere Beta, solange Beta-Installationen eine höhere Version haben.
- Ungültige Werte werden in Oberfläche und CLI abgelehnt; aus der Umgebung werden sie ignoriert, dann gilt der Standard. Der Kanal ist nur ein Filter; er ändert nichts an der Prüfung.

Versionsmuster und Reihenfolge bleiben:

```
2.6.0-fork.N < 2.6.0 < 2.6.1 < 3.0.0-alpha.1 < 3.0.0-beta.1 < 3.0.0-beta.10 < 3.0.0-rc.1 < 3.0.0 < 3.0.1
```

Alphas stehen nie in `update.json`. Andere installierte Versionen (`dev`, `-fork.N`) aktualisieren sich nicht selbst.

## 5. Erste Installation von Hand

Offizielle Installationen, Alphas und `-fork.N` kennen diesen Kanal nicht. Der erste Schritt ist immer von Hand:

1. ZIP und `.minisig` von GitHub Releases laden. Die **aktuelle** `keys.json` mit Signatur vom Update-Host laden, nicht aus dem Archiv am Release (sie könnte einen widerrufenen Schlüssel nennen). Der Host muss dafür nicht vertrauenswürdig sein, die Datei ist vom Root signiert.
2. Öffentlichen Haupt-Root aus dem Repository nehmen und mit der Produktwebsite vergleichen, nicht vom Update-Host.
3. `minisign -Vm keys.json -p r1.pub`. Ablaufdatum ansehen und `version` mit der Zahl auf der Produktwebsite vergleichen: Eine Neuinstallation hat noch keinen gespeicherten Zähler.
4. Den Schlüssel aus `keys` übernehmen: `minisign -Vm panopticon-3.0.0-beta.1.zip -P RW...`. Im "Trusted comment" muss der Dateiname mit der erwarteten Version stehen, sonst könnte es ein altes, echt signiertes ZIP sein.
5. Sichern, austauschen, `database:update` und `selfupdate:cleanup` ausführen.

## 6. Veröffentlichungsablauf

Der Ablauf steht in 29_RELEASE_HOWTO.md: doppelt bauen, vergleichen, ZIP signieren, an GitHub hochladen, zurückladen und vergleichen, erst dann `update.json` signieren und hochladen, nachprüfen. Dabei gilt:

1. Signiert wird nur mit dem Release-Schlüssel. Die Roots bleiben dabei unbenutzt.
2. `keys.json` und Signatur liegen in jedem Releaseordner und werden mitgeprüft, auch wenn sie unverändert sind.
3. Auf dem Offline-Rechner werden Version, SHA-256 und `update.json` vor dem Signieren mit dem Abnahmebericht verglichen.
4. Commit vorher pushen, Tag auf genau diesen SHA, bei Vorabversionen "Pre-release" ankreuzen.

**Rückruf**: Eintrag entfernen oder durch eine höhere, reparierte Version ersetzen, `issued` erhöhen, neu signieren, danach das Paket am GitHub Release entfernen. Wer schon aktualisiert hat, braucht die reparierte Version. Installationen, die die neue Datei nicht gesehen haben, können das alte Release bis zu dessen Ablauf einspielen.

`update.json`, `keys.json` und Signaturen werden binär, ohne Weiterleitung und ohne langes Caching ausgeliefert.

## 7. Connector

Ausgelagert nach 32_CONNECTOR_UPDATES.md. Die Signaturkette dieses Dokuments schützt die Zentrale, nicht den Joomla-Feed des Connectors.

## 7a. Joomla-Prüfsummen

Siehe 32_CONNECTOR_UPDATES.md.

## 8. Verbleibende Restrisiken

Diebstahl von R2 oder beider Roots; gestohlener Release-Schlüssel zusammen mit dem Host, bis Installationen die neue `keys.json` sehen; bereits installierte bösartige Pakete; Neuinstallation und zurückgespielte Datenbank ohne Zähler; eine einzige Person als Signierer.
