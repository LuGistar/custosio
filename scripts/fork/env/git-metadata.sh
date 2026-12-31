#!/usr/bin/env bash
# Gives the work volume a self-contained, minimal .git (shallow clone of the current HEAD, no network, no
# remotes of the host repo are kept) so that tests calling "git ls-files" (GuardLineTest) can run.
# A worktree's .git is a file pointing at a host path and is not resolvable in the container.
source "$(dirname "$0")/_common.sh"
TMP="$(mktemp -d)"; if command -v cygpath >/dev/null 2>&1; then TMP="$(cygpath -m "$TMP")"; fi
trap 'rm -rf "$TMP"' EXIT
git clone --quiet --no-checkout --depth 1 "file://$HOST_REPO" "$TMP/repo"
git -C "$TMP/repo" remote remove origin
HEAD_SHA="$(git -C "$HOST_REPO" rev-parse HEAD)"
tar -C "$TMP/repo" -cf - .git | docker run --rm -i -v "$WORK_VOLUME:/work" "$IMAGE" sh -c \
  'rm -rf /work/.git && tar --no-same-owner -xf - -C /work && git -C /work read-tree HEAD && git -C /work rev-parse HEAD'
echo "host HEAD: $HEAD_SHA"
