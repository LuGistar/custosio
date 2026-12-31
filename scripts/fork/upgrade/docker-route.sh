# Sourced by run.sh: the Docker way ("Upgrading the containers" in assets/Docker Build.md) with the shipped Compose
# files, Apache only. The old image is built from the 2.6.0 tag. Nothing is published to the host; internal network.
# With MySQL, --db names the server of the 2.6.0 stack; the new stack runs the database of its shipped Compose file, so
# the upgrade converts the data. With MariaDB, both stacks run the given image.

DKT=
dk_files() {
	DKT=$(winpath "$(mktemp -d)")
	git -C "$REPO" show "$OLD_SHA:docker-compose.yml" > "$DKT/old.yml"
	git -C "$REPO" show "$SHA:docker-compose.yml" > "$DKT/new.yml"
}
# dk_env <file> <cron jobs> <admin password>
dk_env() {
	printf '%s\n' PANOPTICON_USING_ENV=0 PANOPTICON_CRON_JOBS=$2 PANOPTICON_DB_HOST=mysql PANOPTICON_DB_PREFIX=pnptc_ \
		MYSQL_DATABASE=panopticon MYSQL_USER=panopticon MYSQL_PASSWORD=pnpt-lab-pw MYSQL_ROOT_PASSWORD=installtest \
		TZ=UTC ADMIN_USERNAME=bootstrap "ADMIN_PASSWORD=$3" ADMIN_NAME=Bootstrap ADMIN_EMAIL=bootstrap@example.invalid > "$1"
}
dk_override() { # <file> <application image> <env file> <database image> <old|new>
	local db= wait=
	# The new stack with MySQL keeps image, command and health check of the shipped file
	if [[ $4 != mysql:* ]]; then
		db="    image: $4"$'\n''    command: !reset null'
		# The shipped health check calls mysqladmin, which MariaDB images may lack
		[ "$5" = old ] || db+=$'\n''    healthcheck:'$'\n''      test: ["CMD", "mariadb-admin", "ping", "-h127.0.0.1", "--silent"]'
	elif [ "$5" = old ]; then
		db="    image: $4"
	fi
	# Only the Compose file of 2.6.0 has this service
	[ "$5" = new ] || wait="  wait-for-db:
    image: $4
    entrypoint: []
    command: !override [\"bash\", \"-c\", \"for i in \$\$(seq 1 120); do c=\$\$(command -v mariadb-admin || command -v mysqladmin); \$\$c ping -h mysql -uroot -pinstalltest --silent 2>/dev/null && exit 0; sleep 1; done; exit 1\"]"
	# The shipped php.ini has error_reporting = 0, which would leave the container log without any PHP message
	printf '%s\n' 'error_reporting = E_ALL' 'log_errors = On' > "$DKT/zz-pnpt.ini"
	cat > "$1" <<EOT
services:
  php:
    image: $2
    build: !reset null
    container_name: !reset null
    ports: !reset []
    restart: "no"
    env_file: !override
      - $3
    volumes:
      - $DKT/zz-pnpt.ini:/usr/local/etc/php/conf.d/zz-pnpt.ini:ro
  mysql:
$db
    container_name: !reset null
    restart: "no"
    env_file: !override
      - $3
$wait
networks:
  default:
    internal: true
EOT
}
# dk_server <text> <expected major.minor>: the database server which answers, only for MySQL runs
dk_server() {
	[[ $DBIMG == mysql:* ]] || return 0
	local v; v=$(sql -e 'SELECT VERSION()')
	expect "$1: MySQL $2 (server $v)" test "$(cut -d. -f1,2 <<<"$v")" = "$2"
}
# Point dc() at one of the stacks
dk_use() { DKP=$1 DKF=$2; dc() { docker compose -p "$DKP" -f "$DKT/$DKF.yml" -f "$DKT/$DKF.override.yml" --env-file "$DKT/$DKF.env" "$@"; }; }
dk_up() {
	dc up -d > "$LOGDIR/$TAG.$DKP.up.log" 2>&1 || return 1
	dk_wait
}
dk_wait() {
	local i
	for i in $(seq 1 90); do
		dc exec -T php curl -s -o /dev/null http://localhost/index.php 2>/dev/null && return 0
		sleep 2
	done
	return 1
}
docker_route_cleanup() {
	[ -n "$DKT" ] || return 0
	local p
	for p in "$PREFIX-src old" "$PREFIX-up new" "$PREFIX-fresh new"; do
		set -- $p
		[ -f "$DKT/$2.env" ] && { dk_use $1 $2; dc down -v --remove-orphans >/dev/null 2>&1; }
	done
	rm -rf "$DKT"; DKT=
}

case_docker() {
	DBIMG=$1; local olddb=${DBIMG#mysql:} newdb=8.4; olddb=${olddb%%@*}
	CTX="docker $DBIMG"; TAG=docker-$(echo "$DBIMG" | tr -d ':.')
	local old=$PREFIX-old:${OLD_SHA:0:8} v
	docker image inspect "$IMAGE" >/dev/null 2>&1 || { ko "fork image $IMAGE missing (accept/stage.sh images-apache builds it)"; return 1; }
	if ! docker image inspect "$old" >/dev/null 2>&1; then
		[ "$(free_gb)" -ge 8 ] || { ko "less than 8 GB free, image not built"; return 1; }
		# A directory as context: with a tar on stdin .dockerignore is ignored, src/.not_docker stays in the image and
		# 2.6.0 then writes config.php into the program folder instead of the config volume
		local ctx=$LOGDIR/old-context rc
		mkdir "$ctx" && tar -C "$ctx" -xf - < "$OLD_TAR" || { ko "old release not unpacked"; return 1; }
		docker build -t "$old" "$(winpath "$ctx")" > "$LOGDIR/build-old-image.log" 2>&1; rc=$?
		rm -rf "$ctx"
		[ $rc = 0 ] || { ko "old image does not build (build-old-image.log)"; return 1; }
	fi
	info "old image $old (built locally from tag 2.6.0, not the published image), new image $IMAGE $(docker image inspect -f '{{.Id}}' "$IMAGE")"
	( # own shell: dc, appx, ... are redefined for these stacks
		FAILS=0
		trap docker_route_cleanup EXIT
		DBSVC=mysql DBHOST=mysql WEBUSER=panopticon OLDDB=panopticon
		appx() { dc exec -T -u panopticon php "$@"; }
		dbx() { dc exec -T mysql "$@"; }
		phplog_reset() { LOGSINCE=$(date +%s); sleep 1; }
		phplog_get() { dc logs --no-color --since "${LOGSINCE:-0}" php 2>&1; }
		dk_files
		facts() { appput "$DKT/facts.json" /srv/facts.json; appr chmod 666 /srv/facts.json; }
		local d=/var/www/html
		dk_env "$DKT/old.env" 0 'Bootstrap-Passw0rd-x7!'; dk_override "$DKT/old.override.yml" "$old" "$DKT/old.env" "$DBIMG" old
		dk_env "$DKT/new.env" 0 ''; dk_override "$DKT/new.override.yml" "$IMAGE" "$DKT/new.env" "$DBIMG" new

		dk_use $PREFIX-src old
		dc down -v >/dev/null 2>&1
		dk_up || { ko "2.6.0 containers do not start"; dc logs php | tail -n 30; exit 1; }
		helpers; stubs
		info "server $(sql -e 'SELECT VERSION()'), PHP $(appx php -r 'echo PHP_VERSION;')"
		dk_server "2.6.0 stack" "$olddb"
		seed $d
		websave pnptvalue-old || ko "saving a site with the custom field in 2.6.0"
		expect "old: custom user_code field stored" test "$(note_value panopticon)" = pnptvalue-old
		step $d "old backup" database:backup >/dev/null
		appx sh -c 'mkdir -p cache/extension_install; echo PNPTDATA > log/pnpt-keep.log; echo PNPTDATA > cache/extension_install/pnpt.zip'
		snap panopticon golden
		# The accounts and sites which the checks expect: kept here for the containers which come after this one
		dc cp php:/srv/facts.json "$DKT/facts.json" >/dev/null 2>&1 || ko "old: the facts file cannot be saved"
		local secret; secret=$(appx sh -c 'grep -E "[\$]secret *=" config/config.php' | tr -d '\r')
		[ -n "$secret" ] || ko "old: no installation secret in config/config.php"

		# "Once: upgrading from an image without these volumes"
		mkdir -p "$DKT/rescue/cache"
		for v in log cache/db_backups cache/extension_install; do
			expect "rescue copy of $v" dc cp "php:$d/$v" "$DKT/rescue/$v"
		done
		# As documented: MySQL has to shut down cleanly before a newer version converts its files
		dc stop -t 60 >/dev/null 2>&1

		# The copy: own project, copied volumes
		dk_use $PREFIX-up new
		dc down -v >/dev/null 2>&1
		dc create > "$LOGDIR/$TAG.create.log" 2>&1 || { ko "new stack cannot be created"; exit 1; }
		for v in panopticon_usercode panopticon_config panopticon_mysql; do
			docker run --rm --network none -v "$PREFIX-src_$v:/a:ro" -v "$PREFIX-up_$v:/b" --entrypoint sh "$old" \
				-c 'cp -a /a/. /b/' || ko "copying volume $v"
		done
		phplog_reset
		expect "new containers start on the copied volumes (up -d, no ADMIN_PASSWORD)" dk_up
		for v in log cache/db_backups cache/extension_install; do dc cp "$DKT/rescue/$v/." "php:$d/$v" >/dev/null 2>&1; done
		dc restart php >/dev/null 2>&1
		expect "starts again after copying the rescued files back" dk_wait
		phplog_get > "$LOGDIR/$TAG.start.log"
		helpers; stubs; facts
		dk_server "upgraded stack" $newdb
		snap panopticon up
		# This way runs no selfupdate:cleanup, so stored mail templates must not change at all
		data_kept upgrade golden up ""
		expect "installation secret unchanged" test -n "$secret" -a "$(appx sh -c 'grep -E "[\$]secret *=" config/config.php' | tr -d '\r')" = "$secret"
		expect "own settings kept" appx sh -c 'grep -q 777 config/config.php && grep -q Europe/Vienna config/config.php && grep -q 2525 config/config.php'
		expect "rescued files present" appx sh -c 'grep -q PNPTDATA log/pnpt-keep.log && grep -q PNPTDATA cache/extension_install/pnpt.zip && ls cache/db_backups/backup-* >/dev/null'
		expect "no CRON job with PANOPTICON_CRON_JOBS=0" test "$(appr crontab -u panopticon -l 2>/dev/null | grep -c task:run)" = 0
		expect "custom plugin still there" appx test -f user_code/Plugin/Pnptnote/Plugin.php
		expect "the new image reports $VERSION" test "$(appx sh -c "grep PANOPTICON_VERSION version.php | cut -d\' -f2" | tr -d '\r')" = "$VERSION"
		dc restart php >/dev/null 2>&1; dk_wait; snap panopticon up2
		v=$(dbdiff up up2)
		if [ -z "$v" ]; then ok "another container start changes no data"; else ko "another container start changes data: $(echo "$v" | head -n 3)"; fi
		stubs
		dbphp schema panopticon > "$LOGDIR/$TAG.schema-up.json"
		functional upgraded $d panopticon

		# The complete backup of the database as the installation guide describes it, with the application's own user
		stubs
		snap panopticon before-dump
		expect "documented backup: the dump is written" dc exec -T mysql sh -c 'd=$(command -v mysqldump || command -v mariadb-dump)
			"$d" -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --single-transaction --no-tablespaces "$MYSQL_DATABASE" > /tmp/documented.sql'
		freshdb panopticon
		expect "documented restore: the dump loads into the emptied database" dc exec -T mysql sh -c 'c=$(command -v mysql || command -v mariadb)
			"$c" -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" < /tmp/documented.sql'
		snap panopticon after-dump
		v=$(dbdiff before-dump after-dump)
		if [ -z "$v" ]; then ok "documented restore: all data is back"; else ko "documented restore: $(echo "$v" | head -n 3)"; fi

		# Back to 2.6.0: the volumes of before the upgrade (still in the source project) and the old image
		dk_use $PREFIX-up new
		dc down -v >/dev/null 2>&1
		dk_use $PREFIX-up old
		dc create > "$LOGDIR/$TAG.rollback-create.log" 2>&1 || { ko "old stack cannot be created again"; exit 1; }
		for v in panopticon_usercode panopticon_config panopticon_mysql; do
			docker run --rm --network none -v "$PREFIX-src_$v:/a:ro" -v "$PREFIX-up_$v:/b" --entrypoint sh "$old" \
				-c 'find /b -mindepth 1 -delete; cp -a /a/. /b/' || ko "rollback: copying volume $v"
		done
		expect "rollback: 2.6.0 starts again on the volumes of before the upgrade" dk_up
		# The original entrypoint runs config:create on every start, which puts the settings back to their defaults.
		# Record that, then copy the saved config.php back as the upgrade guide says.
		info "rollback: after the start of 2.6.0 config.php has $(appx sh -c 'grep -E "[\$](session_timeout|timezone|smtpport|mail_online) *=" config/config.php' | tr -d '\r' | sed 's/.*public//' | tr -s ' \t\n' ' ')"
		docker run --rm --network none -v "$PREFIX-src_panopticon_config:/a:ro" -v "$PREFIX-up_panopticon_config:/b" \
			--entrypoint sh "$old" -c 'cp -a /a/config.php /b/config.php' || ko "rollback: copying config.php back"
		expect "rollback: the saved settings are back" appx sh -c 'grep -q 777 config/config.php && grep -q Europe/Vienna config/config.php && grep -q 2525 config/config.php'
		helpers; stubs; facts
		dk_server "rollback" "$olddb"
		snap panopticon rolledback
		v=$(dbdiff golden rolledback)
		if [ -z "$v" ]; then ok "rollback: the data equals the state before the upgrade"; else ko "rollback: $(echo "$v" | head -n 3)"; fi
		functional rollback-docker $d panopticon old
		dc down -v >/dev/null 2>&1

		dk_use $PREFIX-fresh new
		dk_env "$DKT/new.env" 0 'Bootstrap-Passw0rd-x7!'
		dc down -v >/dev/null 2>&1
		if dk_up; then
			helpers
			dk_server "fresh installation" $newdb
			dbphp schema panopticon > "$LOGDIR/$TAG.schema-fresh.json"
			v=$(dbdiff schema-fresh schema-up)
			echo "$v" > "$LOGDIR/$TAG.schema-diff.txt"
			if [ -z "$v" ]; then ok "schema after the upgrade equals a new installation"; else ko "schema differs from a new installation ($TAG.schema-diff.txt)"; echo "$v" | head -n 20; fi
		else
			ko "fresh installation of the new image does not start"
		fi
		exit 0
	)
	FAILS=$(grep -c '^FAIL' "$SUMMARY")
}
