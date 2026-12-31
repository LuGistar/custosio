#!/usr/bin/env bash
# End-to-end test of the central server against real Joomla sites with the connector. See README.md.
set -euo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
# Nothing this script writes may be readable by others: the work directory holds lab logs.
umask 077

E2E=$(cd "$(dirname "$0")" && pwd)
REPO=$(cd "$E2E/../../.." && pwd)
# shellcheck source=scenarios.sh
source "$E2E/scenarios.sh"

ZIP= ZIP_SHA= UPSTREAM= MATRIX="5.4.12 6.2.2" SCENARIOS="1 2 4 3 5 6 8" BREAK= LOG_DIR= PRODUCT_SHA=
CACHE=${PNPT_E2E_CACHE:-$HOME/.cache/pnpt-e2e}
usage() {
	cat >&2 <<'USAGE'
usage: run.sh --zip=CONNECTOR.zip --zip-sha256=HEX [--upstream=pkg_panopticon-1.2.2.zip] [--matrix="5.4.12 6.2.2"]
              [--scenarios="1 2 4 3 5 6 8"] [--break=N] [--product=COMMIT] [--log-dir=DIR]
USAGE
	exit 2
}
for arg in "$@"; do
	case "$arg" in
		--zip=*) ZIP=${arg#*=} ;;
		--zip-sha256=*) ZIP_SHA=${arg#*=} ;;
		--upstream=*) UPSTREAM=${arg#*=} ;;
		--matrix=*) MATRIX=${arg#*=} ;;
		--scenarios=*) SCENARIOS=${arg#*=} ;;
		--break=*) BREAK=${arg#*=} ;;
		--product=*) PRODUCT_SHA=${arg#*=} ;;
		--log-dir=*) LOG_DIR=${arg#*=} ;;
		*) echo "Unknown argument: $arg" >&2; usage ;;
	esac
done

[ -f "$ZIP" ] || usage
[[ $ZIP_SHA =~ ^[0-9a-f]{64}$ ]] || usage
echo "$ZIP_SHA *$ZIP" | sha256sum -c --quiet || { echo "--zip does not match --zip-sha256" >&2; exit 2; }
UPSTREAM_SHA=396dbfa0dae1dfe0a836673f7ac6d594fe10f12723f4fb801c6d7dca97b0b934
if [ -n "$UPSTREAM" ]; then
	echo "$UPSTREAM_SHA *$UPSTREAM" | sha256sum -c --quiet || { echo "--upstream is not the official 1.2.2 package" >&2; exit 2; }
fi
for v in $MATRIX; do [ "$v" = 5.4.12 ] || [ "$v" = 6.2.2 ] || usage; done
for s in $SCENARIOS; do [[ $s =~ ^[1-8]$ ]] || usage; done
[[ " $SCENARIOS " != *" 7 "* || "${SCENARIOS// }" == 7 ]] || { echo "scenario 7 runs alone (--scenarios=7)" >&2; exit 2; }
[ -z "$BREAK" ] || [[ $BREAK =~ ^[1-8]$ ]] || usage
[[ " $SCENARIOS " != *" 3 "* || " $SCENARIOS " == *" 2 "* ]] || { echo "scenario 3 needs scenario 2" >&2; exit 2; }

host_path() { if command -v cygpath >/dev/null; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
random() { od -An -N20 -tx1 /dev/urandom | tr -d ' \n'; }
git_repo() { git -C "$(host_path "$REPO")" "$@"; }

# The application under test is HEAD without this harness; it must equal the product commit and be committed.
PRODUCT_SHA=$(git_repo rev-parse "${PRODUCT_SHA:-$(git_repo log -1 --format=%H -- . ':(exclude)scripts/fork/e2e')}")
git_repo diff --quiet "$PRODUCT_SHA" -- . ':(exclude)scripts/fork/e2e' ||
	{ echo "application files differ from $PRODUCT_SHA" >&2; exit 2; }
HEAD_SHA=$(git_repo rev-parse HEAD)

mkdir -p "$CACHE/joomla" "$CACHE/tuf"
LOG_DIR=${LOG_DIR:-$CACHE/logs}
mkdir -p "$LOG_DIR"
RUN=$(date +%H%M%S)-$$
PREFIX=pnpt-e2e-$RUN
WORK=$(mktemp -d)

cleanup() {
	local code=$? ids
	trap - EXIT INT TERM
	ids=$(docker ps -aq --filter "name=^$PREFIX-")
	# shellcheck disable=SC2086
	[ -z "$ids" ] || docker rm -fv $ids >/dev/null 2>&1 || true
	ids=$(docker network ls -q --filter "name=^$PREFIX-")
	# shellcheck disable=SC2086
	[ -z "$ids" ] || docker network rm $ids >/dev/null 2>&1 || true
	ids=$(docker volume ls -q --filter "name=^$PREFIX-")
	# shellcheck disable=SC2086
	[ -z "$ids" ] || docker volume rm $ids >/dev/null 2>&1 || true
	rm -rf "$WORK"
	if [ -z "$(docker ps -aq --filter "name=^$PREFIX-"; docker network ls -q --filter "name=^$PREFIX-"; docker volume ls -q --filter "name=^$PREFIX-")" ]; then
		echo "cleanup: nothing left for $PREFIX"
	else
		echo "cleanup: LEFTOVERS for $PREFIX" >&2
		code=1
	fi
	echo "exit code: $code"
	exit "$code"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# tee outlives an interrupt of the process group, so that the cleanup can still report; a closed output never stops it.
trap '' PIPE
exec > >(trap '' INT TERM; exec tee "$LOG_DIR/run-$RUN.log") 2>&1
echo "run $RUN  $(date -Is)"
echo "product commit: $PRODUCT_SHA  harness commit: $HEAD_SHA  uncommitted: $(git_repo status --porcelain | wc -l)"
echo "connector sha256: $ZIP_SHA  upstream package: ${UPSTREAM:+$UPSTREAM_SHA}"

# --- Preparation: the only phase with network access -------------------------------------------------------------
echo "=== prepare"
docker image inspect panopticon-fork-dev:local >/dev/null 2>&1 ||
	docker build -q -t panopticon-fork-dev:local "$(host_path "$REPO/docker/fork-dev")" >/dev/null
docker image inspect pnpt-e2e-central:local >/dev/null 2>&1 ||
	docker build -q -t pnpt-e2e-central:local "$(host_path "$E2E/central")" >/dev/null
DB_IMAGE=mariadb@sha256:a106fece95d9c406df814614fb6c7922df0687a04b38810c794223e12758eca0
declare -A WEB_IMAGES=(
	[5.4.12]=joomla@sha256:ef2a732e5a617c17c3520a997e5790e7274e8a619d7bc043153b1396a89c6751
	[6.2.2]=joomla@sha256:3cf32db257d49ed3927a11964468022c1a2a6107c1a22cd404bd409895a82e7b
)
for image in "$DB_IMAGE" "${WEB_IMAGES[@]}"; do docker image inspect "$image" >/dev/null 2>&1 || docker pull -q "$image"; done
CENTRAL_IMAGE=$(docker image inspect -f '{{.Id}}' pnpt-e2e-central:local)
echo "central image: $CENTRAL_IMAGE"

CENTRAL_TAR=$CACHE/central-$PRODUCT_SHA.tar
if [ ! -f "$CENTRAL_TAR" ]; then
	echo "building the central server tree (composer install)"
	# Not "git archive": it drops export-ignore paths (build/) which the composer scripts need.
	mkdir "$WORK/src"
	GIT_INDEX_FILE="$(host_path "$WORK/index")" git_repo read-tree "$PRODUCT_SHA"
	GIT_INDEX_FILE="$(host_path "$WORK/index")" git_repo checkout-index -a --prefix="$(host_path "$WORK/src")/"
	tar -C "$WORK/src" -cf - . | docker run --rm -i --name "$PREFIX-build" -e NPM_CONFIG_IGNORE_SCRIPTS=true \
		"$CENTRAL_IMAGE" sh -c 'mkdir /tmp/src && cd /tmp/src && tar -xf - && composer install --no-interaction --no-progress >&2 &&
		test -f version.php && test ! -e config.php && rm -rf node_modules && tar -cf - .' > "$CENTRAL_TAR.part" 2> "$LOG_DIR/build-$RUN.log" ||
		{ echo "central build failed, see $LOG_DIR/build-$RUN.log" >&2; exit 1; }
	mv "$CENTRAL_TAR.part" "$CENTRAL_TAR"
fi

# The cache directory is bind mounted so that downloads are kept between runs.
docker run --rm --name "$PREFIX-prepare" -v "$(host_path "$CACHE"):/cache" -v "$(host_path "$E2E/prepare.php"):/prepare.php:ro" \
	"$CENTRAL_IMAGE" php /prepare.php

# --- Test runs: internal network only ----------------------------------------------------------------------------
RESULTS=$WORK/results
: > "$RESULTS"
overall=0

run_combo() {
	local joomla=$1 connector=$2 name=$3 code
	echo "=== $name"
	# `set -e` has no effect inside a subshell which is a condition, or is followed by && or ||.
	set +e
	( combo "$joomla" "$connector" "$name" )
	code=$?
	set -e
	[ "$code" = 0 ] || overall=1
}

for v in $MATRIX; do
	run_combo "$v" fork "joomla-$v-fork"
done
if [ -n "$UPSTREAM" ]; then
	saved=$SCENARIOS
	# Compatibility with the upstream connector covers scenarios 1 to 3.
	SCENARIOS=$(for s in $saved; do case $s in 1|2|3) printf '%s ' "$s" ;; esac; done)
	for v in $MATRIX; do
		if [ -n "${SCENARIOS// }" ]; then run_combo "$v" upstream "joomla-$v-upstream-1.2.2"; fi
	done
	SCENARIOS=$saved
else
	echo "NOT_RUN scenario 7 (no --upstream given)"
fi

echo "=== summary"
cat "$RESULTS"
printf 'PASS %s  FAIL %s  BLOCKED %s  MISSING %s\n' "$(grep -c ' PASS ' "$RESULTS" || true)" \
	"$(grep -c ' FAIL ' "$RESULTS" || true)" "$(grep -c ' BLOCKED ' "$RESULTS" || true)" "$(grep -c ' MISSING ' "$RESULTS" || true)"
grep -Eq ' (FAIL|MISSING|BLOCKED) ' "$RESULTS" && overall=1
[ -s "$RESULTS" ] || overall=1
exit "$overall"
