# Custosio 3.0.0-beta.1

*Your websites. Under control.*

Custosio is an independent open-source fork of Akeeba Panopticon. It is not affiliated with or endorsed by
Akeeba Ltd or the Joomla! project.


**This is a beta.** Use it on test systems, or on copies of your installation. Make a backup before you install or
upgrade.

With this beta:

| Component | Version |
|---|---|
| Custosio (central application) | 3.0.0-beta.1 |
| Custosio Connect | 1.3.0-beta.1 |

It is based on Akeeba Panopticon 2.6.0 and Akeeba Panopticon Connector 1.2.2.

## Moving from the original Panopticon

The first switch is done **by hand**. The original 2.6.0 and connector 1.2.2 ask the original update sources and will
not offer this fork. Read [UPGRADE.md](UPGRADE.md) first.

## Please read before upgrading

* **Permission checks (security fix).** A flaw in the permission checks of the web interface is fixed. It affects 2.6.0.
  Please upgrade.
* **Replace API tokens.** Access to the API tokens of Custosio is checked more strictly now. If your installation has, or
  had, accounts other than Super Users, delete these tokens after the upgrade, create new ones and change them in the
  programs which use them. A Super User can see and delete the tokens of all users. The tokens of your sites' connectors
  are not concerned.
* **Two-factor authentication (security fix).** A passkey you removed from your account is no longer accepted as a
  second factor. Passkeys which are still listed keep working; you do not have to set them up again. If you only have a
  passkey which is no longer listed in your profile, set up another method or have your backup codes ready before you
  upgrade.
* **One-time codes work once.** A code from an authenticator app is accepted for a single login. After setting up the
  app, or to log in on a second device, wait for the next code. Backup codes also work only once, even when several
  logins happen at the same time.
* Failed second factors are now recorded in the login log, without the code.
* **Automatic core updates.** A site with no stored core update setting now follows the global setting, which installs
  patch releases by default. Such a site may be updated right after the upgrade. Check the global setting first.
* **Everybody has to log in again.** A password change now also ends the other sessions of that account. API tokens
  stay valid (but see "Replace API tokens" above).
* **Passwords.** New passwords need 12 to 256 characters and must not be easy to guess. Existing ones keep working.
* **Site URL.** Password reset and registration emails are only sent when `live_site` is configured.
* **Redirects.** Enter the final address of each site. Requests with credentials are not redirected to another scheme,
  host or port.
* **User name and password in a site address** (`https://user:password@…`) are no longer part of the site links and
  site lists, the site address in e-mails, `site:list`, the site list of the API, or MCP. They are still sent to the
  site. Your browser may therefore ask for them when you open such a link.
* **Personal data export.** The export only lists the sites you own, normally those you added yourself, not other sites
  you have access to. For a site you own but do not manage, its name and address are listed without user names and
  passwords.
* **Less output.** `config:set` confirms the key without printing the value, and errors of failed HTTP requests no longer
  quote the response of the server. Check scripts which read either.
* **Email templates you changed.** Variables are now escaped in HTML. Variables ending in `URL` must be http or https
  addresses.
* **Own plugins in `user_code`** that add `config[...]` fields to the site form must declare them through the
  `onSiteConfigKeys` event.
* **Failed logins are limited.** By default five failed logins within 60 seconds lock the IP address out for 15 minutes.
  **Behind a reverse proxy or load balancer** set `behind_load_balancer` to true, otherwise all visitors share the
  proxy's address and are locked out together; switch it on only if nothing but the proxy can reach the server. To
  switch the limit off, also while locked out: `php cli/panopticon.php config:set login_failure_enable false`.
* **Uptime monitoring on MySQL 8.** Sites configured through the web form are now checked. Expect checks, and possibly
  notifications, for sites which were silent before.
* **Docker database.** The Compose files use MySQL 8.4 instead of 8.0. The database files are converted at the first
  start and cannot be used by MySQL 8.0 afterwards. Back up first. Server options of your own which MySQL 8.4 no longer
  knows stop the database from starting.
* **Docker.** There is no built-in database password any more, the configuration is kept across restarts, logs and
  database backups are now in named volumes, and the container does not start if the database migration fails. See
  [UPGRADE.md](UPGRADE.md).

## What is new

This is a beta. Only the beta channel is published; there is no stable release yet.

* Updates of the application only accept signed update information from the fork's own update server
  (`updates.luluksa.de`). The keys which the signature has to lead back to are built into the application. This needs the
  PHP `sodium` extension. A beta installation is offered beta and stable releases. A stable installation is only
  offered beta releases after you choose this under System Configuration, Automatic Tasks, Custosio Updates, Update
  channel.
* The connector package of this release has the fork's own Joomla update server (`updates.luluksa.de`) as its update
  site.
* Database backups made with `database:backup` can be loaded again. Files made by 2.6.0 cannot.
* Database backups taken in the browser or by the scheduled task can continue over several requests or runs. A backup
  which cannot be written now fails and leaves no unfinished file.
* E-mails of an installation without a stored sender name now use "Custosio".
* Super Users can approve, block and unblock user accounts.
* Better error messages when a site cannot be connected.
* Core file checks no longer use a third-party source. Until you configure a checksum source, no check is made.
  There is no default source; set one under System Configuration, Automatic Tasks, Core File Integrity.
* Security hardening. Please update.

The full list of changes is in `CHANGELOG`.

## Privacy

Custosio sends no telemetry to its maintainers. It does connect to other services: the update server, the sites you
manage and a few optional or convenience services. The list is in [PRIVACY.md](../../../PRIVACY.md).

## Docker images

No ready-made images are published for this beta. The release contains the Dockerfiles, the Compose files and the
build instructions in [INSTALL.md](INSTALL.md). The base images are pinned by digest: building again does not bring a
newer PHP or FrankenPHP. Debian package fixes are installed when you build without the layer cache
(`docker compose --env-file .env.docker build --no-cache`).

The images contain no mail server: with the mail handlers "PHP Mail" and "Sendmail" nothing is sent. Set up SMTP
(System Configuration, tab "Email") and send a test email.

### Database image

The Compose files use the official MySQL 8.4 image, pinned by digest. This image still has known vulnerability reports.
For this beta they are accepted as a time-limited exception. Do not publish the database port.

### Known vulnerabilities without a fix in the Docker images

The Debian 13 packages of the base images have findings rated critical or high for which no fix was available when the
images were scanned. After an independent assessment they are accepted for this beta as a documented exception.

| Image | Critical | High | CVEs |
|---|---|---|---|
| Apache | 1 | 86 | 34 |
| FrankenPHP | 1 | 80 | 29 |

Critical and high are counted once for every affected binary package.

| Source package | CVEs | Image |
|---|---|---|
| libxml2 | CVE-2026-6653, CVE-2026-86138, CVE-2026-86140, CVE-2026-86142, CVE-2026-86143, CVE-2026-86144, CVE-2026-74860 | both |
| curl | CVE-2026-12064, CVE-2026-8458 | both |
| krb5 | CVE-2026-137717, CVE-2026-144713, CVE-2026-144715 | both |
| expat | CVE-2026-113351, CVE-2026-115506, CVE-2026-117610, CVE-2026-118370, CVE-2026-137992 | Apache only |
| glibc | CVE-2026-146838 | both |
| sqlite3 | CVE-2026-119373, CVE-2026-119374, CVE-2026-119379, CVE-2026-119586, CVE-2026-154739, CVE-2026-154740, CVE-2026-159452 | both |
| perl | CVE-2026-9538 | both |
| dpkg | CVE-2026-91094 | both |
| util-linux | CVE-2026-76642, CVE-2026-78408, CVE-2026-78409, CVE-2026-78410 | both |
| systemd | CVE-2026-16742 | both |
| acl | CVE-2026-54369 | both |
| ncurses | CVE-2025-69720 | both |

Our review found no path to these findings in the default use of the product. This is an assessment, not a guarantee,
and it does not cover your own code in `user_code/` or changes to the images.

The scan does not cover PHP itself. Because the base images are pinned by digest, PHP and FrankenPHP fixes only arrive
with a new digest; Debian package fixes also arrive by building with `--no-cache`.

Commit and date of the scan are named in the release text.

## Test exception: licensed Akeeba extensions

The integration with the paid extensions Akeeba Backup Professional and Admin Tools Professional has **not been
tested**, because no licensed packages were available (acceptance check `P6-LICENSED`). This is a time-limited
exception for 3.0.0-beta.1 only. Both have to be tested before the stable release 3.0.0.

## Tested and supported

| | Tested |
|---|---|
| Joomla | 5.4 and 6.2, as far as the test record of the release lists them as passed |
| Architecture | amd64, as far as the test record of the release lists it as passed |

Before publication the upgrade from 2.6.0 is tested in a lab with made-up data: ZIP on Apache with PHP-FPM and the
Apache Docker image, with MariaDB 11.4 and MySQL 8.0; the Docker installation moves from the MySQL 8.0 of the original to MySQL 8.4. The test record attached to the release names the commit, the combinations and the
results; only what it lists as passed counts as tested.
See [UPGRADE.md](UPGRADE.md) for what this does not cover.

PHP, database and web server versions tested for a new installation: see the test record of the release.

Present, but **without any promise**: WordPress, Joomla 3 and 4.4, arm64, Admin Tools Professional features (**untested**), the mobile view.

The optional integration with Akeeba Backup Professional is **untested**: it has not been tried against a licensed installation.
Do not rely on it to protect your sites before updates.

## Known limitations

* A passkey which a Super User sets up as a second factor for another user does not work for that user. Users should set
  up their own passkeys. If an account is affected, a Super User can turn off its two-factor authentication.
* `database:update` reports success although new mail templates are missing when the database user lacks the `INSERT`
  right. Affected e-mails, such as password resets, are then not sent. Grant the right and run it again.
* A file of `database:backup` does not hold passkeys, API tokens, reports, queued e-mails or `config.php`, and restoring it needs several steps.
  Use a dump of the database server for complete backups. `database:backup` files made by 2.6.0 cannot be loaded.
* Backups made in the browser or by the scheduled task are not one consistent state. Use `database:backup` on the
  command line and change nothing while it runs. Never restore a `.part` file. Backup files can only be read by the user
  who made them.
* Connector updates are only offered to Joomla 5.4 and 6.2. Other Joomla versions get none, without a notice.
* After a failed self-update the scheduled tasks stay paused until an update completes or you resume them
  (`task:unpause`).
* A real Joomla core update through the connector counts as tested only if the test record of the release lists it as
  passed.
* If an update server of a site does not answer, the extension list of that site can be out of date.
* There is no automatic way back after a failed self-update. Restore your backup.
* Joomla does not check signatures of extension updates. The connector update is protected by HTTPS and checksums.
* Some help links still lead to the original project.
* Intended behaviour in this beta:
  * Super Users, and users who manage a site, can see the download keys of its extensions (on the site page, when editing
    a key, and through the API) and the password for its administrator directory (in the site form and through the API).
  * Whoever manages a site, Super Users included, can see a user name and password stored in its address, for example in
    the site form, in some connection error texts, in API answers about that single site and, for sites they own, in their
    personal data export. `site:config:get` and `site:config:list` print them too.
  * A user who is allowed to create API tokens can view their own tokens again. Super Users can also view the tokens of
    other users.
* With the default settings PHP errors do not appear in the log of the Docker containers (`error_reporting = 0`, as in
  2.6.0).

## Downloads and verification

* Custosio: `panopticon-3.0.0-beta.1.zip` and its signature `panopticon-3.0.0-beta.1.zip.minisig`
* Custosio Connect: `pkg_panopticon-1.3.0-beta.1.zip`, from <https://github.com/LuGistar/custosio-connect/releases>

Public key of the signature: `RWQjY/CMUYNtP7KBS0YBfsDhKgpsdljDezc/myC+ZQURMnLG7qZKx55v`

Check: `minisign -V -P RWQjY/CMUYNtP7KBS0YBfsDhKgpsdljDezc/myC+ZQURMnLG7qZKx55v -m panopticon-3.0.0-beta.1.zip`

SHA-256 values are in SHA256SUMS on the release page.

Releases: <https://github.com/LuGistar/custosio/releases>

## Reporting problems

Security problems: see the security policy, never a public issue. Other
problems: <https://github.com/LuGistar/custosio/issues>.
