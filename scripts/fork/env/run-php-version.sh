#!/usr/bin/env bash
# Prints tool versions inside the image (no network).
source "$(dirname "$0")/_common.sh"
run_offline "$IMAGE" sh -c 'php -v; composer --version; node -v; npm -v; git --version; php -m | tr "\n" " "'
