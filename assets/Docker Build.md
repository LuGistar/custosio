# Docker Build & manual GHCR Release Instructions

> **Original project document.** The image names and publishing steps below belong to Akeeba Panopticon, not to this
> fork. Do not push to them. This fork publishes no image yet.

> [!IMPORTANT]
> Docker images are built and published to GitHub Container Repository (GHCR) automatically when we tag a new release. This is taken care of by the `.github/workflows/docker.yml` file.
> 
> The instructions below are only meant to be used when building the image locally (e.g. for development reasons), or if the workflow breaks for any reason and a manual release of the Docker image is necessary. 

> [!NOTE]
> The image is `ghcr.io/getpanopticon/panopticon`. Up to version 2.5.0 it was also published as `ghcr.io/akeeba/panopticon`, from before the repository moved to the `getpanopticon` organisation. That name gets no new versions: the workflow's `GITHUB_TOKEN` cannot write to another organisation's package.

## Prerequisites

### 1. Docker with Buildx

Buildx is required for multi-architecture builds (`linux/amd64` + `linux/arm64`).

```bash
# Verify Docker is installed and running
docker version

# Verify buildx is available (included in Docker Desktop ≥ 2.1 and Docker Engine ≥ 19.03)
docker buildx version
```

For manual GHCR releases we need multi-arch builds. Therefore, we must create a builder that can cross-compile:

```bash
docker buildx create --name panopticon-builder --use
docker buildx inspect --bootstrap
```

### 2. GitHub CLI (`gh`)

This step is only necessary if we are doing a manual GHCR release.

```bash
gh --version          # must be ≥ 2.x
gh auth status        # must show "Logged in to github.com"
```

If not logged in: `gh auth login`.

### 3. GHCR write access

This step is only necessary if we are doing a manual GHCR release.

Your GitHub account (or token) needs `write:packages` scope on `getpanopticon/panopticon`.

```bash
gh auth status --show-token 2>&1 | grep -i packages
# Expected output includes "write:packages"
```

If the scope is missing, re-authenticate:

```bash
gh auth login --scopes "write:packages,read:packages,repo"
```

### 4. Docker logged in to GHCR

This step is only necessary if we are doing a manual GHCR release.

```bash
echo $(gh auth token) | docker login ghcr.io -u $(gh api user --jq .login) --password-stdin
# Expected: "Login Succeeded"
```

### 5. Repository is clean and built

The `.dockerignore` excludes `node_modules/`, build artefacts, and dev files, but `vendor/` and `media/` (compiled assets) **must be present** because the image copies them in.

```bash
# From the repo root
composer install --no-dev --optimize-autoloader
# This also runs npm install, SCSS compilation, and JS transpilation
```

---

## Credentials and public files

* The images ship no default passwords. The Compose files require `MYSQL_PASSWORD`; pass the settings file to Compose
  itself (`docker compose --env-file .env.docker ...`, also for `down` and `logs`), because `env_file:` is not used for
  variable substitution.
* A **new** installation needs `ADMIN_USERNAME`, `ADMIN_EMAIL` and an `ADMIN_PASSWORD` of 12+ characters which passes
  the same strength check as the web interface. Otherwise the container exits with an error. `user:create` and
  `user:add` apply the same check.
* Once any Super User exists, the `ADMIN_*` variables are ignored (empty `ADMIN_PASSWORD` afterwards). Changing
  `ADMIN_USERNAME` no longer creates another account on restart; use `php cli/panopticon.php user:create` for that.
* The container also exits, to be restarted by Docker, if the database cannot be reached at startup.
* `PANOPTICON_USING_ENV` defaults to `0`: settings are kept in `config/config.php`. `PANOPTICON_CRON_JOBS` defaults to 1.
* The container no longer writes its variables to `/etc/environment`. Your own entries in the `panopticon` crontab
  which need `PANOPTICON_*`, `TZ` or (in environment mode) `MYSQL_*` variables must start with
  `. /etc/panopticon-cron.env;`.

### E-mail needs an SMTP server

The images contain no mail server, so the mailers `mail` (the default) and `sendmail` cannot send anything in a
container. Unless SMTP is already configured, set it up under System Configuration, Email, and send a test message.
Until then no e-mail is delivered, including password resets and notifications.

### The configuration file is created once

`config/config.php` is written on the first start only; restarts and upgrades keep it (settings, installation secret,
API tokens). Consequently, changing `MYSQL_PASSWORD`, `MYSQL_USER`, `MYSQL_DATABASE`, `PANOPTICON_DB_HOST` or
`PANOPTICON_DB_PREFIX` afterwards has **no effect** on an installation which uses the file (earlier images rewrote it on
every start). Change the file instead, with `config:set` and the keys `dbpass`, `dbuser`, `dbname`, `dbhost`, `prefix`.

While the container runs:

```bash
docker exec panopticon_php su panopticon -c 'php /var/www/html/cli/panopticon.php config:set dbpass "new password"'
```

If it does not start because the values are already wrong, run the command once without the entrypoint (FrankenPHP:
the path is `/app/public/cli/panopticon.php`):

```bash
docker compose --env-file .env.docker run --rm --entrypoint bash php -c \
  'useradd panopticon 2>/dev/null; su panopticon -c "php /var/www/html/cli/panopticon.php config:set dbpass \"new password\""'
```
* **Upgrading** an installation which relied on the former built-in database password: set `MYSQL_PASSWORD` to that
  same value first (changing the variable does not change the password stored in the database), then rotate it in
  MySQL and in your settings. Change the administrator password if it is still a default one.
* The web server only publishes the front controller, `media/`, web assets (CSS, JavaScript, images, fonts) in
  `user_code/`, `robots.txt`, `LICENSE.txt` and `.well-known/`.

---

## Upgrading the containers

The program is part of the image. To upgrade, run `up -d --build` (or pull the new image, then `up -d`); no volume of
the old program files is involved. To also get current Debian packages, run `build --no-cache` before `up -d` (see
[Base images](#base-images)). These directories are named volumes in the Compose files and survive the upgrade:

| Directory (below `/var/www/html`, FrankenPHP: `/app/public`) | Contents |
|---|---|
| `config/` | settings, installation secret |
| `user_code/` | your plugins, templates and settings |
| `log/` | log files |
| `cache/db_backups/` | database backups taken by Custosio |
| `cache/extension_install/` | uploaded extension packages waiting to be installed |

Everything else is replaced, including `tmp/` (all users have to log in again) and files which you added by hand
elsewhere, such as under `media/` or `templates/`. If you maintain your own Compose file, add the last three volumes.

The entrypoint refuses to start (`The program files ... do not belong to this image`) if a volume or bind mount on the
program directory keeps other program files. Remove that mount and recreate the container.

### Database migration and privileges

Every start of the container updates the database schema (`database:update`). The container **does not start** if that
fails, or if tables or columns are still missing afterwards. With `restart: always`, as in the shipped Compose files,
this shows as a restart loop. The cause is in the container log: `docker logs panopticon_php`.

The database user created by the shipped Compose files has all privileges on the Custosio database. If you restrict
them (e.g. with your own database server), upgrades need `CREATE`, `ALTER`, `INDEX` and `REFERENCES` in addition to
`SELECT`, `INSERT`, `UPDATE` and `DELETE`. The scheduled tasks also need `LOCK TABLES`. `DROP` is not needed for schema
updates. After granting a missing privilege, restart the container.

### Once: upgrading from an image without these volumes

Earlier images kept `log/` and `cache/` inside the container (Apache) or in an anonymous volume of the whole program
directory (FrankenPHP). Copy them **before** the upgrade, and copy them back afterwards (a directory which does not
exist yet makes `docker cp` report an error; skip it). Apache paths shown, use `/app/public` for FrankenPHP:

```bash
mkdir -p rescue/cache
docker cp panopticon_php:/var/www/html/log/. rescue/log
docker cp panopticon_php:/var/www/html/cache/db_backups/. rescue/cache/db_backups
docker cp panopticon_php:/var/www/html/cache/extension_install/. rescue/cache/extension_install

docker compose --env-file .env.docker up -d --build   # add -f docker-compose-frankenphp.yml for FrankenPHP

docker cp rescue/log/. panopticon_php:/var/www/html/log
docker cp rescue/cache/db_backups/. panopticon_php:/var/www/html/cache/db_backups
docker cp rescue/cache/extension_install/. panopticon_php:/var/www/html/cache/extension_install
docker restart panopticon_php                      # restores the file ownership
```

FrankenPHP only: if you upgraded without copying, the old anonymous volume still exists until you prune it. Find it with
`docker volume ls -qf dangling=true` and copy from it, e.g.
`docker run --rm -v <volume>:/old:ro -v "$PWD/rescue:/rescue" alpine cp -a /old/log /old/cache /rescue/`. With the Apache
image the files are gone with the old container.

`config/` and `user_code/` are already named volumes and need no action.

**Environment mode without `PANOPTICON_SECRET`:** the installation secret is then only stored in `tmp/secret.php`, which
does not survive recreating the container (API tokens stop working). Read it from the old container before the upgrade
(`docker exec panopticon_php cat /var/www/html/tmp/secret.php`) and set it as `PANOPTICON_SECRET`.

---

## Creating the Image

The `Dockerfile` at the repo root produces an Apache + PHP image. The base image, and with it the PHP version, is set at the top of the `Dockerfile`, in the `PHP_IMAGE` argument.

### Single-arch build (local, fast)

This is only meant to be used for local development and testing.

```bash
# From the repo root
docker build \
  --tag ghcr.io/getpanopticon/panopticon:latest \
  --tag ghcr.io/getpanopticon/panopticon:$(git describe --tags --abbrev=0) \
  .
```

Replace `$(git describe --tags --abbrev=0)` with the version tag manually if not on a tagged commit (e.g. `1.2.3`).

### Multi-arch build (amd64 + arm64, for release)

This is meant to be used for a manual GHCR release.

```bash
docker buildx build \
  --platform linux/amd64,linux/arm64 \
  --tag ghcr.io/getpanopticon/panopticon:latest \
  --tag ghcr.io/getpanopticon/panopticon:$(git describe --tags --abbrev=0) \
  --provenance false \
  .
  # Add --push here only when ready to release (see Deploying section)
```

`--provenance false` avoids a Docker manifest quirk that breaks `docker pull` for some clients when using Buildx without pushing.

### Base images

Both Dockerfiles pin their base image by digest, so rebuilding does **not** pick up a newer PHP release by itself. When
PHP or FrankenPHP publish security fixes, or the base image is rebuilt, update the digest (`docker pull <image:tag>`,
then `docker image inspect -f '{{index .RepoDigests 0}}' <image:tag>`) in `Dockerfile` (`PHP_IMAGE`) respectively
`frankenphp.Dockerfile` (`FROM`), including the version in the comment above it, then rebuild and test.

Debian package updates are installed while the image is built, but only if the build does not reuse its layer cache:

```bash
docker compose --env-file .env.docker build --no-cache   # or: docker build --no-cache ...
docker compose --env-file .env.docker up -d
```

`--pull` changes nothing for a base image pinned by digest.

For development only, e.g. to try another PHP version, override the Apache base image:

```bash
docker build --build-arg PHP_IMAGE=php:8.4-apache --tag custosio:php8.4 .
```

### What the images contain

Compilers, make and the Debian development packages are removed from the images, including those the base image ships.
The files of the base image nevertheless remain in its lower layers (and therefore in `docker save`), they are just not
part of the container's file system. The PHP build files of the base image stay: the headers (`/usr/local/include/php`),
the source archive (`/usr/src/php.tar.xz`), `phpize`, `php-config`, `pecl` and `docker-php-ext-install` (FrankenPHP
also `install-php-extensions`). An image scanner evaluates the container's file system only. It does not see PHP itself
or the PECL redis extension, which are built from source: check those against their own security announcements.

### Version of the image

Pass the version the image is to report, e.g. `--build-arg PANOPTICON_VERSION=3.0.0-beta.1` (with Compose: set
`PANOPTICON_VERSION` in the environment or in `.env.docker`). Accepted are `X.Y.Z`, `X.Y.Z-alpha.N`, `-beta.N`, `-rc.N`
and, for test images, `X.Y.Z-fork.N`; anything else fails the build. Without the argument the image reports `0.0.0-dev`.

---

## Testing the Image

### 1. Create the test directory structure

When doing a local test you typically don't want your test data to mix with your regular Custosio data. You can use the file `docker-compose.override.yml` (in the repo root) to bind `./docker-testing/` subdirectories as persistent data volumes instead of using named Docker volumes, making data easily inspectable and disposable.

```bash
mkdir -p docker-testing/user_code docker-testing/config docker-testing/db
```

The contents of the `docker-compose.override.yml` file are:

```yaml
services:
  php:
    volumes:
      - type: bind
        source: ./docker-testing/user_code
        target: /var/www/html/user_code
      - type: bind
        source: ./docker-testing/config
        target: /var/www/html/config
  mysql:
    volumes:
      - type: bind
        source: ./docker-testing/db
        target: /var/lib/mysql
```

### 2. Create `.env.docker`

The entrypoint reads this file. Create it from the distributed example:

```bash
cp .env.docker.dist .env.docker
```

Then edit `.env.docker` with at minimum the following settings:

```ini
# Database (must match what the mysql container uses)
MYSQL_DATABASE=panopticon
MYSQL_USER=panopticon
# REQUIRED: long and random, e.g. the output of `openssl rand -hex 24`
MYSQL_PASSWORD=
MYSQL_ROOT_PASSWORD=root

# Custosio bootstrap
PANOPTICON_DB_HOST=mysql
PANOPTICON_DB_PREFIX=pnptc_
PANOPTICON_USING_ENV=0

# Number of parallel task:run CRON workers
PANOPTICON_CRON_JOBS=2

# Admin account auto-created on first run
ADMIN_USERNAME=admin
# REQUIRED for a new installation: 12+ characters, hard to guess
ADMIN_PASSWORD=
ADMIN_NAME=Administrator
ADMIN_EMAIL=admin@example.com
```

### 3. Start the stack

```bash
# docker-compose.override.yml is automatically merged by docker compose
docker compose --env-file .env.docker up --build
```

Watch the logs until you see `Starting Apache` — the entrypoint has finished setup.

### 4. Verify

```bash
# Web UI
open http://localhost:4280

# CLI smoke test
docker exec panopticon_php php cli/panopticon.php list

# Check cron is running
docker exec panopticon_php crontab -u panopticon -l
```

### 5. Test an existing image (without rebuilding)

The Compose files build the image from the sources; the fork publishes no images. To run one you built or loaded
earlier, give the `php` service its name in a `docker-compose.override.yml`:

```yaml
services:
  php:
    image: my-panopticon:3.0.0-beta.1
    build: !reset null
```

Then:

```bash
docker compose --env-file .env.docker up
```

### 6. Tear down

```bash
docker compose down
rm -rf docker-testing/db docker-testing/config
```

---

## Deploying the Image to GHCR

This entire section is only relevant when doing a manual GHCR build.

### Tag conventions

| Tag | Meaning |
|---|---|
| `latest` | Most recent stable release |
| `1.2.3` | Exact version |
| `1.2` | Latest patch for minor series (optional) |

### Push a single-arch image (quick path)

```bash
VERSION=$(git describe --tags --abbrev=0)   # e.g. 1.2.3

docker build \
  --tag ghcr.io/getpanopticon/panopticon:${VERSION} \
  --tag ghcr.io/getpanopticon/panopticon:latest \
  .

docker push ghcr.io/getpanopticon/panopticon:${VERSION}
docker push ghcr.io/getpanopticon/panopticon:latest
```

### Push a multi-arch image (release path)

Buildx builds and pushes in one step. Use this for all public releases:

```bash
VERSION=$(git describe --tags --abbrev=0)

docker buildx build \
  --platform linux/amd64,linux/arm64 \
  --tag ghcr.io/getpanopticon/panopticon:${VERSION} \
  --tag ghcr.io/getpanopticon/panopticon:latest \
  --provenance false \
  --push \
  .
```

`--push` sends the multi-arch manifest directly to GHCR without loading it into the local Docker daemon.

### Verify the push

```bash
# Inspect the manifest
docker buildx imagetools inspect ghcr.io/getpanopticon/panopticon:latest

# Pull and run a quick sanity check
docker run --rm ghcr.io/getpanopticon/panopticon:latest php --version
```

### Make the package public (first time only)

> [!NOTE]
> Already done for `ghcr.io/getpanopticon/panopticon`. Only needed again if the image ever moves to a new name.

GHCR packages are private by default. To make it publicly pullable:

1. Go to `https://github.com/getpanopticon/panopticon/pkgs/container/panopticon`
2. Click **Package settings**
3. Under **Danger Zone**, change visibility to **Public**
