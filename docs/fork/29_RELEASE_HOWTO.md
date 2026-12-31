# Release der Zentrale: Anleitung für den Eigentümer

Entwurf für die Root-Kette. Externe Schritte, produktive Schlüssel und Veröffentlichung erfordern jeweils ausdrückliche Freigabe. Hintergrund: `28_UPDATE_TRUST.md` (Vertrauensmodell, Schlüssel), `15_FORK_BUILD.md` (Bau),
`22_SELFUPDATE.md` (Verhalten der Anwendung). Kein Skript signiert, lädt hoch oder veröffentlicht etwas. Das machst nur du.

Beispiel unten: Version `3.0.0-beta.1`. Repository der Zentrale ist `LuGistar/custosio`, das des Connectors
`LuGistar/custosio-connect`.

## Einmalig, vor dem ersten Release

1. Haupt- und Reserve-Root und einen getrennten Release-Schlüssel vorbereiten, wie in `28_UPDATE_TRUST.md` Abschnitt 3 (offline, mit Passwort, getrennte Datenträger).
2. Aus `root-main.pub` und `root-reserve.pub` jeweils die **zweite Zeile** (beginnt mit `RW`) in
   `src/Library/SelfUpdate/TrustAnchor.php` bei `ROOT_KEYS` eintragen und committen. Nur die öffentlichen Schlüssel.
   Solange dort Platzhalter stehen, scheitert der Releasebau. **Erledigt:** beide Roots sind eingetragen (Haupt vor
   Reserve). Der öffentliche Release-Schlüssel steht nicht im Programm, sondern wird bei `release.sh keys` übergeben:
   `RWQjY/CMUYNtP7KBS0YBfsDhKgpsdljDezc/myC+ZQURMnLG7qZKx55v`
3. Webspace `updates.luluksa.de`: nur HTTPS, `panopticon/v1/central/` anlegen. `update.json` und `update.json.minisig`
   werden **ohne Weiterleitung** ausgeliefert (Antwort 200) und nicht lange zwischengespeichert. Zwei-Faktor-Anmeldung.

Versionen: `3.0.0-alpha.N`, `3.0.0-beta.N`, `3.0.0-rc.N`, `3.0.0`, `3.0.1`, immer mit Punkt. Alphas werden von Hand
installiert und stehen nie in `update.json`.

## Arbeitsordner

Ein Ordner, z. B. `D:\release\3.0.0-beta.1`. Befehle in Git Bash, im Repository, auf dem freizugebenden Commit.
`PANOPTICON_FORKBUILD_IMAGE` ist die geprüfte Image-ID (`sha256:...`).

```bash
export PANOPTICON_FORKBUILD_IMAGE=sha256:<Image-ID>
R=/d/release/3.0.0-beta.1
```

## Delegation vorbereiten

Die Reihenfolge ist Haupt-Root, Reserve-Root. Der öffentliche Release-Schlüssel steht nur in der signierten Schlüsselliste.
Bei der Erstaufnahme auf dem Offline-Rechner die öffentlichen Schlüssel und Fingerabdrücke unabhängig vergleichen.
Mit dem lokalen Werkzeug erzeugt man ausschließlich unsignierte Dateien.

    bash scripts/fork/release/release.sh keys "$R" --first --key="RWQjY/CMUYNtP7KBS0YBfsDhKgpsdljDezc/myC+ZQURMnLG7qZKx55v"

Für Erneuerung statt --first und --key die Option --previous=previous/keys.json verwenden. Zum Wechsel den neuen
Schlüssel mit --key angeben, bei Überlappung beide Schlüssel einzeln angeben. Zum Widerruf den betroffenen Schlüssel
weglassen und alle weiter angebotenen Pakete mit einem gültigen Release-Schlüssel neu signieren.
Vor dem Ablauf erneuern. Haupt-Root offline für keys.json verwenden, niemals für ein ZIP oder update.json.
Reserve-Root und Vorrang zuerst mit Testmaterial gegen den Anker des ZIP proben. Eine Übernahme mit --reserve-root
ist eine gesonderte Entscheidung nach Abschnitt 3 des Vertrauensmodells. Ein Rückwechsel ist gesperrt.

In jedem Arbeitsordner müssen keys.json und keys.json.minisig liegen. Die vier vorherigen signierten Metadaten-Dateien
einschließlich der beiden Signaturen stammen immer aus dem eigenen Archiv in previous/. Dieselbe Regel gilt bei Rückruf
und Erneuerung. Schlüsselliste und Signatur liegen auf dem Server unter panopticon/v1/ oberhalb von central/.

## 1. Bauen und prüfen

```bash
bash scripts/fork/build/package.sh --commit=<SHA> --version=3.0.0-beta.1 --out=$R
bash scripts/fork/build/package.sh --commit=<SHA> --version=3.0.0-beta.1 --out=$R/zweitbau
cmp $R/panopticon-3.0.0-beta.1.zip $R/zweitbau/panopticon-3.0.0-beta.1.zip && echo gleich
bash scripts/fork/build/verify-zip.sh $R/panopticon-3.0.0-beta.1.zip 3.0.0-beta.1
```

Beide Bauten müssen gleich sein, `verify-zip.sh` muss ohne Fehler enden.

## 2. update.json erzeugen

In den Ordner gehören außerdem `notes.md` (Versionshinweise) und, ab dem zweiten Release, die zuletzt veröffentlichten
Dateien `previous/update.json` und `previous/update.json.minisig`.

```bash
bash scripts/fork/release/release.sh make $R --zip=panopticon-3.0.0-beta.1.zip --notes=notes.md --no-upgrade-from --no-db-min \
  --url=https://github.com/LuGistar/custosio/releases/download/v3.0.0-beta.1/panopticon-3.0.0-beta.1.zip \
  --previous=previous/update.json
```

Beim allerersten Release `--first` statt `--previous=...`. Das Skript trägt den anderen Kanal aus der vorherigen Datei
weiter, setzt `issued` neu und die Gültigkeit auf höchstens 90 Tage, begrenzt durch die Delegation. Für Mindeststände die beiden negativen Optionen durch --upgrade-from=VERSION und --db-min=mysql:X.Y.Z,mariadb:X.Y.Z ersetzen. Zwischenversionen mit --keep=VERSION erhalten. Vergleiche Version und SHA-256 mit dem Abnahmebericht.

## Vor dem Upload prüfen

Alle Punkte müssen erfüllt sein, sonst nichts hochladen.

- [ ] In den Release-Dateien und in `notes.md` steht kein `TODO` (`git grep TODO -- docs/fork/release .github/SECURITY.md`
      ist leer).
- [ ] Der finale Commit ist im Release-Text und im Testprotokoll genannt; der Tag zeigt genau auf ihn.
- [ ] `SHA256SUMS` ist aus den finalen Paketen erzeugt und `sha256sum -c SHA256SUMS` läuft ohne Fehler.
- [ ] CVE-Liste und Zahlen in den Versionshinweisen entsprechen dem Scan der finalen Images; Commit und Datum dieses
      Scans stehen im Release-Text.
- [ ] Relative Links in `notes.md` sind durch absolute Links auf den Tag ersetzt
      (`https://github.com/LuGistar/custosio/blob/v3.0.0-beta.1/...`).
- [ ] `INSTALL.md` und `UPGRADE.md` sind mit den Release-Dateien durchgespielt.
- [ ] Private Schwachstellenmeldung ist in beiden Repositories aktiviert.
- [ ] `security@luluksa.de` ist eingerichtet und mit einer Testnachricht geprüft.
- [ ] Im Connector-Repository liegt die Sicherheitsrichtlinie als `SECURITY.md` im Wurzelverzeichnis.

## 3. ZIP signieren und hochladen

Erst nach Freigabe den geprüften Commit pushen, dann den Tag auf genau diesen SHA setzen. Für Beta in GitHub Pre-release wählen. Hash und update.json am Offline-Rechner gegen den Abnahmebericht prüfen.

1. Am Rechner ohne Netz: `minisign -S -s <Datenträger>/release.key -m panopticon-3.0.0-beta.1.zip`. Die Datei `.minisig` zurück in den
   Arbeitsordner legen. Nicht `-E` zusammen mit `-s` verwenden, keinen eigenen Kommentar setzen: Im signierten Kommentar
   muss der Dateiname stehen.
2. Im Arbeitsordner `SHA256SUMS` erzeugen: `sha256sum panopticon-3.0.0-beta.1.zip panopticon-3.0.0-beta.1.zip.minisig <Testbericht> > SHA256SUMS`, wobei `<Testbericht>` der Dateiname des Testberichts („test record“) ist; die Liste enthält alle Anhänge außer `SHA256SUMS` selbst. Danach auf GitHub das Release `v3.0.0-beta.1` anlegen, ZIP, `.minisig`, Testbericht („test record“) und `SHA256SUMS` anhängen, veröffentlichen.
3. Das Paket **zurückladen und vergleichen**, bevor du weitermachst:

```bash
mkdir -p $R/zurueck
curl --fail -L --proto =https --proto-redir =https -o $R/zurueck/panopticon-3.0.0-beta.1.zip \
  https://github.com/LuGistar/custosio/releases/download/v3.0.0-beta.1/panopticon-3.0.0-beta.1.zip
sha256sum $R/panopticon-3.0.0-beta.1.zip $R/zurueck/panopticon-3.0.0-beta.1.zip
```

## 4. update.json signieren, prüfen, hochladen

1. Am Rechner ohne Netz: `minisign -S -s <Datenträger>/release.key -m update.json`, `update.json.minisig` zurücklegen.
2. Prüfen. Liegt im Kanal `stable` oder `beta` noch ein älteres Release, müssen dessen ZIP und `.minisig` auch im
   Ordner liegen.

```bash
bash scripts/fork/release/release.sh check $R --previous=previous/update.json
```

3. Neue Schlüsselliste und ihre Signatur vor den zugehörigen Metadaten bereitstellen, erst nach erfolgreicher Prüfung aller vier Dateien. Erst wenn `RELEASE FILES OK` erscheint: `update.json` und `update.json.minisig` unverändert (binär) nach
   `updates.luluksa.de/panopticon/v1/central/` hochladen.

## 5. Nachprüfen (nach jedem Upload)

```bash
mkdir -p "$R/zurueck"
for f in keys.json keys.json.minisig; do
  curl --fail --proto =https -o "$R/zurueck/$f" -w "%{http_code} $f\n" https://updates.luluksa.de/panopticon/v1/$f
done
for f in update.json update.json.minisig; do
  curl --fail --proto =https -o $R/zurueck/$f -w "%{http_code} $f\n" https://updates.luluksa.de/panopticon/v1/central/$f
done
```

Alle vier Zeilen müssen mit `200` beginnen (eine Weiterleitung wäre `301`/`302`). Dann die ZIP-Dateien mit ihren `.minisig`
ebenfalls nach `$R/zurueck` laden und:

```bash
bash scripts/fork/release/release.sh check $R/zurueck
bash scripts/fork/release/release.sh check "$R" --compare=zurueck --previous=previous/update.json
# First issue: omit --previous. Compare all downloaded ZIPs and detached signatures, too.
for f in "$R"/*.zip "$R"/*.zip.minisig; do cmp "$f" "$R/zurueck/$(basename "$f")" || exit 1; done
```

Zum Schluss eine Testinstanz aktualisieren.

## Alle 60 Tage: neu ausstellen

`update.json` gilt höchstens 90 Tage. Danach melden alle Installationen einen abgelaufenen Feed. In einen neuen Ordner die
veröffentlichten Dateien als `previous/` legen, außerdem alle genannten ZIPs mit `.minisig`, dann:

```bash
bash scripts/fork/release/release.sh make $R --renew --previous=previous/update.json
```

Weiter mit Schritt 4 (ohne neues ZIP).

## Zurückrufen

```bash
bash scripts/fork/release/release.sh make $R --recall=3.0.0-beta.1 --previous=previous/update.json
```

Signieren, prüfen, hochladen wie in Schritt 4 und 5, über eine Entfernung auf GitHub entscheidet der Eigentümer separat. Besser ist oft eine höhere,
reparierte Version (Schritte 1 bis 5). Wer schon aktualisiert hat, braucht diese: eine Rückstufung gibt es nicht.
Installationen, die die neue `update.json` noch nicht gesehen haben, können das alte Release bis zum Ablauf der alten
Datei einspielen.

## Wenn etwas nicht klappt

- `the public keys are placeholders`: Die Schlüssel fehlen in `TrustAnchor.php`.
- `issued ... must be later`: Uhr prüfen; die neue Datei braucht einen späteren Zeitpunkt als die alte.
- `signature refused`: falscher Schlüssel, oder die Datei wurde nach dem Signieren verändert (auch Zeilenenden).
- `update.json ... already exists`: die alte Datei nach `previous/` verschieben.
- Firewall der Installationen: `updates.luluksa.de`, `github.com`, `release-assets.githubusercontent.com` (HTTPS).

Ein Schlüsselwechsel oder Widerruf ist immer deine Entscheidung (`28_UPDATE_TRUST.md` Abschnitt 3).
