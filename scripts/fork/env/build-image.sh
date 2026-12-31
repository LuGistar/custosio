#!/usr/bin/env bash
# Builds the dev image. Needs network (apt, Composer image).
source "$(dirname "$0")/_common.sh"
docker build -t "$IMAGE" "$HOST_REPO/docker/fork-dev"
