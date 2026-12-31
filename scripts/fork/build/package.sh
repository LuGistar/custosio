#!/usr/bin/env bash
# Build the local package from a committed tree using a reviewed local image ID.
#   package.sh --version=X.Y.Z[-alpha.N|-beta.N|-rc.N] [--test-build] [--commit=SHA] [--out=DIR] [--allow-dirty-tools]
# Without --test-build this is a release build: it fails while the shipped trust anchor holds placeholders.
# With --test-build the version may also be X.Y.Z-fork.N; the result is marked as a test and never release-eligible.
set -euo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

die() { echo "package: $*" >&2; exit 2; }
IMAGE="${PANOPTICON_FORKBUILD_IMAGE:-}"
VERSION=""; COMMIT="HEAD"; OUT=""; ALLOW_DIRTY_TOOLS=0; BUILD=release
for arg in "$@"; do
	case "$arg" in
		--version=*) VERSION="${arg#*=}" ;;
		--commit=*)  COMMIT="${arg#*=}" ;;
		--out=*)     OUT="${arg#*=}" ;;
		--allow-dirty-tools) ALLOW_DIRTY_TOOLS=1 ;;
		--test-build) BUILD=test ;;
		*) die "Unknown argument: $arg" ;;
	esac
done

[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc)\.[1-9][0-9]*)?$ ]] ||
	[[ "$BUILD" == test && "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+-fork\.[0-9]+$ ]] ||
	die "Specify --version=X.Y.Z, X.Y.Z-alpha.N, -beta.N or -rc.N (-fork.N only with --test-build)."
[[ "$IMAGE" =~ ^sha256:[a-f0-9]{64}$ ]] ||
	die "Set PANOPTICON_FORKBUILD_IMAGE to the reviewed local image ID (sha256:...)."

host_path() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }

TOOL_ROOT="$(host_path "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")"
REPO_ROOT="$(git -C "$TOOL_ROOT" rev-parse --show-toplevel)"
GIT_OBJECTS="$(git -C "$REPO_ROOT" rev-parse --path-format=absolute --git-path objects)"
SHA="$(git -C "$REPO_ROOT" rev-parse --verify --end-of-options "${COMMIT}^{commit}")"
EPOCH="$(git -C "$REPO_ROOT" show -s --format=%ct "$SHA")"
ORCHESTRATOR_COMMIT="$(git -C "$REPO_ROOT" rev-parse --verify HEAD)"

# The orchestrator (this script and the files the build trusts) must be exactly what is committed. Their blob
# hashes go into the build-info. A dirty tool tree is refused, or, with --allow-dirty-tools, recorded and
# excludes the build from release use.
TOOL_FILES=(package.sh package-zip.php inner-phase1.sh inner-phase2.sh check-build-config.sh package-rules.txt
	check-release-anchor.php)
TOOLS_DIRTY=no
if [[ -n "$(git -C "$REPO_ROOT" status --porcelain -- scripts/fork/build)" ]]; then
	[[ "$ALLOW_DIRTY_TOOLS" == 1 ]] || die "scripts/fork/build has uncommitted changes (use --allow-dirty-tools for a non-release test build)."
	TOOLS_DIRTY=yes
	echo "WARNING: dirty build tools, this build is not release-eligible" >&2
fi
TOOL_INFO=""
TOOLS_MATCH_BUILD_COMMIT=yes
for tool in "${TOOL_FILES[@]}"; do
	blob="$(git -C "$REPO_ROOT" hash-object -- "$TOOL_ROOT/$tool")"
	[[ "$blob" =~ ^[0-9a-f]{40,64}$ ]] || die "Cannot hash tool file: $tool"
	TOOL_INFO+="tool_blob_${tool//[.-]/_}: $blob"$'\n'
	# The container runs the inner scripts and the rules from the BUILD commit, not from this checkout.
	if [[ "$(git -C "$REPO_ROOT" rev-parse --verify --quiet "$SHA:scripts/fork/build/$tool" || true)" != "$blob" ]]; then
		TOOLS_MATCH_BUILD_COMMIT=no
	fi
done
RELEASE_ELIGIBLE=no
if [[ "$BUILD" == release && "$TOOLS_DIRTY" == no && "$TOOLS_MATCH_BUILD_COMMIT" == yes ]]; then RELEASE_ELIGIBLE=yes; fi
[[ -n "$OUT" ]] || OUT="$REPO_ROOT/release"
mkdir -p "$OUT"
OUT="$(host_path "$(cd "$OUT" && pwd)")"

NAME="panopticon-$VERSION"
STAGE="$OUT/.$NAME.build"
mkdir "$STAGE" || die "Output is locked: $STAGE"
VOL=""
cleanup() {
	if [[ -n "$VOL" ]]; then
		if [[ "${PANOPTICON_FORKBUILD_KEEP:-0}" == 1 ]]; then
			echo "==> volume kept: $VOL"
		else
			docker volume rm "$VOL" >/dev/null 2>&1 || true
		fi
	fi
	rm -f -- "$STAGE/$NAME.zip" "$STAGE/$NAME.filelist.txt" "$STAGE/$NAME.manifest.txt" "$STAGE/$NAME.build-info.txt"
	rmdir "$STAGE"
}
trap cleanup EXIT
for suffix in zip filelist.txt manifest.txt build-info.txt; do
	target="$OUT/$NAME.$suffix"
	[[ ! -e "$target" && ! -L "$target" ]] || die "Output exists: $target"
done

VOL="$(docker volume create)"
echo "==> commit $SHA, version $VERSION, SOURCE_DATE_EPOCH $EPOCH, image $IMAGE"

# Use a fresh Git directory so the host repository configuration and hooks are never read.
# checkout-index preserves committed inputs removed by git archive export-ignore.
docker run --rm --pull never --network none -v "$VOL:/build" -v "$GIT_OBJECTS:/objects:ro" \
	"$IMAGE" sh -ec '
		mkdir /build/src
		git init --quiet --template= /build/repository
		export GIT_DIR=/build/repository/.git GIT_INDEX_FILE=/build/index
		export GIT_ALTERNATE_OBJECT_DIRECTORIES=/objects GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null
		git -c core.hooksPath=/dev/null read-tree "$1"
		git -c core.attributesFile=/dev/null checkout-index -a --prefix=/build/src/
	' sh "$SHA"

# Checked in the exported build commit, not in this checkout.
if [[ "$BUILD" == release ]]; then
	docker run --rm --pull never --network none -v "$VOL:/build:ro" "$IMAGE" \
		php /build/src/scripts/fork/build/check-release-anchor.php /build/src ||
		die "Release build refused (use --test-build for a test package)."
fi

echo "==> phase 1: locked dependency retrieval"
docker run --rm --pull never -v "$VOL:/build" "$IMAGE" sh /build/src/scripts/fork/build/inner-phase1.sh

echo "==> phase 2: asset generation and ZIP (network disabled)"
docker run --rm --pull never --network none -v "$VOL:/build" "$IMAGE" \
	sh /build/src/scripts/fork/build/inner-phase2.sh "$VERSION" "$EPOCH"

# Stream files from the internal volume without giving container processes a writable host mount.
for suffix in filelist.txt manifest.txt zip; do
	docker run --rm --pull never --network none -v "$VOL:/build:ro" "$IMAGE" \
		cat "/build/out/$NAME.$suffix" > "$STAGE/$NAME.$suffix"
	test -s "$STAGE/$NAME.$suffix"
done
HASH="$(sha256sum "$STAGE/$NAME.zip" | cut -d' ' -f1)"
MANIFEST_HASH="$(sha256sum "$STAGE/$NAME.manifest.txt" | cut -d' ' -f1)"
printf 'file: %s.zip\nsha256: %s\ncommit: %s\nversion: %s\nbuild: %s\nsource_date_epoch: %s\nimage: %s\norchestrator_commit: %s\ntools_dirty: %s\ntools_match_build_commit: %s\nrelease_eligible: %s\nmanifest_sha256: %s\n%s' \
	"$NAME" "$HASH" "$SHA" "$VERSION" "$BUILD" "$EPOCH" "$IMAGE" "$ORCHESTRATOR_COMMIT" "$TOOLS_DIRTY" \
	"$TOOLS_MATCH_BUILD_COMMIT" "$RELEASE_ELIGIBLE" "$MANIFEST_HASH" "$TOOL_INFO" > "$STAGE/$NAME.build-info.txt"
for suffix in filelist.txt manifest.txt build-info.txt zip; do
	mv -- "$STAGE/$NAME.$suffix" "$OUT/$NAME.$suffix"
done
echo "==> done: $OUT/$NAME.zip"
echo "sha256 $HASH"
