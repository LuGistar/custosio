#!/usr/bin/env bash
# PHASE 2 for the web-server tests (P01-03a). Starts mysql + app (Apache+PHP) + runner in ONE internal network,
# proves there is no egress, mints the token and removes .htaccess from the host via `compose exec`, then runs
# `vendor/bin/phpunit -c phpunit.webserver.xml` in the runner. Usage: run-webserver-tests.sh --sapi=fpm|modphp [--php-version=8.4] [--evidence-dir=DIR]
# Prerequisites: PANOPTICON_FORKDEV_WORK_VOLUME populated by composer-install.sh --with-scripts, image from build-webserver-image.sh.
source "$(dirname "$0")/_common.sh"
SAPI=fpm; PHPV=8.4; EV=""
for a in "$@"; do case "$a" in --sapi=*) SAPI="${a#*=}";; --php-version=*) PHPV="${a#*=}";; --evidence-dir=*) EV="${a#*=}";; *) echo "unknown option $a" >&2; exit 2;; esac; done
case "$SAPI" in fpm|modphp) ;; *) echo "invalid sapi" >&2; exit 2;; esac
[[ "$PHPV" =~ ^[0-9]+\.[0-9]+$ ]] || { echo "invalid php version" >&2; exit 2; }
export P0103A_PROJECT="p0103a-web-${SAPI}-${PHPV//./}"
export P0103A_APP_IMAGE="panopticon-fork-web:${SAPI}-${PHPV}"
export P0103A_WORK_VOLUME="$WORK_VOLUME"
export P0103A_DOCROOT_VOLUME="${P0103A_PROJECT}-docroot"
export P0103A_SAPI="$SAPI"
CF="$HOST_REPO/docker/fork-dev/compose.webserver.yml"
c() { docker compose -f "$CF" "$@"; }
out() { if [ -n "$EV" ]; then tee "$EV/$1"; else cat; fi; }
[ -z "$EV" ] || mkdir -p "$EV"
cleanup() { c down -v --remove-orphans >/dev/null 2>&1 || true; }
trap cleanup EXIT
c up -d --wait mysql app runner

echo "== network: internal flag"
docker network inspect "${P0103A_PROJECT}_webnet" --format 'Internal={{.Internal}} Subnet={{range .IPAM.Config}}{{.Subnet}}{{end}}' | out egress-network.txt
echo "== published ports (expect none)"
c ps --format '{{.Service}} {{.Ports}}' | out ports.txt

PROBE='$r=[];foreach(["1.1.1.1","8.8.8.8"] as $ip){$e=0;$s="";$f=@stream_socket_client("tcp://$ip:443",$e,$s,4);$r[]="tcp $ip:443 => ".($f?"CONNECTED":"blocked ($s)");}
foreach(["example.com","api.pwnedpasswords.com","endoflife.date","github.com"] as $h){$ip=gethostbyname($h);$r[]="dns $h => ".($ip===$h?"unresolved":"RESOLVED $ip");}
echo implode("\n",$r),"\n";'
{ echo "--- from runner"; c exec -T runner php -r "$PROBE"; echo "--- from app"; c exec -T app php -r "$PROBE"; } | out egress-probe.txt

echo "== token mint + htaccess removal (host-side compose exec)"
TOKEN="$(c exec -T app php cli/panopticon.php token:create --username=admin 2>/dev/null | tr -d '\r\n')"
[ -n "$TOKEN" ] || { echo "token mint failed" >&2; exit 1; }
c exec -T app rm -f /var/www/html/.htaccess

echo "== versions"
c exec -T app sh -c 'php -v | head -1; apache2 -v | head -1; php -m | grep -i -E "^(mysqli)$"; php -r "echo php_sapi_name(),\"\n\";"; ls /var/www/html/.htaccess 2>&1 || true' | out versions.txt
c exec -T app sh -c 'apache2ctl -M 2>/dev/null | grep -E "php|proxy_fcgi|rewrite|setenvif"; ps -e -o comm | sort -u | grep -E "php-fpm|apache2"' | out modules.txt || true

echo "== phpunit"
set +e
c exec -T -e PANOPTICON_TEST_TOKEN="$TOKEN" runner vendor/bin/phpunit -c phpunit.webserver.xml --colors=never --testdox --display-skipped --display-warnings --log-junit /tmp/junit.xml 2>&1 | out phpunit.log
STATUS=${PIPESTATUS[0]}
set -e
echo "exit=$STATUS" | out phpunit.exit
c exec -T runner sh -c 'cat /tmp/docker-shim.log 2>/dev/null' | out shim-log.txt || true
c exec -T runner sh -c 'grep -o "tests=\"[0-9]*\" assertions=\"[0-9]*\" errors=\"[0-9]*\" failures=\"[0-9]*\" skipped=\"[0-9]*\"" /tmp/junit.xml | head -1' | out junit-summary.txt || true
echo "== app logs (sanitized tail)"
c logs --no-color app 2>&1 | sed -E "s/(X-Panopticon-Token|_panopticon_token=|Bearer )[A-Za-z0-9+\/=._-]+/\1<redacted>/g" | tail -60 | out app-log-tail.txt >/dev/null
echo "== image ids"
{ docker image inspect "$P0103A_APP_IMAGE" --format 'app image: {{.Id}} created={{.Created}}';
  for i in mysql:8.4@sha256:40cbe63f35f4ebcf8261d4bf3eceabce8a7d0043fef38b36315206a0c91a60ea panopticon-fork-dev:local; do docker image inspect "$i" --format "$i: {{.Id}} digests={{.RepoDigests}}"; done; } | out images.txt
exit "$STATUS"
