# Ausgehende Verbindungen

Ermittelt durch Lesen des Quelltexts. Ein Mitschnitt in einer Testumgebung mit nachgebildeten Gegenstellen deckte Setup, Anmeldung, Über-Seite, das Anlegen von Sites und die aktivierten Aufgaben ab, nicht aber die Updateabfrage und die Connector-Seite; die übrigen Zeilen sind damit nicht belegt. Verbindungen aus dem Inneren der Fremdbibliotheken und der Basis-Images sind nicht geprüft.

Datenschutzziel: standardmäßig keine Herstellertelemetrie; jede ausgehende Verbindung ist dokumentiert und einer Klasse zugeordnet.

Die frühere Nutzungsstatistik des Originals ist entfernt: Aufgabe, gespeicherte Werte und Ansicht werden beim Upgrade gelöscht (`src/Model/Setup.php`, `removeUsageStatisticsData`; `src/Model/Task.php`, `REMOVED_TYPES`). Eine andere Telemetrie wurde im Quelltext nicht gefunden.

Jede Verbindung verrät dem Ziel mindestens die IP-Adresse des Absenders und den Zeitpunkt. Spalte "Daten" nennt, was darüber hinausgeht. Ein konfigurierter Proxy (`proxy_*`) gilt für die HTTP-Aufrufe über die HTTP-Factory.

## 1. Server der Zentrale

### Klasse: notwendig (Updates)

| Ziel | Anlass | Daten | Standard | Abschalten | Fundstelle |
|---|---|---|---|---|---|
| `updates.luluksa.de/panopticon/v1/keys.json` und `.../v1/central/update.json`, je mit `.minisig` | Aufgabe `selfupdatefinder` alle 6 Stunden, Selfupdate-Seite, CLI | keine Instanzdaten, keine Versionsangabe (User-Agent der HTTP-Bibliothek) | an (öffentliche Root-Schlüssel sind eingebaut); bis dort signierte Dateien liegen, nur Fehlermeldung | Systemkonfiguration, "Update channel" (`update_channel = off`) | `src/Model/Selfupdate.php`, `src/Library/SelfUpdate/TrustAnchor.php`, `src/Task/SelfUpdateFinder.php` |
| Paketadresse aus den signierten Metadaten (vorgesehen `github.com`, Weiterleitung auf `release-assets.githubusercontent.com`) | Update durch den Betreiber; nicht in Docker-Installationen | keine | nur auf Anforderung | nicht auslösen | `src/Model/Selfupdate.php::download` |

### Klasse: Verfügbarkeits- und Zustandsprüfung der verwalteten Sites

| Ziel | Anlass | Daten | Standard | Abschalten | Fundstelle |
|---|---|---|---|---|---|
| Verwaltete Site (HTTP) | Uptime-Aufgabe, jede Minute | User-Agent `panopticon/<Version>` | **aus** (`uptime = none`) | Systemkonfiguration, Uptime | `src/Task/UptimeMonitor.php` |
| Verwaltete Site, TLS-Port | Zertifikatsprüfung bei der Site-Aktualisierung | Hostname (SNI) | an | keine Option | `src/Model/Site.php::getCertificateInformation`, `src/Task/RefreshSiteInfo.php` |
| WHOIS-Server der jeweiligen Registry | Domainablauf, bei der Site-Aktualisierung | **die Domain der verwalteten Site** (letzte zwei Namensteile) | an | `whois_lookups` | `src/Model/Site.php::getWhoIsInformation`, `src/Task/DomainExpiration.php`, `GuardedCurlLoader` |
| Verwaltete Site (Startseite) und **die dort verlinkte Symboladresse, auch auf fremden Hosts** (z. B. CDN) | Favicon | keine | an | keine Option | `src/Library/SiteInfo/Retriever.php` |

### Klasse: CMS-Verbindung

| Ziel | Anlass | Daten | Standard | Abschalten | Fundstelle |
|---|---|---|---|---|---|
| Connector-API der verwalteten Joomla-Site | Onboarding, Aktualisierung, Updates, Installation, Prüfsummen, Dateiscan, Overrides | API-Token der Site, ggf. HTTP-Auth, Befehle, Paketdateien, eingestellte Prüfsummenquelle | an, je angelegter Site | Site entfernen oder deaktivieren | `src/Model/Site.php`, `src/Task/*`, `src/Model/Trait/*` |
| `administrator/components/com_joomlaupdate/extract.php` der Site | Joomla-Kernupdate, Update-Doctor | einmaliges Kennwort, verschlüsselte Anweisungen | nur bei Update oder Diagnose | nicht auslösen | `src/Task/JoomlaUpdate.php`, `SiteJoomlaUpdateDoctorTrait.php` |
| WordPress-Connector, Admin Tools, Akeeba Backup der Site | wie oben, soweit vorhanden | zusätzlich deren Schlüssel | nur wenn auf der Site installiert | je Site | `SiteTestConnectionWPTrait.php`, `AkeebaBackupIntegrationTrait.php`, `AdminToolsIntegrationTrait.php` |

### Klasse: optional oder Komfort

| Ziel | Anlass | Daten | Standard | Abschalten | Fundstelle |
|---|---|---|---|---|---|
| `endoflife.date/api/php.json`, `.../wordpress.json` | Übersicht, Site-Ansicht, API und MCP (Versionsstatus); zwischengespeichert | keine | **an** | `eol_lookups` | `src/Library/SoftwareVersions/PhpVersion.php`, `WordPressVersion.php` (Joomla-Daten sind fest eingebaut, keine Verbindung) |
| `api.pwnedpasswords.com/range/<5 Zeichen>` | Setzen eines Kennworts | die ersten 5 Zeichen des SHA-1 des Kennworts | **an** | `password_hibp` | `src/Library/Password/HIBPCheck.php`, `src/Library/User/User.php` |
| Mailserver (`mail`, `sendmail`, SMTP) | Benachrichtigungen, Berichte | Empfänger, Inhalt mit Site-Namen und -Adressen | Vorgabe `mail_online = false` | Systemkonfiguration, E-Mail | `src/Library/Mailer/Mailer.php`, `src/Task/SendMail.php` |
| Push-Dienst des Browsers (Hersteller des Browsers) | Web-Push | verschlüsselte Nachricht, Abonnement-Adresse | aus, bis ein Benutzer abonniert | Abonnement beenden | `src/Task/SendWebPush.php` |
| `checkip.amazonaws.com` | CLI `site:security:unblock` ohne IP-Argument | keine (die Antwort ist die eigene IP) | nur bei diesem Befehl | IP als Argument angeben | `src/CliCommand/SiteSecurityUnblock.php` |
| `api.hcaptcha.com`, `www.google.com/recaptcha` (Server-Prüfung) | Registrierung oder Anmeldung mit Fremd-Captcha | Captcha-Antwort | **aus** (`captcha_provider = altcha`, lokal) | Anbieterwahl | `src/Library/Captcha/` |
| Redis oder Memcached des Betreibers | Cache | Cache-Inhalte | aus (`filesystem`) | `cache_adapter` | `src/Library/Cache/CacheFactory.php` |

Dazu kommen die Datenbank des Betreibers und die DNS-Auflösung aller genannten Ziele.

## 2. Browser des Benutzers

| Ziel | Anlass | Daten | Standard | Fundstelle |
|---|---|---|---|---|
| `www.gravatar.com` | Avatare in Kopfzeile, Benutzerliste, Berichten | Hash der E-Mail-Adresse | **aus** (`avatars`) | `src/Model/Trait/UserAvatarTrait.php` |
| `js.hcaptcha.com`, `www.google.com/recaptcha/api.js` | Seiten mit Fremd-Captcha | Browserdaten | aus | `src/Library/Captcha/` |
| Links (GitHub-Wiki des Originals, akeeba.com, endoflife.date, Wikipedia, tiny.cloud) | nur bei Klick | Browserdaten | – | Vorlagen, TinyMCE |

Die Gravatar-Adresse steht nur bei eingeschalteten Avataren (`avatars`) in den WebAuthn-Optionen eines Passkeys (`src/Library/Passkey/Authentication.php`, `getUserEntity`).

Die Über-Seite fragt niemanden ab: Die Mitwirkenden des Originals sind eine feste Liste (`src/Model/About.php`).

In den Skript- und Stildateien wurden keine nachgeladenen Fremdressourcen gefunden (Stichprobe im Paket: nur Dokumentationslinks in TinyMCE und ALTCHA). Das ersetzt keinen Mitschnitt.

## 3. Verwaltete Joomla-Site (Connector)

Diese Verbindungen baut die Site auf, ausgelöst durch die Zentrale.

| Ziel | Anlass | Daten | Standard | Fundstelle (`component/api/src`) |
|---|---|---|---|---|
| alle in Joomla eingetragenen Update-Server (Joomla, Erweiterungen) | Updatesuche | was Joomla selbst sendet | bei jeder Updatesuche | `Controller/UpdatesController.php`, `Model/CoreModel.php`, `Model/ExtensionsModel.php` |
| Download-Adresse des Joomla-Kernpakets und `detailsurl` | Vorbereitung eines Kernupdates | User-Agent von Joomla | nur beim Update | `Model/CoreModel.php` |
| beliebige HTTPS/HTTP-Adresse, die der Betreiber angibt | Installation einer Erweiterung per URL | keine | nur auf Anforderung | `Controller/ExtensionsController.php::downloadPackageFromUrl` |
| `<Prüfsummenquelle>/joomla/<Version>/sha256_squash.json.gz` | Kern-Prüfsummen | Joomla-Version im Pfad | **aus**: keine Vorgabe (`checksums_base_url` leer), nur HTTPS | `Controller/CoreController.php`, `Library/ChecksumSource.php` |
| `updates.luluksa.de/panopticon/v1/connector/` | Update des Connectors über Joomla | was Joomla selbst sendet | nur in Paketen, die mit Feed gebaut wurden | `scripts/build/feed.php` |

Beim Upgrade entfernt das Installationsskript die beiden Update-Server des Originals (`component/script.panopticon.php`).

## 4. Bau und Installation

| Ziel | Anlass | Anmerkung |
|---|---|---|
| Packagist, GitHub, npm-Registry | `composer install`, `npm` | Bau aus den Quellen |
| `download.tiny.cloud` (Sprachpakete) | Composer-Skript `InstallationScript` | nur wenn Composer mit Skripten läuft. Der Release-Bau nutzt `--no-scripts` (`scripts/fork/build/inner-phase1.sh`) |
| `curl.haxx.se/ca/cacert.pem`, Debian-Paketquellen, PECL | `docker build` | Download beim Imagebau |
| Docker-Registry (`php`, `mysql`) | `docker compose` | `mysql` per Digest |

Die englische Kurzfassung für die Öffentlichkeit ist `PRIVACY.md`.
