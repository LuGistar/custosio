#!/usr/bin/env bash
# Runs "composer test:integration" against the throw-away MariaDB and the endoflife.date stub on an internal
# (no-egress) network. Extra args go to phpunit.
source "$(dirname "$0")/_common.sh"
exec "$(dirname "$0")/run-in-env.sh" composer test:integration -- "$@"
