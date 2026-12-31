#!/usr/bin/env bash
# Runs "composer test:unit". The PHPUnit bootstrap applies the schema to the test DB even for the unit
# suite, so the throw-away MariaDB is started on an internal (no-egress) network. Extra args go to phpunit.
source "$(dirname "$0")/_common.sh"
exec "$(dirname "$0")/run-in-env.sh" composer test:unit -- "$@"
