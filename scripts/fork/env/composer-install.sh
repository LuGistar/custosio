#!/usr/bin/env bash
# Copies the working tree (without .git, vendor, node_modules, config, env files) into the work volume and
# runs "composer install". PHASE 1 of the environment: network is needed ONLY for the dependency download
# (Composer/npm registries, read-only, no credentials). All test runs afterwards use the internal network.
# Default is --no-scripts. With --with-scripts the Composer post-install scripts run (npm install,
# copyNodeDependencies, minifyJs, sass, makeVersionPhp -> version.php, ...). They run in the throw-away
# container which has NO config.php/.env*: the .env.test is written only AFTER the install, and
# PANOPTICON_ENVIRONMENT is unset here, so schemaUpdate() finds no configuration and returns without
# touching any database. npm lifecycle scripts of third-party packages are disabled (supply chain).
source "$(dirname "$0")/_common.sh"
SCRIPTS_FLAG="--no-scripts"
[ "${1:-}" = "--with-scripts" ] && SCRIPTS_FLAG=""
docker volume create "$WORK_VOLUME" >/dev/null
# Refresh the source copy (read-only mount); keep vendor/ and node_modules/ in the volume for incremental installs.
docker run --rm -v "$WORK_VOLUME:/work" -v "$HOST_REPO:/src:ro" "$IMAGE" \
  rsync -a --delete \
    --exclude=/.git --exclude=/vendor --exclude=/node_modules --exclude=/config.php --exclude=/config/ \
    --exclude='/.env*' --exclude=/.phpunit.cache --exclude=/version.php \
    --exclude=/user_code/cacert.pem \
    /src/ /work/
# rsync excludes /.env* (so --delete keeps them): a .env.test left over from an earlier run would let schemaUpdate()
# find a configuration. Remove any .env* in OUR work volume before phase 1 (only inside the volume, never on the host).
docker run --rm -v "$WORK_VOLUME:/work" "$IMAGE" sh -c 'rm -f /work/.env /work/.env.*'
docker run --rm -e NPM_CONFIG_IGNORE_SCRIPTS=true -e NPM_CONFIG_AUDIT=false -e NPM_CONFIG_FUND=false \
  -v "$WORK_VOLUME:/work" -w /work "$IMAGE" \
  composer install $SCRIPTS_FLAG --no-progress --prefer-dist
# Throw-away test settings, written only inside the volume (matches docker-compose.yml).
docker run --rm -v "$WORK_VOLUME:/work" "$IMAGE" sh -c 'cat > /work/.env.test <<EOT
PANOPTICON_DBDRIVER=mysqli
PANOPTICON_DBHOST=db
PANOPTICON_DBPORT=3306
PANOPTICON_DBUSER=panopticon_test
PANOPTICON_DBPASS=throwaway-test-pw
PANOPTICON_DBNAME=panopticon_test
PANOPTICON_PREFIX=pnptctest_
PANOPTICON_DBENCRYPTION=false
PANOPTICON_SECRET=throwaway-secret-not-for-prod
EOT'
