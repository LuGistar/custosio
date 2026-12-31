#!/bin/sh
# Allow-listed stand-in for the "docker" CLI inside the isolated test runner (P01-03a).
# The upstream web-server tests call `docker exec <container> cp|rm ...` to toggle .htaccess. The runner has
# NO Docker socket. The docroot volume is shared between the app container and the runner, so the two
# allowed commands are executed locally on that volume. Everything else is refused (exit 125).
# Every call is logged to /tmp/docker-shim.log for the evidence.
log() { printf '%s %s\n' "$1" "$2" >> /tmp/docker-shim.log; }
if [ "${1:-}" != "exec" ]; then log DENY "$*"; echo "docker shim: only 'exec' is supported" >&2; exit 125; fi
shift
if [ "${1:-}" != "${PANOPTICON_TEST_CONTAINER:-__unset__}" ]; then log DENY "container $*"; echo "docker shim: unexpected container" >&2; exit 125; fi
shift
case "$*" in
	"cp /var/www/html/htaccess.txt /var/www/html/.htaccess") log ALLOW "$*"; exec cp /var/www/html/htaccess.txt /var/www/html/.htaccess ;;
	"rm -f /var/www/html/.htaccess") log ALLOW "$*"; exec rm -f /var/www/html/.htaccess ;;
	*) log DENY "$*"; echo "docker shim: command not allowed" >&2; exit 125 ;;
esac
