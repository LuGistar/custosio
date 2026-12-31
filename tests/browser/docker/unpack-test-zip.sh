#!/usr/bin/env bash
set -euo pipefail

unzip -oq /lab/panopticon.zip -d /var/www/html
rm -f -- /var/www/html/src/.not_docker
exec bash /usr/local/bin/docker-entrypoint-fpm.sh