#!/usr/bin/env bash
# Upgrade test (B3: INS-02, INS-03, BKP-02): an installation of the 2.6.0 tag with existing data, upgraded to a fork
# package; failing upgrades; backup and restore. Lab only: internal Docker network, synthetic data, own resources.
#
#   run.sh --zip=<fork ZIP> --commit=<SHA of that package> --version=<target version> [--db=mariadb:11.4,mysql:8.0]
#          [--cases=zip,backup,failure,docker] [--log-dir=DIR] [--image=<fork Apache image, for "docker">]
#
# --db names the database server of the existing installation. The ZIP cases keep it; in "docker" a MySQL server is
# replaced by the one of the shipped Compose file.
# $PNPT_B3_PREFIX (default pnpt-u260) names every Docker project, volume and image the harness creates.
#
# The ZIP's build-info file (written by scripts/fork/build/package.sh) must sit next to it and name the commit.
# The old installation is built from the tag with its own lock files (network for the dependency download only) and
# cached in $PNPT_B3_CACHE. It is NOT the official 2.6.0 package.
# Exit: 0 all checks passed, 1 at least one FAIL, 2 usage or prerequisite.
set -uo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

die() { echo "upgrade: $*" >&2; exit 2; }
winpath() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
HERE=$(winpath "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")
REPO=$(git -C "$HERE" rev-parse --show-toplevel)

ZIP= COMMIT= VERSION= DBS=mariadb:11.4,mysql:8.0 CASES=zip,backup,failure,docker LOGDIR= IMAGE=
for a in "$@"; do case "$a" in
	--zip=*) ZIP=${a#*=} ;; --commit=*) COMMIT=${a#*=} ;; --version=*) VERSION=${a#*=} ;; --db=*) DBS=${a#*=} ;; --cases=*) CASES=${a#*=} ;;
	--log-dir=*) LOGDIR=${a#*=} ;; --image=*) IMAGE=${a#*=} ;; *) die "unknown argument $a" ;;
esac; done
[[ -f $ZIP && -n $COMMIT && $VERSION =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] ||
	die "--zip=<file>, --commit=<sha> and --version=<target version> are required"
ZIP=$(winpath "$(cd "$(dirname "$ZIP")" && pwd)/$(basename "$ZIP")")
SHA=$(git -C "$REPO" rev-parse --verify "$COMMIT^{commit}") || die "unknown commit"
INFO=${ZIP%.zip}.build-info.txt
grep -qx "commit: $SHA" "$INFO" || die "$INFO does not name commit $SHA"
grep -qx "version: $VERSION" "$INFO" || die "$INFO does not name version $VERSION"
grep -qx "sha256: $(sha256sum "$ZIP" | cut -d' ' -f1)" "$INFO" || die "ZIP does not match its build-info"
OLD_SHA=$(git -C "$REPO" rev-parse --verify '2.6.0^{commit}') || die "tag 2.6.0 missing"
IMAGE=${IMAGE:-panopticon-fork-prod-apache:acc${SHA:0:8}}
BUILD_IMAGE=${PANOPTICON_FORKBUILD_IMAGE:-panopticon-fork-dev:local}
CACHE=$(winpath "${PNPT_B3_CACHE:-${TMPDIR:-/tmp}/pnpt-b3-cache}")
LOGDIR=$(winpath "${LOGDIR:-$CACHE/logs/$SHA}")
mkdir -p "$CACHE" "$LOGDIR"
free_gb() { df -Pk "$HERE" /c 2>/dev/null | awk 'NR>1 {g=int($4/1048576); if (m=="" || g<m) m=g} END {print m}'; }
[ "$(free_gb)" -ge 8 ] || die "less than 8 GB free"
[ -n "$CASES" ] || die "--cases is empty"
for c in ${CASES//,/ }; do [[ $c =~ ^(zip|backup|failure|docker)$ ]] || die "unknown case $c"; done
PREFIX=${PNPT_B3_PREFIX:-pnpt-u260}
[[ $PREFIX =~ ^[a-z0-9][a-z0-9-]*$ ]] || die "bad PNPT_B3_PREFIX"

STAMP=$(date -u +%Y%m%dT%H%M%SZ)
SUMMARY=$LOGDIR/summary.$STAMP.txt
exec > >(tee "$LOGDIR/run.$STAMP.log") 2>&1
FAILS=0 CTX=- DBIMG=
note() { echo "$1 [$CTX] $2" | tee -a "$SUMMARY"; }
ok() { note PASS "$1"; }
ko() { FAILS=$((FAILS+1)); note FAIL "$1"; }
info() { note INFO "$1"; }
# expect <text> <command...>: PASS when the command succeeds
expect() { local t=$1; shift; if "$@"; then ok "$t"; else ko "$t"; fi; }
note INFO "target $VERSION, commit $SHA, zip $(basename "$ZIP"), old tag 2.6.0 = $OLD_SHA"

# ---------------------------------------------------------------------------------------------------- old release --
OLD_TAR=$CACHE/panopticon-2.6.0-tag-${OLD_SHA:0:8}.tar
build_old() {
	[ -s "$OLD_TAR" ] && return 0
	echo "==> building 2.6.0 from the tag (network: dependency download only)"
	local vol=$PREFIX-build-old objects
	objects=$(git -C "$REPO" rev-parse --path-format=absolute --git-path objects)
	docker volume rm "$vol" >/dev/null 2>&1
	docker run --rm --pull never --network none -v "$vol:/build" -v "$objects:/objects:ro" "$BUILD_IMAGE" sh -ec '
		mkdir /build/src; git init --quiet --template= /build/repository
		export GIT_DIR=/build/repository/.git GIT_INDEX_FILE=/build/index GIT_ALTERNATE_OBJECT_DIRECTORIES=/objects
		git read-tree "$1"; git checkout-index -a --prefix=/build/src/' sh "$OLD_SHA" || die "checkout failed"
	docker run --rm --pull never -v "$vol:/build" -w /build/src -e NPM_CONFIG_IGNORE_SCRIPTS=true \
		-e NPM_CONFIG_AUDIT=false -e NPM_CONFIG_FUND=false "$BUILD_IMAGE" \
		composer install --no-dev --no-progress --prefer-dist > "$LOGDIR/build-old.log" 2>&1 || die "composer failed, see build-old.log"
	docker run --rm --pull never --network none -v "$vol:/build:ro" -w /build/src "$BUILD_IMAGE" \
		tar --exclude=./node_modules --exclude=./config.php -cf - . > "$OLD_TAR.part" || die "tar failed"
	mv "$OLD_TAR.part" "$OLD_TAR"
	docker volume rm "$vol" >/dev/null
}

# ------------------------------------------------------------------------------------------------------------ lab --
P=$PREFIX-lab
export INSTALLTEST_PHP=8.4 INSTALLTEST_ZIP=$ZIP INSTALLTEST_DB_PLATFORM=
dc() { docker compose -p $P -f "$REPO/tests/Installation/docker/compose.yml" "$@"; }
# The application container and its web user; redefined for the Docker route
APP=/var/www/html
appx() { dc exec -T -u www-data php "$@"; }
appr() { dc exec -T php "$@"; }
appput() { dc cp "$1" "php:$2" >/dev/null 2>&1; }
dbx() { dc exec -T db "$@"; }
DBHOST=db
DBSVC=db WEBUSER=www-data OLDDB=pnptold
phplog_reset() { appr sh -c ': > /var/log/php/error.log; : > /var/log/apache2/error.log'; }
phplog_get() { appr sh -c 'cat /var/log/php/error.log /var/log/apache2/error.log'; }

sql() { dbx sh -c 'c=$(command -v mariadb || command -v mysql); exec "$c" -uroot -pinstalltest -N -B "$@"' sh "$@" 2>&1 | { grep -v 'Using a password' || true; }; }
dbdump() { dbx sh -c 'd=$(command -v mariadb-dump || command -v mysqldump); "$d" -uroot -pinstalltest --single-transaction --routines --triggers "$1" 2>/dev/null > "/tmp/$2.sql"' sh "$1" "$2"; }
dbload() { dbx sh -c 'c=$(command -v mariadb || command -v mysql); exec "$c" -uroot -pinstalltest "$1" < "$2"' sh "$1" "$2" 2>&1 | { grep -v 'Using a password' || true; }; return "${PIPESTATUS[0]}"; }
freshdb() { sql -e "DROP DATABASE IF EXISTS $1; CREATE DATABASE $1 DEFAULT CHARACTER SET utf8mb4"; }
clonedb() {
	dbdump "$1" clone && freshdb "$2" && dbload "$2" /tmp/clone.sql &&
		[ "$(sql -e "SELECT COUNT(*) FROM $2.pnptc_users")" = "$(sql -e "SELECT COUNT(*) FROM $1.pnptc_users")" ] || ko "copying database $1 to $2"
}
dbphp() { appx env "PNPT_DBHOST=$DBHOST" php /srv/b3/db.php "$@"; }
snap() { dbphp data "$1" > "$LOGDIR/$TAG.$2.json" || ko "snapshot $2"; }
# dbdiff <a> <b> [upgraded]: "upgraded" allows the rewrite of the trademark sign which every update makes
dbdiff() { MSYS_NO_PATHCONV=1 dc_diff "$LOGDIR/$TAG.$1.json" "$LOGDIR/$TAG.$2.json" "${3:-}"; }
# The callers take empty output as "equal", so a comparison which did not run must print something
dc_diff() {
	local rc
	appput "$1" /srv/a.json && appput "$2" /srv/b.json || { echo "DIFF ERROR: snapshot not copied"; return 2; }
	appr chmod 644 /srv/a.json /srv/b.json
	appx php /srv/b3/db.php diff /srv/a.json /srv/b.json ${3:-}; rc=$?
	[ $rc -le 1 ] || echo "DIFF ERROR: exit $rc"
	return $rc
}
cli() { local dir=$1; shift; appx php "$dir/cli/panopticon.php" "$@" 2>&1; }
# step <dir> <text> <command...>: CLI command which has to succeed
step() { local dir=$1 text=$2 out rc; shift 2; out=$(cli "$dir" "$@"); rc=$?; echo "\$ $* -> $rc"; echo "$out"; [ $rc = 0 ] || ko "$text: '$1' exit $rc"; return $rc; }

# Serve this folder
use() {
	appr sh -c '[ -L /var/www/html ] || rm -rf /var/www/html; ln -sfn "$1" /var/www/html
		for p in /proc/[0-9]*; do grep -qa "php-fpm: master" $p/cmdline 2>/dev/null && kill -USR2 ${p#/proc/}; done
		apache2ctl -k graceful >/dev/null 2>&1; sleep 3' sh "$1"
}

helpers() {
	appr mkdir -p /srv/b3
	appput "$HERE/." /srv/b3
	appput "$REPO/docker/fork-dev/stubs/fixtures" /srv/b3/fixtures
	appr sh -c 'chmod -R a+rX /srv/b3; chown "$1" /srv' sh $WEBUSER
	# Lab Apache with PHP-FPM drops the Authorization header otherwise; a real host passes it
	appr sh -c '[ -d /etc/apache2/conf-enabled ] && [ -f /etc/apache2/sites-enabled/installtest.conf ] &&
		echo "SetEnvIf Authorization \"(.*)\" HTTP_AUTHORIZATION=\$1" > /etc/apache2/conf-enabled/pnpt-auth.conf && apache2ctl -k graceful >/dev/null 2>&1; true'
}
stubs() {
	appr sh -c ': > /srv/stub-http.log; : > /srv/mail.log; chmod 666 /srv/stub-http.log /srv/mail.log'
	dc exec -d -u $WEBUSER php php -S 0.0.0.0:8081 /srv/b3/stub.php
	dc exec -d -u $WEBUSER php php /srv/b3/stub.php smtp /srv/mail.log
	# https://endoflife.date, which the site pages ask; the lab has no egress
	appr sh -c 'set -e; cd /tmp
		openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj /CN=endoflife.date -addext subjectAltName=DNS:endoflife.date -keyout eol.key -out eol.crt 2>/dev/null
		cat eol.crt eol.key > eol.pem; cp eol.crt /usr/local/share/ca-certificates/pnpt-eol.crt; update-ca-certificates >/dev/null 2>&1
		grep -q endoflife.date /etc/hosts || echo "127.0.0.1 endoflife.date" >> /etc/hosts'
	dc exec -d php php /srv/b3/stub.php endoflife /tmp/eol.pem /srv/b3/fixtures
	sleep 2
}

# ----------------------------------------------------------------------------------------------- existing data --
ADMIN_PW='Old-Admin pässword 7!x' WEAK_PW='abc123' STRONG_PW='9#vQ-tr4il-Mx_ünï "q" 2!' MFA_PW='Old-Mfa-Passw0rd-91!'
# seed <installation dir>: everything through the old version's own CLI, models and web forms
seed() {
	local d=$1 spec u
	for spec in "live_site http://localhost" "session_timeout 777" "timezone Europe/Vienna" "log_level debug" \
		"mail_online true" "mailer smtp" "smtphost 127.0.0.1" "smtpport 2525" "mailfrom panopticon@example.invalid"; do
		step $d seed config:set ${spec%% *} "${spec#* }" >/dev/null
	done
	step $d seed user:create --username=admin "--password=$ADMIN_PW" --email=admin@example.invalid --name=Admin >/dev/null
	step $d seed user:add --username=weak "--password=$WEAK_PW" --email=weak@example.invalid --name="Weak Ünï" >/dev/null
	step $d seed user:add --username=strong "--password=$STRONG_PW" --email=strong@example.invalid --name=Strong >/dev/null
	step $d seed user:add --username=mfa "--password=$MFA_PW" --email=mfa@example.invalid --name=Mfa >/dev/null
	step $d seed group:add --title=Viewers --role=viewer >/dev/null
	step $d seed group:add --title=Managers --role=manager >/dev/null
	step $d seed config:tasks:install >/dev/null
	printf '{"passwords":{"admin":%s,"weak":%s,"strong":%s,"mfa":%s}}' "$(json "$ADMIN_PW")" "$(json "$WEAK_PW")" \
		"$(json "$STRONG_PW")" "$(json "$MFA_PW")" > "$LOGDIR/$TAG.facts.json"
	appput "$LOGDIR/$TAG.facts.json" /srv/facts.json; appr chmod 666 /srv/facts.json
	appx mkdir -p $d/user_code/Plugin $d/user_code/ViewTemplates/Mailtemplates
	appput "$HERE/plugin/Pnptnote" $d/user_code/Plugin/Pnptnote
	appr sh -c 'echo "<p>custom override [SITE_NAME]</p>" > "$1/user_code/ViewTemplates/Mailtemplates/pnpt.blade.php"; chown -R --reference="$1/index.php" "$1/user_code"' sh $d
	appx php /srv/b3/seed.php $d /srv/facts.json || ko "seed.php failed"
	local out id
	step $d seed site:add http://127.0.0.1:8081/joomla/api --name='Connected Joomla site' \
		--token="$(printf 'sha256:1:pnpt-connected-site-token' | base64)" >/dev/null
	id=$(sql -e "SELECT id FROM $OLDDB.pnptc_sites WHERE name='Connected Joomla site'")
	appx php -r '$f="/srv/facts.json"; $j=json_decode(file_get_contents($f),true); $j["sites"]["connected"]=["id"=>(int)$argv[1],"name"=>"Connected Joomla site"]; file_put_contents($f,json_encode($j));' "$id"
	appx php /srv/b3/assign.php $d /srv/facts.json || ko "assigning the connected site to its group failed"
	for u in admin weak; do
		local t; t=$(cli $d token:create --username=$u --name="token of $u" | tr -d '\r' | tail -n 1)
		appx php -r '$f="/srv/facts.json"; $j=json_decode(file_get_contents($f),true); $j["tokens"][$argv[1]]=$argv[2]; file_put_contents($f,json_encode($j));' "$u" "$t"
	done
	step $d seed backup:schedule:add --site-id=1 --cron='0 3 * * *' >/dev/null
	step $d seed scanner:schedule:add --site-id=2 --cron='0 4 * * 1' >/dev/null
	step $d seed mailtemplate:set --type=joomlaupdate_found --language=en-GB --subject='PNPT custom [SITE_NAME]' \
		--html='<p>PNPT own template [SITE_NAME] [NEW_VERSION] 😀</p>' >/dev/null
	step $d seed mailtemplate:set --type=pnpt_custom --language=de-DE --subject='Eigene "Vorlage"' --html=$'<p>Zeile 1\nZeile 2 \\ Ü</p>' >/dev/null
	# Neither has a CLI command: one row each, so that keeping them is shown and not just an empty table
	sql -e "INSERT INTO $OLDDB.pnptc_passkeys (id, user_id, label, credential) VALUES ('pnpt-credential', 'pnpt-handle', 'PNPT key ü', '{\"pnpt\":1}');
		INSERT INTO $OLDDB.pnptc_audit_log (occurred_on, user_id, ip, action, target_type, target_id, details)
		SELECT '2026-01-02 03:04:05', id, 'AAAA', 'pnpt.seeded', 'site', 1, '{\"pnpt\":\"ü\"}' FROM $OLDDB.pnptc_users WHERE username = 'admin'"
	expect "seed: a passkey and an audit entry exist" test "$(sql -e "SELECT CONCAT((SELECT COUNT(*) FROM $OLDDB.pnptc_passkeys WHERE id = 'pnpt-credential'), (SELECT COUNT(*) FROM $OLDDB.pnptc_audit_log WHERE action = 'pnpt.seeded'))")" = 11
}
json() { local s=${1//\\/\\\\}; printf '"%s"' "${s//\"/\\\"}"; }
websave() { appx php /srv/b3/check.php websave /srv/facts.json "$1"; }
note_value() { sql -e "SELECT config FROM $1.pnptc_sites WHERE id=1" | grep -o 'pnptvalue-[a-z0-9]*' | head -n 1; }

# The connected site: the stored token and URL still work, new data arrives
connected() {
	local label=$1 d=$2 db=$3 new out id log
	id=$(sql -e "SELECT id FROM $db.pnptc_sites WHERE name='Connected Joomla site'")
	new=5.2.$((RANDOM % 800 + 100))
	appr sh -c 'echo "$1" > /srv/joomla-version; chmod 644 /srv/joomla-version; : > /srv/stub-http.log' sh $new
	out=$(cli $d site:info:refresh --force --id=$id); echo "$out"
	out=$(cli $d site:extensions:refresh --force --id=$id); echo "$out"
	log=$(appr cat /srv/stub-http.log); echo "$log"
	expect "$label: connected site accepts the stored token (core and extensions)" \
		test "$(grep -c '^ACCEPTED .*/panopticon/core/update' <<<"$log")" -ge 1 -a "$(grep -c '^ACCEPTED .*/panopticon/extensions' <<<"$log")" -ge 1
	expect "$label: connected site data is refreshed ($new)" test \
		"$(sql -e "SELECT JSON_UNQUOTE(JSON_EXTRACT(config,'\$.core.current.version')) FROM $db.pnptc_sites WHERE id=$id")" = $new
	expect "$label: connected site keeps URL and token" test "$(sql -e "SELECT CONCAT(url,' ',JSON_UNQUOTE(JSON_EXTRACT(config,'\$.config.apiKey'))) FROM $db.pnptc_sites WHERE id=$id")" \
		= "http://127.0.0.1:8081/joomla/api $(printf 'sha256:1:pnpt-connected-site-token' | base64)"
}

# functional <label> <installation dir> <database> [old]: logins, MFA, permissions, API, redirect, task run.
# "old" says that the code under test is 2.6.0, which answers refused pages with 500 and logs warnings of its own.
functional() {
	local label=$1 d=$2 db=$3 code=${4:-} out rc i
	phplog_reset
	out=$(appx php -d display_errors=stderr -d error_reporting=-1 /srv/b3/check.php login /srv/facts.json "$code" 2>&1); rc=$?
	echo "$out"
	echo "$out" | grep '^FAIL' | while read -r line; do note FAIL "$label: ${line#FAIL }"; done
	if [ $rc = 0 ]; then ok "$label: logins, MFA, permissions, API ($(echo "$out" | grep -c '^PASS') checks)"; else FAILS=$((FAILS+1)); [[ $out == *FAIL* ]] || note FAIL "$label: check.php exit $rc"; fi

	connected "$label" $d $db
	appr sh -c ': > /srv/stub-http.log'
	out=$(cli $d site:info:refresh --force --id="$(sql -e "SELECT id FROM $db.pnptc_sites WHERE name='Redirecting site'")")
	echo "$out"; appr cat /srv/stub-http.log
	info "$label: redirecting site: $(appr sh -c 'cut -d" " -f2- /srv/stub-http.log | tr "\n" ";"')"
	info "$label: redirecting site, stored error: $(sql -e "SELECT JSON_UNQUOTE(JSON_EXTRACT(config,'\$.core.lastErrorMessage')) FROM $db.pnptc_sites WHERE name='Redirecting site'" | head -c 300)"

	appr sh -c ': > /srv/mail.log'
	for i in $(seq 1 60); do
		cli $d task:run > "$LOGDIR/$TAG.taskrun.log"; rc=$?
		grep -q 'no pending tasks' "$LOGDIR/$TAG.taskrun.log" && sleep 3
		[ $rc = 0 ] || { echo "task:run exit $rc"; cat "$LOGDIR/$TAG.taskrun.log"; break; }
		appr grep -q PNPTQUEUED /srv/mail.log && break
	done
	expect "$label: task:run processes the e-mail queued before (own template)" appr sh -c 'grep -q "PNPT own template PNPTQUEUED" /srv/mail.log || grep -q "PNPT custom PNPTQUEUED\|PNPT_own" /srv/mail.log'
	expect "$label: mail queue is empty" test "$(sql -e "SELECT COUNT(*) FROM $db.pnptc_queue WHERE item LIKE '%PNPTQUEUED%'")" = 0
	phplog_get > "$LOGDIR/$TAG.$label.php.log"
	# Counter-check: the refused pages above must show up, otherwise "no errors" says nothing
	if [ "$code" != old ]; then
		expect "$label: the log receives PHP messages" grep -qE 'Exception\\{1,2}AccessDenied' "$LOGDIR/$TAG.$label.php.log"
	fi
	# AccessDenied comes from the refused pages which check.php opens on purpose; Apache writes the backslash doubled
	local bad; bad=$(grep -E 'PHP (Fatal|Parse|Warning)|Uncaught' "$LOGDIR/$TAG.$label.php.log" | grep -vcE 'Exception\\{1,2}AccessDenied')
	if [ "$code" = old ]; then info "$label: PHP errors in the log of 2.6.0: $bad"
	else expect "$label: no PHP fatal errors or warnings in the logs ($bad)" test "$bad" = 0; fi
	info "$label: PHP notices/deprecations: $(grep -cE 'PHP (Notice|Deprecated)' "$LOGDIR/$TAG.$label.php.log")"
}

# A new folder with the package and the files the instructions name, taken from the old folder; own database
newfolder() {
	local dir=$1 db=$2
	appr sh -c 'set -e; rm -rf "$1"; mkdir "$1"; unzip -q /lab/panopticon.zip -d "$1"; chown -R www-data:www-data "$1"' sh $dir
	[ -z "$db" ] && return 0
	appx sh -c 'set -e; cd /srv/old; for f in config.php .htaccess user_code log cache/db_backups cache/extension_install tmp/secret.php; do
		[ -e "$f" ] || { echo "not present in the old installation: $f"; continue; }; mkdir -p "$1/$(dirname "$f")"; rm -rf "$1/$f"; cp -a "$f" "$1/$f"; done
		sed -i "s/pnptold/$2/" "$1/config.php"' sh $dir $db
}

# Old installation with data, plus the golden copy (full database dump and folder) every case starts from
prepare_old() {
	sql -e "CREATE USER IF NOT EXISTS 'pnpt'@'%' IDENTIFIED BY 'pnpt-lab-pw'; GRANT ALL ON \`pnpt%\`.* TO 'pnpt'@'%'"
	freshdb pnptold
	appr sh -c 'set -e; rm -rf /srv/old; mkdir /srv/old; tar --warning=no-timestamp -C /srv/old -xf /srv/old-release.tar
		cd /srv/old; chown -R www-data:www-data .' || die "old installation not unpacked"
	use /srv/old
	step /srv/old install config:create --driver mysqli --host db --user pnpt --password pnpt-lab-pw --name pnptold --prefix pnptc_ >/dev/null
	step /srv/old install database:update >/dev/null
	step /srv/old install config:set finished_setup true >/dev/null
	seed /srv/old
	appx sh -c 'cd /srv/old; mkdir -p cache/extension_install cache/db_backups; printf "# pnpt-own-htaccess\n" > .htaccess; echo PNPTDATA > log/pnpt-keep.log; echo PNPTDATA > cache/extension_install/pnpt.zip; echo PNPTDATA > cache/db_backups/pnpt-own.txt'
	websave pnptvalue-old || ko "saving a site with the custom field in 2.6.0"
	expect "old: custom user_code field stored" test "$(note_value pnptold)" = pnptvalue-old
	dbdump pnptold golden
	appr sh -c 'tar -C /srv/old -cf /srv/golden.tar .'
	snap pnptold golden
}
reset_old() {
	freshdb pnptold; dbload pnptold /tmp/golden.sql || ko "golden dump does not load"
	appr sh -c 'rm -rf /srv/old; mkdir /srv/old; tar --warning=no-timestamp -C /srv/old -xf /srv/golden.tar; chown -R www-data:www-data /srv/old'
}
upgrade() { # <dir> <label>
	local rc1 rc2 out
	out=$(cli $1 database:update); rc1=$?; echo "$out"
	expect "$2: database:update exit 0 (got $rc1)" test $rc1 = 0
	out=$(cli $1 selfupdate:cleanup); rc2=$?; echo "$out"
	expect "$2: selfupdate:cleanup exit 0 (got $rc2)" test $rc2 = 0
}
# data_kept <label> <snapshot before> <snapshot after> [upgraded|""]: only the documented changes
data_kept() {
	local out unexpected
	out=$(dbdiff $2 $3 "${4-upgraded}" | tr -d '\r')
	echo "$out" > "$LOGDIR/$TAG.diff-$2-$3.txt"
	unexpected=$(echo "$out" | grep -v -e '^mailtemplates added ' -e '^tasks removed .*"type":"usagestats"' -e '^akeeba_common removed stats_' \
		-e '^akeeba_common added tasks.paused {"key":"tasks.paused","value":"0"}' -e '^$')
	info "$1: expected changes: $(echo "$out" | grep -c '^mailtemplates added ') mail templates added, $(echo "$out" | grep -c '^tasks removed .*usagestats') usagestats task removed"
	if [ -z "$unexpected" ]; then ok "$1: all data unchanged otherwise"; else ko "$1: data differs ($(echo "$unexpected" | wc -l) lines, $TAG.diff-$2-$3.txt)"; echo "$unexpected" | head -n 30; fi
}

# ------------------------------------------------------------------------------ settings, session, sender name --
# The upgrade must leave config.php as it was, apart from the database name of the copy
settings_kept() { # <label> <dir>
	expect "$1: config.php is unchanged (all settings)" appx sh -c 'sed "s/pnptup/pnptold/" "$1/config.php" | diff - /srv/old/config.php' sh $2
}
session_save() {
	expect "session: a session of 2.6.0 is open and usable" appx php /srv/b3/check.php session-save /srv/facts.json
	expect "session: the saved cookies alone reach that session" appx php /srv/b3/check.php session-alive /srv/facts.json
}
session_ended() {
	expect "session ($1): the session opened in 2.6.0 has ended, a new login is needed" appx php /srv/b3/check.php session-ended /srv/facts.json
}
# Sender name of a real message, for the four states a stored setting can be in
sender() { # <version label> <dir>
	local label=$1 d=$2 state from
	appx cp $d/config.php /srv/config.keep
	info "sender $label: stored in config.php as seeded: $(appx sh -c 'grep -F "\$fromname" "$1/config.php" || echo "no line"' sh $d | tr -s ' \t' ' ')"
	for state in as-seeded stored-default own not-stored; do
		appx cp /srv/config.keep $d/config.php
		case $state in
			stored-default) step $d "sender $label" config:set fromname Panopticon >/dev/null ;;
			own) step $d "sender $label" config:set fromname "PNPT Sender" >/dev/null ;;
			not-stored) appx sed -i '/\$fromname *=/d' $d/config.php ;;
		esac
		from=$(send_one $d)
		info "sender $label, $state: $from"
		case $state in
			own) expect "sender $label: an own name is used" grep -q 'PNPT Sender' <<<"$from" ;;
			not-stored) if [[ $label == 2.6.0 ]]; then
					expect "sender 2.6.0: without a stored value the message has no sender name" test "$from" = "From: panopticon@example.invalid"
				else
					expect "sender $label: without a stored value the default name is used" grep -q '^From: Custosio <' <<<"$from"
				fi ;;
			*) expect "sender $label, $state: the name stays Panopticon" grep -q 'Panopticon' <<<"$from" ;;
		esac
	done
	appx cp /srv/config.keep $d/config.php
}
# Queue one message, run the tasks until the SMTP sink has it, print its From header
send_one() { # <dir>
	local i
	appr sh -c ': > /srv/mail.log'
	appx php /srv/b3/mail.php $1 /srv/facts.json >&2
	for i in $(seq 1 60); do
		cli $1 task:run >/dev/null
		appr grep -q PNPTFROM /srv/mail.log && break
		sleep 2
	done
	appr grep -m1 '^From:' /srv/mail.log | tr -d '\r'
}

# ------------------------------------------------------------------------------------------------------ ZIP way --
case_zip() {
	CTX="zip $DBIMG"
	reset_old; use /srv/old
	info "--- baseline: the same checks on 2.6.0 before the upgrade"
	functional baseline-260 /srv/old pnptold old
	sender 2.6.0 /srv/old
	reset_old
	use /srv/old; session_save
	clonedb pnptold pnptup
	newfolder /srv/new pnptup; use /srv/new
	upgrade /srv/new upgrade
	session_ended "new folder"
	settings_kept upgrade /srv/new
	expect "installed version is $VERSION" appr grep -q "AKEEBA_PANOPTICON_VERSION *= *'${VERSION//./\\.}'" /srv/new/version.php
	snap pnptup up
	data_kept upgrade golden up
	step /srv/new "second run" database:update >/dev/null
	snap pnptup up2
	local out; out=$(dbdiff up up2)
	if [ -z "$out" ]; then ok "a second database:update changes nothing"; else ko "second database:update changes data: $(echo "$out" | head -n 3)"; fi

	freshdb pnptfresh; newfolder /srv/fresh ""
	step /srv/fresh fresh config:create --driver mysqli --host db --user pnpt --password pnpt-lab-pw --name pnptfresh --prefix pnptc_ >/dev/null
	step /srv/fresh fresh database:update >/dev/null
	dbphp schema pnptfresh > "$LOGDIR/$TAG.schema-fresh.json"; dbphp schema pnptup > "$LOGDIR/$TAG.schema-up.json"
	out=$(dbdiff schema-fresh schema-up)
	echo "$out" > "$LOGDIR/$TAG.schema-diff.txt"
	if [ -z "$out" ]; then ok "schema after the upgrade equals a new installation"; else ko "schema differs from a new installation ($TAG.schema-diff.txt)"; echo "$out" | head -n 20; fi
	local q="SELECT CONCAT(type,':',language) FROM %s.pnptc_mailtemplates ORDER BY 1"
	out=$(comm -23 <(sql -e "$(printf "$q" pnptfresh)") <(sql -e "$(printf "$q" pnptup)") | tr '\n' ' ')
	expect "no mail template of a new installation is missing (${out:-none})" test -z "${out// /}"

	expect "files taken over" appr sh -c 'grep -q pnpt-own-htaccess /srv/new/.htaccess && grep -q PNPTDATA /srv/new/log/pnpt-keep.log && grep -q PNPTDATA /srv/new/cache/extension_install/pnpt.zip && test -f /srv/new/user_code/Plugin/Pnptnote/Plugin.php'
	functional upgraded /srv/new pnptup
	settings_kept "after use" /srv/new
	sender "$VERSION" /srv/new

	websave pnptvalue-new1 || ko "saving the site form after the upgrade"
	expect "custom field, plugin without onSiteConfigKeys: stored value is kept, not overwritten (now: $(note_value pnptup))" test "$(note_value pnptup)" = pnptvalue-old
	appx touch /srv/new/user_code/Plugin/Pnptnote/declare
	websave pnptvalue-new2 || ko "saving the site form with the declared field"
	expect "custom field declared with onSiteConfigKeys: new value is saved (now: $(note_value pnptup))" test "$(note_value pnptup)" = pnptvalue-new2
	expect "config.php keeps the own settings" appx sh -c 'grep -q "777" /srv/new/config.php && grep -q Europe/Vienna /srv/new/config.php && grep -q 2525 /srv/new/config.php'
}

# -------------------------------------------------------------------------------------- backup and restore (BKP-02) --
newest_backup() { appr sh -c 'ls -t "$1"/cache/db_backups/backup-* | grep -v "[.]part$" | head -n 1' sh "$1" | tr -d '\r'; }
# restore <label> <code: old|new> <dump file in the app container> <snapshot of the source> : the product's own backup.
# It only holds the rows of the base tables: the schema has to be there first (an empty database does not take it), and
# tokens, reports, the queue and akeeba_common are not in it. The product has no restore command.
BASE_TABLES='groups|users|sites|tasks|mailtemplates|mfa'
restore() {
	local label=$1 code=$2 dump=$3 src=$4 rc out lost
	appr sh -c 'gzip -dcf "$1" > /srv/restore.sql; chmod 644 /srv/restore.sql' sh "$dump"
	dc cp "php:/srv/restore.sql" "$LOGDIR/$TAG.restore.sql" >/dev/null 2>&1; dc cp "$LOGDIR/$TAG.restore.sql" db:/tmp/restore.sql >/dev/null 2>&1
	freshdb pnptrest
	out=$(dbload pnptrest /tmp/restore.sql); rc=$?
	expect "$label: the dump alone does not load into an empty database (exit $rc)" test $rc != 0
	freshdb pnptrest
	if [ "$code" = old ]; then
		appr sh -c 'rm -rf /srv/rest; mkdir /srv/rest; tar --warning=no-timestamp -C /srv/rest -xf /srv/golden.tar; chown -R www-data:www-data /srv/rest'
		appx sed -i s/pnptold/pnptrest/ /srv/rest/config.php
	else
		newfolder /srv/rest pnptrest
	fi
	step /srv/rest "$label: schema" database:update >/dev/null
	out=$(dbload pnptrest /tmp/restore.sql); rc=$?
	expect "$label: schema from database:update, then the dump loads (exit $rc $(echo "$out" | head -c 160))" test $rc = 0
	step /srv/rest "$label: update after restore" database:update >/dev/null || return 1
	snap pnptrest restored
	out=$(dbdiff $src restored); echo "$out" > "$LOGDIR/$TAG.$label.diff.txt"
	# An update of the new code removes the usage statistics task, as after the upgrade
	lost=$(echo "$out" | grep -E "^($BASE_TABLES) " | grep -v '^tasks removed .*"type":"usagestats"')
	if [ -z "$lost" ]; then ok "$label: the base tables equal the source"; else ko "$label: base tables differ: $(echo "$lost" | head -n 3 | cut -c1-200)"; fi
	info "$label: not in the backup: $(echo "$out" | grep -vE "^($BASE_TABLES) " | awk 'NF {print $1" "$2}' | sort | uniq -c | tr '\n' ';')"
	info "$label: tasks.paused after restore: '$(sql -e "SELECT value FROM pnptrest.pnptc_akeeba_common WHERE \`key\`='tasks.paused'")'"
	use /srv/rest
	# What the backup does not hold is created again: API tokens and a queued message
	appx cp /srv/facts.json /srv/facts.keep
	for u in admin weak; do
		t=$(cli /srv/rest token:create --username=$u --name="restored token of $u" | tr -d '\r' | tail -n 1)
		appx php -r '$f="/srv/facts.json"; $j=json_decode(file_get_contents($f),true); $j["tokens"][$argv[1]]=$argv[2]; file_put_contents($f,json_encode($j));' "$u" "$t"
	done
	appx php /srv/b3/mail.php /srv/rest /srv/facts.json PNPTQUEUED
	functional "$label" /srv/rest pnptrest "$([ "$code" = old ] && echo old)"
	appx cp /srv/facts.keep /srv/facts.json
}
# unloadable <label> <2.6.0 backup>: confirms that it cannot be restored, even into a complete schema
unloadable() {
	local out rc
	appr sh -c 'gzip -dcf "$1" > /srv/restore.sql; chmod 644 /srv/restore.sql' sh "$2"
	dc cp "php:/srv/restore.sql" "$LOGDIR/$TAG.$1.sql" >/dev/null 2>&1; dc cp "$LOGDIR/$TAG.$1.sql" db:/tmp/restore.sql >/dev/null 2>&1
	freshdb pnptrest; newfolder /srv/rest pnptrest
	step /srv/rest "$1: schema" database:update >/dev/null
	out=$(dbload pnptrest /tmp/restore.sql); rc=$?
	expect "2.6.0 backup: cannot be loaded, NULL is written as text (known defect of 2.6.0; exit $rc)" grep -q "Incorrect .*'NULL'" <<<"$out"
	info "2.6.0 backup: $(echo "$out" | grep -m1 ERROR | cut -c1-200)"
}
full_restore() { # <label> <dump name in db container> <folder tar or dir> [old]
	freshdb pnptrest; dbload pnptrest "/tmp/$2.sql" || { ko "$1: full dump does not load"; return 1; }
	appr sh -c 'rm -rf /srv/rest; mkdir /srv/rest; tar --warning=no-timestamp -C /srv/rest -xf "$1"; chown -R www-data:www-data /srv/rest' sh "$3"
	appx sed -i "s/pnptold\|pnptup/pnptrest/" /srv/rest/config.php
	use /srv/rest
	functional "$1" /srv/rest pnptrest "${4:-}"
}
case_backup() {
	CTX="backup $DBIMG"
	reset_old; use /srv/old
	step /srv/old "backup of 2.6.0" database:backup >/dev/null
	local olddump; olddump=$(newest_backup /srv/old); expect "2.6.0: database:backup wrote $olddump" test -n "$olddump"
	appx cp "$olddump" /srv/old-dump
	snap pnptold src-old
	clonedb pnptold pnptup; newfolder /srv/new pnptup; use /srv/new; upgrade /srv/new upgrade
	step /srv/new "backup of the fork" database:backup >/dev/null
	local newdump; newdump=$(newest_backup /srv/new)
	appx cp "$newdump" /srv/new-dump
	snap pnptup src-new
	dbdump pnptup upfull; appr sh -c 'tar -C /srv/new -cf /srv/upfull.tar .'
	# Known defect of 2.6.0, which no later version can repair in an existing file: NULL is written as 'NULL'
	unloadable old-dump /srv/old-dump
	restore product-new-dump-new-code new /srv/new-dump src-new
	full_restore fulldump-260-code-260 golden /srv/golden.tar old
	full_restore fulldump-fork-code-fork upfull /srv/upfull.tar
}

# ------------------------------------------------------------------------------------- failing upgrades (INS-03) --
# limited <dir> <database> <privileges>: a database user with only these privileges, used by this folder
limited() {
	sql -e "DROP USER IF EXISTS 'pnptlim'@'%'; CREATE USER 'pnptlim'@'%' IDENTIFIED BY 'pnpt-lab-pw'; GRANT $3 ON $2.* TO 'pnptlim'@'%'"
	appx sed -i "s/\(\$dbuser *= *\)'[^']*'/\1'pnptlim'/" "$1/config.php"
}
full_user() { appx sed -i "s/\(\$dbuser *= *\)'[^']*'/\1'pnpt'/" "$1/config.php"; }
attempt() { local out rc; out=$(cli "$1" database:update); rc=$?; echo "$out" >&2; echo "$rc $(echo "$out" | tr -s ' \n\r' ' ' | tail -c 400)"; }
templates() { sql -e "SELECT COUNT(*) FROM $1.pnptc_mailtemplates"; }
case_failure() {
	CTX="failure $DBIMG"
	reset_old; clonedb pnptold pnptup; newfolder /srv/new pnptup; use /srv/new
	upgrade /srv/new reference; snap pnptup ref
	local ref; ref=$(templates pnptup)

	info "--- database user without ALTER, CREATE, INDEX, REFERENCES on a genuine 2.6.0 database"
	clonedb pnptold pnptup; newfolder /srv/new pnptup; limited /srv/new pnptup "SELECT, INSERT, UPDATE, DELETE, LOCK TABLES"
	local r; r=$(attempt /srv/new)
	info "without DDL privileges: exit ${r%% *}, $(templates pnptup)/$ref mail templates"

	info "--- database user without INSERT (templates are canfail actions)"
	clonedb pnptold pnptup; newfolder /srv/new pnptup; limited /srv/new pnptup "SELECT, UPDATE, DELETE, LOCK TABLES, ALTER, CREATE, INDEX, REFERENCES"
	r=$(attempt /srv/new)
	# By design database:update verifies the schema only, not the rows it adds (SchemaVerifierTest,
	# testReportsAPendingTableChangeButNoPendingData): it succeeds and the templates stay missing.
	expect "without INSERT database:update still succeeds (known limitation: exit ${r%% *}, $(templates pnptup)/$ref templates)" \
		test "${r%% *}" = 0 -a "$(templates pnptup)" -lt "$ref"
	full_user /srv/new; step /srv/new "retry with INSERT" database:update >/dev/null
	expect "repeating with all privileges adds the templates ($(templates pnptup)/$ref)" test "$(templates pnptup)" = "$ref"

	info "--- synthetic: a table the schema must create is missing and the user may not create it"
	clonedb pnptold pnptup; newfolder /srv/new pnptup
	sql -e "DROP TABLE pnptup.pnptc_login_lockouts"
	limited /srv/new pnptup "SELECT, INSERT, UPDATE, DELETE, LOCK TABLES"
	r=$(attempt /srv/new)
	expect "missing table without CREATE: exit is not 0 (${r%% *})" test "${r%% *}" != 0
	expect "missing table without CREATE: the output names it" grep -q login_lockouts <<<"$r"
	full_user /srv/new; upgrade /srv/new "retry after granting"
	expect "table created by the retry" test "$(sql -e "SHOW TABLES IN pnptup LIKE 'pnptc_login_lockouts'")" = pnptc_login_lockouts

	info "--- database:update killed in the middle of the migration"
	clonedb pnptold pnptup; newfolder /srv/new pnptup
	interrupt
	upgrade /srv/new "retry after the kill"
	snap pnptup killed
	local out; out=$(dbdiff ref killed | grep -vE ' changed [^ ]+ (created_on|modified_on|next_execution|last_execution):')
	if [ -z "$out" ]; then ok "after the retry the data equals an uninterrupted upgrade"; else ko "after the retry: $(echo "$out" | head -n 5)"; fi

	info "--- new ZIP unpacked over the old folder"
	reset_old; clonedb pnptold pnptup
	appr sh -c 'set -e; rm -rf /srv/over; mkdir /srv/over; tar --warning=no-timestamp -C /srv/over -xf /srv/golden.tar; unzip -q -o /lab/panopticon.zip -d /srv/over; chown -R www-data:www-data /srv/over'
	use /srv/old; session_save
	appx sed -i s/pnptold/pnptup/ /srv/over/config.php
	use /srv/over; upgrade /srv/over "unpacked over"
	session_ended "unpacked over"
	functional unpacked-over /srv/over pnptup
	appr sh -c 'cd /srv/over; find . -type f | sed "s#^\./##" | sort' | tr -d '\r' > "$LOGDIR/$TAG.over-files.txt"
	unzip -Z1 "$ZIP" | grep -v '/$' | sort > "$LOGDIR/$TAG.zip-files.txt"
	comm -23 "$LOGDIR/$TAG.over-files.txt" "$LOGDIR/$TAG.zip-files.txt" | grep -vE '^(config\.php|\.htaccess|user_code/|log/|cache/|tmp/)' > "$LOGDIR/$TAG.leftovers.txt"
	info "files of 2.6.0 left over after unpacking over it: $(wc -l < "$LOGDIR/$TAG.leftovers.txt") (PHP in src/ and cli/: $(grep -cE '^(src|cli)/.*\.php$' "$LOGDIR/$TAG.leftovers.txt"))"

	info "--- config.php and the other files not taken over"
	clonedb pnptold pnptup; newfolder /srv/bare ""
	r=$(attempt /srv/bare)
	expect "without config.php database:update fails (exit ${r%% *})" test "${r%% *}" != 0
	use /srv/bare
	info "web without config.php: $(appx curl -s -o /dev/null -w '%{http_code} -> %{redirect_url}' http://localhost/index.php)"
	newfolder /srv/bare pnptup; use /srv/bare; upgrade /srv/bare "after copying the files"

	info "--- killed again, then back to 2.6.0 from the backup (old folder, full dump into the emptied database)"
	clonedb pnptold pnptup; newfolder /srv/new pnptup; use /srv/new
	interrupt
	freshdb pnptup
	expect "rollback: the dump loads into the emptied database" dbload pnptup /tmp/golden.sql
	appr sh -c 'rm -rf /srv/rest; mkdir /srv/rest; tar --warning=no-timestamp -C /srv/rest -xf /srv/golden.tar; chown -R www-data:www-data /srv/rest'
	appx sed -i s/pnptold/pnptup/ /srv/rest/config.php
	snap pnptup rolledback
	out=$(dbdiff golden rolledback)
	if [ -z "$out" ]; then ok "rollback: the data equals the state before the upgrade"; else ko "rollback: $(echo "$out" | head -n 5)"; fi
	use /srv/rest
	functional rollback-after-kill /srv/rest pnptup old
}
# Kill database:update while the INSERT of one of the new mail templates is running on the database server: the
# migration is then partly applied. The CLI process and its database connection both go away.
interrupt() {
	local i thread= before
	before=$(templates pnptup)
	# One statement without semicolons: the client would split the body otherwise
	sql -e "CREATE TRIGGER pnptup.pnpt_hold BEFORE INSERT ON pnptup.pnptc_mailtemplates FOR EACH ROW SET @pnpt_hold = IF(NEW.type = 'pwreset', SLEEP(90), 0)"
	expect "kill: the trigger which holds the migration is in place" test "$(sql -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='pnptup' AND trigger_name='pnpt_hold'")" = 1
	dc exec -d -u www-data php sh -c 'echo $$ > /srv/kill.pid; exec php /srv/new/cli/panopticon.php database:update > /srv/killed.log 2>&1'
	for i in $(seq 1 60); do
		thread=$(sql -e "SELECT id FROM information_schema.processlist WHERE db='pnptup' AND state='User sleep' LIMIT 1")
		[ -n "$thread" ] && break
		sleep 1
	done
	expect "kill: a migration INSERT is running, held in its trigger (database thread ${thread:-none})" test -n "$thread"
	info "kill: statement on the server: $(sql -e "SELECT LEFT(info,80) FROM information_schema.processlist WHERE id=${thread:-0}" | tr -s '\\n\t ' ' ')"
	expect "kill: database:update is killed" appx sh -c 'kill -9 "$(cat /srv/kill.pid)"'
	[ -n "$thread" ] && sql -e "KILL $thread"
	sleep 2
	expect "kill: the migration is partly applied ($before before, $(templates pnptup) now, $ref complete)" \
		test "$(templates pnptup)" -gt "$before" -a "$(templates pnptup)" -lt "$ref"
	expect "kill: the step after the schema did not run" test "$(sql -e "SELECT COUNT(*) FROM pnptup.pnptc_tasks WHERE type='usagestats'")" = 1
	info "kill: tasks.paused: '$(sql -e "SELECT value FROM pnptup.pnptc_akeeba_common WHERE \`key\`='tasks.paused'")'"
	sql -e "DROP TRIGGER pnptup.pnpt_hold"
}

run_db() {
	DBIMG=$1; CTX="setup $DBIMG"; TAG=$(echo "$DBIMG" | tr -d ':.')
	export INSTALLTEST_DB_IMAGE=$DBIMG
	dc down -v >/dev/null 2>&1
	dc up -d --build --wait --quiet-pull > "$LOGDIR/$TAG.up.log" 2>&1 || { ko "lab does not start, see $TAG.up.log"; return 1; }
	helpers; appput "$OLD_TAR" /srv/old-release.tar; appr chmod 644 /srv/old-release.tar
	stubs
	info "server $(sql -e 'SELECT VERSION()'), PHP $(appx php -r 'echo PHP_VERSION;')"
	prepare_old
	local c
	for c in zip backup failure; do
		[[ ,$CASES, == *,$c,* ]] && { echo "=================== $c $DBIMG"; case_$c; }
	done
	dc logs --no-color db > "$LOGDIR/$TAG.db.log" 2>&1
	dc down -v >/dev/null 2>&1
}

source "$HERE/docker-route.sh"
cleanup() {
	dc down -v >/dev/null 2>&1; docker_route_cleanup
	docker volume rm "$PREFIX-build-old" >/dev/null 2>&1
}
# Refuse to reset a Compose project or build volume that already exists.
containers=$(docker ps -a --format '{{.Names}}') || die 'cannot inspect Docker containers'
networks=$(docker network ls --format '{{.Name}}') || die 'cannot inspect Docker networks'
volumes=$(docker volume ls --format '{{.Name}}') || die 'cannot inspect Docker volumes'
if grep -Eq "^$PREFIX-(lab|src|up|fresh)[_-]|^$PREFIX-build-old\$" <<<"$containers"$'\n'"$networks"$'\n'"$volumes"; then
	die "a $PREFIX project or build volume already exists; preserve that lab and set another PNPT_B3_PREFIX"
fi
trap cleanup EXIT
export INSTALLTEST_DB_IMAGE=mariadb:11.4
build_old
for db in ${DBS//,/ }; do
	[[ ,$CASES, =~ ,(zip|backup|failure), ]] && run_db "$db"
	[[ ,$CASES, == *,docker,* ]] && case_docker "$db"
done
CTX=-
note INFO "PASS $(grep -c '^PASS' "$SUMMARY"), FAIL $(grep -c '^FAIL' "$SUMMARY"), summary $SUMMARY"
[ "$(grep -c '^FAIL' "$SUMMARY")" = 0 ]
