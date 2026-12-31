#!/usr/bin/env bash
# Black-box tests of the PRODUCTION Docker images (Dockerfile = apache, frankenphp.Dockerfile = frankenphp):
# what the web server publishes, which headers it sends, and how the entrypoint treats the administrator password.
# Everything runs under its own names on an internal network (no egress, no host ports) with a throw-away MariaDB.
#
# Usage: run-webroot-tests.sh --variant=apache|frankenphp [--tag=test] [--build] [--only=web|extensions|version|entrypoint|restart|upgrade] [--version=X.Y.Z] [--db-image=mysql:8.4] [--old-image=IMAGE] [--compose-dir=DIR]
#   --build  build panopticon-fork-prod-<variant>:<tag> from the work volume first (needs network for apt; base
#            images are not re-pulled). The work volume must be up to date (composer-install.sh --with-scripts).
#            It also builds <tag>-next, the same sources with a visibly changed page, for the upgrade cases.
#   --version=V  --build builds the images as version V; the image must report V. Without it a built image must
#            report 0.0.0-dev. Without --build the version is only checked when --version is given.
#   --only=upgrade runs the shipped Compose files (own project name, no host ports, internal network): from
#            --old-image (default: <variant>:before) to <tag>, then from <tag> to <tag>-next. Not part of the default run.
source "$(dirname "$0")/_common.sh"
set +e

VARIANT=""; TAG=test; BUILD=0; ONLY=""; DB_IMAGE=mariadb:11.4; OLD_IMG=""; COMPOSE_DIR=""; WANT_VERSION=""
for a in "$@"; do case "$a" in
	--variant=*) VARIANT="${a#*=}";; --tag=*) TAG="${a#*=}";; --build) BUILD=1;; --only=*) ONLY="${a#*=}";; --db-image=*) DB_IMAGE="${a#*=}";; --old-image=*) OLD_IMG="${a#*=}";; --compose-dir=*) COMPOSE_DIR="${a#*=}";; --version=*) WANT_VERSION="${a#*=}";;
	*) echo "unknown option $a" >&2; exit 2;;
esac; done
case "$VARIANT" in
	apache) DOCKERFILE=Dockerfile; APP=/var/www/html;;
	frankenphp) DOCKERFILE=frankenphp.Dockerfile; APP=/app/public;;
	*) echo "--variant=apache|frankenphp is required" >&2; exit 2;;
esac
IMG="panopticon-fork-prod-${VARIANT}:${TAG}"
P="pnpt-webroot-${VARIANT}-${TAG}"
NEXT_IMG="$IMG-next"
OLD_IMG="${OLD_IMG:-panopticon-fork-prod-${VARIANT}:before}"
case "$VARIANT" in apache) COMPOSE=docker-compose.yml;; frankenphp) COMPOSE=docker-compose-frankenphp.yml;; esac
UP_DIR=""; OLD_VOLS=""
NET="$P-net"; DB="$P-db"; WEB="$P-web"; CLIENT="$P-client"; CFG="$P-config"

if [ "$BUILD" = 1 ]; then
	VERSION_ARG=(--build-arg "PANOPTICON_VERSION=$WANT_VERSION")
	WANT_VERSION="${WANT_VERSION:-0.0.0-dev}"
	CTX="$(mktemp -d)"
	docker run --rm -v "$WORK_VOLUME:/work:ro" "$IMAGE" tar -C /work -cf - . | tar -C "$CTX" -xf - || exit 1
	WCTX="$(cygpath -m "$CTX" 2>/dev/null || echo "$CTX")"
	docker build --progress=plain "${VERSION_ARG[@]}" -f "$WCTX/$DOCKERFILE" -t "$IMG" "$WCTX"; rc=$?
	if [ $rc = 0 ] && [ "$ONLY" = upgrade ]; then
		echo '<!-- pnpt-next -->' >> "$CTX/ViewTemplates/Login/default.blade.php"
		docker build --progress=plain "${VERSION_ARG[@]}" -f "$WCTX/$DOCKERFILE" -t "$NEXT_IMG" "$WCTX"; rc=$?
	fi
	rm -rf "$CTX"
	[ $rc = 0 ] || exit $rc
fi

cleanup() {
	docker rm -f -v "$WEB" "$CLIENT" "$DB" >/dev/null 2>&1
	docker volume rm "$CFG" "$P-usercode" >/dev/null 2>&1
	docker network rm "$NET" >/dev/null 2>&1
	if [ -n "$UP_DIR" ]; then
		dc down -v >/dev/null 2>&1
		rm -rf "$UP_DIR"
	fi
	# anonymous program volumes of the old image survive "down -v" once the container was replaced
	for v in $OLD_VOLS; do docker volume rm "$v" >/dev/null 2>&1; done
	docker volume rm "$P-program" >/dev/null 2>&1
	rm -f "$SCRATCH"
}
SCRATCH="$(mktemp)"
trap cleanup EXIT
cleanup
SCRATCH="$(mktemp)"

PASS=0; FAIL=0
ok() { PASS=$((PASS+1)); echo "PASS $1"; }
ko() { FAIL=$((FAIL+1)); echo "FAIL $1"; }
check() { local name="$1"; shift; if "$@" >/dev/null 2>&1; then ok "$name"; else ko "$name"; fi; }

# Throw-away credentials, generated per run; they never leave this script and are not printed.
rnd() { od -An -N12 -tx1 /dev/urandom | tr -d ' \n'; }
DB_PASS="Db-$(rnd) \$(x)'\"#z"   # also shell and env-file metacharacters
ADMIN_PASS="Ok_$(rnd) aB'\"\$(x)!"   # spaces, quotes and $( ) must survive the entrypoint unharmed

docker network create --internal "$NET" >/dev/null || exit 1
case "$DB_IMAGE" in
	mysql:5.*|mysql:8.0*) SQL_CLIENT=mysql; DB_ARGS=(--default-authentication-plugin=mysql_native_password);;
	mysql:*) SQL_CLIENT=mysql; DB_ARGS=(--mysql-native-password=ON);;   # as in the shipped Compose files
	*) SQL_CLIENT=mariadb; DB_ARGS=();;
esac
# The official mysql image puts the password into SQL unescaped, so it cannot contain a single quote there.
[ "$SQL_CLIENT" != mysql ] || DB_PASS="${DB_PASS//\'/}"
# start_db: (re)creates the database server with the current $DB_PASS and waits until it accepts that user
start_db() {
	docker rm -f -v "$DB" >/dev/null 2>&1
	docker run -d --name "$DB" --network "$NET" --network-alias mysql --tmpfs /var/lib/mysql \
		-e MYSQL_DATABASE=panopticon -e MYSQL_USER=panopticon -e "MYSQL_PASSWORD=$DB_PASS" \
		-e "MYSQL_ROOT_PASSWORD=$ROOT_PASS" "$DB_IMAGE" "${DB_ARGS[@]}" >/dev/null || exit 1
	local i
	for i in $(seq 1 120); do
		docker exec "$DB" "$SQL_CLIENT" -h127.0.0.1 -upanopticon "-p$DB_PASS" panopticon -e 'select 1' >/dev/null 2>&1 && return 0
		sleep 1
	done
	echo "database did not start" >&2; exit 1
}
ROOT_PASS="Root-$(rnd)"
start_db
docker run -d --name "$CLIENT" --network "$NET" "$IMAGE" sleep 3600 >/dev/null || exit 1
sql() { docker exec "$DB" "$SQL_CLIENT" -N -B -upanopticon "-p$DB_PASS" panopticon -e "$1" 2>/dev/null; }
reset_db() { docker exec "$DB" "$SQL_CLIENT" -upanopticon "-p$DB_PASS" -e 'drop database panopticon; create database panopticon' >/dev/null 2>&1; }

# start_web <using_env 0|1|unset> <server name> [extra docker run options...]
start_web() {
	local using_env="$1" server_name="$2"; shift 2
	local mode_env=(-e "PANOPTICON_USING_ENV=$using_env")
	[ "$using_env" != unset ] || mode_env=()
	docker rm -f -v "$WEB" >/dev/null 2>&1
	docker run -d --name "$WEB" --network "$NET" --network-alias web -v "$CFG:$APP/config" \
		"${mode_env[@]}" -e PANOPTICON_CRON_JOBS=1 -e PANOPTICON_DB_HOST=mysql \
		-e PANOPTICON_DB_PREFIX=pnptc_ -e MYSQL_DATABASE=panopticon -e MYSQL_USER=panopticon \
		-e "MYSQL_PASSWORD=$DB_PASS" -e PANOPTICON_SECRET=throwaway0secret0for0webroot0tests \
		-e PANOPTICON_PASSWORD_HIBP=false -e "SERVER_NAME=$server_name" "$@" "$IMG" >/dev/null
}
# Wait until the server answers; fails when the container exits.
wait_up() {
	local i
	for i in $(seq 1 90); do
		[ "$(docker inspect -f '{{.State.Running}}' "$WEB" 2>/dev/null)" = true ] || return 1
		docker exec "$CLIENT" curl -sk -o /dev/null --max-time 5 "${1:-http://web/index.php}" && return 0
		sleep 1
	done
	return 1
}
# Wait for the container to stop and print its exit code; "running" when it did not stop.
wait_exit() {
	local i
	for i in $(seq 1 90); do
		if [ "$(docker inspect -f '{{.State.Running}}' "$WEB" 2>/dev/null)" = false ]; then
			docker inspect -f '{{.State.ExitCode}}' "$WEB"; return
		fi
		docker exec "$CLIENT" curl -s -o /dev/null --max-time 2 http://web/index.php && break
		sleep 1
	done
	echo running
}
ADMIN_ENV=(-e ADMIN_USERNAME=admin -e ADMIN_EMAIL=admin@example.com -e "ADMIN_NAME=Super O'Admin \$(x)")
cli() { docker exec -w "$APP" "$WEB" su panopticon -c "php cli/panopticon.php $1"; }
# Never "! producer | grep": with pipefail a match can break the pipe and turn a leak into a PASS. A command which
# cannot be executed must fail, too.
no_secret_in_logs() { docker logs "$WEB" >"$SCRATCH" 2>&1 || return 1; ! grep -qF -e "$1" "$SCRATCH"; }
in_logs() { docker logs "$WEB" >"$SCRATCH" 2>&1 || return 1; grep -qF -e "$1" "$SCRATCH"; }
lacks() { local c="$1" file="$2" pattern="$3"; docker exec "$c" cat "$file" >"$SCRATCH" 2>/dev/null || return 1; ! grep -qiE -e "$pattern" "$SCRATCH"; }

########################################################################################################################
# Entrypoint: administrator credentials
########################################################################################################################
entrypoint_cases() {
	local name pass rc
	start_db
	for name in empty:"" default:"admin" banned:"password1234" short:"Ab1!Ab1!"; do
		pass="${name#*:}"; name="${name%%:*}"
		reset_db; docker rm -f -v "$WEB" >/dev/null 2>&1; docker volume rm "$CFG" >/dev/null 2>&1
		start_web 0 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$pass"
		rc="$(wait_exit)"
		echo "case new/$name: exit=$rc"
		check "new install, $name password: refused with non-zero exit" test "$rc" != running -a "$rc" != 0
		check "new install, $name password: no user created" test "$(sql 'select count(*) from pnptc_users')" = 0
		check "new install, $name password: clear message" in_logs 'refusing to start'
		if [ -n "$pass" ] && [ "$pass" != admin ]; then
			check "new install, $name password: not in docker logs" no_secret_in_logs "$pass"
		fi
	done

	reset_db; docker rm -f -v "$WEB" >/dev/null 2>&1; docker volume rm "$CFG" >/dev/null 2>&1
	start_web 0 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS"
	check "new install, strong password: starts" wait_up
	check "new install, strong password: super user created" test "$(sql 'select count(*) from pnptc_users')" = 1
	check "log check positive control" in_logs 'Creating new user'
	check "new install, strong password: not in docker logs" no_secret_in_logs "$ADMIN_PASS"
	check "database password not in docker logs" no_secret_in_logs "$DB_PASS"

	local before after
	before="$(docker exec "$WEB" sha256sum "$APP/config/config.php" | cut -c1-64)"
	# Restart of the same container, then a NEW container on the same volume and database, without any password
	docker restart "$WEB" >/dev/null
	check "restart of the same container: starts" wait_up
	after="$(docker exec "$WEB" sha256sum "$APP/config/config.php" | cut -c1-64)"
	echo "INFO config.php rewritten by a restart: $([ "$before" = "$after" ] && echo no || echo yes)"
	start_web 0 ":80" "${ADMIN_ENV[@]}"
	check "existing installation, new container without ADMIN_PASSWORD: starts" wait_up
	check "existing installation: still exactly one user" test "$(sql 'select count(*) from pnptc_users')" = 1
	start_web 0 ":80" "${ADMIN_ENV[@]}" -e ADMIN_USERNAME=other -e ADMIN_PASSWORD=admin
	check "existing installation, other ADMIN_USERNAME and weak password: starts" wait_up
	check "existing installation: no additional super user" test "$(sql 'select count(*) from pnptc_users')" = 1
}

########################################################################################################################
# Environment hygiene and CRON, for config.php mode (0) and environment mode (1)
########################################################################################################################
runtime_cases() {
	local mode
	start_db
	for mode in 0 1; do
		reset_db; docker rm -f -v "$WEB" >/dev/null 2>&1; docker volume rm "$CFG" >/dev/null 2>&1
		start_web "$mode" ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS"
		check "env=$mode: starts" wait_up
		check "env=$mode: no ADMIN_* in /etc/environment" lacks "$WEB" /etc/environment '^ADMIN_'
		check "env=$mode: no ADMIN_PASSWORD in the web server's environment" docker exec "$WEB" bash -c \
			'found=0; for p in /proc/[0-9]*; do grep -qa environ $p/cmdline && continue; case "$(tr "\0" " " <$p/cmdline 2>/dev/null)" in apache2*|"frankenphp run"*|*cron\ *|*/cron*) found=1; tr "\0" "\n" <$p/environ | grep -q "^ADMIN_PASSWORD=" && exit 1;; esac; done; [ $found = 1 ]'
		check "env=$mode: no database credentials in /etc/environment" lacks "$WEB" /etc/environment '^MYSQL_'
		check "env=$mode: no ADMIN_* in the CRON environment file" lacks "$WEB" /etc/panopticon-cron.env 'ADMIN_(USERNAME|PASSWORD|NAME|EMAIL)='
		if [ "$mode" = 0 ]; then
			check "env=0: no database credentials in the CRON environment file" lacks "$WEB" /etc/panopticon-cron.env 'MYSQL_'
		fi
		local last="" i
		for i in $(seq 1 90); do
			last="$(sql "select value from pnptc_akeeba_common where \`key\`='panopticon.task.last.execution'")"
			[ -n "$last" ] && break
			sleep 1
		done
		check "env=$mode: CRON ran task:run" test -n "$last"
		check "env=$mode: no root-owned files in log/ cache/ tmp/" docker exec "$WEB" sh -c \
			"test -z \"\$(find $APP/log $APP/cache $APP/tmp -user root ! -name .htaccess ! -name web.config ! -path $APP/log ! -path $APP/cache ! -path $APP/tmp)\""
	done
}

########################################################################################################################
# Restarts: existing configuration, CRON entries, missing variables
########################################################################################################################
fresh() { reset_db; docker rm -f -v "$WEB" >/dev/null 2>&1; docker volume rm "$CFG" >/dev/null 2>&1; }
in_config() { docker exec "$WEB" grep -qE -e "$1" "$APP/config/config.php"; }
secret_hash() { docker exec "$WEB" sh -c "grep -E '\\\$secret ' $APP/config/config.php | sha256sum" | cut -c1-64; }
file_hash() { docker run --rm -v "$CFG:/c:ro" "$IMAGE" sha256sum /c/config.php 2>/dev/null | cut -c1-64; }
has_secret() { in_config "secret = '.{32,}'"; }
no_config() { docker run --rm -v "$CFG:/c:ro" "$IMAGE" sh -c 'test -d /c && ! test -e /c/config.php'; }
api_code() { get -H "Authorization: Bearer $1" http://web/index.php/api/v1/sites; }
cron_lines() { docker exec "$WEB" crontab -u panopticon -l | grep -c 'task:run --loop'; }

restart_cases() {
	local DB_PASS="Db-$(rnd)" ADMIN_PASS="Ok-$(rnd)-Zz!" secret hash token i code
	start_db

	echo "--- existing configuration"
	fresh
	start_web 0 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS"
	check "config: new installation starts" wait_up
	check "config: new installation is marked as set up" in_config 'finished_setup = true'
	cli "config:set session_timeout 777" >/dev/null
	token="$(docker exec -w "$APP" "$WEB" su panopticon -c 'php cli/panopticon.php token:create --username=admin' | tr -d '\r\n')"
	sleep 3 # OPcache revalidation of config.php
	code="$(api_code "$token")"; check "config: token works (got $code)" test "$code" = 200
	check "config: installation secret is set" has_secret
	secret="$(secret_hash)"; hash="$(file_hash)"
	for i in restart "new container"; do
		if [ "$i" = restart ]; then docker restart "$WEB" >/dev/null; else start_web 0 ":80" "${ADMIN_ENV[@]}"; fi
		check "$i: starts" wait_up
		check "$i: changed setting survives" in_config "session_timeout = '?777"
		check "$i: installation secret unchanged" test -n "$secret" -a "$(secret_hash)" = "$secret"
		check "$i: config.php unchanged" test -n "$hash" -a "$(file_hash)" = "$hash"
		code="$(api_code "$token")"; check "$i: API token still works (got $code)" test "$code" = 200
	done

	# Simulate a failed migration on an existing installation. Other CLI commands still work.
	check "migration: inject failure" docker exec -i -w "$APP" "$WEB" sh -c 'mv cli/panopticon.php cli/original.php && cat > cli/panopticon.php' <<'PHP'
<?php
if (($argv[1] ?? '') === 'database:update') {
    fwrite(STDERR, "simulated migration failure\n");
    exit(1);
}
require __DIR__ . '/original.php';
PHP
	docker restart "$WEB" >/dev/null
	code="$(wait_exit)"
	check "migration: update was attempted" in_logs "simulated migration failure"
	check "migration: startup failed" test "$code" = 1
	check "migration: configuration unchanged" test "$(file_hash)" = "$hash"
	start_web 0 ":80" "${ADMIN_ENV[@]}"
	check "migration: healthy replacement starts" wait_up

	# A REAL failed migration: a column is pending and the database user may not ALTER. The schema installer ignores
	# that error; database:update has to notice it.
	db_root() { docker exec "$DB" "$SQL_CLIENT" -uroot "-p$ROOT_PASS" panopticon -e "$1" >/dev/null 2>&1; }
	column() { sql "select count(*) from information_schema.columns where table_schema='panopticon' and table_name='pnptc_groups' and column_name='api_token_limit'"; }
	check "migration: revoke ALTER" db_root "REVOKE ALL PRIVILEGES ON panopticon.* FROM 'panopticon'@'%'; GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, INDEX, REFERENCES, DROP ON panopticon.* TO 'panopticon'@'%'"
	docker restart "$WEB" >/dev/null
	check "migration: nothing pending, starts without ALTER privilege" wait_up
	check "migration: make a column pending" db_root 'ALTER TABLE pnptc_groups DROP COLUMN api_token_limit'
	docker restart "$WEB" >/dev/null
	code="$(wait_exit)"; echo "case real migration failure: exit=$code"
	check "migration: real failure, startup failed" test "$code" = 1
	check "migration: real failure, missing column named" in_logs 'Missing: #__groups.api_token_limit'
	check "migration: real failure, column still absent" test "$(column)" = 0
	check "migration: real failure, configuration unchanged" test "$(file_hash)" = "$hash"
	check "migration: grant ALTER again" db_root "GRANT ALL PRIVILEGES ON panopticon.* TO 'panopticon'@'%'"
	docker start "$WEB" >/dev/null
	check "migration: starts after the privilege is restored" wait_up
	check "migration: column has been added" test "$(column)" = 1

	echo "--- incomplete configuration (interrupted before finished_setup)"
	cli "config:set finished_setup false" >/dev/null
	check "incomplete: precondition, finished_setup is false" in_config 'finished_setup = false'
	docker restart "$WEB" >/dev/null
	check "incomplete: starts" wait_up
	check "incomplete: setup is completed" in_config 'finished_setup = true'
	check "incomplete: installation secret unchanged" test "$(secret_hash)" = "$secret"
	check "incomplete: other settings kept" in_config "session_timeout = '?777"

	echo "--- database password changed in the environment"
	local old="$DB_PASS"
	DB_PASS="New-$(rnd)"; hash="$(file_hash)"
	docker exec "$DB" "$SQL_CLIENT" -uroot "-p$ROOT_PASS" -e "ALTER USER 'panopticon'@'%' IDENTIFIED BY '$DB_PASS'" >/dev/null 2>&1
	start_web 0 ":80" "${ADMIN_ENV[@]}"
	code="$(wait_exit)"; echo "case changed database password: exit=$code"
	check "changed password: refuses to start with non-zero exit" test "$code" != running -a "$code" != 0
	check "changed password: config.php unchanged" test "$(file_hash)" = "$hash"
	# The documented remedy, run without the entrypoint against the same config volume
	docker run --rm --network "$NET" -v "$CFG:$APP/config" -e "NEW_PASS=$DB_PASS" -w "$APP" --entrypoint bash "$IMG" \
		-c 'useradd panopticon 2>/dev/null; su panopticon -c '"'"'php cli/panopticon.php config:set dbpass "$NEW_PASS"'"'" >/dev/null 2>&1
	start_web 0 ":80" "${ADMIN_ENV[@]}"
	check "changed password: starts after config:set dbpass" wait_up
	check "changed password: installation secret unchanged" test "$(secret_hash)" = "$secret"

	echo "--- damaged configuration file"
	docker exec "$WEB" sh -c "printf '<?php\nclass AConfig { public \$secret = \"' > $APP/config/config.php"
	hash="$(file_hash)"
	docker restart "$WEB" >/dev/null
	code="$(wait_exit)"; echo "case damaged config.php: exit=$code"
	check "damaged config.php: refuses to start with non-zero exit" test "$code" != running -a "$code" != 0
	check "damaged config.php: not overwritten" test "$(file_hash)" = "$hash"

	echo "--- configuration cannot be created"
	fresh
	start_web 0 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS" -e MYSQL_PASSWORD=wrong-password
	code="$(wait_exit)"; echo "case config:create fails: exit=$code"
	check "config:create fails: non-zero exit" test "$code" != running -a "$code" != 0
	check "config:create fails: no config.php" no_config

	echo "--- CRON entries"
	fresh
	start_web 0 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS" -e PANOPTICON_CRON_JOBS=2
	check "cron: starts" wait_up
	docker exec "$WEB" sh -c '(crontab -u panopticon -l; echo "17 3 * * * /bin/true # operator entry") | crontab -u panopticon -'
	for i in 1 2; do docker restart "$WEB" >/dev/null; check "cron: restart $i starts" wait_up; sleep 2; done
	check "cron: exactly 2 task:run entries after two restarts (got $(cron_lines))" test "$(cron_lines)" = 2
	check "cron: operator entry kept once" test "$(docker exec "$WEB" crontab -u panopticon -l | grep -c 'operator entry')" = 1

	echo "--- configured through user_code/.env"
	fresh
	local uc="$P-usercode"
	docker volume rm "$uc" >/dev/null 2>&1
	printf '%s\n' PANOPTICON_DBDRIVER=mysqli PANOPTICON_DBHOST=mysql PANOPTICON_DBUSER=panopticon "PANOPTICON_DBPASS=$DB_PASS" \
		PANOPTICON_DBNAME=panopticon PANOPTICON_PREFIX=pnptc_ PANOPTICON_SECRET=throwaway0secret0for0webroot0tests \
		PANOPTICON_PASSWORD_HIBP=false |
		docker run --rm -i -v "$uc:/u" "$IMAGE" sh -c 'cat > /u/.env && chmod 644 /u/.env'
	start_web 0 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS" -v "$uc:$APP/user_code"
	check ".env: starts" wait_up
	check ".env: super user created" test "$(sql 'select count(*) from pnptc_users')" = 1
	check ".env: no config.php written" no_config
	docker restart "$WEB" >/dev/null
	check ".env: restart starts" wait_up
	docker rm -f -v "$WEB" >/dev/null 2>&1; docker volume rm "$uc" >/dev/null 2>&1

	echo "--- PANOPTICON_USING_ENV not set"
	fresh
	start_web unset ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS"
	check "unset: starts" wait_up
	check "unset: config.php created" in_config 'finished_setup = true'
	check "unset: super user created" test "$(sql 'select count(*) from pnptc_users')" = 1
	check "unset: log check positive control" in_logs 'Installing CRON jobs'
	check "unset: no shell error in the log" no_secret_in_logs 'integer expression'

	echo "--- PANOPTICON_CRON_JOBS not set, CRON environment file"
	fresh
	start_web 0 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS" -e PANOPTICON_CRON_JOBS=
	check "cron default: starts" wait_up
	check "cron default: exactly 1 task:run entry" test "$(cron_lines)" = 1
	check "CRON environment file: owner and mode" test "$(docker exec "$WEB" stat -c '%U %a' /etc/panopticon-cron.env)" = "panopticon 600"
}

########################################################################################################################
# Web root
########################################################################################################################
MARK=PNPTMARK
get() { docker exec "$CLIENT" curl -sk --path-as-is -L --max-redirs 3 --max-time 20 -o /tmp/body -D /tmp/head -w '%{http_code}' "$@"; }
body_has() { docker exec "$CLIENT" grep -aq -- "$1" /tmp/body; }
head_has() { docker exec "$CLIENT" grep -aiq -- "$1" /tmp/head; }

# blocked <path> [text which must not be in the body]
blocked() {
	local code; code="$(get "$BASE$1")"
	if body_has "${2:-$MARK}"; then ko "blocked $1 (content served, $code)";
	else case "$code" in 400|403|404|405) ok "blocked $1 ($code)";; *) ko "blocked $1 (status $code)";; esac; fi
}
# nocontent <path>: may be answered by the application, but never with the file's content
nocontent() {
	local code; code="$(get "$BASE$1")"
	if body_has "$MARK" || [ "$code" -ge 500 ] 2>/dev/null; then ko "no content $1 ($code)"; else ok "no content $1 ($code)"; fi
}
# served <path> <status> [text expected in the body]
served() {
	local code; code="$(get "$BASE$1")"
	if [ "$code" != "$2" ]; then ko "served $1 (status $code, expected $2)";
	elif [ -n "${3:-}" ] && ! body_has "$3"; then ko "served $1 ($code, content missing)";
	else ok "served $1 ($code)"; fi
}

web_cases() {
	# Plain passwords here, so that images with a different shell quoting are measured on equal terms.
	local DB_PASS="Db-$(rnd)" ADMIN_PASS="Ok-$(rnd)-Zz!"
	start_db
	reset_db; docker rm -f -v "$WEB" >/dev/null 2>&1; docker volume rm "$CFG" >/dev/null 2>&1
	start_web 0 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS"
	wait_up || { ko "web container did not start"; docker logs "$WEB" 2>&1 | tail -30; return; }
	BASE=http://web
	check "super user exists" test "$(sql 'select count(*) from pnptc_users')" = 1

	# Marker files. PHP markers reveal both source disclosure (PNPTMARK) and execution (PNPTEXEC).
	docker exec -i -w "$APP" "$WEB" bash -s <<'EOS'
set -e
# The leading "#" keeps the .env markers harmless: the application itself reads .env files.
mk() { mkdir -p "$(dirname "$1")"; echo "# PNPTMARK $1" > "$1"; chmod 644 "$1"; }
mkphp() { mkdir -p "$(dirname "$1")"; echo '<?php /* PNPTMARK */ echo "PNPT"."EXEC";' > "$1"; chmod 644 "$1"; }
for d in log cache cache/db_backups tmp config user_code cli vendor src includes languages ViewTemplates patches \
	assets build docs scripts templates release node_modules tests docker; do
	mk "$d/pnpt.txt"; mkphp "$d/pnpt.php"
done
for f in log/pnpt.log log/PNPT2.LOG cache/db_backups/pnpt.sql.gz tmp/pnpt.sql pnpt.sql pnpt.gz pnpt.log pnpt.bak pnpt.txt \
	.env .env.production .git/config config.php.bak config.php~ config.php.save .config.php.swp config/config.php.bak \
	media/.env media/.git/config media/pnpt.sql media/pnpt.SQL media/pnpt.sql.gz media/pnpt.log media/pnpt.bak \
	user_code/pnpt.log user_code/pnpt.json user_code/pnpt.sql.gz user_code/.env user_code/pnpt.zip; do
	mk "$f"
done
mkphp pnpt.php; mkphp media/pnpt.php; mkphp media/pnpt.Php; mkphp user_code/x.phtml
# Positive controls
mk user_code/pnpt-asset.css; mk media/pnpt-asset.css; mk media/pnpt-asset.txt
chmod -R a+rX log cache tmp config user_code media .git pnpt.* .env*
EOS
	check "markers are readable for the web server user" docker exec -w "$APP" "$WEB" su panopticon -c \
		'cat log/pnpt.log cache/db_backups/pnpt.sql.gz tmp/pnpt.sql .env media/pnpt.sql user_code/.env >/dev/null'

	echo "--- blocked paths"
	local p d
	for d in log cache cache/db_backups tmp config user_code cli vendor src includes languages ViewTemplates patches \
		assets build docs scripts templates release node_modules tests docker; do
		blocked "/$d/pnpt.txt"; blocked "/$d/pnpt.php" 'PNPT'
	done
	for p in /log/pnpt.log /log/PNPT2.LOG /cache/db_backups/pnpt.sql.gz /tmp/pnpt.sql /pnpt.sql /pnpt.gz /pnpt.log \
		/pnpt.bak /pnpt.txt /.env /.env.production /.git/config /config.php.bak /config.php~ /config.php.save \
		/.config.php.swp /config/config.php.bak /media/.env /media/.git/config /media/pnpt.sql /media/pnpt.SQL \
		/media/pnpt.sql.gz /media/pnpt.log /media/pnpt.bak /user_code/pnpt.log /user_code/pnpt.json \
		/user_code/pnpt.sql.gz /user_code/.env /user_code/pnpt.zip; do
		blocked "$p"
	done
	blocked /pnpt.php PNPT; blocked /media/pnpt.php PNPT; blocked /media/pnpt.Php PNPT; blocked /user_code/x.phtml PNPT
	blocked /composer.json '"require"'; blocked /composer.lock 'content-hash'; blocked /package.json '"dependencies"'
	blocked /package-lock.json 'lockfileVersion'; blocked /AGENTS.md '# '; blocked /AGENTS.upstream.md '# '
	blocked /START_HERE.md '# '; blocked /htaccess.txt 'RewriteRule'; blocked /defines.php 'APATH'
	blocked /version.php 'AKEEBA'; blocked /config/config.php 'dbpass'; blocked /cli/panopticon.php 'Symfony'
	blocked /vendor/composer/installed.json '"packages"'; blocked /languages/en-GB.ini 'PANOPTICON_'
	blocked /src/routes.php 'Rule'; blocked /scripts/fork/env/_common.sh 'WORK_VOLUME'
	blocked /media/ 'Index of'; blocked /media/js 'Index of'

	echo "--- blocked paths, bypass attempts"
	for p in /LOG/pnpt.log /Log/Pnpt.Log /%6c%6f%67/pnpt.log /log%2fpnpt.log /log/%70npt.log //log/pnpt.log \
		///log//pnpt.log /./log/pnpt.log /media/../log/pnpt.log /media/%2e%2e/log/pnpt.log /media/..%2flog/pnpt.log \
		/media/%2e%2e%2flog%2fpnpt.log /log/pnpt.log/ /log/pnpt.log%20 /log/pnpt.log%00.css /log/pnpt.log%3f.css \
		/log%5cpnpt.log /index.php/../log/pnpt.log /api/../log/pnpt.log /%2eenv /.ENV /media/%2eenv \
		/media/pnpt.sql%00.css /media/pnpt.sql/.css /media/pnpt.sql%20 /media//pnpt.sql /media/./pnpt.sql \
		/media/pnpt%2esql /MEDIA/pnpt.sql /.well-known/../.env /robots.txt/../.env /media/pnpt.log/ \
		/user_code/pnpt.log%00.png /user_code/pnpt.log/x.png /user_code/../.env; do
		# %-encoded or odd forms may be refused in several ways; none may return the content
		blocked "$p"
	done
	blocked /media/pnpt.php/x.css PNPT
	for p in /index.php/log/pnpt.log /index.php/.env "/index.php?x=/../log/pnpt.log" /api/v1/../../log/pnpt.log%00 \
		"/index.php/%2e%2e/log/pnpt.log"; do
		nocontent "$p"
	done

	echo "--- legitimate paths"
	served / 200 'password'
	served /index.php 200 'password'
	served "/index.php?view=login" 200 'password'
	served "/index.php?view=setup" 200
	served /media/css/theme.min.css 200
	served /media/js/main.min.js 200
	served /media/js/darkmode.min.js 200
	served /media/images/logo_colour.svg 200 '<svg'
	served /media/images/logo_bw_32.png 200
	local font; font="$(docker exec -w "$APP" "$WEB" sh -c 'find media -name "*.woff*" | head -1')"
	served "/$font" 200
	served /media/pnpt-asset.css 200 "$MARK"
	served /media/pnpt-asset.txt 200 "$MARK"
	served /user_code/pnpt-asset.css 200 "$MARK"
	served /LICENSE.txt 200 'GNU'

	echo "--- API and MCP"
	local token code
	token="$(docker exec -w "$APP" "$WEB" su panopticon -c 'php cli/panopticon.php token:create --username=admin' | tr -d '\r\n')"
	check "API token created" grep -qE '^[A-Za-z0-9+/=]{40,}$' <<<"$token"
	for p in /api/v1/sites /index.php/api/v1/sites; do
		code="$(get "$BASE$p")"; check "$p without token: 401 (got $code)" test "$code" = 401
		code="$(get -H "Authorization: Bearer $token" "$BASE$p")"; check "$p with Authorization header: 200 (got $code)" test "$code" = 200
		code="$(get -H "X-Panopticon-Token: $token" "$BASE$p")"; check "$p with X-Panopticon-Token header: 200 (got $code)" test "$code" = 200
	done
	code="$(get "$BASE/api/v1/sites?limit=1" -H "Authorization: Bearer $token")"; check "API with query string: 200 (got $code)" test "$code" = 200
	cli "config:set mcp_enabled true" >/dev/null
	sleep 3 # OPcache revalidation of config.php
	for p in /mcp /index.php/mcp; do
		code="$(get -X POST -H "Authorization: Bearer $token" -H 'Content-Type: application/json' \
			-H 'Accept: application/json, text/event-stream' \
			--data '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"t","version":"1"}}}' "$BASE$p")"
		check "$p initialize: 200 (got $code)" test "$code" = 200
	done

	echo "--- headers"
	get "$BASE/index.php" >/dev/null
	check "page: CSP" head_has "^content-security-policy: default-src 'self'; img-src"
	check "page: X-Frame-Options" head_has '^x-frame-options: SAMEORIGIN'
	check "page: X-XSS-Protection" head_has '^x-xss-protection: 1; mode=block'
	check "page: X-Content-Type-Options" head_has '^x-content-type-options: nosniff'
	check "page: Referrer-Policy" head_has '^referrer-policy: same-origin'
	check "page: no X-Powered-By" lacks "$CLIENT" /tmp/head '^x-powered-by'
	check "page: no HSTS over plain HTTP" lacks "$CLIENT" /tmp/head '^strict-transport'
	get "$BASE/media/css/theme.min.css" >/dev/null
	check "asset: CSP" head_has "^content-security-policy: default-src 'self'; img-src"
	check "asset: X-Content-Type-Options" head_has '^x-content-type-options: nosniff'
	get "$BASE/media/images/logo_colour.svg" >/dev/null
	check "SVG: scripts disabled by CSP" head_has "^content-security-policy: default-src 'self'; script-src 'none'"
	code="$(get -X TRACE "$BASE/index.php")"; check "TRACE refused: 405 (got $code)" test "$code" = 405

	if [ "$VARIANT" = frankenphp ]; then
		echo "--- default HTTPS mode (internal CA)"
		start_web 0 localhost "${ADMIN_ENV[@]}"
		local to=(--connect-to localhost:443:web:443 --connect-to localhost:80:web:80)
		for i in $(seq 1 60); do code="$(get "${to[@]}" https://localhost/index.php)"; [ "$code" = 200 ] && break; sleep 1; done
		check "HTTPS: login page 200 (got $code)" test "$code" = 200
		check "HTTPS: HSTS" head_has '^strict-transport-security: max-age=31536000'
		code="$(get "${to[@]}" https://localhost/composer.lock)"; check "HTTPS: composer.lock 404 (got $code)" test "$code" = 404
		code="$(get "${to[@]}" http://localhost/index.php)"; check "HTTP redirects to HTTPS and works (got $code)" test "$code" = 200
	fi

	extension_cases
}

########################################################################################################################
# Upgrades: no volume on the program directory, new image means new code, data survives
########################################################################################################################
dc() {
	PNPT_IMG="${PNPT_IMG:-$IMG}" MYSQL_PASSWORD="$UP_DB_PASS" docker compose -p "$P-up" --env-file "$UP_WIN/env" \
		-f "${UP_COMPOSE:-${COMPOSE_DIR:-$HOST_REPO}/$COMPOSE}" -f "$UP_WIN/override.yml" "$@"
}
in_php() { dc exec -T php sh -c "$1"; }
# Recreates the web service with the given image and waits for the login page; fails when the container exits.
up_with() {
	PNPT_IMG="$1" dc up -d >"$SCRATCH" 2>&1 || { tail -n 5 "$SCRATCH"; return 1; }
	local i id
	for i in $(seq 1 150); do
		id="$(dc ps -a -q php 2>/dev/null)"
		[ "$(docker inspect -f '{{.State.Running}}' "$id" 2>/dev/null)" = true ] || return 1
		in_php 'curl -s -o /dev/null --max-time 5 http://127.0.0.1/index.php' 2>/dev/null && return 0
		sleep 1
	done
	return 1
}
program_volume() { docker inspect -f '{{range .Mounts}}{{if eq .Destination "'"$APP"'"}}{{.Name}}{{end}}{{end}}' "$(dc ps -a -q php)"; }
no_program_volume() { local v; v="$(program_volume)" && [ -z "$v" ]; }
page_has() { in_php 'curl -sL --max-time 20 http://127.0.0.1/index.php' >"$SCRATCH" 2>/dev/null && grep -q -e "$1" "$SCRATCH"; }
page_lacks() { in_php 'curl -sL --max-time 20 http://127.0.0.1/index.php' >"$SCRATCH" 2>/dev/null && grep -q '<form' "$SCRATCH" && ! grep -q -e "$1" "$SCRATCH"; }
# The program file in the running container is the one shipped in the given image
same_code() {
	local a b f=src/CliCommand/ConfigCreate.php
	a="$(in_php "sha256sum $APP/$f" | cut -c1-64)"
	b="$(docker run --rm --network none --entrypoint sha256sum "$1" "$APP/$f" | cut -c1-64)"
	[ -n "$a" ] && [ "$a" = "$b" ]
}
# The server answers, but neither with 200 nor with the file's content
sh_not_served() {
	local code
	code="$(in_php "curl -s -o /tmp/pnpt-body -w '%{http_code}' --max-time 20 http://127.0.0.1$1")" || return 1
	[ "$code" != 200 ] && [ "$code" != 000 ] && in_php '! grep -q PNPTDATA /tmp/pnpt-body 2>/dev/null'
}
DATA_FILES="log/pnpt-keep.log cache/db_backups/pnpt.sql cache/extension_install/pnpt.zip user_code/pnpt.txt"
seed_data() {
	in_php "cd $APP && mkdir -p cache/db_backups cache/extension_install && for f in $DATA_FILES; do echo PNPTDATA > \$f; done"
	in_php "cd $APP && su panopticon -c 'php cli/panopticon.php config:set session_timeout 777'"
}
has_data() { in_php "grep -q PNPTDATA $APP/$1"; }
check_config_kept() {
	check "$1: changed setting survives" in_php "grep -q \"session_timeout = '777'\" $APP/config/config.php"
	check "$1: user_code kept" has_data user_code/pnpt.txt
}

upgrade_cases() {
	local ovr_db oldvol f

	echo "--- image metadata"
	for f in "$IMG" "$NEXT_IMG"; do
		check "no VOLUME on the program directory or above ($f)" sh -c \
			"v=\"\$(docker image inspect -f '{{range \$k, \$x := .Config.Volumes}}{{\$k}} {{end}}' $f)\" || exit 1; case \" \$v\" in *' $APP '*|*' ${APP%/*} '*) exit 1;; esac"
	done

	UP_DIR="$(mktemp -d)"; UP_WIN="$(cygpath -m "$UP_DIR" 2>/dev/null || echo "$UP_DIR")"
	UP_DB_PASS="Db-$(rnd)"
	printf '%s\n' PANOPTICON_USING_ENV=0 PANOPTICON_CRON_JOBS=1 PANOPTICON_DB_HOST=mysql PANOPTICON_DB_PREFIX=pnptc_ \
		MYSQL_DATABASE=panopticon MYSQL_USER=panopticon "MYSQL_PASSWORD=$UP_DB_PASS" "MYSQL_ROOT_PASSWORD=Root-$(rnd)" \
		ADMIN_USERNAME=admin "ADMIN_PASSWORD=Ok-$(rnd)-Zz!" ADMIN_EMAIL=admin@example.com ADMIN_NAME=Admin \
		SERVER_NAME=:80 PANOPTICON_PASSWORD_HIBP=false >"$UP_DIR/env"
	cat >"$UP_DIR/override.yml" <<EOT
services:
  php:
    image: \${PNPT_IMG}
    build: !reset null
    container_name: !reset null
    ports: !reset []
    restart: "no"
    env_file: !override
      - $UP_WIN/env
  mysql:
    container_name: !reset null
    restart: "no"
    env_file: !override
      - $UP_WIN/env
networks:
  default:
    internal: true
EOT

	echo "--- environment mode without a configured secret"
	fresh
	start_web 1 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS" -e PANOPTICON_SECRET= \
		-e PANOPTICON_DBDRIVER=mysqli -e PANOPTICON_DBHOST=mysql -e PANOPTICON_DBUSER=panopticon \
		-e "PANOPTICON_DBPASS=$DB_PASS" -e PANOPTICON_DBNAME=panopticon -e PANOPTICON_PREFIX=pnptc_
	check "no secret: starts" wait_up
	check "no secret: warns that the secret will not survive" in_logs 'only stored in tmp/secret.php'
	docker rm -f -v "$WEB" >/dev/null 2>&1

	echo "--- transition: $OLD_IMG -> $IMG"
	# The old installation was created with the Compose file of its time, without the data directory volumes
	sed -E '/panopticon_(log|db_backups|extension_install)/d' "${COMPOSE_DIR:-$HOST_REPO}/$COMPOSE" >"$UP_DIR/before.yml"
	UP_COMPOSE="$UP_WIN/before.yml" check "transition: old installation starts" up_with "$OLD_IMG"
	seed_data >/dev/null
	oldvol="$(program_volume)"; OLD_VOLS="$oldvol"
	echo "old anonymous program volume: ${oldvol:-none}"
	# documented rescue, before the upgrade
	mkdir -p "$UP_DIR/rescue/cache"
	dc cp "php:$APP/log" "$UP_WIN/rescue/log" >/dev/null 2>&1
	dc cp "php:$APP/cache/db_backups" "$UP_WIN/rescue/cache/db_backups" >/dev/null 2>&1
	dc cp "php:$APP/cache/extension_install" "$UP_WIN/rescue/cache/extension_install" >/dev/null 2>&1
	check "transition: plain 'up -d' with the new image starts" up_with "$IMG"
	check "transition: new program code runs" same_code "$IMG"
	check "transition: no volume on the program directory" no_program_volume
	check_config_kept transition
	# without this, the restore below would hide where the data would have gone
	check "transition: program log directory is a named volume" test -n "$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "'"$APP/log"'"}}{{.Name}}{{end}}{{end}}' "$(dc ps -a -q php)")"
	for f in log cache/db_backups cache/extension_install; do
		dc cp "$UP_WIN/rescue/$f/." "php:$APP/$f" >/dev/null 2>&1
	done
	dc restart php >/dev/null 2>&1
	check "transition: starts after restoring the rescued files" up_with "$IMG"
	for f in $DATA_FILES; do check "transition: $f present" has_data "$f"; done
	if [ -n "$oldvol" ]; then
		if docker run --rm --network none -v "$oldvol:/old:ro" --entrypoint grep "$IMG" \
			PNPTDATA /old/log/pnpt-keep.log >"$SCRATCH" 2>&1; then
			ok "transition: the old volume is still there for a late rescue"
		else
			ko "transition: the old volume is still there for a late rescue"; tail -n 3 "$SCRATCH"
			docker volume inspect -f '{{.Name}}' "$oldvol"
		fi
	fi
	dc down -v >/dev/null 2>&1

	echo "--- update between two new images"
	check "update: installation starts" up_with "$IMG"
	seed_data >/dev/null
	check "update: page of the first image, compiled once" page_lacks pnpt-next
	check "update: compiled templates exist before the update" in_php "test -n \"\$(ls -A $APP/tmp/compiled_templates)\""
	check "update: 'up -d' with the next image starts" up_with "$NEXT_IMG"
	check "update: the changed page is served (no old code or template)" page_has pnpt-next
	check "update: no volume on the program directory" no_program_volume
	check_config_kept update
	for f in $DATA_FILES; do check "update: $f present" has_data "$f"; done
	for f in /log/pnpt-keep.log /cache/db_backups/pnpt.sql /cache/extension_install/pnpt.zip; do
		check "update: $f not served from its volume" sh_not_served "$f"
	done
	dc down -v >/dev/null 2>&1

	echo "--- a volume with other program files mounted on the program directory"
	local prog="$P-program" src
	for src in "$OLD_IMG" "$IMG" "$NEXT_IMG"; do
		fresh; docker volume rm "$prog" >/dev/null 2>&1
		docker run --rm --network none -v "$prog:$APP" --entrypoint true "$src"
		start_web 0 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS" -v "$prog:$APP"
		if [ "$src" = "$IMG" ]; then
			check "mounted files of the same image: starts" wait_up
			continue
		fi
		local code; code="$(wait_exit)"
		check "mounted files of $src: exits with an error (got $code)" test "$code" != running -a "$code" != 0
		check "mounted files of $src: message names the reason" in_logs 'do not belong to this image'
		check "mounted files of $src: database untouched" test -z "$(sql 'show tables')"
	done
	docker rm -f -v "$WEB" >/dev/null 2>&1; docker volume rm "$prog" >/dev/null 2>&1
}

########################################################################################################################
# PHP extensions the application needs or can use, for the command line and for the web server
########################################################################################################################
extension_cases() {
	local probe
	probe="$(cat <<'EOT'
<?php
$need = ['bcmath', 'curl', 'dom', 'gmp', 'intl', 'json', 'mbstring', 'mysqli', 'openssl', 'pdo_mysql', 'redis',
	'SimpleXML', 'sockets', 'sodium', 'Zend OPcache', 'zip', 'zlib'];
$missing = array_filter($need, fn($e) => !extension_loaded($e));
echo 'SAPI=' . PHP_SAPI . ' missing=' . implode(',', $missing) . ';';
EOT
)"
	echo "--- PHP extensions"
	start_web 0 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS"
	check "extensions: container starts" wait_up
	printf '%s\n' "$probe" | docker exec -i "$WEB" php >"$SCRATCH" 2>&1
	echo "CLI probe: $(tail -n 1 "$SCRATCH")"
	check "CLI: no extension missing" grep -q '^SAPI=cli missing=;' "$SCRATCH"
	# The web server only executes the front controller, so it is replaced in this throw-away container
	printf '%s\n' "$probe" | docker exec -i -u panopticon "$WEB" sh -c "cat > $APP/index.php"
	sleep 3 # OPcache revalidation
	get http://web/index.php >/dev/null
	echo "web probe: $(docker exec "$CLIENT" head -c 300 /tmp/body)"
	check "web SAPI: no extension missing" body_has '^SAPI=[a-z0-9-]* missing=;'
	[ -z "$WANT_VERSION" ] || version_cases
}

########################################################################################################################
# The image reports the version it was built as (needs a running web container)
########################################################################################################################
version_cases() {
	local reported
	reported="$(docker exec -w "$APP" "$WEB" php -r 'define("AKEEBA", 1); require "version.php"; echo AKEEBA_PANOPTICON_VERSION;')"
	check "version.php of the image is $WANT_VERSION (got $reported)" test "$reported" = "$WANT_VERSION"
	reported="$(cli '--version --no-ansi' 2>&1 | tail -n 1)"
	echo "CLI reports: $reported"
	check "CLI reports $WANT_VERSION" grep -qF -e "$WANT_VERSION" <<<"$reported"
}

version_only() {
	[ -n "$WANT_VERSION" ] || { echo "--only=version needs --version or --build" >&2; exit 2; }
	start_web 0 ":80" "${ADMIN_ENV[@]}" -e "ADMIN_PASSWORD=$ADMIN_PASS"
	check "version: container starts" wait_up
	version_cases
}

case "$ONLY" in
	extensions) extension_cases;;
	version) version_only;;
	upgrade) upgrade_cases;;
	web) web_cases;;
	entrypoint) entrypoint_cases; runtime_cases; restart_cases;;
	restart) restart_cases;;
	"") web_cases; entrypoint_cases; runtime_cases; restart_cases;;
	*) echo "invalid --only" >&2; exit 2;;
esac
echo "$VARIANT:$TAG image=$(docker image inspect -f '{{.Id}}' "$IMG") PASS=$PASS FAIL=$FAIL"
[ "$FAIL" = 0 ] && [ "$PASS" -gt 0 ]
