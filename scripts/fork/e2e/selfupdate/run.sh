#!/usr/bin/env bash
# End-to-end test of the self-update: an installed test package is updated over HTTPS through the web interface,
# the CLI and the API, and refused updates leave the installation as it was. See README.md.
#   run.sh --app-image=IMAGE [--work=DIR] [--commit=SHA]
# Needs PANOPTICON_FORKBUILD_IMAGE (sha256:...) and the local image panopticon-fork-dev:local.
set -uo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

die() { echo "selfupdate-e2e: $*" >&2; exit 2; }
host_path() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
random() { od -An -N16 -tx1 /dev/urandom | tr -d ' \n'; }

HERE=$(host_path "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")
REPO=$(git -C "$HERE" rev-parse --show-toplevel)
TOOLS_IMAGE=panopticon-fork-dev:local
DB_IMAGE=mariadb:11.4
APP_IMAGE= WORK= COMMIT=HEAD
for arg in "$@"; do
	case "$arg" in
		--app-image=*) APP_IMAGE=${arg#*=} ;;
		--work=*) WORK=${arg#*=} ;;
		--commit=*) COMMIT=${arg#*=} ;;
		*) die "unknown argument: $arg" ;;
	esac
done
[[ -n $APP_IMAGE ]] || die "--app-image=IMAGE is required: an image with Apache, PHP and the extensions, e.g. a fork production image"
[[ ${PANOPTICON_FORKBUILD_IMAGE:-} =~ ^sha256:[a-f0-9]{64}$ ]] || die "set PANOPTICON_FORKBUILD_IMAGE"
SHA=$(git -C "$REPO" rev-parse --verify "$COMMIT^{commit}") || die "no such commit"
WORK=${WORK:-$(mktemp -d)}
mkdir -p "$WORK/packages"
WORK=$(host_path "$(cd "$WORK" && pwd)")

P=${PNPT_SU_PREFIX:-pnpt-beta-su}
NET=$P-net APP=$P-app DB=$P-db FEED=$P-feed CLIENT=$P-client
VOL_APP=$P-vol-app VOL_SNAP=$P-vol-snap VOL_FEED=$P-vol-feed VOL_KEYS=$P-vol-keys VOL_TLS=$P-vol-tls
ROOT=/var/www/html
OLD=3.0.0-beta.1 NEW=3.0.0-beta.2 FINAL=3.0.0 NEXT_BETA=3.1.0-beta.1

cleanup() {
	docker rm -f -v "$APP" "$DB" "$FEED" "$CLIENT" >/dev/null 2>&1
	docker volume rm "$VOL_APP" "$VOL_SNAP" "$VOL_FEED" "$VOL_KEYS" "$VOL_TLS" >/dev/null 2>&1
	docker network rm "$NET" >/dev/null 2>&1
	rm -f "$WORK/db.sql" "$WORK/state."* "$WORK/out."*
}
cleanup
# PNPT_SU_KEEP=1 leaves the lab running for diagnosis; the next run removes it.
[[ ${PNPT_SU_KEEP:-0} == 1 ]] || trap cleanup EXIT

PASS=0 FAIL=0
RESULTS=()
ok() { PASS=$((PASS + 1)); echo "PASS $1"; RESULTS+=("PASS  $1"); }
ko() { FAIL=$((FAIL + 1)); echo "FAIL $1"; RESULTS+=("FAIL  $1"); }
check() { local name=$1; shift; if "$@"; then ok "$name"; else ko "$name"; fi; }
step() { echo; echo "=== $*"; }
# A failed preparation step makes everything after it meaningless.
must() { "$@" || die "preparation failed: $*"; }

########################################################################################################################
# Packages: the old one is the commit; the newer ones add a database column, so that the update has to migrate.
########################################################################################################################
# A dangling commit, on no branch, with one schema change more than the commit under test.
fixture_commit() {
	local index xml blob tree
	index=$WORK/fixture.index
	rm -f "$index"
	xml=$(git -C "$REPO" show "$SHA:src/schema/mysql.xml") || return 1
	local change='<action table="#__sites" canfail="0"><condition type="missing" value="pnpt_e2e"/><query>ALTER TABLE `#__sites` ADD COLUMN `pnpt_e2e` VARCHAR(16) NOT NULL DEFAULT '"'"'migrated'"'"'</query></action>'
	blob=$(printf '%s\n' "$xml" | awk -v add="$change" '/<\/sql>/ {print add} {print}' | git -C "$REPO" hash-object -w --stdin) || return 1
	GIT_INDEX_FILE=$index git -C "$REPO" read-tree "$SHA" || return 1
	GIT_INDEX_FILE=$index git -C "$REPO" update-index --cacheinfo "100644,$blob,src/schema/mysql.xml" || return 1
	tree=$(GIT_INDEX_FILE=$index git -C "$REPO" write-tree) || return 1
	rm -f "$index"
	GIT_AUTHOR_DATE=$(git -C "$REPO" show -s --format=%cI "$SHA") GIT_COMMITTER_DATE=$(git -C "$REPO" show -s --format=%cI "$SHA") \
		GIT_AUTHOR_NAME=lab GIT_AUTHOR_EMAIL=lab@example.invalid GIT_COMMITTER_NAME=lab GIT_COMMITTER_EMAIL=lab@example.invalid \
		git -C "$REPO" commit-tree "$tree" -p "$SHA" -m "Self-update lab: schema fixture"
}

build() { # version commit
	local dir=$WORK/packages/$1
	if ! grep -qsx "commit: $2" "$dir/panopticon-$1.build-info.txt"; then
		rm -rf "$dir"
		df -Pk /c 2>/dev/null | awk 'NR==2 && $4 / 1048576 < 8 {exit 1}' || die "less than 8 GB free on C:"
		bash "$REPO/scripts/fork/build/package.sh" --test-build --commit="$2" --version="$1" --out="$dir" || return 1
	fi
	echo "package $1: commit $2, sha256 $(sha256sum "$dir/panopticon-$1.zip" | cut -d' ' -f1)"
}

step "packages of $SHA"
FIXTURE=$(fixture_commit) || die "cannot create the fixture commit"
must build "$OLD" "$SHA"
must build "$NEW" "$FIXTURE"
must build "$FINAL" "$FIXTURE"

########################################################################################################################
# Lab: database, update server (two hosts) and the installation
########################################################################################################################
step "lab"
must docker network create --internal "$NET" >/dev/null
for v in "$VOL_APP" "$VOL_SNAP" "$VOL_FEED" "$VOL_KEYS" "$VOL_TLS"; do must docker volume create "$v" >/dev/null; done

tools() { docker run --rm -i --network none -v "$VOL_FEED:/feed" -v "$VOL_KEYS:/keys" -v "$VOL_TLS:/tls" -v "$HERE:/lab:ro" "$TOOLS_IMAGE" "$@"; }

must tools sh -ec '
	cd /tls
	openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=pnpt self-update lab CA" -keyout ca.key -out ca.crt 2>/dev/null
	openssl req -newkey rsa:2048 -nodes -subj /CN=updates.lab -keyout server.key -out server.csr 2>/dev/null
	printf "subjectAltName=DNS:updates.lab,DNS:downloads.lab\nbasicConstraints=CA:FALSE\n" > ext
	openssl x509 -req -in server.csr -CA ca.crt -CAkey ca.key -CAcreateserial -days 2 -extfile ext -out server.crt 2>/dev/null
	rm ca.key server.csr ext
	mkdir -p /feed/pkg'
for v in "$OLD" "$NEW" "$FINAL"; do
	must docker run --rm -i --network none -v "$VOL_FEED:/feed" "$TOOLS_IMAGE" sh -c "cat > /feed/pkg/panopticon-$v.zip" < "$WORK/packages/$v/panopticon-$v.zip"
done
MAIN=$(tools php /lab/lab.php keygen main) || die "keygen failed"
RESERVE=$(tools php /lab/lab.php keygen reserve) || die "keygen failed"
must tools php /lab/lab.php keygen rotated >/dev/null
must tools php /lab/lab.php keygen release >/dev/null || die "keygen failed"
must tools php /lab/lab.php keygen intruder >/dev/null

DB_PASS=db-$(random) ADMIN_PASS="Lab-$(random)-Aa1!" USER_PASS="Usr-$(random)-Bb2!"
must docker run -d --name "$DB" --network "$NET" --network-alias db --tmpfs /var/lib/mysql \
	-e MARIADB_ROOT_PASSWORD="root-$(random)" -e MARIADB_DATABASE=panopticon -e MARIADB_USER=panopticon -e MARIADB_PASSWORD="$DB_PASS" "$DB_IMAGE" >/dev/null
must docker run -d --name "$FEED" --network "$NET" --network-alias updates.lab --network-alias downloads.lab \
	-v "$VOL_FEED:/feed" -v "$VOL_TLS:/tls:ro" -v "$HERE:/lab:ro" "$TOOLS_IMAGE" node /lab/server.js >/dev/null
must docker run -d --name "$CLIENT" --network "$NET" -v "$HERE:/lab:ro" "$TOOLS_IMAGE" sleep 7200 >/dev/null
for i in $(seq 1 90); do docker exec "$DB" mariadb -h127.0.0.1 -upanopticon "-p$DB_PASS" panopticon -e 'select 1' >/dev/null 2>&1 && break; sleep 1; done

sql() { docker exec "$DB" mariadb -N -B -upanopticon "-p$DB_PASS" panopticon -e "$1"; }
app_sh() { docker run --rm -i --network none -v "$VOL_APP:/app" -v "$VOL_SNAP:/snap" -v "$VOL_TLS:/tls:ro" "$TOOLS_IMAGE" sh -ec "$1"; }
cli() { docker exec -u panopticon -w "$ROOT" "$APP" php cli/panopticon.php "$@"; }
# The output as one line: the console wraps long messages.
cli_out() { cli "$@" 2>&1 | tr '\n' ' ' | tr -s ' '; return "${PIPESTATUS[0]}"; }
start_app() {
	docker rm -f -v "$APP" >/dev/null 2>&1
	docker run -d --name "$APP" --network "$NET" --network-alias app --mount "type=volume,src=$VOL_APP,dst=$ROOT,volume-nocopy" \
		--entrypoint apache2-foreground "$APP_IMAGE" >/dev/null || return 1
	local i
	for i in $(seq 1 60); do
		docker exec "$CLIENT" curl -s -o /dev/null --max-time 5 http://app/index.php && return 0
		sleep 1
	done
	return 1
}

step "install $OLD from its package"
APP_UID=$(docker run --rm --entrypoint id "$APP_IMAGE" -u panopticon) || die "the application image has no user panopticon"
must docker run --rm -i --network none -v "$VOL_APP:/app" -v "$VOL_FEED:/feed:ro" "$TOOLS_IMAGE" \
	sh -ec "cd /app && unzip -q /feed/pkg/panopticon-$OLD.zip && test -f src/.not_docker"
# The override path of the product: the address and keys of the update server in user_code, its CA as cacert.pem.
# This is the only place which configures the installation's side of the channel.
configure_installation() {
	app_sh 'mkdir -p /app/user_code && cp /tls/ca.crt /app/user_code/cacert.pem && cat > /app/user_code/bootstrap.php' <<PHP
<?php
defined('AKEEBA') || die;

\$container = \Akeeba\Panopticon\Factory::getContainer();
\$container['primaryUpdateUrl'] = 'https://updates.lab/panopticon/update.json';
\$container['updateKeysUrl'] = 'https://updates.lab/panopticon/keys.json';
\$container['updateRootKeys'] = ['$MAIN', '$RESERVE'];
PHP
}
must configure_installation
must app_sh "chown -R $APP_UID:$APP_UID /app"
must start_app
must cli config:create --if-not-configured --driver mysqli --host db --user panopticon --password "$DB_PASS" --name panopticon --prefix lab_ >/dev/null
must cli database:update >/dev/null
must cli user:create --no-interaction --username=labadmin --password="$ADMIN_PASS" --name="Lab Admin" --email=admin@example.invalid >/dev/null
must cli user:add --no-interaction --username=keeper --password="$USER_PASS" --name="Kept User" --email=keeper@example.invalid >/dev/null
TOKEN=$(cli token:create --username=labadmin --name=lab | tail -n 1 | tr -d '\r') || die "no API token"
must sql "INSERT INTO lab_groups (title, privileges) VALUES ('Kept group', '[\"panopticon.view\"]')"
must sql "INSERT INTO lab_sites (name, url, enabled, created_by, config, notes) SELECT 'Kept site', 'https://kept.example.invalid/api', 0, id, '{\"config\":{\"core_update\":{\"install\":\"none\"}}}', 'Notes with umlauts: äöü' FROM lab_users WHERE username = 'labadmin'"
SUCCESS_TEXT=$(app_sh 'sed -n "s/^PANOPTICON_SELFUPDATE_LBL_SUCCESS=\"\(.*\)\"$/\1/p" /app/languages/en-GB.ini')

client() { docker exec -e "LAB_PASSWORD=$ADMIN_PASS" -e "LAB_TOKEN=$TOKEN" -e "LAB_SUCCESS=$SUCCESS_TEXT" "$CLIENT" php /lab/client.php "$@"; }
api() { client api "$1"; }
kept_data() {
	sql "SELECT username, name, email, password FROM lab_users ORDER BY username;
		SELECT name, url, enabled, config, notes FROM lab_sites ORDER BY id;
		SELECT title, privileges FROM lab_groups ORDER BY id"
}
installed_version() { app_sh "sed -n \"s/^const AKEEBA_PANOPTICON_VERSION *= *'\\(.*\\)';.*/\\1/p\" /app/version.php"; }
column_exists() { [[ $(sql "SHOW COLUMNS FROM lab_sites LIKE 'pnpt_e2e'") == *pnpt_e2e* ]]; }

check "installed version is $OLD" test "$(installed_version)" = "$OLD"
check "no schema column of the newer version yet" bash -c "[ -z \"$(sql "SHOW COLUMNS FROM lab_sites LIKE 'pnpt_e2e'")\" ]"
check "sign-in works before the update" client web-login
check "API token works before the update" grep -q '^200 ' <<<"$(api v1/selfupdate)"

step "snapshot of the installation"
must app_sh 'tar -C /app -cf /snap/app.tar .'
must docker exec "$DB" sh -c "mariadb-dump -upanopticon -p'$DB_PASS' panopticon" > "$WORK/db.sql"
KEPT=$(kept_data)
CONFIG_HASH=$(app_sh 'sha256sum /app/config.php /app/user_code/bootstrap.php')

restore() {
	docker rm -f -v "$APP" >/dev/null 2>&1
	app_sh 'find /app -mindepth 1 -delete && tar --warning=no-timestamp -C /app -xf /snap/app.tar' || return 1
	sql 'DROP DATABASE panopticon; CREATE DATABASE panopticon' || return 1
	docker exec -i "$DB" mariadb -upanopticon "-p$DB_PASS" panopticon < "$WORK/db.sql" || return 1
	tools sh -ec 'rm -f /feed/abort /feed/tamper /feed/update.json /feed/update.json.minisig' || return 1
	tools php /lab/lab.php delegate main 1 release || return 1
	start_app
}

# publish [options] VERSION...
publish() {
	local args=() a
	for a in "$@"; do
		case "$a" in --*) args+=("$a") ;; *) args+=("$a=panopticon-$a.zip") ;; esac
	done
	tools php /lab/lab.php publish "${args[@]}"
}
# The next beta only exists as an entry of the feed, it is never downloaded.
tools cp "/feed/pkg/panopticon-$FINAL.zip" "/feed/pkg/panopticon-$NEXT_BETA.zip" || die "copy failed"

feed_log_since() { docker logs "$FEED" 2>&1 | tail -n "+$(($1 + 1))"; }
feed_log_lines() { docker logs "$FEED" 2>&1 | wc -l; }
tasks_not_paused() { [[ -z $(sql "SELECT value FROM lab_akeeba_common WHERE \`key\` LIKE 'tasks.paused%' AND value = '1'") ]]; }

# Everything which must hold after a successful update to $1, seen by new processes and requests.
verify_updated() { # label version log-position
	local label=$1 version=$2 log
	log=$(feed_log_since "$3")
	check "$label: version.php says $version" test "$(installed_version)" = "$version"
	check "$label: a new request reports $version" grep -q "\"installed_version\":\"$version\"" <<<"$(api v1/selfupdate)"
	check "$label: redirect on the update host" grep -q "^updates.lab /download/panopticon-$version.zip 302" <<<"$log"
	check "$label: package served by the second host" grep -q "^downloads.lab /files/panopticon-$version.zip 200" <<<"$log"
	check "$label: database migrated" column_exists
	check "$label: existing rows got the new column" test "$(sql 'SELECT pnpt_e2e FROM lab_sites')" = migrated
	check "$label: users, sites and groups kept" test "$(kept_data)" = "$KEPT"
	check "$label: config.php and user_code/bootstrap.php unchanged" test "$(app_sh 'sha256sum /app/config.php /app/user_code/bootstrap.php')" = "$CONFIG_HASH"
	check "$label: scheduled tasks are not paused" tasks_not_paused
	check "$label: sign-in works" client web-login
	echo "INFO $label: staged package left in tmp: $(app_sh 'test -f /app/tmp/update.zip && echo yes || echo no')"
}

########################################################################################################################
# Successful updates
########################################################################################################################
cli_update() { # label
	local out rc
	out=$(cli_out selfupdate:run --force); rc=$?
	echo "$out"
	check "$1: selfupdate:run succeeds" test $rc = 0
	check "$1: tasks stay paused until the cleanup" test "$(sql "SELECT value FROM lab_akeeba_common WHERE \`key\` = 'tasks.paused'")" = 1
	out=$(cli_out selfupdate:cleanup); rc=$?
	echo "$out"
	check "$1: selfupdate:cleanup succeeds" test $rc = 0
}

step "update through the web interface"
must restore; must publish "$NEW"; pos=$(feed_log_lines)
check "web: the update runs to the success message" client web-update
verify_updated web "$NEW" "$pos"

step "update through the API"
must restore; must publish "$NEW"; pos=$(feed_log_lines)
out=$(api 'v1/selfupdate?force=1'); echo "$out" | cut -c1-200
check "api: the update is offered" grep -q "\"latest_version\":\"$NEW\"" <<<"$out"
for call in download install; do
	out=$(api "v1/selfupdate/$call"); echo "$out"
	check "api: $call" grep -q '^200 ' <<<"$out"
done
check "api: tasks paused between install and postinstall" test "$(sql "SELECT value FROM lab_akeeba_common WHERE \`key\` = 'tasks.paused'")" = 1
out=$(api v1/selfupdate/postinstall); echo "$out"
check "api: postinstall" grep -q '^200 ' <<<"$out"
verify_updated api "$NEW" "$pos"

step "update through the CLI"
must restore; must publish "$NEW"; pos=$(feed_log_lines)
cli_update cli
verify_updated cli "$NEW" "$pos"

########################################################################################################################
# Refused updates leave the installation as it was
########################################################################################################################
# Program files, configuration and database. Left out: tmp, log, cache, the audit log and the newest accepted `issued`.
state() {
	app_sh 'cd /app && find . -type f ! -path "./tmp/*" ! -path "./log/*" ! -path "./cache/*" -print0 | sort -z | xargs -0 sha256sum'
	docker exec "$DB" sh -c "mariadb-dump --skip-comments --skip-extended-insert --ignore-table=panopticon.lab_audit_log -upanopticon -p'$DB_PASS' panopticon" \
		| grep -v "'selfupdate.issued'" | sed 's/ AUTO_INCREMENT=[0-9]*//'
}
unchanged() { # label
	state > "$WORK/state.after"
	if cmp -s "$WORK/state.before" "$WORK/state.after"; then ok "$1: installation unchanged"; else
		ko "$1: installation unchanged"; diff "$WORK/state.before" "$WORK/state.after" | head -20 | cut -c1-200
	fi
	check "$1: no staged package left" app_sh 'test ! -e /app/tmp/update.zip'
	check "$1: version still $OLD" test "$(installed_version)" = "$OLD"
}
refused() { # label expected-message
	local out rc
	state > "$WORK/state.before"
	[[ -s $WORK/state.before ]] || die "cannot read the state of the installation"
	out=$(cli_out selfupdate:run --force); rc=$?
	echo "$out"
	check "$1: refused with a non-zero exit" test $rc != 0
	check "$1: reason \"$2\"" grep -qF -- "$2" <<<"$out"
	unchanged "$1"
}

step "rotation, revocation and reserve takeover"
must restore
must publish "$NEW"
offered() { api 'v1/selfupdate?force=1' | grep -qF "\"latest_version\":\"$NEW\",\"has_update\":true"; }
check "main root delegates to first release key" offered
must tools sh -ec 'cp /feed/keys.json /feed/keys.old; cp /feed/keys.json.minisig /feed/keys.old.minisig'
must tools php /lab/lab.php delegate main 2 rotated
check "API rejects revoked release" grep -qF '"error":"unknown_key"' <<<"$(api 'v1/selfupdate?force=1')"
refused "revoked release" "error code: unknown_key"
must publish --signer=rotated "$NEW"
check "rotated key without application update" offered
must tools sh -ec 'cp /feed/keys.old /feed/keys.json; cp /feed/keys.old.minisig /feed/keys.json.minisig'
refused "replayed delegation" "error code: keys_rollback"
must tools php /lab/lab.php delegate reserve 1 rotated
check "reserve takes precedence over higher counter" offered
must tools php /lab/lab.php delegate main 999999999 rotated
refused "retired root" "error code: keys_rollback"
must tools php /lab/lab.php delegate reserve 2 rotated 2
sleep 3
refused "expired delegation" "error code: keys_expired"
must tools php /lab/lab.php delegate reserve 2 rotated
must tools sh -ec 'printf " " >> /feed/keys.json'
refused "altered delegation" "error code: keys_invalid"
must tools php /lab/lab.php delegate reserve 2 rotated
must tools sh -ec 'printf "!" >> /feed/keys.json.minisig'
refused "altered delegation signature" "error code: keys_invalid"

step "refused updates"
must restore
must publish "$NEW"
check "seed verified key counter before refusal checks" offered

must publish --signer=intruder "$NEW"
refused "foreign key" "error code: unknown_key"
must publish "$NEW"
must tools sed -i 's/Lab release/Lab  release/' /feed/update.json
refused "wrong signature" "error code: invalid_signature"

must publish "$NEW"
must tools touch /feed/tamper
pos=$(feed_log_lines)
refused "modified package" "does not match the size and checksum"
check "modified package: it was fetched from the second host" grep -q "^downloads.lab /files/" <<<"$(feed_log_since "$pos")"
must tools rm /feed/tamper

must publish "$OLD"
must tools sh -ec 'mkdir -p /feed/old && cp /feed/update.json /feed/update.json.minisig /feed/old/'
sleep 2
must publish "$NEW"
check "older metadata: the newer feed is accepted first" grep -q '"error":null' <<<"$(api 'v1/selfupdate?force=1')"
must tools sh -ec 'cp /feed/old/* /feed/'
refused "older metadata" "error code: rollback"

sleep 2
must publish --expires=2 "$NEW"
sleep 4
refused "expired metadata" "error code: expired"

must publish "$NEW"
must tools touch /feed/abort
pos=$(feed_log_lines)
refused "aborted download" "The update package could not be downloaded."
check "aborted download: the transfer was cut" grep -q "aborted" <<<"$(feed_log_since "$pos")"
must tools rm /feed/abort

must docker stop -t 1 "$FEED" >/dev/null
refused "server gone" "error code: unreachable"
must docker start "$FEED" >/dev/null
sleep 2

step "the good update still works after all refusals"
sleep 1
must publish "$NEW"; pos=$(feed_log_lines)
cli_update "after refusals"
verify_updated "after refusals" "$NEW" "$pos"

########################################################################################################################
# Channels
########################################################################################################################
step "beta to stable"
sleep 2
must publish "$NEW" "$FINAL"; pos=$(feed_log_lines)
check "beta installation: $FINAL offered" grep -q "\"latest_version\":\"$FINAL\"" <<<"$(api 'v1/selfupdate?force=1')"
cli_update "beta to stable"
verify_updated "beta to stable" "$FINAL" "$pos"

step "no beta for a stable installation"
sleep 2
must publish "$FINAL" "$NEXT_BETA"; pos=$(feed_log_lines)
out=$(cli_out selfupdate:run --force); rc=$?; echo "$out"
check "stable: selfupdate:run finds nothing to do" test $rc = 0
check "stable: it says it is up to date" grep -qF "You already have the latest version, $FINAL" <<<"$out"
out=$(api 'v1/selfupdate?force=1'); echo "$out" | cut -c1-200
check "stable: the API offers no update" grep -q "\"latest_version\":\"$FINAL\",\"has_update\":false" <<<"$out"
check "stable: nothing was downloaded" bash -c '! grep -q "/download/\|/files/" <<<"$1"' _ "$(feed_log_since "$pos")"
check "stable: version still $FINAL" test "$(installed_version)" = "$FINAL"
# Positive control: the same kind of feed is offered to a beta installation.
must restore; must publish "$FINAL" "$NEXT_BETA"
check "beta: the same feed offers $NEXT_BETA" grep -q "\"latest_version\":\"$NEXT_BETA\",\"has_update\":true" <<<"$(api 'v1/selfupdate?force=1')"

step "summary ($SHA)"
printf '%s\n' "${RESULTS[@]}"
echo "PASS=$PASS FAIL=$FAIL"
[[ $FAIL == 0 && $PASS -gt 0 ]]
