#!/usr/bin/env bash
# Lab of one matrix combination and the scenarios run in it. Sourced by run.sh; `combo` runs in a subshell.

SITE_URL=https://joomla.lab/api
declare -A OLD=([5.4.12]=5.4.11 [6.2.2]=6.2.1)

# Checks each scenario must report; a missing one fails the run, so an early abort cannot look green.
declare -A EXPECTED=(
	[1]="1-wrong-token 1-wrong-url 1-unknown-host 1-add-site 1-scanner-control 1-no-secret-leak"
	[2]="2-control 2-site-info 2-extensions"
	[3]="3-control 3-detected 3-feed-503 3-feed-reset 3-before-install 3-installed"
	[4]="4-detected 4-before-update 4-core-updated 4-central-sees-new"
	[5]="5-not-configured 5-no-request 5-clean 5-control 5-modified"
	[6]="6-control 6-error-state 6-api-refresh-reports-failure 6-api-extensions-reports-failure 6-cli-refresh-reports-failure 6-recovered"
	[7]="7-before 7-patch-installed 7-task-query"
	[8]="8-logging-control 8-add-refused 8-asked-entered-address 8-existing-api-refresh 8-existing-recorded 8-no-credentials-elsewhere"
)

report() { # status id detail
	printf '%-7s %s %s\n' "$1" "$2" "${3:-}"
	echo "$NAME $1 $2 ${3:-}" >> "$RESULTS"
}
check() { # id detail command...
	local id=$1 detail=$2; shift 2
	if "$@"; then report PASS "$id" "$detail"; else report FAIL "$id" "$detail"; fi
}
# A control must fail: it proves that the assertion can tell the disturbed state apart.
control() { # id detail command...
	local id=$1 detail=$2; shift 2
	if "$@"; then report FAIL "$id" "the assertion also holds without the expected state: $detail"
	else report PASS "$id" "assertion fails as it must: $detail"; fi
}
broken() { [ "$BREAK" = "$1" ] && echo "!!! --break=$1: disturbing scenario $1 !!!"; }

central() { docker exec -w /work "$PREFIX-central" "$@"; }
site() { docker exec -u www-data -w /var/www/html "$PREFIX-site" "$@"; }
dbq() { docker exec -i "$PREFIX-db" sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb -uroot -N'; }
api() { central php /e2e/api.php "$@"; }
cli() { central timeout 600 php cli/panopticon.php --no-ansi "$@"; }

# Controlled clock: every tick moves the central server (libfaketime) and its database sessions (init_connect, which
# does not apply to the site's root account) 16 minutes ahead, so that the installed schedule becomes due, then runs
# the real task runner.
tick() {
	OFFSET=$((OFFSET + 960))
	echo "SET GLOBAL init_connect='SET timestamp = UNIX_TIMESTAMP() + $OFFSET';" | dbq
	docker exec -w /work -e "FAKETIME=+${OFFSET}s" -e FAKETIME_DONT_FAKE_MONOTONIC=1 \
		-e LD_PRELOAD=/usr/lib/x86_64-linux-gnu/faketime/libfaketime.so.1 "$PREFIX-central" \
		sh -c 'echo "--- tick $FAKETIME"; timeout 600 php cli/panopticon.php --no-ansi task:run -v 2>&1' >> "$WORK/$NAME-runner.log" &
	wait $! || { echo "task:run failed (exit $?)"; return 1; }
}

site_config() { api GET "v1/site/$SITE_ID" "\$d['config'] ?? null"; }
cfg() { api GET "v1/site/$SITE_ID" "\$d['config']$1 ?? null"; }
ext() { # expression over $e, the extension with element $1
	api GET "v1/site/$SITE_ID/extensions" "(function(\$l){ foreach (\$l as \$i => \$e) if ((\$e['element'] ?? '') === '$1') { return $2; } return null; })(\$d['extensions'] ?? [])"
}
offered() { ext pnpte2e "\$e['version']['new'] ?? null"; }
installed_on_site() { docker exec "$PREFIX-site" sed -n 's:.*<version>\(.*\)</version>.*:\1:p' "$1" | head -1; }
plugin_version() { installed_on_site /var/www/html/plugins/system/pnpte2e/pnpte2e.xml; }
core_version() { site php cli/joomla.php --version --no-ansi | grep -Eo '[0-9]+\.[0-9]+\.[0-9]+' | head -1; }
is() { [ "$1" = "$2" ]; }
feed() { central php /e2e/fixtures.php feed "$1"; }
outage() { central sh -c "mkdir -p /srv/control && echo $2 > /srv/control/$1"; }
restore() { central rm -f "/srv/control/$1"; }
lab_requests() { docker logs "$PREFIX-lab" 2>&1 | grep -c "^REQ $1 " || true; }
site_requests() { docker exec "$PREFIX-site" sh -c "grep -c '$1' /tmp/pnpt-access.log || true"; }

wait_for() { # description command...
	local what=$1 i; shift
	for i in $(seq 1 120); do "$@" >/dev/null 2>&1 && return 0; sleep 1; done
	echo "timed out waiting for $what" >&2
	return 1
}

# Sites start one patch release behind only where scenario 4 has to update them.
start_version() {
	if [[ " $SCENARIOS " == *" 4 "* || " $SCENARIOS " == *" 7 "* ]]; then echo "${OLD[$1]}"; else echo "$1"; fi
}

start_lab() {
	local joomla=$1 old octet
	old=$(start_version "$1")
	export DB_ROOT_PASS PNP_DB_PASS ADMIN_PASS
	DB_ROOT_PASS=$(random) PNP_DB_PASS=$(random) ADMIN_PASS="Aa1!$(random)"
	# 198.18.0.0/15 is reserved for benchmarking (RFC 2544).
	for octet in $(seq $((RANDOM % 200)) 250); do
		docker network create --internal --subnet "198.18.$octet.0/24" "$PREFIX-net" >/dev/null 2>&1 && break
	done
	docker network inspect -f 'network: internal={{.Internal}} subnet={{(index .IPAM.Config 0).Subnet}}' "$PREFIX-net"
	docker volume create "$PREFIX-srv" >/dev/null

	docker create --name "$PREFIX-central" --network "$PREFIX-net" --network-alias central -v "$PREFIX-srv:/srv" \
		-e PNP_DB_PASS -e ADMIN_PASS "$CENTRAL_IMAGE" sh /e2e/start.sh >/dev/null
	docker cp "$(host_path "$E2E/central")" "$PREFIX-central:/e2e"
	docker start "$PREFIX-central" >/dev/null
	docker exec -i "$PREFIX-central" sh -c 'tar -xf - -C /work' < "$CENTRAL_TAR"

	# Lab content. The signed core update metadata keeps its original host names; only the lab CA is added.
	central sh /e2e/tls.sh
	central sh -c 'mkdir -p /srv/joomla /srv/www/update.joomla.org/cms /srv/www/endoflife.date/api /srv/control'
	local dir path
	path=$(cat "$CACHE/joomla/update-path-$joomla.txt")
	dir=$(dirname "$path")
	central mkdir -p "/srv/www/$dir"
	docker cp "$(host_path "$CACHE/joomla/$(basename "$path")")" "$PREFIX-central:/srv/www/$path"
	docker cp "$(host_path "$CACHE/tuf")/." "$PREFIX-central:/srv/www/update.joomla.org/cms/"
	docker cp "$(host_path "$CACHE/joomla/Joomla_$old-Stable-Full_Package.zip")" "$PREFIX-central:/srv/joomla/full.zip"
	docker cp "$(host_path "$CACHE/joomla/Joomla_$joomla-Stable-Full_Package.zip")" "$PREFIX-central:/srv/joomla/new-full.zip"
	docker cp "$(host_path "$REPO/docker/fork-dev/stubs/fixtures/php.json")" "$PREFIX-central:/srv/www/endoflife.date/api/php.json"
	central php /e2e/fixtures.php plugin 1.0.0 2.0.0
	feed 1.0.0
	central sh -c 'chmod -R a+rX /srv && touch /srv/tls/ready'

	docker run -d --pull=never --name "$PREFIX-lab" --network "$PREFIX-net" \
		--network-alias feeds.lab --network-alias sums.lab --network-alias update.joomla.org \
		--network-alias downloads.joomla.org --network-alias endoflife.date --network-alias getpanopticon.com \
		--network-alias github.com --network-alias moved.lab --network-alias other.lab -v "$PREFIX-srv:/srv:ro" -v "$(host_path "$E2E/lab"):/lab:ro" \
		"$CENTRAL_IMAGE" node /lab/server.js >/dev/null

	MARIADB_ROOT_PASSWORD=$DB_ROOT_PASS docker run -d --pull=never --name "$PREFIX-db" --network "$PREFIX-net" \
		--network-alias db --tmpfs /var/lib/mysql -e MARIADB_ROOT_PASSWORD -e MARIADB_DATABASE=joomla "$DB_IMAGE" >/dev/null
	wait_for database docker exec "$PREFIX-db" healthcheck.sh --connect --innodb_initialized
	printf "CREATE DATABASE panopticon; CREATE USER 'pnp'@'%%' IDENTIFIED BY '%s'; GRANT ALL ON panopticon.* TO 'pnp'@'%%';\n" "$PNP_DB_PASS" | dbq

	docker run -d --pull=never --name "$PREFIX-site" --network "$PREFIX-net" --network-alias joomla.lab \
		--tmpfs /var/www/html -v "$PREFIX-srv:/srv:ro" -v "$(host_path "$E2E/site/setup.sh"):/setup.sh:ro" \
		-e DB_ROOT_PASS -e ADMIN_PASS --entrypoint sh "${WEB_IMAGES[$joomla]}" /setup.sh >/dev/null
	wait_for "site web server" docker exec "$PREFIX-site" sh -c 'test -f /tmp/pnpt-ready && curl -s -o /dev/null http://127.0.0.1/'
}

setup_site() { # connector
	docker cp "$(host_path "$E2E/central/argv.php")" "$PREFIX-site:/tmp/argv.php"
	site php /tmp/argv.php /var/www/html/installation/joomla.php install --site-name=e2e --admin-user=Admin \
		--admin-username=admin --admin-password=@env:ADMIN_PASS --admin-email=admin@example.com --db-type=mysqli \
		--db-host=db --db-user=root --db-pass=@env:DB_ROOT_PASS --db-name=joomla --db-prefix=jtest_ --db-encryption=0 \
		--public-folder= --no-interaction >/dev/null
	docker exec "$PREFIX-site" rm -rf /var/www/html/installation
	local package=$ZIP
	[ "$1" = upstream ] && package=$UPSTREAM
	docker cp "$(host_path "$package")" "$PREFIX-site:/tmp/connector.zip"
	docker exec "$PREFIX-site" chmod 644 /tmp/connector.zip /tmp/argv.php
	site php cli/joomla.php extension:install --path=/tmp/connector.zip --no-interaction >/dev/null
	docker exec "$PREFIX-site" php -r 'echo "site: PHP ", PHP_VERSION, PHP_EOL;'
	is "$(core_version)" "$(start_version "$JOOMLA_NEW")" || { echo "unexpected start version" >&2; return 1; }
	echo "site: Joomla $(core_version), connector $(installed_on_site /var/www/html/administrator/components/com_panopticon/panopticon.xml)"
}

setup_central() {
	wait_for "central web server" central curl -s -o /dev/null http://127.0.0.1:8080/
	central php /e2e/argv.php /work/cli/panopticon.php config:create --driver=mysqli --host=db --user=pnp \
		--password=@env:PNP_DB_PASS --name=panopticon --prefix=ak_ >/dev/null
	cli database:update >/dev/null
	cli config:set siteinfo_freq 15 >/dev/null
	cli config:set max_execution 180 >/dev/null
	cli config:set mail_online 0 >/dev/null
	cli config:tasks:install >/dev/null
	central php /e2e/argv.php /work/cli/panopticon.php user:create --username=e2eadmin --password=@env:ADMIN_PASS \
		--email=admin@example.com >/dev/null
	central sh -c 'umask 077 && php cli/panopticon.php token:create --username=e2eadmin > /e2e-secrets/api-token &&
		printf %s "$ADMIN_PASS" > /e2e-secrets/admin-password && printf %s "$PNP_DB_PASS" > /e2e-secrets/central-db-password'
	printf %s "$DB_ROOT_PASS" | docker exec -i "$PREFIX-central" sh -c 'umask 077; cat > /e2e-secrets/db-root-password'
	site php cli/joomla.php panopticon:token:get -u admin --no-ansi -q | grep -E '^[A-Za-z0-9+/=]{20,}' | tail -1 |
		docker exec -i "$PREFIX-central" sh -c 'umask 077; tr -d "\r\n " > /e2e-secrets/site-token; test -s /e2e-secrets/site-token'
	# A plausible but invalid token for the rejection test.
	central php -r '$p = explode(":", base64_decode(file_get_contents("/e2e-secrets/site-token")));
		$p[2] = strrev($p[2]); file_put_contents("/e2e-secrets/wrong-token", base64_encode(implode(":", $p)));'
}

# Without "none" the scheduled update director installs patch releases on its own, whenever a tick happens to run it.
# Scenario 7 tests exactly that default and empties the variable.
UPDATE_FLAG=--update-action=none
add_site() { # token-file url output-file
	local code=0
	central php /e2e/argv.php /work/cli/panopticon.php site:add "$2" --name=e2e --token="@file:/e2e-secrets/$1" \
		$UPDATE_FLAG \
		> "$WORK/$NAME-$3" 2>&1 || code=$?
	docker cp "$(host_path "$WORK/$NAME-$3")" "$PREFIX-central:/e2e-out/$3" || return 1
	return $code
}
# The exception message as the console prints it: the block after "In <file> line N:".
error_message() { awk '/^In .* line [0-9]+:/ {f=1; next} /^site:add / {f=0} f && NF' "$1"; }
# A failed attempt must say why in a sentence (a bare exception class name does not), without a crash dump.
rejected() { # token-file url output-file required-pattern [forbidden-pattern]
	if add_site "$1" "$2" "$3"; then echo "site:add unexpectedly succeeded"; return 1; fi
	error_message "$WORK/$NAME-$3" | sed 's/^/    | /'
	local said
	said=$(error_message "$WORK/$NAME-$3" | tr -s '[:space:]' ' ')
	grep -Eiq "$4" <<< "$said" || { echo "the message does not say: $4"; return 1; }
	if [ -n "${5:-}" ] && grep -Eiq "$5" <<< "$said"; then echo "the message wrongly says: $5"; return 1; fi
	error_message "$WORK/$NAME-$3" | grep -v 'Akeeba\\Panopticon\\' | grep -Eq '[A-Za-z]{3,} [A-Za-z]{2,}' &&
		! grep -Eq 'Fatal error|Stack trace|#0 /' "$WORK/$NAME-$3"
}

# Called where `set -e` has no effect, therefore every step which collects evidence is checked by hand.
leak_scan() {
	docker logs "$PREFIX-central" > "$WORK/$NAME-central.log" 2>&1 || return 1
	docker logs "$PREFIX-lab" > "$WORK/$NAME-lab.log" 2>&1 || return 1
	docker exec "$PREFIX-site" sh -c 'cat /tmp/pnpt-access.log /var/www/html/administrator/logs/*.php 2>/dev/null; true' > "$WORK/$NAME-site.log" 2>&1 || return 1
	docker logs "$PREFIX-site" >> "$WORK/$NAME-site.log" 2>&1 || return 1
	central sh -c 'rm -rf /e2e-out/host && mkdir -p /e2e-out/host' || return 1
	local f files=("$WORK/$NAME"-*.log "$LOG_DIR/run-$RUN.log") copied
	for f in "${files[@]}"; do
		docker cp "$(host_path "$f")" "$PREFIX-central:/e2e-out/host/$(basename "$f")" || return 1
	done
	# At least central, lab, site and run log; all of them have to have arrived.
	copied=$(central sh -c 'ls /e2e-out/host | wc -l') || return 1
	if [ "${#files[@]}" -lt 4 ] || [ "$copied" -ne "${#files[@]}" ]; then
		echo "leak scan: $copied of ${#files[@]} host logs present"
		return 1
	fi
	central php /e2e/scan.php /e2e-out /work/log
}

scenario_1() {
	local token=site-token
	echo "site's own answer to the invalid token: $(central php -r '$t = trim(file_get_contents("/e2e-secrets/wrong-token"));
		$c = curl_init("https://joomla.lab/api/index.php/v1/extensions");
		curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ["X-Joomla-Token: $t",
			"Authorization: Bearer $t", "Accept: application/vnd.api+json"]]);
		$b = curl_exec($c); echo "HTTP ", curl_getinfo($c, CURLINFO_HTTP_CODE), " ", substr($b, 0, 200);')"
	check 1-wrong-token "site:add with an invalid token is refused with a message" rejected wrong-token "$SITE_URL" add-wrong-token.log "API Token is invalid" "password"
	check 1-wrong-url "site:add with a wrong path is refused with a message" rejected site-token https://joomla.lab/nothing/api add-wrong-url.log "check the URL" "Installer"
	check 1-unknown-host "site:add with an unknown host is refused with a message" rejected site-token https://nowhere.lab/api add-unknown-host.log "hostname"
	broken 1 && token=wrong-token
	check 1-add-site "site:add with the valid token succeeds (connection test)" add_site "$token" "$SITE_URL" add-site.log
	SITE_ID=$(api GET v1/sites '$d[0]["id"] ?? ($d["items"][0]["id"] ?? null)')
	echo "site id: $SITE_ID"
	central sh -c 'cp /e2e-secrets/site-token /e2e-out/canary.tmp'
	control 1-scanner-control "a planted token is found by the scan" central php /e2e/scan.php /e2e-out/canary.tmp
	central rm -f /e2e-out/canary.tmp
	check 1-no-secret-leak "no token or password in command output, API errors and logs" leak_scan
}

has_test_plugin() { is "$(ext pnpte2e "\$e['version']['current'] ?? null")" 1.0.0; }

scenario_2() {
	# Installed after the site was added, so only a real fetch can show it.
	docker exec "$PREFIX-site" cp /srv/www/feeds.lab/pnpte2e/pnpte2e-1.0.0.zip /tmp/plugin.zip
	docker exec "$PREFIX-site" chmod 644 /tmp/plugin.zip
	site php cli/joomla.php extension:install --path=/tmp/plugin.zip --no-interaction >/dev/null
	control 2-control "the new extension is unknown before the fetch" has_test_plugin
	broken 2 && docker network disconnect "$PREFIX-net" "$PREFIX-site"
	echo "refresh: $(api POST "v1/site/$SITE_ID/refresh" | head -c 300)"
	echo "extensions: $(api POST "v1/site/$SITE_ID/extensions" | head -c 300)"
	if [ "$BREAK" = 2 ]; then docker network connect --alias joomla.lab "$PREFIX-net" "$PREFIX-site"; fi

	local php current latest
	php=$(docker exec "$PREFIX-site" php -r 'echo PHP_VERSION;')
	current=$(cfg "['core']['current']['version']")
	echo "central: Joomla $current, PHP $(cfg "['core']['php']"); site: Joomla $(core_version), PHP $php"
	info_ok() { is "$current" "$(core_version)" && is "$(cfg "['core']['php']")" "$php"; }
	check 2-site-info "Joomla and PHP version match the site" info_ok
	local connector
	connector=$(installed_on_site /var/www/html/administrator/components/com_panopticon/panopticon.xml)
	list_ok() { has_test_plugin && is "$(ext pkg_panopticon "\$e['version']['current'] ?? null")" "$connector"; }
	check 2-extensions "list contains the connector $connector and the new plugin 1.0.0" list_ok
}

detected() { is "$(offered)" 2.0.0; }

# The site's clock cannot be moved with the central server's, so the time which would have passed is taken off the site's
# own "last checked" stamps. Only Joomla's cache ages; nothing the central server stores is touched.
age_site_cache() { echo 'UPDATE joomla.jtest_update_sites SET last_check_timestamp = GREATEST(0, last_check_timestamp - 25200);' | dbq; }
site_tick() { age_site_cache; tick; }

scenario_3() {
	feed 1.0.0
	site_tick
	control 3-control "no update while the feed offers the installed version" detected
	broken 3 || feed 2.0.0
	tick
	echo "within the site's 6 hour cache: offered=$(offered)"
	site_tick
	check 3-detected "scheduled fetch offers 2.0.0 (offered: $(offered))" detected

	local mode
	for mode in 503 reset; do
		outage feeds.lab "$mode"
		local before
		before=$(lab_requests feeds.lab)
		site_tick
		echo "during outage ($mode): offered=$(offered) error=$(cfg "['extensions']['lastErrorMessage']") feed requests=$(($(lab_requests feeds.lab) - before))"
		restore feeds.lab
		site_tick
		check "3-feed-$mode" "update offered again after the feed returns (offered: $(offered))" detected
	done

	# Without a detected update the installation could not be tested; a forced fetch is then used and reported.
	if ! detected; then
		echo "not detected by the schedule; forcing: $(api POST "v1/site/$SITE_ID/extensions" | head -c 200); offered=$(offered)"
	fi

	local id
	id=$(api GET "v1/site/$SITE_ID/extensions" "(function(\$l){ foreach (\$l as \$i => \$e) if ((\$e['element'] ?? '') === 'pnpte2e') return \$e['extension_id'] ?? \$i; return 0; })(\$d['extensions'] ?? [])")
	plugin_is_new() { is "$(plugin_version)" 2.0.0; }
	control 3-before-install "the site still has 1.0.0" plugin_is_new
	echo "schedule update of extension $id: $(api POST "v1/site/$SITE_ID/extensions/scheduleupdate/$id" | head -c 300)"
	local i
	for i in 1 2 3; do tick; plugin_is_new && break; done
	after_ok() { plugin_is_new && is "$(ext pnpte2e "\$e['version']['current'] ?? null")" 2.0.0; }
	check 3-installed "site has $(plugin_version) after the queued update, central agrees" after_ok
}

scenario_4() {
	local joomla=$JOOMLA_NEW old=${OLD[$JOOMLA_NEW]} path i
	echo "central: current=$(cfg "['core']['current']['version']") latest=$(cfg "['core']['latest']['version']") canUpgrade=$(cfg "['core']['canUpgrade']")"
	core_offered() { is "$(cfg "['core']['latest']['version']")" "$joomla" && is "$(cfg "['core']['canUpgrade']")" true; }
	tick
	check 4-detected "scheduled fetch offers the core update $old -> $joomla" core_offered
	core_is_new() { is "$(core_version)" "$joomla"; }
	control 4-before-update "the site runs $(core_version) before the update" core_is_new
	if broken 4; then
		path=$(cat "$CACHE/joomla/update-path-$joomla.txt")
		central sh -c "printf X | dd of='/srv/www/$path' bs=1 seek=1000 conv=notrunc status=none"
	fi
	echo "schedule core update: $(api POST "v1/site/$SITE_ID/cmsupdate" | head -c 300)"
	for i in 1 2 3 4 5 6; do tick; core_is_new && break; done
	check 4-core-updated "Joomla on the site is $(core_version), expected $joomla" core_is_new
	tick
	central_new() { is "$(cfg "['core']['current']['version']")" "$joomla" && is "$(cfg "['core']['canUpgrade']")" false; }
	check 4-central-sees-new "central records $(cfg "['core']['current']['version']") and no pending core update" central_new
}

checksum_detail() { api GET "v1/site/$SITE_ID/status" "\$d['areas']['core_checksums']$1 ?? null"; }
modified_listed() { site_config | grep -q 'includes.\{0,4\}framework.php'; }
last_check() { cfg "['core']['coreChecksums']['lastCheck']"; }

scenario_5() {
	local version
	version=$(core_version)
	central php /e2e/fixtures.php sums "/srv/joomla/$([ "$version" = "$JOOMLA_NEW" ] && echo new-full.zip || echo full.zip)" "$version"
	central chmod -R a+rX /srv/www
	echo "task: $(printf '{"site_id":%s,"type":"corechecksums","cron_expression":"* * * * *"}' "$SITE_ID" |
		docker exec -i -e E2E_BODY=1 -w /work "$PREFIX-central" php /e2e/api.php PUT v1/task | head -c 200)"
	tick
	tick
	echo "status without source: $(checksum_detail '')"
	not_configured() { is "$(checksum_detail "['detail']['reason']")" not_configured; }
	nothing_requested() { is "$(lab_requests sums.lab)" 0 && is "$(site_requests core/checksum)" 0; }
	check 5-not-configured "status without a source" not_configured
	check 5-no-request "no checksum request to the site or a source (site: $(site_requests core/checksum), source: $(lab_requests sums.lab))" nothing_requested

	cli config:set checksums_base_url https://sums.lab >/dev/null
	tick
	tick
	echo "status with source: $(checksum_detail '')"
	# The same pattern which must not match without a source has to match with one.
	clean() { [ "$(site_requests core/checksum)" -gt 0 ] && [ "$(lab_requests sums.lab)" -gt 0 ] && is "$(cfg "['core']['coreChecksums']['modifiedCount']")" 0 && is "$(cfg "['core']['coreChecksums']['lastStatus']")" true; }
	check 5-clean "unchanged site is clean (source requests: $(lab_requests sums.lab), modified: $(cfg "['core']['coreChecksums']['modifiedFiles']"))" clean
	control 5-control "no modified file is reported before the change" modified_listed
	broken 5 || docker exec "$PREFIX-site" sh -c 'echo "// e2e change" >> /var/www/html/includes/framework.php'
	tick
	tick
	echo "status after change: $(checksum_detail '')"
	check 5-modified "changed includes/framework.php is reported" modified_listed
}

error_state() {
	local a b
	a=$(cfg "['core']['lastErrorMessage']") b=$(cfg "['extensions']['lastErrorMessage']")
	[ "$a" != null ] && [ -n "$a" ] && [ "$b" != null ] && [ -n "$b" ]
}
healthy() { is "$(cfg "['core']['lastErrorMessage']")" null && is "$(cfg "['extensions']['lastErrorMessage']")" null; }

scenario_6() {
	tick
	control 6-control "a reachable site has no error state" error_state
	broken 6 || docker network disconnect "$PREFIX-net" "$PREFIX-site"
	tick
	echo "core error: $(cfg "['core']['lastErrorMessage']" | head -c 250)"
	echo "extensions error: $(cfg "['extensions']['lastErrorMessage']" | head -c 250)"
	local refresh
	refresh=$(api POST "v1/site/$SITE_ID/refresh" | head -c 250)
	echo "api refresh: $refresh"
	local extensions cli_code=0
	extensions=$(api POST "v1/site/$SITE_ID/extensions" | head -c 250)
	echo "api extensions refresh: $extensions"
	cli site:info:refresh --force --id="$SITE_ID" > "$WORK/$NAME-cli-refresh.log" 2>&1 || cli_code=$?
	check 6-error-state "site information and extension list both record the failure" error_state
	check 6-api-refresh-reports-failure "POST site/:id/refresh of an unreachable site answered HTTP ${refresh%% *}" is "${refresh%% *}" 502
	check 6-api-extensions-reports-failure "POST site/:id/extensions of an unreachable site answered HTTP ${extensions%% *}" is "${extensions%% *}" 502
	check 6-cli-refresh-reports-failure "site:info:refresh of an unreachable site exits $cli_code" is "$cli_code" 1
	[ "$BREAK" = 6 ] || docker network connect --alias joomla.lab "$PREFIX-net" "$PREFIX-site"
	wait_for "site" central curl -s -o /dev/null https://joomla.lab/
	tick
	check 6-recovered "both error messages are cleared once the site is back" healthy
}

core_update_tasks() { # version
	echo "SELECT COUNT(*) FROM panopticon.ak_tasks WHERE type='joomlaupdate' AND params LIKE '%\"$1\"%';" | dbq
}

# The default of a new site (no --update-action): patch releases are installed unattended, a new major never is.
scenario_7() {
	local new=$JOOMLA_NEW i
	core_is_new() { is "$(core_version)" "$new"; }
	control 7-before "the site runs $(core_version) before any scheduled run" core_is_new
	# The negative run takes the default away, so nothing installs the patch.
	broken 7 && dbq <<< "UPDATE panopticon.ak_sites SET config = JSON_SET(config, '$.config.core_update.install', 'none');"
	for i in 1 2 3 4 5 6 7 8; do tick; core_is_new && break; done
	check 7-patch-installed "Joomla on the site is $(core_version), expected $new without anybody asking" core_is_new
	# Positive control: the query used for the major below does find the task which installed the patch.
	patch_task_found() { [ "$(core_update_tasks "$new")" -ge 1 ]; }
	check 7-task-query "the update task for $new is found" patch_task_found
	# Only the 5.4 site has a newer major to offer.
	[ "$new" = 5.4.12 ] || return 0
	echo "UPDATE joomla.jtest_extensions SET params = JSON_SET(params, '\$.updatesource', 'next') WHERE element = 'com_joomlaupdate';" | dbq
	major_offered() { [[ $(cfg "['core']['latest']['version']") == 6.* ]]; }
	for i in 1 2 3; do site_tick; major_offered && break; done
	check 7-major-offered "central records $(cfg "['core']['latest']['version']") as the latest version" major_offered
	for i in 1 2 3 4; do tick; done
	major_untouched() { core_is_new && is "$(core_update_tasks "$(cfg "['core']['latest']['version']")")" 0; }
	check 7-major-not-installed "Joomla stays $(core_version), no update task for the major" major_untouched
}

# What the third party received with something which identifies the central server or its user.
credentials_at_other_host() {
	docker logs "$PREFIX-lab" 2>&1 | grep '^HDR other.lab ' | grep -Eic '"(authorization|x-joomla-token|x-panopticon-token|x-akeeba-auth|cookie)"' || true
}
redirect_lab() { central sh -c "mkdir -p /srv/control && echo '$1' > /srv/control/$2"; }
# A client which does send the token on, as a positive control and as the disturbance of the negative run.
forward_token() {
	central php -r '$c = curl_init("https://moved.lab/forwarded");
		curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_HTTPHEADER => ["X-Joomla-Token: " . trim(file_get_contents($argv[1]))]]);
		curl_exec($c);' "$1"
}

# A site whose address starts to redirect to another host must be told to enter the final URL, and that host must not
# receive anything which identifies us.
scenario_8() {
	local moved=https://moved.lab/api other_before
	redirect_lab "redirect https://other.lab" moved.lab
	central sh -c 'printf %s not-a-secret-canary > /tmp/canary'
	forward_token /tmp/canary
	logged() { [ "$(credentials_at_other_host)" -gt 0 ]; }
	check 8-logging-control "the third party logs a header which is forwarded to it" logged
	other_before=$(credentials_at_other_host)

	check 8-add-refused "site:add for a redirecting address is refused with a message" rejected site-token "$moved" add-moved.log "redirects to https://other.lab.*final URL" "Token is invalid"
	asked() { [ "$(lab_requests moved.lab)" -gt 1 ]; }
	check 8-asked-entered-address "the entered address was contacted" asked

	# An existing site whose server starts to redirect.
	dbq <<< "UPDATE panopticon.ak_sites SET url = '$moved' WHERE id = $SITE_ID;"
	local refresh
	refresh=$(api POST "v1/site/$SITE_ID/refresh" | head -c 250)
	echo "api refresh: $refresh"
	check 8-existing-api-refresh "POST site/:id/refresh answered HTTP ${refresh%% *}" is "${refresh%% *}" 502
	cli site:extensions:refresh --force --id="$SITE_ID" > "$WORK/$NAME-moved-extensions.log" 2>&1 || true
	tick
	recorded() { [[ $(cfg "['core']['lastErrorMessage']") == *"redirects to https://other.lab"* ]]; }
	echo "core error: $(cfg "['core']['lastErrorMessage']" | head -c 250)"
	check 8-existing-recorded "the site record says where the address leads" recorded

	broken 8 && forward_token /e2e-secrets/site-token
	nothing_more() { is "$(credentials_at_other_host)" "$other_before"; }
	check 8-no-credentials-elsewhere "requests with credentials at the third party: $(credentials_at_other_host), of which $other_before are the control" nothing_more

	dbq <<< "UPDATE panopticon.ak_sites SET url = '$SITE_URL' WHERE id = $SITE_ID;"
	restore moved.lab
}

combo() { # joomla connector name
	JOOMLA_NEW=$1 NAME=$3 OFFSET=0 SITE_ID=0
	local s id
	# The subshell owns the lab of this combination and removes it again, whatever happens.
	combo_cleanup() {
		local code=$? f
		for f in "$WORK/$NAME"-*.log; do [ -f "$f" ] && cp "$f" "$LOG_DIR/$RUN-$(basename "$f")"; done
		docker exec "$PREFIX-central" sh -c 'cat /work/log/*.log 2>/dev/null' > "$LOG_DIR/$RUN-$NAME-application.log" 2>/dev/null || true
		docker logs "$PREFIX-lab" 2>&1 | grep '^REQ' > "$LOG_DIR/$RUN-$NAME-lab-requests.log" || true
		docker rm -fv "$PREFIX-central" "$PREFIX-lab" "$PREFIX-site" "$PREFIX-db" >/dev/null 2>&1 || true
		docker network rm "$PREFIX-net" >/dev/null 2>&1 || true
		docker volume rm "$PREFIX-srv" >/dev/null 2>&1 || true
		for s in $SCENARIOS; do
			local extra=
			[ "$s" != 7 ] || [ "$JOOMLA_NEW" != 5.4.12 ] || extra="7-major-offered 7-major-not-installed"
			for id in ${EXPECTED[$s]} $extra; do
				grep -q "^$NAME [A-Z]* $id " "$RESULTS" || report MISSING "$id" "not reached"
			done
		done
		grep -Eq "^$NAME (FAIL|MISSING|BLOCKED) " "$RESULTS" && code=1
		exit "$code"
	}
	trap combo_cleanup EXIT
	trap 'exit 130' INT
	trap 'exit 143' TERM
	set -e
	start_lab "$1"
	setup_site "$2"
	setup_central
	for s in $SCENARIOS; do
		echo "--- scenario $s ($NAME)"
		# Scenarios other than 1 need the site record.
		if [ "$s" != 1 ] && [ "$SITE_ID" = 0 ]; then
			[ "$s" != 7 ] || UPDATE_FLAG=
			add_site site-token "$SITE_URL" add-site.log
			SITE_ID=$(api GET v1/sites '$d[0]["id"] ?? ($d["items"][0]["id"] ?? null)')
		fi
		"scenario_$s"
	done
	echo "--- final leak scan and unexpected requests"
	if ! leak_scan; then report FAIL final-leak-scan "see above"; else report PASS final-leak-scan ""; fi
	echo "requests to the lab by host and status:"
	docker logs "$PREFIX-lab" 2>&1 | awk '/^REQ/ {print "  " $2, $5}' | sort | uniq -c
}
