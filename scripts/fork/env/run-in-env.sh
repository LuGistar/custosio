#!/usr/bin/env bash
# PHASE 2 of the environment: runs a command in the dev container on the internal network (no egress) with the
# throw-away MariaDB and the endoflife.date stub. Usage: run-in-env.sh composer test:integration -- --colors=never
source "$(dirname "$0")/_common.sh"
docker compose -f "$COMPOSE_FILE" up -d --wait db endoflife-stub
trap 'docker compose -f "$COMPOSE_FILE" down -v' EXIT
docker compose -f "$COMPOSE_FILE" run --rm -v "$HOST_REPO/docker/fork-dev/dev-entrypoint.sh:/dev-entrypoint.sh:ro" --entrypoint /dev-entrypoint.sh dev "$@"
