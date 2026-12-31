#!/usr/bin/env bash
# Negative tests for the exact ZIP comparison of verify-zip.sh (P03-01a): mutates private copies of a real build
# output (extra files, also in generated areas, changed content with identical metadata, missing file or parent directory,
# wrong mtime, wrong modes) and requires every mutation to be rejected and the controls to pass.
#
# Usage (run where Docker and the reviewed image are available, i.e. the parent/orchestrator host):
#   export PANOPTICON_FORKBUILD_IMAGE=sha256:<full local image id>
#   bash scripts/fork/build/verify-selftest.sh <dir>/panopticon-2.6.0-fork.N.zip
#   (the sibling .build-info.txt and .manifest.txt written by package.sh must exist)
#
# Exit codes: 0 all cases as expected, 1 at least one case failed, 2 usage/input error,
#             3 NOT_RUN (Docker or the image is not available; this is NOT a pass).
set -euo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

not_run() { echo "NOT_RUN: $* (PHP with ext-zip is needed in the build image; run this script on a host with Docker and the reviewed image)" >&2; exit 3; }
IMAGE="${PANOPTICON_FORKBUILD_IMAGE:-}"
[[ "$IMAGE" =~ ^sha256:[a-f0-9]{64}$ ]] || { echo "Set PANOPTICON_FORKBUILD_IMAGE to the reviewed local image ID." >&2; exit 2; }
ZIP="${1:?usage: verify-selftest.sh <zip>}"
[[ -f "$ZIP" ]] || { echo "No such file: $ZIP" >&2; exit 2; }
command -v docker >/dev/null 2>&1 || not_run "docker command not found"
docker image inspect "$IMAGE" >/dev/null 2>&1 || not_run "docker daemon not reachable or image $IMAGE not present"

host_path() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
ZDIR="$(host_path "$(cd "$(dirname "$ZIP")" && pwd)")"
ZNAME="$(basename "$ZIP")"
INFO="$(cd "$(dirname "$ZIP")" && pwd)/${ZNAME%.zip}.build-info.txt"
[[ -f "$INFO" ]] || { echo "build-info missing: $INFO" >&2; exit 2; }
MANIFEST="${INFO%.build-info.txt}.manifest.txt"
[[ -f "$MANIFEST" ]] || { echo "manifest missing: $MANIFEST" >&2; exit 2; }
COMMIT="$(sed -n 's/^commit: //p' "$INFO" | head -n 1 | tr -d '\r')"
EPOCH="$(sed -n 's/^source_date_epoch: //p' "$INFO" | head -n 1 | tr -d '\r')"
[[ "$COMMIT" =~ ^[0-9a-f]{40,64}$ && "$EPOCH" =~ ^[0-9]+$ ]] || { echo "build-info lacks commit or source_date_epoch" >&2; exit 2; }
TOOL_ROOT="$(host_path "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")"
REPO_ROOT="$(git -C "$TOOL_ROOT" rev-parse --show-toplevel)"

EXPECT_DIR="$(mktemp -d)"
trap 'rm -rf "$EXPECT_DIR"' EXIT
git -C "$REPO_ROOT" ls-tree -r -z "$COMMIT" > "$EXPECT_DIR/lstree"
for f in package-rules.txt package-zip.php; do
	git -C "$REPO_ROOT" show "$COMMIT:scripts/fork/build/$f" > "$EXPECT_DIR/$f"
done
cp -- "$MANIFEST" "$EXPECT_DIR/manifest.txt"

docker run --rm --pull never --network none -v "$ZDIR/$ZNAME:/in/$ZNAME:ro" -v "$(host_path "$EXPECT_DIR"):/expect:ro" \
	-v "$TOOL_ROOT:/tools:ro" -e ZNAME="$ZNAME" -e EPOCH="$EPOCH" -e TZ=UTC "$IMAGE" sh -ec '
	php /expect/package-zip.php --match-list=/expect/lstree --rules=/expect/package-rules.txt --list=/tmp/expected.txt
	php /tools/verify-compare.php "/in/$ZNAME" /tmp/expected.txt "$EPOCH" /expect/manifest.txt
	php /tools/verify-selftest.php "/in/$ZNAME" /tmp/expected.txt "$EPOCH" /expect/manifest.txt
	# verify-licences.php: the untouched release passes, every mutation has to be rejected
	mkdir /x && cd /x && unzip -q "/in/$ZNAME"
	php /tools/verify-licences.php /x
	rejected() {
		if php /tools/verify-licences.php /y >/tmp/licences.txt; then echo "FAIL licence mutation accepted: $1"; exit 1; fi
		echo "ok rejected: $1: $(head -n 1 /tmp/licences.txt)"
	}
	for mutation in "rm licenses/npm/tinymce-license.md" "rm licenses/vendored/GPL-3.0.txt" "rm licenses/vendored/locutus-LICENSE" "rm licenses/vendored/babel-helpers-LICENSE" "rm licenses/vendored/requirejs-text-LICENSE" "rm vendor/monolog/monolog/LICENSE" \
		"truncate -s 0 licenses/npm/petite-vue-LICENSE" "mkdir media/newlib" "rm THIRD-PARTY-LICENSES" "rm NOTICE"; do
		rm -rf /y && cp -a /x /y && (cd /y && $mutation)
		[ "$mutation" != "mkdir media/newlib" ] || echo "x" > /y/media/newlib/lib.js
		rejected "$mutation"
	done
'
