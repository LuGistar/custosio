#!/bin/sh
# PHASE 2 (inside the throw-away container, WITHOUT network = docker --network none):
# Build assets from installed dependencies and assemble the ZIP.
# Arguments: VERSION EPOCH
set -eu
VERSION="$1"
EPOCH="$2"
cd /build/src
export TZ=UTC COMPOSER_HOME=/build/composer-home COMPOSER_CACHE_DIR=/build/composer-cache COMPOSER_ALLOW_SUPERUSER=1
export COMPOSER_DISABLE_NETWORK=1 NPM_CONFIG_OFFLINE=true
. scripts/fork/build/check-build-config.sh

# Egress probe: this phase must have no network. Fail closed if a connection or name lookup succeeds.
php -r '
$s = @stream_socket_client("tcp://1.1.1.1:443", $e, $m, 3);
if ($s) { fwrite(STDERR, "EGRESS-OPEN: tcp\n"); exit(3); }
$ip = gethostbyname("example.com");
if ($ip !== "example.com") { fwrite(STDERR, "EGRESS-OPEN: dns $ip\n"); exit(3); }
echo "egress probe: blocked (tcp and dns)\n";
'

# The tracked languages/*.ini must equal what assets/po_to_ini.php generates from the .po files (running
# `php assets/po_to_ini.php --all` regenerates them). Fail closed if they are stale.
mkdir -p /tmp/lc/assets /tmp/lc/languages /tmp/lc/src/Helper
cp assets/po_to_ini.php /tmp/lc/assets/
cp src/Helper/LanguageTools.php /tmp/lc/src/Helper/
cp languages/*.po languages/en-GB.ini /tmp/lc/languages/
(cd /tmp/lc && php assets/po_to_ini.php --all >/dev/null)
stale=0
for f in languages/*.ini; do
	cmp -s "$f" "/tmp/lc/$f" || { echo "STALE language file: $f" >&2; stale=1; }
done
for f in /tmp/lc/languages/*.ini; do
	test -f "languages/${f##*/}" || { echo "MISSING language file: ${f##*/}" >&2; stale=1; }
done
[ "$stale" = 0 ] || exit 4
echo "language check: .ini files match the .po files"

composer --no-plugins dump-autoload --no-dev --no-scripts --no-interaction
# Dart Sass is outside the pinned package toolchain. Require the committed CSS and maps.
for source in media/scss/*.scss; do
	name="${source##*/}"
	case "$name" in _*) continue ;; esac
	test -s "media/css/${name%.scss}.min.css"
	test -s "media/css/${name%.scss}.min.css.map"
done
PANOPTICON_PACKAGE_BUILD=1 composer --no-plugins run-script fork-package-assets --no-interaction
cmp package-lock.json vendor/composer/package-lock.json
test ! -e vendor/phpunit
test ! -e config.php
test ! -L config.php
test ! -e config/config.php
test ! -L config/config.php
mkdir /build/out
php scripts/fork/build/package-zip.php --src=/build/src --rules=scripts/fork/build/package-rules.txt \
	--version="$VERSION" --epoch="$EPOCH" --out="/build/out/panopticon-$VERSION.zip" \
	--list="/build/out/panopticon-$VERSION.filelist.txt" --manifest="/build/out/panopticon-$VERSION.manifest.txt"
