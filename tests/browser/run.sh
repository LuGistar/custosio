#!/usr/bin/env bash
#
# Orchestrator of the browser (Playwright) test tier.
#
# Installs the verified package in the WebServer test environment with an
# ephemeral database and a PHP notice collector, then drives the site with the fork Playwright toolchain.
# Run it with `composer test:browser`. It is NOT part of `composer test`: it is slow.
#
#
# Usage:
#   tests/browser/run.sh [options]       (composer test:browser -- [options])
#     --php=X.Y            PHP version (default: 8.4)
#     --db=mysql:X.Y|mariadb:X.Y   Database server (default: mysql:8.4)
#     --matrix             Run the floor / middle / ceiling pairs one after the other
#     --grep=PATTERN       Run only the specs whose title matches
#     --zip=<path>        Test this verified fork ZIP
#     --headed             Run Chromium on a virtual display
#     --keep               Leave the stack up afterwards
#     --down               Tear down a left-over stack and exit
#     --project=NAME      Name of a disposable panopticon_browsertest_* stack
#     --help
#
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "$SCRIPT_DIR/../.." && pwd)"
if command -v cygpath >/dev/null 2>&1; then
	SCRIPT_DIR="$(cygpath -m "$SCRIPT_DIR")"
	ROOT_DIR="$(cygpath -m "$ROOT_DIR")"
fi
COMPOSE_FILE="$SCRIPT_DIR/docker/compose.yml"
TOOLCHAIN="$ROOT_DIR/tests/e2e-toolchain/run.sh"
PROJECT=""
ZIP=""
export COMPOSE_DISABLE_ENV_FILE=1 MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

die() { echo "$*" >&2; exit 2; }

usage() { sed -n '2,/^set -euo/p' "${BASH_SOURCE[0]}" | grep '^#' | sed 's/^# \{0,1\}//'; }

# --- The matrix bounds --------------------------------------------------------------------------
# Floor: the lowest PHP composer.json allows and the oldest documented database. Ceiling: the newest stable PHP
# composer.json allows. 8.6 is not released yet.
PHP_OLDEST="$(php -r '
	$c = json_decode(file_get_contents($argv[1]), true);
	echo preg_match("/>=\s*(\d+\.\d+)/", $c["require"]["php"] ?? "", $m) ? $m[1] : "";
' "$ROOT_DIR/composer.json" 2>/dev/null || true)"
PHP_OLDEST="${PHP_OLDEST:-8.3}"
PHP_NEWEST="8.5"
PHP_MIDDLE="8.4"

OPT_PHP="$PHP_MIDDLE"
OPT_DB="mysql:8.4"
OPT_MATRIX=0
OPT_GREP=""

HEADED=0
KEEP=0
DOWN_ONLY=0

for arg in "$@"; do
	case "$arg" in
		--php=*)      OPT_PHP="${arg#*=}" ;;
		--db=*)       OPT_DB="${arg#*=}" ;;
		--matrix)     OPT_MATRIX=1 ;;
		--grep=*)     OPT_GREP="${arg#*=}" ;;
		--zip=*)      ZIP="${arg#*=}" ;;
		--headed)     HEADED=1 ;;
		--keep)       KEEP=1 ;;
		--down)       DOWN_ONLY=1 ;;
		--project=*)  PROJECT="${arg#*=}" ;;
		--help|-h)    usage; exit 0 ;;
		*)            die "Unknown option: $arg (see --help)" ;;
	esac
done

[[ "$OPT_PHP" =~ ^[0-9]+\.[0-9]+$ ]] || die "Invalid --php '$OPT_PHP' (expected e.g. 8.4)."
[[ "$OPT_DB" =~ ^(mysql|mariadb):[0-9]+\.[0-9]+$ ]] || die "Invalid --db '$OPT_DB' (expected mysql:X.Y or mariadb:X.Y)."
if [[ "$DOWN_ONLY" == 1 ]]; then
	[[ -n "$PROJECT" ]] || die "Use --down with the --project name printed by the run."
fi
PROJECT="${PROJECT:-panopticon_browsertest_$(date +%s)_$$}"
[[ "$PROJECT" =~ ^panopticon_browsertest_[a-z0-9_]+$ ]] || die "Invalid browser test project name."
if [[ "$DOWN_ONLY" == 0 ]]; then
	[[ -n "$ZIP" && -r "$ZIP" && -f "$ZIP" ]] || die "Pass a readable fork package with --zip=<path>."
	ZIP="$(cd "$(dirname "$ZIP")" && pwd)/$(basename "$ZIP")"
fi
if [[ -n "$ZIP" ]] && command -v cygpath >/dev/null 2>&1; then ZIP="$(cygpath -m "$ZIP")"; fi
export BROWSERTEST_ZIP="${ZIP:-/dev/null}"
export BROWSERTEST_PHP="$OPT_PHP"
export BROWSERTEST_DB_IMAGE="$OPT_DB"
export BROWSERTEST_DB_PLATFORM=""

# shellcheck source=../e2e-toolchain/run.sh
source "$TOOLCHAIN"
e2e_local_engine

compose() { docker compose -f "$COMPOSE_FILE" -p "$PROJECT" "$@"; }
scrub() { compose down -v --remove-orphans; }

docker compose version >/dev/null 2>&1 || die "Docker with the Compose v2 plugin is required ('docker compose version' failed)."

if [[ "$DOWN_ONLY" -eq 1 ]]; then
	echo "==> Tearing down any $PROJECT stack ..."
	scrub
	exit 0
fi

bash "$ROOT_DIR/scripts/fork/build/verify-zip.sh" "$ZIP"
active="$(compose ps -aq)"
if [[ -n "$active" ]]; then
	echo "Project already has containers. Choose a fresh name or use --down explicitly." >&2
	exit 2
fi
e2e_prepare_images "$PROJECT" "$ROOT_DIR"
echo "==> Local browser test project: $PROJECT"

RESULTS_DIR="$SCRIPT_DIR/results/$PROJECT"
mkdir -p "$RESULTS_DIR"

cleanup() {
	local status=$?
	if [[ "$KEEP" -eq 1 ]]; then
		echo "==> Leaving the stack up (--keep). Tear it down with: tests/browser/run.sh --down --project=$PROJECT"
		return
	fi
	echo "==> Tearing down the stack ..."
	# A failed teardown must be loud, and must never turn a failed run into a successful one (or hide the real status).
	if ! scrub; then
		echo "!! Teardown of $PROJECT failed. Remove it with: tests/browser/run.sh --down --project=$PROJECT" >&2
		[[ "$status" -ne 0 ]] || status=1
	fi
	exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

# The pairs to run: "PHP|database".
PAIRS=()
if [[ "$OPT_MATRIX" -eq 1 ]]; then
	PAIRS+=("$PHP_OLDEST|mysql:5.7" "$PHP_MIDDLE|mysql:8.0" "$PHP_MIDDLE|mysql:8.4" "$PHP_NEWEST|mariadb:11.8")
else
	PAIRS+=("$OPT_PHP|$OPT_DB")
fi

OVERALL=0
SUMMARY=()

run_pair() {
	local php="$1" db="$2" slug out_dir probe status=0
	slug="php${php}-${db/:/}"
	out_dir="$RESULTS_DIR/$slug"
	mkdir -p "$out_dir"

	export BROWSERTEST_PHP="$php"
	export BROWSERTEST_DB_IMAGE="$db"
	# mysql:5.7 has no arm64 image.
	if [[ "$db" == "mysql:5.7" && "$(uname -m)" != "x86_64" ]]; then
		export BROWSERTEST_DB_PLATFORM="linux/amd64"
	else
		export BROWSERTEST_DB_PLATFORM=""
	fi

	echo
	echo "==> PHP $php · $db"
	scrub

	if ! compose up -d --build --wait; then
		echo "!! The stack for PHP $php / $db did not come up." >&2
		compose logs --no-color > "$out_dir/container-output.log" 2>&1 || true
		SUMMARY+=("PHP $php / $db: STACK DID NOT START (see results/$slug/container-output.log)")
		OVERALL=1
		return
	fi

	# Wait for the application: the entrypoint migrates the database and creates the admin user before Apache starts,
	# so a 200/302 on the login page means everything is provisioned.
	local ready=0 code=""
	for _ in $(seq 1 90); do
		code="$(compose exec -T php curl -s -o /dev/null -w '%{http_code}' "http://localhost/index.php?view=login" || true)"
		if [[ "$code" == "200" ]]; then ready=1; break; fi
		sleep 2
	done
	if [[ "$ready" -ne 1 ]]; then
		echo "!! The application did not answer 200 on the login page (last code: ${code:-none})." >&2
		compose logs --no-color > "$out_dir/container-output.log" 2>&1 || true
		SUMMARY+=("PHP $php / $db: APPLICATION DID NOT COME UP (see results/$slug/container-output.log)")
		OVERALL=1
		return
	fi

	# Prove the notice collector is alive. A zero-notice report is meaningless without it.
	compose cp "$SCRIPT_DIR/docker/e2e-probe.php" php:/var/www/html/e2e-probe.php
	compose exec -T php chown www-data:www-data /var/www/html/e2e-probe.php
	compose exec -T php curl -fsS -o /dev/null "http://localhost/e2e-probe.php"
	probe="$(compose exec -T php grep -c 'E2E collector probe' /e2e-log/notices.jsonl 2>/dev/null || true)"
	if [[ "${probe//[^0-9]/}" =~ ^[1-9][0-9]*$ ]]; then
		echo "==> The PHP notice collector is alive (the probe was recorded)."
		COLLECTOR="alive"
	else
		echo "!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!" >&2
		echo "!! The PHP notice collector recorded nothing for the probe. The notice report below is MEANINGLESS." >&2
		echo "!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!" >&2
		COLLECTOR="DEAD"
	fi

	local pw_args=()
	[[ "$HEADED" -eq 1 ]] && pw_args+=(--headed)
	[[ -n "$OPT_GREP" ]] && pw_args+=(--grep "$OPT_GREP")

	set +e
	(
		cd "$SCRIPT_DIR"
		BROWSERTEST_BASE_URL="http://php" \
		BROWSERTEST_ADMIN_USER="admin" \
		BROWSERTEST_ADMIN_PASSWORD="Adm1n-P@ssw0rd!" \
		BROWSERTEST_COMPOSE_FILE="$COMPOSE_FILE" \
		BROWSERTEST_PROJECT="$PROJECT" \
		BROWSERTEST_RESULTS_DIR="$out_dir" \
			e2e_playwright "$PROJECT" "$COMPOSE_FILE" "$ROOT_DIR" tests/browser "$out_dir" php,db -- "${pw_args[@]}"
	)
	status=$?
	set -e

	# The notice report. NEVER fails the run: the raw JSONL and the Markdown report are kept next to the results.
	compose exec -T php php /e2e/notices-report.php 2>&1 | tee "$out_dir/notices-summary.txt" || true
	# tmpfs content cannot be copied with `docker compose cp`: read it through exec.
	compose exec -T php cat /e2e-log/notices.jsonl > "$out_dir/notices.jsonl" 2>/dev/null || true
	compose exec -T php cat /e2e-log/notices-report.md > "$out_dir/notices-report.md" 2>/dev/null || true
	compose exec -T php sh -c 'cat /var/log/apache2/error.log 2>/dev/null; cat /var/www/html/log/*.log 2>/dev/null' > "$out_dir/server-logs.txt" 2>/dev/null || true
	compose logs --no-color > "$out_dir/container-output.log" 2>&1 || true

	local report="$out_dir/playwright/report.json"
	if [[ ! -f "$report" || -L "$report" ]] || ! node -e '
		const stats = require(process.argv[1]).stats;
		if (!(stats.expected > 0) || stats.unexpected !== 0 || stats.flaky !== 0) process.exit(1);
		console.log(JSON.stringify(stats));
	' "$report"; then
		echo "!! Playwright did not produce a complete successful report." >&2
		OVERALL=1
	fi
	if [[ "$status" -ne 0 || "$COLLECTOR" != alive ]]; then
		OVERALL=1
	fi
	SUMMARY+=("PHP $php / $db: Playwright exit $status; collector $COLLECTOR; $(tail -n1 "$out_dir/notices-summary.txt" 2>/dev/null)")
}

for pair in "${PAIRS[@]}"; do
	run_pair "${pair%%|*}" "${pair#*|}"
done

echo
echo "==> Summary"
for line in "${SUMMARY[@]}"; do
	echo "    $line"
done

exit "$OVERALL"
