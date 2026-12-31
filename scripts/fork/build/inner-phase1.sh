#!/bin/sh
# Fetch locked dependencies. Application and dependency hooks are disabled.
set -eu
cd /build/src
. scripts/fork/build/check-build-config.sh
test -f composer.lock
test -f package-lock.json
export COMPOSER_HOME=/build/composer-home COMPOSER_CACHE_DIR=/build/composer-cache COMPOSER_ALLOW_SUPERUSER=1
export NPM_CONFIG_CACHE=/build/npm-cache
composer install --no-dev --no-autoloader --no-scripts --no-plugins --no-interaction --no-progress --prefer-dist
npm ci --ignore-scripts --no-audit --no-fund
