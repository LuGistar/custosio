#!/usr/bin/env bash
# Runs "composer test" (unit + integration) in the isolated environment. Extra args go to phpunit.
source "$(dirname "$0")/_common.sh"
exec "$(dirname "$0")/run-in-env.sh" composer test -- "$@"
