# Custosio 3.0.0-beta.1

Please read this before upgrading.

* **Docker: database.** The Compose files use MySQL 8.4 instead of 8.0 and no longer need the `wait-for-db` container. The database is converted at the first start and cannot go back to 8.0: back up first and follow [the upgrade guide](docs/fork/release/UPGRADE.md).
* **Akeeba Backup Professional and Admin Tools Professional.** The optional integrations are untested: they have not been tried against licensed installations.
* **Automatic core updates.** A site with no stored core update setting at all now follows the global setting, which defaults to installing patch releases. Such sites were skipped before and may be updated right after the upgrade. Review the global setting first, or set the preference on each site.
* **Redirecting site URLs.** Authenticated requests now follow redirects only within the same address (scheme, host and port). If a stored site URL redirects, e.g. from `http` to `https`, or to add or remove `www`, enter the final URL in the site's settings; the error message names the address it redirects to.
* **Uptime monitoring on MySQL 8.** Sites configured through the web form are now checked. Expect checks, and possibly notifications, for sites which were silent before.
* **Failed logins are now limited.** By default, five failed logins within 60 seconds lock the IP address out for 15 minutes; the lockout ends by itself. To switch the limit off, also while locked out, run `php cli/panopticon.php config:set login_failure_enable false` (if the settings come from environment variables or a `.env` file, set `PANOPTICON_LOGIN_FAILURE_ENABLE=false` there instead). **Behind a reverse proxy or load balancer** set `behind_load_balancer` to true, otherwise all visitors share the proxy's address and are locked out together. The last `X-Forwarded-For` address is used then; with several proxies in a row that is the address of an outer proxy, shared by its visitors. Switch `behind_load_balancer` on only if nothing but the proxy can reach the server. With Docker, NAT can make all visitors appear under the gateway address.
* **Self-update** only accepts update information signed with a trusted key and needs the PHP `sodium` extension. It stays off until an update server and public keys are built in or configured; a feed URL alone, as used before, is no longer enough. This release has the address `updates.luluksa.de` and its root keys built in.
* **Failed self-update.** Scheduled tasks stay paused until an update completes or a Super User resumes them on the self-update page (CLI: `task:unpause`). After `selfupdate:run`, run `selfupdate:cleanup`. With the API, `selfupdate/postinstall` is a required step after `selfupdate/install`.
* **Custom plugins in `user_code`** which add `config[...]` fields to the site form must declare them through the `onSiteConfigKeys` event, otherwise the fields are not saved.
* **Custom email templates.** Variables are escaped in the HTML body, except `[RENDERED_HTML]` and `[NAMESERVERS_HTML]`. Variables ending in `URL` are left empty unless they are http or https addresses. Image inlining only applies to images the template itself refers to.
* **Stricter handling of input.** A new or changed site address must be a web address (http or https, or an address without a scheme); anything else is refused. Addresses already stored keep working. Unknown page layouts and response formats are ignored. So is a list filter value of the wrong type, except that a wrong value for a filter with several choices clears its selection. A page requested in a format it does not support answers with 404. With a valid API token, unknown API addresses answer with 404.
* **Connector API tokens.** Only Super Users see a site's stored token, in the site form and in API responses. Others who manage the site can leave the field empty to keep it, or enter a new one. To change the site URL or CMS type they have to enter the token along with it. The stored Akeeba Backup connection is forgotten when the URL, token or CMS type changes, and detected again.
* **Updated libraries.** PHPMailer (7.5.2), league/commonmark (2.12.1) and nette/utils (4.1.7) fix denial of service issues published by their maintainers. SVG images in e-mails are now declared as `image/svg+xml`.
* **Log in again.** Sessions opened before the upgrade end. From now on a password change also ends the account's other sessions. API tokens are not revoked by a password change; disable or delete them if someone else may know them.
* **Password rules** are the same everywhere a password is chosen: 12 to 256 characters, not too easy to guess and not a repetition of a few characters. Existing passwords keep working.
* **Site URL for account e-mails.** Password reset and user registration only send their e-mails once the URL of your installation (`live_site`) is configured. Super Users see a notice on the dashboard while it is missing.
* **Docker: database password.** There is no built-in default any more. Compose requires `MYSQL_PASSWORD` and the settings file must be passed to Compose itself: `docker compose --env-file .env.docker ...`. If you relied on the former built-in password, set it explicitly first, then rotate it.
* **Docker: administrator password.** A new installation needs an `ADMIN_PASSWORD` of 12+ characters which passes the strength check; `user:create` and `user:add` apply the same check. Existing installations do not need it.
* **Docker: configuration is kept.** `config/config.php` is created once. Restarts no longer reset settings, and changed `MYSQL_*` or `PANOPTICON_DB_*` variables are no longer copied into it. Use `config:set dbpass ...` (see `assets/Docker Build.md`).
* **Docker: your own CRON jobs** no longer receive the container variables automatically. Start them with `. /etc/panopticon-cron.env;`.
* **Docker: startup fails** (and Docker restarts the container) if the database cannot be reached or the configuration cannot be read.
* **Docker: failed database migration.** The container no longer starts if the database migration fails, or if tables or columns are still missing afterwards. The database user needs the `CREATE`, `ALTER`, `INDEX` and `REFERENCES` privileges for upgrades. With `restart: always` this shows as a restart loop; the container log names the cause. See `assets/Docker Build.md`, "Database migration and privileges".
* **Docker: before you upgrade, save your data.** Copy `log/`, `cache/db_backups/` and `cache/extension_install/` out of the old container; they are now named volumes, which start empty. Use the new Compose file. With Apache these files are lost when the old container is replaced. In environment mode without `PANOPTICON_SECRET`, save the secret from `tmp/secret.php` too. Steps: `assets/Docker Build.md`, "Upgrading the containers".
* **Docker, FrankenPHP image:** earlier images kept running their old program files after an image upgrade, because `/app/public` was a volume. It no longer is; the program always comes from the image, and the container refuses to start if a volume or bind mount replaces it.

---

The notes below are those of the upstream release this fork is based on.

> [!IMPORTANT]
> **This is a security release. Please update as soon as possible.**

> [!NOTE]
> After upgrading, each site's Scheduled Update Summary email may be sent once more, even if its updates have not changed. The summary now includes the security level of extension updates, so Panopticon considers it different from the one it last sent. This happens only once.

## Highlights

**Security fixes.** Earlier versions let users who can log into your Panopticon do things they should not be able to. The most serious issues are:

* Any logged-in user could change another user’s password, email, and name, including a Superuser’s.
* Extension installation accepted any file. On some web servers an uploaded PHP file could then be run.
* Site administrators could read and delete any file on the server through the JSON API.

This version also fixes several ways to reach or change sites and scheduled tasks without permission, and updates PHPMailer and the library used for Web Push notifications, both of which had security fixes of their own.

**New permissions.** The old privileges are replaced by Superusers, Self-serve users, and user groups with a Viewer or Manager role. Your users and groups are converted when you upgrade. Some people may end up with different access than before: Superusers get a notice on the Dashboard listing who, so please review it. See [Permissions in Panopticon 2.6.0](https://github.com/getpanopticon/panopticon/wiki/Permissions-in-Panopticon-2.6.0). [gh-1131]

**If you have ever deleted a user group,** check the groups of each of your users. The user edit page may have saved the wrong ones, giving them access they should not have. [gh-1130]

**If you have custom code in `user_code`, plugins, or command line scripts,** check them after upgrading:

* The old permission names (`panopticon.view`, `.run`, `.admin`, `.addown`, `.editown`) no longer grant anything, and `group:add` takes `--role` instead of `--privilege`.
* Guzzle 8 and PHPMailer 7 may require changes to code which makes HTTP requests, or extends the mailer.
* HTTPS connections made by Panopticon, e.g. to your sites, now require TLS 1.2 or later. This applies even if you have no custom code.

**Security levels of Joomla! extension updates.** Joomla! 5.4.9 and later, and Joomla! 6.2 and later, let developers mark an extension update as a security release, with a level of Low, Medium, High, or Critical. Panopticon now shows that level wherever it lists extension updates, and turns the Sites Overview updates badge red when any of them is a security release. It sends a dedicated “Security Update Found” email and push notification, filters the Extension Updates and Extensions pages by security level, and states the level in Site Reports, the Scheduled Update Summary, and the MCP server. The new Security Update Override setting installs security releases at or above a chosen level automatically, overriding the update preference, “Do nothing” included. Sites need version 1.2.2 or later of the Panopticon Connector for Joomla! to report security levels. [gh-1120]

**Expiry warnings and summaries.** SSL/TLS certificate expiry warnings were never sent on MariaDB, and domain name expiry warnings were never sent at all. Monthly Site Action Summary emails were always empty. All of these work again. [gh-1117] [gh-1119]

## This is the last release

2.6.0 is the final update to Panopticon, ever. 

I am discontinuing Akeeba Panopticon effective immediately, and I am archiving its repositories. Any emails about it will go unanswered. Any tickets about it will be closed without a reply.

AI-led issue discovery has made development a frantic race with the finish line moving away the further and faster you go. I have been trying my best to keep up with it for the past six months. I have worked myself ragged, pulling 16 hour days, and working over the weekends. I hoped this would get better. It only got worse. This pace is completely unsustainable. It has had an adverse effect on my physical and mental health. I had to put a stop to it.

Before you ask, no, making this a for-a-fee software would not solve anything either. Doing so would bind me to the draconian EU CRA compliance rules which come in full effect on 11 December 2027. This would require even more time spent on it due to the substantial compliance requirements, and I doubt it would stop the influx of AI-generated issues. Worse yet, any exploitable vulnerabilities would trigger the free security updates provision of the EU CRA which would give a disincentive to users considering the purchase of a subscription on the grounds that software this complex will most definitely have vulnerabilities every so often – and they'd probably be right. I would end up worse than I am now, with a lot more bureaucracy, and the threat of crippling fines over my head as well.

The only honest thing I can do is discontinue the software I do not make a living from – even more so when it requires a substantial and ongoing time investment, like Panopticon does.

Thank you for your support all these years.