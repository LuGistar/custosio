#!/bin/sh
# Runs as the main process of the central container: trust the lab CA, then serve the application.
set -eu
while [ ! -f /srv/tls/ca.crt ] || [ ! -f /srv/tls/ready ]; do sleep 0.2; done
cp /srv/tls/ca.crt /usr/local/share/ca-certificates/pnpt-e2e.crt
update-ca-certificates >/dev/null 2>&1
mkdir -p /e2e-out /e2e-secrets
chmod 700 /e2e-secrets
cd /work
PHP_CLI_SERVER_WORKERS=4 exec php -S 0.0.0.0:8080 >/e2e-out/webserver.log 2>&1
