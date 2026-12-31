#!/usr/bin/env bash
# Shared settings for the fork dev environment scripts. Source, do not execute.
# Local only: no push, no real credentials, no production configuration.
set -euo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
if command -v cygpath >/dev/null 2>&1; then HOST_REPO="$(cygpath -m "$REPO_ROOT")"; else HOST_REPO="$REPO_ROOT"; fi
IMAGE="panopticon-fork-dev:local"
# Override with PANOPTICON_FORKDEV_WORK_VOLUME to use a fresh work volume (P01-02b used ...-work-b).
export PANOPTICON_FORKDEV_WORK_VOLUME="${PANOPTICON_FORKDEV_WORK_VOLUME:-panopticon-forkdev-work}"
WORK_VOLUME="$PANOPTICON_FORKDEV_WORK_VOLUME"
CERT_VOLUME="panopticon-forkdev-stubcerts"
COMPOSE_FILE="$HOST_REPO/docker/fork-dev/docker-compose.yml"
# Runs a command in the image with the work volume, WITHOUT network.
run_offline() { docker run --rm --network none -v "$WORK_VOLUME:/work" -w /work "$@"; }
