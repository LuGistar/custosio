#!/usr/bin/env bash
# Calls every web view as guest, user and Super User and fails on any HTTP 500. Needs composer-install.sh first.
source "$(dirname "$0")/_common.sh"
exec "$(dirname "$0")/run-in-env.sh" sh scripts/fork/env/view-smoke-inner.sh
