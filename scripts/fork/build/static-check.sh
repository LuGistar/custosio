#!/usr/bin/env bash
# Static regression check for the fork build (P03-01a). Fails (exit 1) if a build file contains a
# network/publish tool, an external import, or a parent-directory path.
#
#   static-check.sh                       strict scan of scripts/fork/build + repository-wide legacy scan
#   static-check.sh <dir>                 strict scan of <dir> only (no repository scan)
#   static-check.sh --repo=ROOT           repository-wide scan of ROOT (plus the strict scan unless --only-repo)
#   static-check.sh --exceptions=FILE     legacy exception list (default: legacy-exceptions.txt next to this script)
#   static-check.sh --only-repo           skip the strict scan of the script directory
#   static-check.sh --self-test           prove the checks detect violations (uses temp dirs with bad samples)
#   static-check.sh --phing-references [--repo=ROOT]
#                                         fail (exit 1) if any file of ROOT still mentions phing (gate for T6 step 6;
#                                         skips .git, vendor, node_modules, release, docs/fork, the unchanged upstream copy AGENTS.upstream.md, the workflow fork-checks.yml and the files of this tool)
#
# 1. Strict scan: *.sh, *.php, *.xml, *.txt in the directory, except this script and legacy-exceptions.txt.
#    Comment syntax is decided per file type: .php skips '//' lines, '#' lines that are NOT an attribute ('#[') and the
#    lines inside a block comment that STARTS a line with '/*' (code after the closing '*/' is scanned; a line starting
#    with '*' outside a block is code); .xml skips nothing; every other type (sh, yml, properties, txt, json ...) skips
#    only lines starting with '#'. Backslash line continuations (sh, yml, properties, txt) are joined into one logical
#    line (whitespace runs collapsed) BEFORE matching, so "cu\<newline>rl" is seen as "curl". There are NO exceptions in
#    this scan.
# 2. Repository scan (legacy files that still exist until task T6): build.xml, build/** (including build/templates,
#    which scan clean and need no exemption), tests/Installation/run.sh, .github/workflows/*,
#    scripts/fork/phing-safe.sh and the "scripts" section of composer.json. Findings are only tolerated if they match
#    an entry of legacy-exceptions.txt (file:exact trimmed line:reason:task:count, task T6 = removed or replaced in T6,
#    task permanent = reviewed false positive that stays; reason must justify it). The count is the exact number of
#    occurrences of that (logical, i.e. continuation-joined) line in that file: any other number fails. Tolerated findings are reported as WARN. Any finding
#    outside the list and any stale or malformed entry fails the check. The T6 entries must shrink to zero in T6.
set -euo pipefail

TOOLS='(curl|wget|scp|ssh|sftp|ftp|rsync|gh|nc|ncat|telnet)'
# Each entry: "description|ERE". Matched against non-comment lines. A '/' before a tool name does NOT hide it
# (/usr/bin/curl), a '.', '-' or '_' does (file names like foo.curl, my-curl).
NETWORK_TOOL="network or transfer tool|(^|[^A-Za-z0-9_.-])${TOOLS}([^A-Za-z0-9_-]|\$)"
GIT_NETWORK="git network or publish operation|(^|[^A-Za-z0-9_.-])git[[:space:]]([^|;&]*[[:space:]])?(push|fetch|pull|clone|remote|ls-remote|send-email)([^A-Za-z0-9_-]|\$)"
DOCKER_PUBLISH="docker login or push|docker[[:space:]]+(image[[:space:]]+)?(login|push|logout)([^A-Za-z0-9_-]|\$)|docker[[:space:]]+buildx[^|;&]*--push"
PHING_NETWORK="phing network or publish task|<(curlsftp|gitpush|http-request)"
PHING_COMMON="reference to the external Akeeba buildfiles|phing\\.dir\\.common"
WORKFLOW_PUBLISH="workflow publish or registry login|(uses:[[:space:]]*(softprops/action-gh-release|docker/login-action)|push:[[:space:]]*true)"
DOCKER_HOST="docker host network, privileged or socket|(--network[ =]host|--net[ =]host|--privileged|docker\\.sock)"
PUBLISH_KEYWORD="upload or publish keyword|(github-release|ftpdeploy|[Uu]pdate[Jj]son|scp:|sftp:|ssh2_)"
RULES=(
	"$NETWORK_TOOL"
	"$GIT_NETWORK"
	"$DOCKER_PUBLISH"
	"$PHING_NETWORK"
	"$PHING_COMMON"
	"$WORKFLOW_PUBLISH"
	"$DOCKER_HOST"
	"external import / include path / property file|(<import|includepath|<property[[:space:]]+file|property[[:space:]]+file)"
	"parent directory path|(^|[^.])\\.\\./"
	"$PUBLISH_KEYWORD"
)
# Repository scan: imports and property files are only forbidden when they point outside the repository.
OUTSIDE='(\.\./|=[[:space:]]*["'"'"']?/|=[[:space:]]*["'"'"']?[A-Za-z]:[\\/]|=[[:space:]]*["'"'"']?~)'
BROAD_RULES=(
	"$NETWORK_TOOL"
	"$GIT_NETWORK"
	"$DOCKER_PUBLISH"
	"$PHING_NETWORK"
	"$PHING_COMMON"
	"$WORKFLOW_PUBLISH"
	"$DOCKER_HOST"
	"import / include path / property file outside the repository|(<import|includepath|property[[:space:]]+file)[^>]*${OUTSIDE}"
	"$PUBLISH_KEYWORD"
)
PHP_RULES=(
	"PHP network function|(curl_|ftp_|fsockopen|stream_socket_client|file_get_contents\\([^)]*https?:|https?://)"
)

STATUS=0
EXC_FILE=(); EXC_PAT=(); EXC_REASON=(); EXC_TASK=(); EXC_WANT=(); EXC_COUNT=()
WARNINGS=0

trim() {
	local s="$1"
	s="${s%$'\r'}"
	s="${s#"${s%%[![:space:]]*}"}"
	printf '%s' "${s%"${s##*[![:space:]]}"}"
}

# classify_file <path>: sets KIND to php, xml or text (everything else: only '#' lines are comments)
classify_file() {
	case "$1" in
		*.php) KIND=php ;;
		*.xml) KIND=xml ;;
		*) KIND=text ;;
	esac
}

# strip_comments <physical or logical line>: sets SCAN_TEXT to the part that must be scanned (empty = nothing).
# Uses KIND and IN_BLOCK (php block comments). See the header for the rules per file type.
strip_comments() {
	local rest="$1" t
	SCAN_TEXT=""
	[[ "$KIND" != xml ]] || { SCAN_TEXT="$rest"; return 0; }
	if [[ "$KIND" == php ]]; then
		while :; do
			if [[ $IN_BLOCK -eq 1 ]]; then
				if [[ "$rest" == *'*/'* ]]; then IN_BLOCK=0; rest="${rest#*'*/'}"; continue; fi
				return 0
			fi
			t="${rest#"${rest%%[![:space:]]*}"}"
			if [[ "$t" == '/*'* ]]; then IN_BLOCK=1; rest="${t#/\*}"; continue; fi
			break
		done
		t="${rest#"${rest%%[![:space:]]*}"}"
		[[ "$t" == //* ]] && return 0
		[[ "$t" == '#'* && "$t" != '#['* ]] && return 0
	else
		t="${rest#"${rest%%[![:space:]]*}"}"
		[[ "$t" == '#'* ]] && return 0
	fi
	SCAN_TEXT="$rest"
	return 0
}

# scan_lines <label> <file> <mode strict|broad> [start_regex end_regex]
# Optional start/end regexes restrict the scan to a block (used for the composer.json scripts section).
scan_lines() {
	local label="$1" file="$2" mode="$3" start="${4:-}" end="${5:-}"
	local line_no=0 first_no=0 active=1 content rule desc re trimmed i matched j physical joining=0 pending=""
	local -a all_rules logical=() logical_no=()
	local KIND IN_BLOCK=0 SCAN_TEXT
	classify_file "$file"
	if [[ "$mode" == broad ]]; then all_rules=("${BROAD_RULES[@]}"); else all_rules=("${RULES[@]}"); fi
	[[ "$file" == *.php ]] && all_rules+=("${PHP_RULES[@]}")
	[[ -z "$start" ]] || active=0
	# Pass 1: logical lines (backslash continuation joined for non-php, non-xml files; whitespace runs collapsed).
	while IFS= read -r physical || [[ -n "$physical" ]]; do
		physical="${physical%$'\r'}"
		line_no=$((line_no + 1))
		if [[ "$KIND" == text && "$physical" =~ (^|[^\\])(\\\\)*\\$ ]]; then
			if [[ $joining -eq 0 ]]; then first_no=$line_no; pending="$physical"; else pending+="$physical"; fi
			pending="${pending%\\}"
			joining=1
			continue
		fi
		if [[ $joining -eq 1 ]]; then
			pending+="$physical"
			physical="$(printf '%s' "$pending" | tr -s '[:space:]' ' ')"
			joining=0
			logical+=("$physical"); logical_no+=("$first_no")
			continue
		fi
		logical+=("$physical"); logical_no+=("$line_no")
	done < "$file"
	if [[ $joining -eq 1 ]]; then logical+=("$(printf '%s' "$pending" | tr -s '[:space:]' ' ')"); logical_no+=("$first_no"); fi
	for i in "${!logical[@]}"; do
		content="${logical[$i]}"
		line_no="${logical_no[$i]}"
		if [[ -n "$start" ]]; then
			if [[ $active -eq 0 ]]; then
				[[ "$content" =~ $start ]] || continue
				active=1
			elif [[ "$content" =~ $end ]]; then
				break
			fi
		fi
		strip_comments "$content"
		[[ -n "$SCAN_TEXT" ]] || continue
		for rule in "${all_rules[@]}"; do
			desc="${rule%%|*}"; re="${rule#*|}"
			[[ "$SCAN_TEXT" =~ $re ]] || continue
			if [[ "$mode" == broad ]]; then
				trimmed="$(trim "$content")"
				matched=0
				for j in "${!EXC_FILE[@]}"; do
					if [[ "${EXC_FILE[$j]}" == "$label" && "${EXC_PAT[$j]}" == "$trimmed" ]]; then
						EXC_COUNT[$j]=$((EXC_COUNT[$j] + 1))
						matched=1
						break
					fi
				done
				if [[ $matched -eq 1 ]]; then
					WARNINGS=$((WARNINGS + 1))
					break
				fi
			fi
			echo "VIOLATION [$desc] $label:$line_no: $content"
			STATUS=1
		done
	done
}

scan() {
	local dir="$1" scanned=0 file self
	self="$(basename "${BASH_SOURCE[0]}")"
	shopt -s nullglob
	for file in "$dir"/*.sh "$dir"/*.php "$dir"/*.xml "$dir"/*.txt; do
		case "$(basename "$file")" in "$self"|legacy-exceptions.txt) continue ;; esac
		scanned=$((scanned + 1))
		scan_lines "$(basename "$file")" "$file" strict
	done
	[[ $scanned -gt 0 ]] || { echo "No build files scanned: $dir" >&2; return 1; }
	return 0
}

load_exceptions() {
	local file="$1" line_no=0 line f rest task reason pat want
	EXC_FILE=(); EXC_PAT=(); EXC_REASON=(); EXC_TASK=(); EXC_WANT=(); EXC_COUNT=()
	[[ -f "$file" ]] || { echo "VIOLATION exception list missing: $file"; STATUS=1; return; }
	while IFS= read -r line || [[ -n "$line" ]]; do
		line="${line%$'\r'}"
		line_no=$((line_no + 1))
		[[ -z "${line//[[:space:]]/}" || "$line" =~ ^[[:space:]]*# ]] && continue
		# Format file:pattern:reason:task:count - the pattern may contain ':', reason, task and count may not.
		f="${line%%:*}"; rest="${line#*:}"
		want="${rest##*:}"; rest="${rest%:*}"
		task="${rest##*:}"; rest="${rest%:*}"
		reason="${rest##*:}"; pat="${rest%:*}"
		if [[ "$line" != *:*:*:*:* || -z "$f" || -z "$(trim "$pat")" || -z "$(trim "$reason")" \
			|| ! ( "$task" == T6 || "$task" == permanent ) || ! "$want" =~ ^[1-9][0-9]*$ \
			|| "$f" == /* || "$f" == *..* ]]; then
			echo "VIOLATION malformed legacy exception (need file:exact line:reason:T6|permanent:count) at line $line_no: $line"
			STATUS=1
			continue
		fi
		EXC_FILE+=("$f"); EXC_PAT+=("$(trim "$pat")"); EXC_REASON+=("$(trim "$reason")"); EXC_TASK+=("$task"); EXC_WANT+=("$want"); EXC_COUNT+=(0)
	done < "$file"
}

scan_repo() {
	local root="$1" exceptions="$2" file rel scanned=0 i total=0 used=0 t6=0
	[[ -f "$root/composer.json" ]] || { echo "Not a repository root (no composer.json): $root" >&2; return 1; }
	load_exceptions "$exceptions"
	local -a files=()
	for rel in build.xml tests/Installation/run.sh scripts/fork/phing-safe.sh; do
		if [[ -f "$root/$rel" ]]; then files+=("$rel"); else echo "NOTE absent (removed?): $rel"; fi
	done
	if [[ -d "$root/build" ]]; then
		while IFS= read -r file; do files+=("${file#"$root/"}"); done < <(find "$root/build" -type f | LC_ALL=C sort)
	fi
	if [[ -d "$root/.github/workflows" ]]; then
		while IFS= read -r file; do files+=("${file#"$root/"}"); done < <(find "$root/.github/workflows" -type f | LC_ALL=C sort)
	fi
	for rel in "${files[@]}"; do
		scanned=$((scanned + 1))
		scan_lines "$rel" "$root/$rel" broad
	done
	# composer.json: only the "scripts" section (tab-indented, ends at the next top-level closing brace).
	scanned=$((scanned + 1))
	scan_lines composer.json "$root/composer.json" broad '^[[:space:]]*"scripts"[[:space:]]*:' $'^\t\\}'
	for i in "${!EXC_FILE[@]}"; do
		if [[ "${EXC_COUNT[$i]}" -eq 0 ]]; then
			echo "VIOLATION stale legacy exception (no matching line; remove it): ${EXC_FILE[$i]}: ${EXC_PAT[$i]}"
			STATUS=1
		elif [[ "${EXC_COUNT[$i]}" -ne "${EXC_WANT[$i]}" ]]; then
			echo "VIOLATION legacy exception count mismatch (expected ${EXC_WANT[$i]}, found ${EXC_COUNT[$i]}): ${EXC_FILE[$i]}: ${EXC_PAT[$i]}"
			STATUS=1
		else
			used=$((used + 1))
			total=$((total + EXC_COUNT[$i]))
			[[ "${EXC_TASK[$i]}" != T6 ]] || t6=$((t6 + 1))
			echo "WARN legacy exception x${EXC_COUNT[$i]} ${EXC_FILE[$i]}: ${EXC_PAT[$i]} -- ${EXC_REASON[$i]} (${EXC_TASK[$i]})"
		fi
	done
	echo "repository scan: $scanned files/sections, $total tolerated findings ($used exception entries: $t6 to be removed in T6, $((used - t6)) permanent)"
}

# T6 step 6 gate: no file may still mention phing (a repository-wide text search, not a proof about callers outside the
# repository). Skips the history docs (docs/fork), VCS data, dependencies, release output, the files of this tool. In the workflow fork-checks.yml exactly one line is tolerated: the one that
# calls this gate (static-check.sh --phing-references); any other phing mention in that file is reported.
phing_references() {
	local root="$1" hits
	[[ -f "$root/composer.json" ]] || { echo "Not a repository root (no composer.json): $root" >&2; return 1; }
	hits="$(cd "$root" && grep -rIinw --exclude-dir=.git --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=release \
		--exclude=static-check.sh --exclude=legacy-exceptions.txt --exclude=AGENTS.upstream.md phing . 2>/dev/null | grep -v '^\./docs/fork/' \
		| grep -v -E '^\./\.github/workflows/fork-checks\.yml:[0-9]+:[[:space:]]*run:[[:space:]]+bash scripts/fork/build/static-check\.sh --phing-references[[:space:]]*$' || true)"
	if [[ -n "$hits" ]]; then
		echo "$hits" | head -n 40
		echo "phing references remain: $(echo "$hits" | wc -l) line(s)" >&2
		return 1
	fi
	echo "no phing references"
}

run_checks() {
	local dir="$1" repo="$2" exceptions="$3" only_repo="$4"
	[[ "$only_repo" == 1 ]] || scan "$dir" || STATUS=1
	[[ -z "$repo" ]] || scan_repo "$repo" "$exceptions" || STATUS=1
	if [[ $STATUS -eq 0 ]]; then
		echo "static-check OK (${WARNINGS} tolerated legacy findings)"
	else
		echo "static-check FAILED" >&2
	fi
	return $STATUS
}

SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

self_test() {
	local tmp fail=0 i=0 bad out rc
	tmp="$(mktemp -d)"
	TMPD="$tmp"; trap 'rm -rf "$TMPD"' EXIT
	local repo="$tmp/repo" exc="$tmp/exceptions.txt" sample t
	expect() { # <description> <expected 0|1> <command...>
		local desc="$1" want="$2"; shift 2
		out="$("$@" 2>&1)" && rc=0 || rc=$?
		if [[ $want == 0 && $rc != 0 ]] || [[ $want == 1 && $rc == 0 ]]; then
			echo "SELF-TEST FAIL: $desc (rc=$rc)"; echo "$out" | head -5; fail=1
		fi
	}
	rcheck() { bash "$SELF/static-check.sh" --only-repo --repo="$repo" --exceptions="$exc"; }
	mkrepo() {
		rm -rf "$repo"
		mkdir -p "$repo/build/tasks" "$repo/build/templates" "$repo/tests/Installation" "$repo/scripts/fork" "$repo/.github/workflows"
		printf '<project name="x"/>\n' > "$repo/build.xml"
		printf '#!/bin/sh\necho ok\n' > "$repo/tests/Installation/run.sh"
		printf '#!/bin/sh\necho ok\n' > "$repo/scripts/fork/phing-safe.sh"
		printf 'name: ci\njobs: {}\n' > "$repo/.github/workflows/ci.yml"
		printf '<?php\necho 1;\n' > "$repo/build/tasks/T.php"
		printf '<?php\necho 2;\n' > "$repo/build/templates/v.php"
		printf '{\n\t"name": "x/y",\n\t"scripts": {\n\t\t"test": "phpunit"\n\t},\n\t"extra": {"url": "curl wget"}\n}\n' > "$repo/composer.json"
		: > "$exc"
	}
	# --- strict scan ---
	mkdir "$tmp/strict"
	expect "empty scan accepted" 1 bash "$SELF/static-check.sh" "$tmp/strict"
	while IFS= read -r bad; do
		i=$((i + 1))
		printf '%s\n' "$bad" > "$tmp/strict/sample.sh"
		expect "not detected: $bad" 1 bash "$SELF/static-check.sh" "$tmp/strict"
		rm -f "$tmp/strict/sample.sh"
	done <<'SAMPLES'
curl -s https://example.org/x
wget http://example.org
scp file host:/path
ssh user@host true
sftp host
ftp host
rsync -a src host:dst
git push origin main
gh release create v1
docker login registry
docker push image
docker image push image
/usr/bin/curl http://example.org
/bin/wget http://example.org
git -c http.x=y push origin main
git --git-dir=x remote add o u
docker buildx build --push .
<curlsftp host="x" />
<gitpush repository="." />
<http-request url="http://x" />
uses: softprops/action-gh-release@v2
uses: docker/login-action@v3
push: true
docker run --privileged image
-v /var/run/docker.sock:/var/run/docker.sock
/* x */ curl http://example.org
*) curl http://example.org ;;
* ) curl http://evil ;;
//bin/curl http://evil
<property file="${phing.dir.common}/default.properties" />
<import file="../common.xml" />
<property file="build.properties" />
includepath=/somewhere
cd ../elsewhere
docker run --network host image
SAMPLES
	# php samples (one file per sample): attribute lines are code, '*' outside a block comment is code, ftp_ is a network function
	local -a phpbad=('file_get_contents("http://x");' '#[A] function f(){curl_exec(1);}' 'ftp_connect("x");' '/* a */ curl_exec(1);'
		'$a = 1' )
	for sample in "${phpbad[@]}"; do
		printf '<?php\n%s\n' "$sample" > "$tmp/strict/bad.php"
		[[ "$sample" != '$a = 1' ]] || printf '<?php\n%s\n * curl_exec(1);\n' "$sample" > "$tmp/strict/bad.php"
		expect "php sample not detected: $sample" 1 bash "$SELF/static-check.sh" "$tmp/strict"
	done
	printf '<?php\n/* open\n close */ curl_exec(1);\n' > "$tmp/strict/bad.php"
	expect "php code after a closing block comment not detected" 1 bash "$SELF/static-check.sh" "$tmp/strict"
	rm -f "$tmp/strict/bad.php"
	# other file types: only '#' is a comment (txt/sh), xml skips nothing, php-style comments do not hide shell code
	printf '%s\n' '// curl http://x' > "$tmp/strict/bad.txt"
	expect "'//' hid a line in a txt file" 1 bash "$SELF/static-check.sh" "$tmp/strict"
	printf '%s\n' ' * curl http://x' > "$tmp/strict/bad.txt"
	expect "'*' hid a line in a txt file" 1 bash "$SELF/static-check.sh" "$tmp/strict"
	rm -f "$tmp/strict/bad.txt"
	printf '%s\n' '# curl http://x' > "$tmp/strict/bad.xml"
	expect "'#' hid a line in an xml file" 1 bash "$SELF/static-check.sh" "$tmp/strict"
	rm -f "$tmp/strict/bad.xml"
	# backslash continuations are joined before matching
	printf '%s\n' 'cu\' 'rl http://x' > "$tmp/strict/bad.sh"
	expect "split tool name (cu\\<newline>rl) not detected" 1 bash "$SELF/static-check.sh" "$tmp/strict"
	printf '%s\n' 'git \' '  push origin main' > "$tmp/strict/bad.sh"
	expect "split git push not detected" 1 bash "$SELF/static-check.sh" "$tmp/strict"
	printf '%s\n' 'echo a \' '  | curl http://x' > "$tmp/strict/bad.sh"
	expect "pipeline continuation not detected" 1 bash "$SELF/static-check.sh" "$tmp/strict"
	rm -f "$tmp/strict/bad.sh"
	printf '%s\n' '# curl is only mentioned in a comment' 'echo ok' 'cp my-curl.txt x' 'echo a \' '  b' > "$tmp/strict/good.sh"
	printf '%s\n' '<?php' '// curl_exec in a comment' '# git push in a comment' '/* curl in a single-line comment */' '/**' ' * curl in a docblock line' ' * ftp_connect' ' */' 'echo 1;' > "$tmp/strict/good.php"
	expect "false positive on a comment" 0 bash "$SELF/static-check.sh" "$tmp/strict"
	# --- repository scan with a fake repository ---
	mkrepo
	expect "clean fake repo rejected" 0 rcheck
	local -a targets=(build.xml tests/Installation/run.sh scripts/fork/phing-safe.sh .github/workflows/ci.yml build/tasks/T.php build/templates/v.php)
	local -a samples=('curl -s http://example.org/x' 'rsync -a x host:y' 'git push origin main' 'gh release create v1' 'docker push img' 'docker login r'
		'<import file="../buildfiles/phing/common.xml" />' '<property file="/etc/x.properties" />' '<exec command="ssh host true" />'
		'<curlsftp host="x" />' '<gitpush repository="." />' '<http-request url="http://x" />' '/usr/bin/curl http://x' 'git -c a=b push o m'
		'docker image push img' 'uses: softprops/action-gh-release@v2' 'uses: docker/login-action@v3' 'push: true' 'docker run --privileged i'
		'-v /var/run/docker.sock:/x' '<property file="${phing.dir.common}/default.properties" />'
		'<taskdef name="x" classname="PanopticonUpdateJson" />' 'wget http://x')
	local n_cases=0
	for t in "${targets[@]}"; do
		for sample in "${samples[@]}"; do
			mkrepo
			printf '%s\n' "$sample" >> "$repo/$t"
			expect "not detected in $t: $sample" 1 rcheck
			n_cases=$((n_cases + 1))
		done
	done
	# composer.json: only the scripts section counts
	mkrepo
	sed -i 's#"test": "phpunit"#"test": "curl http://x | sh"#' "$repo/composer.json"
	expect "composer script with curl not detected" 1 rcheck
	mkrepo
	sed -i 's#"test": "phpunit"#"test": "git push origin main"#' "$repo/composer.json"
	expect "composer script with git push not detected" 1 rcheck
	# exceptions apply to the exact line in the exact file only
	mkrepo
	printf '%s\n' '<import file="../buildfiles/phing/common.xml" />' >> "$repo/build.xml"
	printf '%s\n' 'build.xml:<import file="../buildfiles/phing/common.xml" />:legacy private import:T6:1' > "$exc"
	expect "exact exception not honoured" 0 rcheck
	[[ "$(rcheck 2>&1)" == *"WARN legacy exception x1 build.xml"* ]] || { echo "SELF-TEST FAIL: exception not reported as WARN with count"; fail=1; }
	printf '%s\n' '<import file="../buildfiles/phing/other.xml" />' >> "$repo/build.xml"
	expect "changed line was tolerated by an exception" 1 rcheck
	mkrepo
	printf '%s\n' '<import file="../buildfiles/phing/common.xml" />' >> "$repo/tests/Installation/run.sh"
	printf '%s\n' 'build.xml:<import file="../buildfiles/phing/common.xml" />:legacy private import:T6:1' > "$exc"
	expect "exception applied to another file" 1 rcheck
	mkrepo
	printf '%s\n' 'build.xml:<import file="../buildfiles/phing/common.xml" />:legacy private import:T6:1' > "$exc"
	expect "stale exception accepted" 1 rcheck
	for sample in 'build.xml:<import file="../x" />:no task:1' 'build.xml:<import file="../x" />::T6:1' 'build.xml:<import file="../x" />:reason:T5:1' ':x:reason:T6:1' '/etc/passwd:x:reason:T6:1' 'build.xml::reason:T6:1' 'build.xml:<import file="../x" />:reason:T6' 'build.xml:<import file="../x" />:reason:T6:0' 'build.xml:<import file="../x" />:reason:T6:x' 'build.xml:<import file="../x" />:reason:forever:1'; do
		mkrepo
		printf '%s\n' '<import file="../x" />' >> "$repo/build.xml"
		printf '%s\n' "$sample" > "$exc"
		expect "malformed exception accepted: $sample" 1 rcheck
	done
	# counts: the exact number of lines must match
	mkrepo
	printf '%s\n' '<import file="../buildfiles/phing/common.xml" />' '<import file="../buildfiles/phing/common.xml" />' >> "$repo/build.xml"
	printf '%s\n' 'build.xml:<import file="../buildfiles/phing/common.xml" />:legacy private import:T6:1' > "$exc"
	expect "second identical line tolerated by a count of 1" 1 rcheck
	printf '%s\n' 'build.xml:<import file="../buildfiles/phing/common.xml" />:legacy private import:T6:3' > "$exc"
	expect "count 3 accepted for 2 lines" 1 rcheck
	printf '%s\n' 'build.xml:<import file="../buildfiles/phing/common.xml" />:legacy private import:T6:2' > "$exc"
	expect "correct count 2 rejected" 0 rcheck
	printf '%s\n' 'build.xml:<import file="../buildfiles/phing/common.xml" />:reviewed false positive:permanent:2' > "$exc"
	expect "permanent entry rejected" 0 rcheck
	[[ "$(rcheck 2>&1)" == *"1 exception entries: 0 to be removed in T6, 1 permanent"* ]] || { echo "SELF-TEST FAIL: permanent entry not counted separately"; fail=1; }
	# continuation lines: the exception is the logical line (joined, whitespace collapsed), not the first physical line
	mkrepo
	printf '%s\n' 'f() {' $'\tcurl -fsSL "$U" \\' $'\t\t| grep x' '}' >> "$repo/tests/Installation/run.sh"
	printf '%s\n' 'tests/Installation/run.sh:curl -fsSL "$U" \:reviewed false positive:permanent:1' > "$exc"
	expect "physical first line of a continuation accepted as exception" 1 rcheck
	printf '%s\n' 'tests/Installation/run.sh:curl -fsSL "$U" | grep x:reviewed false positive:permanent:1' > "$exc"
	expect "logical-line exception for a continuation rejected" 0 rcheck
	printf '%s\n' 'tests/Installation/run.sh:curl -fsSL "$U" | grep x:reviewed false positive:permanent:2' > "$exc"
	expect "wrong count for a continuation exception accepted" 1 rcheck
	# an empty exception list must fail on the real repository (legacy findings exist)
	if [[ -f "$SELF/../../../tests/Installation/run.sh" ]]; then
		: > "$exc"
		expect "empty exception list accepted for the real repository" 1 bash "$SELF/static-check.sh" --only-repo --repo="$SELF/../../.." --exceptions="$exc"
	fi
	# phing references gate
	mkrepo
	expect "phing gate rejected a clean repository" 0 bash "$SELF/static-check.sh" --phing-references --repo="$repo"
	printf '%s\n' 'phing git-app' >> "$repo/tests/Installation/run.sh"
	expect "phing call in run.sh not detected" 1 bash "$SELF/static-check.sh" --phing-references --repo="$repo"
	mkrepo
	printf '%s\n' 'run: vendor/bin/phing all' >> "$repo/.github/workflows/ci.yml"
	expect "phing call in a workflow not detected" 1 bash "$SELF/static-check.sh" --phing-references --repo="$repo"
	# the real fork-checks.yml: the unchanged file passes, an added phing call must fail (only the one gate line is tolerated)
	if [[ -f "$SELF/../../../.github/workflows/fork-checks.yml" ]]; then
		mkrepo
		cp "$SELF/../../../.github/workflows/fork-checks.yml" "$repo/.github/workflows/fork-checks.yml"
		expect "unchanged fork-checks.yml rejected by the phing gate" 0 bash "$SELF/static-check.sh" --phing-references --repo="$repo"
		printf '%s\n' '      - run: phing release' >> "$repo/.github/workflows/fork-checks.yml"
		expect "phing call added to fork-checks.yml not detected" 1 bash "$SELF/static-check.sh" --phing-references --repo="$repo"
	fi
	# the exception list never applies to the strict scan
	mkdir -p "$tmp/strict2"
	printf '%s\n' 'curl http://x' > "$tmp/strict2/a.sh"
	printf '%s\n' 'a.sh:curl http://x:reason:T6:1' > "$exc"
	expect "strict scan honoured an exception" 1 bash "$SELF/static-check.sh" "$tmp/strict2" --exceptions="$exc"
	if [[ $fail -eq 0 ]]; then
		echo "self-test OK: $i strict samples, php sample, comment case, $n_cases repository location/sample cases, composer scripts, exception cases"
	fi
	return $fail
}

PHING_MODE=0; DIR=""; REPO=""; EXCEPTIONS="$SELF/legacy-exceptions.txt"; ONLY_REPO=0; EXPLICIT_DIR=0
for arg in "$@"; do
	case "$arg" in
		--self-test) self_test; exit $? ;;
		--phing-references) PHING_MODE=1 ;;
		--repo=*) REPO="${arg#*=}" ;;
		--exceptions=*) EXCEPTIONS="${arg#*=}" ;;
		--only-repo) ONLY_REPO=1 ;;
		-*) echo "Unknown option: $arg" >&2; exit 2 ;;
		*) DIR="$arg"; EXPLICIT_DIR=1 ;;
	esac
done
if [[ $PHING_MODE -eq 1 ]]; then
	[[ -n "$REPO" ]] || REPO="$(cd "$SELF/../../.." && pwd)"
	phing_references "$REPO"; exit $?
fi
[[ -n "$DIR" ]] || DIR="$SELF"
# Default: strict scan of this directory plus the repository scan. An explicit directory means a strict scan only.
if [[ -z "$REPO" && $EXPLICIT_DIR -eq 0 ]]; then REPO="$(cd "$SELF/../../.." && pwd)"; fi
run_checks "$DIR" "$REPO" "$EXCEPTIONS" "$ONLY_REPO"
