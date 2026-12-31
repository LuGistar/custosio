# Installing Custosio

*Your websites. Under control.* An independent open-source fork of Akeeba Panopticon.

For a new installation. If you already run Akeeba Panopticon, read [UPGRADE.md](UPGRADE.md) instead.

A beta is for test systems.

## Platforms

| | Status |
|---|---|
| amd64, Linux containers (Docker with Compose) | see the test record of the release |
| ZIP package on Apache with PHP-FPM or mod_php | see the test record of the release |
| arm64, nginx, LiteSpeed, IIS, Plesk | not tested, no promise |

The test record attached to the release names the commit, the combinations and the
results; only what it lists as passed counts as tested.

Some technical names still say `panopticon` (command line tool, volumes, containers, settings). They are kept so that
existing installations can be upgraded.

## What you need

* PHP 8.3, 8.4 or 8.5 with `curl`, `dom`, `json`, `mbstring`, `openssl`, `simplexml`, `zip`, and `pdo_mysql` or `mysqli`
* `sodium`, for updates of the application (without it everything else works)
* MySQL 5.7 or later, or MariaDB 10.3 or later, and an empty database
* A web server with HTTPS. Apache is tested.
* CRON

To build the Docker image you only need Docker with Compose, plus the tools in "Docker" below.

## ZIP package

1. Download the ZIP from the [GitHub release](https://github.com/LuGistar/custosio/releases) and check it (see the release notes).
   The files are `panopticon-3.0.0-beta.1.zip` and its signature `panopticon-3.0.0-beta.1.zip.minisig`. With both in
   one directory, check the signature with [minisign](https://jedisct1.github.io/minisign/):
   `minisign -V -P RWQjY/CMUYNtP7KBS0YBfsDhKgpsdljDezc/myC+ZQURMnLG7qZKx55v -m panopticon-3.0.0-beta.1.zip`
2. Unpack it into an empty directory. This directory is the web root; the files are directly in the ZIP.
3. On Apache, rename `htaccess.txt` to `.htaccess`.
4. Open the address in your browser and follow the setup wizard.
5. Add the CRON job, **every minute**. The wizard shows the command without the schedule (`* * * * *`). If it shows
   `/path/to/php`, replace that with the path of the PHP command line program. The complete crontab line is:
   ```bash
   * * * * * /path/to/php /path/to/app/cli/panopticon.php task:run --loop >/dev/null 2>&1
   ```

## Docker

No ready-made image is published for this beta. You build it yourself from the source code of the release tag. In addition to Docker you need Git,
PHP, Composer and Node.js with npm.

1. Clone the release tag with Git into a **new** directory.
   ```bash
   git clone --depth 1 --branch v3.0.0-beta.1 https://github.com/LuGistar/custosio.git custosio
   ```
   Do not use the "Source code" archives of the release page: they lack files which the build needs. Run the following
   commands in the new directory.
2. Build the dependencies. Never run this in a directory which contains the configuration of a running installation.
   ```bash
   composer install --no-dev --optimize-autoloader
   ```
3. Copy `.env.docker.dist` to `.env.docker` and set:
   * `MYSQL_PASSWORD`: long and random, for example from `openssl rand -hex 24`
   * `ADMIN_PASSWORD`: at least 12 characters, hard to guess
   * `ADMIN_EMAIL` and `TZ`
   * `PANOPTICON_VERSION=3.0.0-beta.1`, so that the image reports its version

   Put a password which contains `$` in single quotes.
4. For a test on your own computer, change the ports in `docker-compose.yml` to `127.0.0.1:4280:80` and remove the
   second port. For real use, put HTTPS in front of the application.
5. Build and start:
   ```bash
   docker compose --env-file .env.docker up -d --build
   docker logs panopticon_php
   ```
   It is ready when the log shows `resuming normal operations`. CRON runs inside the container.
6. Log in as `admin`. Then empty `ADMIN_PASSWORD` in `.env.docker` and run `docker compose --env-file .env.docker up -d`
   again, so that the password is no longer in the container environment.
7. Set the address of your installation, otherwise password reset emails are not sent:
   ```bash
   docker exec panopticon_php su panopticon -c 'php /var/www/html/cli/panopticon.php config:set live_site "https://your.address"'
   ```

8. **Set up email over SMTP.** The images cannot deliver mail on their own: with the mail handlers "PHP Mail" and "Sendmail" nothing is
   sent, and the message is lost. In System Configuration, tab "Email", set "Mail Handler" to "SMTP" with the
   data of your mail server and save. Then use "Send Test Email Message" in the card "Test Email Sending".

The Compose files run the database with MySQL 8.4. Its port is not published; keep it that way. The option
`--mysql-native-password=ON` is there for databases which were created with MySQL 8.0, see [UPGRADE.md](UPGRADE.md).

For FrankenPHP add `-f docker-compose-frankenphp.yml` before `up`. The log message is `serving initial configuration`
and the path is `/app/public`.

Updating a Docker installation means replacing the image. The built-in self-update is not used.

## Where your data is

Docker keeps these named volumes (the names start with your Compose project name). Never use `down -v` on an
installation you want to keep: it deletes them.

| Volume | Content | Path in the container (Apache / FrankenPHP) |
|---|---|---|
| `panopticon_config` | configuration and secrets | `/var/www/html/config` / `/app/public/config` |
| `panopticon_usercode` | your own code | `.../user_code` |
| `panopticon_log` | logs | `.../log` |
| `panopticon_db_backups` | database backups | `.../cache/db_backups` |
| `panopticon_extension_install` | uploaded extension packages | `.../cache/extension_install` |
| `panopticon_mysql` | the database | `/var/lib/mysql` (database container) |

ZIP installations keep the same things in `config.php`, `user_code/`, `log/`, `cache/` and in your database. `.env.docker`
(Docker) holds passwords; keep it private.

## Updates

* **ZIP installation:** the application checks `updates.luluksa.de` for update information, accepts it only with a valid
  signature which leads back to the keys built into the application, and can then update itself (needs the PHP `sodium`
  extension). If it cannot load the information, it shows a warning and installs nothing. Back up first.
* **Docker:** get the new source into a new directory, build as above with the same Compose project name and start it.
  The built-in self-update is not used.
* **Connector:** through Joomla's extension updates.

The Dockerfiles pin their base images by digest. Building again does not bring a newer PHP or FrankenPHP; those need a
new digest, which comes with a new release of Custosio. Debian package fixes are installed while the image is built,
but only without the layer cache: run `docker compose --env-file .env.docker build --no-cache`, then `up -d` again.

The central application is set under System Configuration, Automatic Tasks, Custosio Updates, Update channel: "Stable
releases only", "Pre-releases (beta, RC) and stable releases" or "Off (no update checks)". Without a choice, a beta
installation is offered beta and stable releases, a stable installation only stable ones. The connector follows the
package you installed: a beta package is offered betas, a stable one is not.

At present only the beta channel is published.

## Backup

A complete backup is **the database, the configuration and `user_code/`**. Store a copy on another machine and protect
it: it contains API tokens, passwords and email addresses.

Each backup gets its own folder with all its parts, outside the folders of the application and of its source code. Take
the database with the tools of the database server. Run the lines of a block in the same shell.

ZIP installation (on MariaDB the command may be called `mariadb-dump`; `/path/to/app` is your installation):

```bash
BACKUP="$HOME/custosio-backup-$(date +%Y%m%d-%H%M%S)"
mkdir -m 700 "$BACKUP"
cp -a /path/to/app/config.php /path/to/app/user_code "$BACKUP/"
mysqldump -u USER -p --single-transaction --no-tablespaces DATABASE > "$BACKUP/custosio.sql.part" && mv "$BACKUP/custosio.sql.part" "$BACKUP/custosio.sql"
tail -n 1 "$BACKUP/custosio.sql"
```

Docker, in the folder of your Compose file (FrankenPHP: `/app/public` instead of `/var/www/html`):

```bash
BACKUP="$HOME/custosio-backup-$(date +%Y%m%d-%H%M%S)"
mkdir -m 700 "$BACKUP"
docker cp panopticon_php:/var/www/html/config/. "$BACKUP/config"
docker cp panopticon_php:/var/www/html/user_code/. "$BACKUP/user_code"
cp .env.docker "$BACKUP/env.docker"
docker exec panopticon_mysql sh -c 'mysqldump -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --single-transaction --no-tablespaces "$MYSQL_DATABASE"' > "$BACKUP/custosio.sql.part" && mv "$BACKUP/custosio.sql.part" "$BACKUP/custosio.sql"
tail -n 1 "$BACKUP/custosio.sql"
```

The dump only gets the name `custosio.sql` when the dump command succeeded. The last line shown must begin with
`-- Dump completed`. Otherwise the backup is not usable; a `custosio.sql.part` is an unfinished dump.

### The backup of the application

The application also writes a database backup every day to `cache/db_backups/`; you can make one at any time:

```bash
# ZIP installation
php cli/panopticon.php database:backup --compress
# Docker (FrankenPHP: /app/public)
docker exec panopticon_php su panopticon -c 'php /var/www/html/cli/panopticon.php database:backup --compress'
```

**This file is not complete.** It holds users, groups, sites, tasks, mail templates and MFA settings, and nothing else.
Missing are:

* passkeys and API tokens,
* reports, the audit log and queued e-mails,
* browser notification subscriptions, the failed login and lockout lists,
* application state, such as the mail style sheet, the terms of service and privacy texts and the keys for browser
  notifications,
* `config.php` with the installation secret, and `user_code/`.

For one consistent state make it on the command line, as above, and change nothing while it runs: backups made in the
browser or by the scheduled task are assembled in several steps. A file ending in `.part` is incomplete; never restore
it. The files can only be read by the user who made them, so restore them as that user.

Run the command as the user of the web server (in Docker `panopticon`, as above, not root), and let CRON run as that
user too. Otherwise the web interface cannot download the file.

## Restore

There is no restore command in the application. Restore the files and the configuration of the **same** version which
made the backup, and stop CRON first.

**Always restore into a new, empty database:** either create a new one and set its name in `config.php`, or delete and
recreate the existing one. Loaded over a database which has been in use, tables which the backup does not contain keep
rows that no longer match the restored users. The database user needs full rights on the database, including `DROP` and
`LOCK TABLES`.

**Always restore all parts from one and the same backup folder:** never combine the dump of one backup with the
configuration or code of another.

### ZIP installation, from a dump of the database server

Name the folder of the backup you want and check its dump **before you delete or replace any database**:

```bash
BACKUP="$HOME/custosio-backup-YYYYMMDD-HHMMSS"
tail -n 1 "$BACKUP/custosio.sql" | grep -q '^-- Dump completed' && echo "dump complete"
```

Only if it prints `dump complete`, create the new, empty database. Then load the dump into it, in the same shell:

```bash
tail -n 1 "${BACKUP:?}/custosio.sql" | grep -q '^-- Dump completed' &&
mysql -u USER -p DATABASE < "$BACKUP/custosio.sql" && echo "database restored"
```

Go on only if it prints `database restored`. Copy `config.php` and `user_code/` of the same folder back (`/path/to/app`
is your installation), set the database name in `config.php`, and switch CRON on again after checking.

```bash
cp -a "${BACKUP:?}/config.php" "${BACKUP:?}/user_code" /path/to/app/
```

### Docker, from a dump of the database server

This **deletes the current database**. Keep a dump of it if you may need it. If a command reports an error, stop and do
not continue with the next one. On MariaDB the command is `mariadb` instead of `mysql`.

```bash
BACKUP="$HOME/custosio-backup-YYYYMMDD-HHMMSS"
tail -n 1 "$BACKUP/custosio.sql" | grep -q '^-- Dump completed' &&
docker compose --env-file .env.docker stop php &&
docker exec panopticon_mysql sh -c 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" -e "DROP DATABASE $MYSQL_DATABASE; CREATE DATABASE $MYSQL_DATABASE DEFAULT CHARACTER SET utf8mb4"' &&
docker exec -i panopticon_mysql sh -c 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' < "$BACKUP/custosio.sql" && echo "database restored"
```

Go on only if it prints `database restored`.

Then copy the configuration and your code of the same folder back while the application is stopped (`env.docker` in that
folder is the `.env.docker` which belongs to it):

```bash
docker cp "${BACKUP:?}/config/." panopticon_php:/var/www/html/config
docker cp "${BACKUP:?}/user_code/." panopticon_php:/var/www/html/user_code
```

Then start it:

```bash
docker compose --env-file .env.docker start php
```

### From a file of `database:backup`

Tested for ZIP installations only. The file does not create the tables, so it cannot be loaded into an empty database
directly. In this order, with the new, empty database already set in `config.php`:

```bash
php cli/panopticon.php database:update
gunzip -c backup.sql.gz | mysql -u USER -p DATABASE
php cli/panopticon.php database:update
```

Then create new API tokens, register the passkeys again and set up browser notifications again, because the file holds
no push subscriptions.

In every case check the settings and users, and only then switch CRON on again.

## Connect a Joomla site

Joomla 5.4 and 6.2 are the versions to be tested before publication. Only what the test record attached to the release
lists as passed counts as tested.

1. Download Custosio Connect 1.3.0-beta.1 from <https://github.com/LuGistar/custosio-connect/releases>.
   Do not use the download links of the original project.
2. In Joomla, install the ZIP under System, Install, Extensions.
3. As Super User open the connector component. If it reports a missing plugin or token, use the button it shows.
4. Copy the endpoint and the API token.
5. In Custosio add a site, choose Joomla, paste both values and save.

Use the final address of the site, without redirect to another scheme, host or port. From inside a container,
`localhost` means the container itself.

## Before you add real sites

The optional integrations with Akeeba Backup Professional and Admin Tools Professional are **untested**: they have not been
tried against licensed installations. Do not rely on them to protect your sites, in particular before updates.

New sites without their own setting follow the global update setting, which installs patch releases automatically.
Check it first.
