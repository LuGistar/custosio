#!/usr/bin/env bash
# Release files of the self-update channel. Runs the PHP tools in the reviewed local image WITHOUT network.
#   release.sh keys  <release folder> [test roots only, see make-keys-json.php]
#   release.sh make  <release folder> [options of make-update-json.php]
#   release.sh check <release folder> [options of check-release.php]
#   release.sh selftest
# Files named in options (--previous=, --compare=) are given relative to the release folder, or as a folder below it.
# Needs PANOPTICON_FORKBUILD_IMAGE (sha256:...). Nothing is signed or uploaded here.
set -euo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
die() { echo "release: $*" >&2; exit 2; }
IMAGE="${PANOPTICON_FORKBUILD_IMAGE:-}"
[[ "$IMAGE" =~ ^sha256:[a-f0-9]{64}$ ]] || die "Set PANOPTICON_FORKBUILD_IMAGE to the reviewed local image ID (sha256:...)."
host_path() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
REPO="$(host_path "$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)")"
TOOLS=/repo/scripts/fork/release
run() { docker run --rm --pull never --network none -v "$REPO:/repo:ro" "$@"; }

case "${1:-}" in
	selftest) run "$IMAGE" php "$TOOLS/keys-selftest.php"; run "$IMAGE" php "$TOOLS/selftest.php" ;;
	make|keys|check)
		MODE="$1"; DIR="${2:-}"; [[ -d "$DIR" ]] || die "usage: release.sh $MODE <release folder> [options]"
		shift 2
		DIR="$(host_path "$(cd "$DIR" && pwd)")"
		if [[ "$MODE" == make ]]; then SCRIPT=make-update-json.php; ACCESS=rw; elif [[ "$MODE" == keys ]]; then SCRIPT=make-keys-json.php; ACCESS=rw; else SCRIPT=check-release.php; ACCESS=ro; fi
		run -v "$DIR:/rel:$ACCESS" -w /rel "$IMAGE" php "$TOOLS/$SCRIPT" --dir=/rel "$@"
		;;
	*) die "usage: release.sh make|keys|check|selftest" ;;
esac
