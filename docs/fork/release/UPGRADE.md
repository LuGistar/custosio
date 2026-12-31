# Upgrading from Akeeba Panopticon 2.6.0 to Custosio 3.0.0

What was tested is named in the test record attached to the release.

This guide starts from the last original versions: Panopticon **2.6.0** and Panopticon Connector **1.2.2**. Upgrade
older installations to these first.

The first switch is done by hand. The original versions do not know about this fork and will not offer it. Do not
run the self-update of the original 2.6.0 afterwards or in between.

Order: **first the central application, then the connectors.** An old central application with a new connector cannot
check core files.

## What has been tested

Before publication the upgrade from 2.6.0 is tested in a lab with made-up data: ZIP on Apache with PHP-FPM and the
Apache Docker image, with MariaDB 11.4 and MySQL 8.0; the Docker installation moves from the MySQL 8.0 of the original to MySQL 8.4. The test record attached to the release names the commit, the combinations and the
results; only what it lists as passed counts as tested.

The 2.6.0 installation of the test is built from the original release tag, not from the published package or images,
and a stand-in takes the place of the Joomla site. The FrankenPHP image, other PHP versions and other database versions
are not part of it. **Try the upgrade on a copy first.**

## What changes and what stays

* Users, passwords, MFA, groups, permissions, sites, API tokens, settings, scheduled tasks, your mail templates and
  your code in `user_code/` are kept.
* **Everybody has to log in again.**
* New mail templates are added. In a ZIP installation `selfupdate:cleanup` also changes "Joomla!™" in stored
  templates to "Joomla!®", as every update of the original does; a Docker upgrade leaves them as they are.
* The task which sent usage statistics is removed.
* The sender name of your e-mails is kept. 2.6.0 normally stored "Panopticon"; change it under System Configuration,
  Email, Sender Name, if you want. If no sender name is stored, e-mails now use "Custosio" (2.6.0 sent none).

## Before you start

1. Read "Please read before upgrading" in the release notes.
2. Check the global setting for automatic core updates. Sites without an own setting follow it now.
   Failed logins are limited now: five failures lock the IP address out for 15 minutes. **Behind a reverse proxy or load
   balancer** switch on `behind_load_balancer` after the upgrade, otherwise all visitors are locked out together (see
   the release notes).
3. Ask users with two-factor authentication to check that the passkeys they use are listed in their profile and to keep
   their backup codes at hand. Passkeys which were removed from the list are no longer accepted after the upgrade.
4. The database user needs full rights on its database, including `INSERT`, `CREATE`, `ALTER`, `INDEX` and
   `REFERENCES`. Without `INSERT` the database update reports success, but the new mail templates are missing; grant
   the right and run it again.
5. Back up **the database and the files**, and check that you can read the backup.
   **Do not rely on `database:backup` of 2.6.0: its files cannot be loaded** (empty values are written as text). Use the
   tools of the database server:
   ```bash
   # ZIP installation
   if [ -e "$HOME/panopticon-2.6.0.sql" ]; then echo "STOP: $HOME/panopticon-2.6.0.sql exists already"; false; else mysqldump -u USER -p --single-transaction --no-tablespaces DATABASE > "$HOME/panopticon-2.6.0.sql.part" && mv "$HOME/panopticon-2.6.0.sql.part" "$HOME/panopticon-2.6.0.sql"; fi
   # Docker
   if [ -e "$HOME/panopticon-2.6.0.sql" ]; then echo "STOP: $HOME/panopticon-2.6.0.sql exists already"; false; else docker exec panopticon_mysql sh -c 'mysqldump -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --single-transaction --no-tablespaces "$MYSQL_DATABASE"' > "$HOME/panopticon-2.6.0.sql.part" && mv "$HOME/panopticon-2.6.0.sql.part" "$HOME/panopticon-2.6.0.sql"; fi
   ```
   On MariaDB the command may be called `mariadb-dump`. The dump includes API tokens and email addresses: protect it.
   Its last line must begin with `-- Dump completed`:
   ```bash
   tail -n 1 "$HOME/panopticon-2.6.0.sql"
   ```

The dump commands do not overwrite an existing file. If one prints `STOP` and the upgrade has **not** been started yet, rename the old file (`mv "$HOME/panopticon-2.6.0.sql" "$HOME/panopticon-2.6.0-$(date +%Y%m%d-%H%M%S).sql"`) and run the command again: the dump you go back to must be made after CRON is stopped and access is blocked. If an upgrade has already been started, do not make a new dump: that file may be your only copy of the state of 2.6.0.

If you practise on a copy: give it its own database, change `live_site`, and do not enable CRON until you have checked
it. A copy with CRON works on your real sites.

## ZIP installation

1. Stop the CRON job and block access to the website (for example with a maintenance page), so that nothing changes
   after the backup.
2. Back up the database (see above) and keep a copy of the **whole** old directory outside the web root. Make a new dump
   now, even if you made one before (see above for `STOP`).
3. Download and check the new ZIP. Unpack it into a **new** directory.
4. Copy from the old directory: `config.php`, `.htaccess`, `user_code/`, `log/`, `cache/db_backups/`,
   `cache/extension_install/` and, if it exists, `tmp/secret.php`. Keep owner and permissions (`cp -a`), and give the
   files of the new directory the same owner as in the old one.
5. In the new directory run, as the user of the web server:
   ```bash
   php cli/panopticon.php database:update
   php cli/panopticon.php selfupdate:cleanup
   ```
   If `database:update` was interrupted, run it again. If it reports an error which you cannot solve, go back (see
   below).
6. Point the web server to the new directory, open access again, log in, and check your settings, users and
   permissions.
7. Set up the CRON job again with the path of the new directory.

## Docker installation

In the commands below `PROJECT` is the name of your Compose project, normally the name of the folder with your Compose
file. `docker compose ls` shows it. With FrankenPHP add `-f docker-compose-frankenphp.yml` to every `docker compose`
command and use `/app/public` instead of `/var/www/html`.

### Before you stop the old containers

The new Compose files run **MySQL 8.4** instead of 8.0:

* The database is converted in place at the first start. **There is no way back** for the converted files: MySQL 8.0
  refuses to start on them. To go back you need the copy of the database volume or the dump which you make below.
* The database user keeps its password. The option `--mysql-native-password=ON` in the Compose file lets users created by
  MySQL 8.0 log in; do not remove it.
* If you changed the `mysql` service yourself: MySQL 8.4 does not start with server options it no longer knows, such as
  `--default-authentication-plugin`.
* Do not publish the port of the database.

Only the upgrade from the original Compose setup is covered.

Do not change anything in the application from here on.

The original images keep logs and database backups **inside the container**. They are lost when the container is
replaced. Copy them out, in the old directory (skip a directory which does not exist):

```bash
mkdir -p rescue/cache
docker cp panopticon_php:/var/www/html/log/. rescue/log
docker cp panopticon_php:/var/www/html/cache/db_backups/. rescue/cache/db_backups
docker cp panopticon_php:/var/www/html/cache/extension_install/. rescue/cache/extension_install
```

Keep the old image. Building the new one in the same project replaces it:

```bash
docker tag "$(docker inspect -f '{{.Image}}' panopticon_php)" panopticon-before:2.6.0
```

Keep the old directory with its Compose file and `.env.docker` unchanged.

If you use environment mode without `PANOPTICON_SECRET`, the installation secret is only in `tmp/secret.php` inside the
container, and API tokens stop working if it is lost. Read it and set its value as `PANOPTICON_SECRET` in the
`.env.docker` of the new directory:

```bash
docker exec panopticon_php cat /var/www/html/tmp/secret.php
```

Then dump the database (see above). Make a new dump now, even if you made one before (see above for `STOP`).

### Stop and copy the volumes

```bash
docker compose -p PROJECT --env-file .env.docker stop -t 60
docker volume ls
```

The list must show `PROJECT_panopticon_config`, `PROJECT_panopticon_usercode` and `PROJECT_panopticon_mysql`. Copy them.
You need the copies to go back. Each command refuses to write into a `_before` volume which exists already:

```bash
if docker volume inspect PROJECT_panopticon_config_before >/dev/null 2>&1; then echo "STOP: PROJECT_panopticon_config_before exists already"; false; else docker volume create PROJECT_panopticon_config_before >/dev/null && docker run --rm -v PROJECT_panopticon_config:/a:ro -v PROJECT_panopticon_config_before:/b alpine sh -c 'cp -a /a/. /b/ && ls -A /b'; fi
if docker volume inspect PROJECT_panopticon_usercode_before >/dev/null 2>&1; then echo "STOP: PROJECT_panopticon_usercode_before exists already"; false; else docker volume create PROJECT_panopticon_usercode_before >/dev/null && docker run --rm -v PROJECT_panopticon_usercode:/a:ro -v PROJECT_panopticon_usercode_before:/b alpine sh -c 'cp -a /a/. /b/ && ls -A /b'; fi
if docker volume inspect PROJECT_panopticon_mysql_before >/dev/null 2>&1; then echo "STOP: PROJECT_panopticon_mysql_before exists already"; false; else docker volume create PROJECT_panopticon_mysql_before >/dev/null && docker run --rm -v PROJECT_panopticon_mysql:/a:ro -v PROJECT_panopticon_mysql_before:/b alpine sh -c 'cp -a /a/. /b/ && ls -A /b'; fi
```

**Each of the three commands must list files.** If one lists nothing, a name is wrong and the copy is empty: stop.

If a command prints `STOP`, do not go on. The volume is left from an earlier attempt and may be your only copy of the
state before it: do not delete or overwrite it until you know what it holds (`docker volume inspect` shows when it was
created). If a copy itself fails (for example a full disk), only the volume which that command has just created is
incomplete and the original is unchanged: remove that new volume (`docker volume rm`
with the name the failed command created, for example `PROJECT_panopticon_mysql_before`) and run the command again.

### Start the new version

1. Get the new source into a new directory and build its dependencies as in [INSTALL.md](INSTALL.md).
2. Copy the `.env.docker` of the old directory into the new one. Set `PANOPTICON_VERSION=3.0.0-beta.1` in it, and set
   `MYSQL_PASSWORD` to the password your database uses now. If you relied on the built-in default of the original, set
   that value explicitly and change it afterwards.
3. In the new directory build and start, with the **same project name**, otherwise the new containers start with empty
   volumes:
   ```bash
   docker compose -p PROJECT --env-file .env.docker up -d --build --remove-orphans
   docker logs panopticon_php
   ```
   `--remove-orphans` removes the old `wait-for-db` container. The application starts once the database is ready.
   Converting a large database can take longer than Compose waits (about five minutes). If `up` reports the database
   container as unhealthy while `docker logs panopticon_mysql` shows that it is still working, do not stop it; wait until
   it is ready and run the same command again.
   If the migration fails, the container does not start and the log names the cause.
4. Copy the saved files back (give the path of the `rescue` folder in the old directory) and restart:
   ```bash
   docker cp OLD_DIRECTORY/rescue/log/. panopticon_php:/var/www/html/log
   docker cp OLD_DIRECTORY/rescue/cache/db_backups/. panopticon_php:/var/www/html/cache/db_backups
   docker cp OLD_DIRECTORY/rescue/cache/extension_install/. panopticon_php:/var/www/html/cache/extension_install
   docker compose -p PROJECT --env-file .env.docker restart php
   ```

The Docker images cannot deliver mail on their own. If your mail handler is "PHP Mail" or "Sendmail", switch to SMTP and send a
test email (System Configuration, tab "Email").

If you added your own CRON jobs in the container, start them with `. /etc/panopticon-cron.env;`.

## Connector 1.2.2 to 1.3.0-beta.1

1. Back up the Joomla site.
2. Download the new connector package from <https://github.com/LuGistar/custosio-connect/releases>.
3. Install it **over** the old one: System, Install, Extensions, Upload Package File. Do not uninstall first:
   uninstalling removes the connector's database table.
4. Test the connection of the site in Custosio. The API token keeps working.

Before publication this is tested in a lab with Joomla 5.4 and 6.2 and a test update server. The test record attached
to the release says whether data and token were kept.

### Check the update site in Joomla

The upgrade removes the update site of the original package and records the one of this fork.

**A disabled update site of this fork stays disabled**, also after installing a package by hand. Joomla then never
offers updates for the connector. Whether a disabled update site of the original package affects the new one has not
been tested.

After the installation open System, Update, Update Sites and check:

* there is exactly **one** update site for the connector,
* its address starts with `https://updates.luluksa.de/panopticon/v1/connector/`,
* it is **enabled**. If not, enable it.

A beta package uses `beta.xml`, a stable package `stable.xml`. A stable installation is not offered beta versions.

## Going back

Restore the old program **and** the old database **together**. The new version changes the database; the old program
must not run on it. With Docker this also means going back to MySQL 8.0, which only works with the saved volume or dump.

### ZIP installation

1. Block access to the website and remove the CRON job of the new directory.
2. Create a new, empty database. The user needs full rights on it, including `DROP` and `LOCK TABLES`.
3. Load your dump into it. Do not load it over the upgraded database.
   ```bash
   mysql -u USER -p DATABASE < "$HOME/panopticon-2.6.0.sql"
   ```
4. Restore the old directory from your copy, set the database name in its `config.php`, point the web server to it,
   open access and set up its CRON job again.

### Docker

In the new directory, stop and remove the containers. **Never add `-v`**, it deletes the volumes:

```bash
docker compose -p PROJECT --env-file .env.docker down
```

Put the saved volumes back. Each command must print `restored`. If one does not, **start nothing**: the volume it was
writing to may be empty or incomplete. The `_before` copy is only read and stays intact, so remove the cause (for
example a full disk) and run the same command again.

```bash
docker run --rm -v PROJECT_panopticon_config_before:/a:ro -v PROJECT_panopticon_config:/b alpine sh -c '[ -n "$(ls -A /a)" ] && find /b -mindepth 1 -delete && cp -a /a/. /b/ && echo restored'
docker run --rm -v PROJECT_panopticon_usercode_before:/a:ro -v PROJECT_panopticon_usercode:/b alpine sh -c '[ -n "$(ls -A /a)" ] && find /b -mindepth 1 -delete && cp -a /a/. /b/ && echo restored'
docker run --rm -v PROJECT_panopticon_mysql_before:/a:ro -v PROJECT_panopticon_mysql:/b alpine sh -c '[ -n "$(ls -A /a)" ] && find /b -mindepth 1 -delete && cp -a /a/. /b/ && echo restored'
```

Change into the **old** directory and start the old image again. If your old Compose file uses `image:` instead of
`build:`, set `image: panopticon-before:2.6.0` there and leave out the first command.

```bash
docker tag panopticon-before:2.6.0 PROJECT-php
docker compose -p PROJECT --env-file .env.docker up -d --no-build
```

Copy the logs and backups back, and then your `config.php`: the original image puts the settings back to their defaults
each time it starts, so repeat the last command after every later restart of the old container.

```bash
docker cp rescue/log/. panopticon_php:/var/www/html/log
docker cp rescue/cache/db_backups/. panopticon_php:/var/www/html/cache/db_backups
docker cp rescue/cache/extension_install/. panopticon_php:/var/www/html/cache/extension_install
docker exec panopticon_php chown -R panopticon /var/www/html/log /var/www/html/cache
docker run --rm -v PROJECT_panopticon_config_before:/a:ro -v PROJECT_panopticon_config:/b alpine cp -a /a/config.php /b/config.php
```

### Connector

Restore the backup of the Joomla site. Installing the old package over the new one is not tested.

## Backups of the new version

`database:backup` does not hold everything (passkeys and API tokens are missing, among other data) and is restored in
its own way: see "Backup" and "Restore" in [INSTALL.md](INSTALL.md). Make it on the command line and change nothing
while it runs, never restore a `.part` file, and restore as the user who made the file: nobody else can read it.

## After the upgrade

* The central application takes update information only from the fork's update server (`updates.luluksa.de`) and only
  with a valid signature which leads back to its built-in keys (ZIP installations update themselves; needs the PHP
  `sodium` extension). Docker installations are updated by replacing the image.
* If your installation has, or had, accounts other than Super Users, delete the API tokens of Custosio, create new ones
  and change them in the programs which use them (see the release notes). The connector tokens of your sites stay.
* Core file checks need a checksum source. Without one they are not run.
