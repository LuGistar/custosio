#!/usr/bin/env bash
# Simple local secret scan (P01-04). Scans the files tracked by Git (working tree content) for
# high-confidence secret patterns and for tracked files that should never be committed.
# Offline, read-only, no upload. This is a fallback, NOT a replacement for a history scan with gitleaks
#. A clean result is not proof that no secret exists.
#
#   secret-scan.sh                   scan the repository containing this script
#   secret-scan.sh --repo=ROOT       scan ROOT (a Git work tree)
#   secret-scan.sh --allow=FILE      allowlist (default: secret-scan-allow.txt next to this script)
#   secret-scan.sh --self-test       prove that the patterns detect samples and the allowlist works
#
# Allowlist format (one entry per line, '#' comments): path-regex<TAB>rule-id<TAB>reason
# Output never prints the matched secret, only file, line number and rule id.
# Exit codes: 0 clean, 1 finding(s) or stale allowlist entry, 2 usage error.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO=""
ALLOW="$HERE/secret-scan-allow.txt"
SELF_TEST=0
for a in "$@"; do
	case "$a" in
		--repo=*) REPO="${a#--repo=}" ;;
		--allow=*) ALLOW="${a#--allow=}" ;;
		--self-test) SELF_TEST=1 ;;
		*) echo "usage error: $a" >&2; exit 2 ;;
	esac
done

# rule-id|ERE (matched with grep -E, case sensitive)
RULES=(
	'private-key|-----BEGIN ((RSA|EC|DSA|OPENSSH|PGP|ENCRYPTED) )?PRIVATE KEY( BLOCK)?-----'
	'aws-access-key|(^|[^A-Za-z0-9])(AKIA|ASIA)[0-9A-Z]{16}([^A-Za-z0-9]|$)'
	'github-token|(ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{50,}'
	'slack-token|xox[abprs]-[0-9A-Za-z-]{20,}'
	'google-api-key|AIza[0-9A-Za-z_-]{35}'
	'stripe-live-key|(sk|rk)_live_[0-9A-Za-z]{20,}'
	'npm-token|npm_[A-Za-z0-9]{36}'
	'url-credentials|[a-z][a-z0-9+.-]*://[^/[:space:]:@]+:[^/[:space:]@]{6,}@[A-Za-z0-9.-]+'
)
# Tracked file names that must not be committed (except explicit templates).
FORBIDDEN_NAMES='(^|/)(\.env|\.env\.[a-z]+|config\.php|id_rsa|id_ed25519|credentials\.json|.*\.(pem|p12|pfx|key|kdbx))$'
TEMPLATE_NAMES='(\.example|\.dist|\.sample|\.template|\.tpl)$'

scan() {
	local root="$1" allow="$2" found=0 used=()
	cd "$root"
	local -a allow_path=() allow_rule=()
	if [ -f "$allow" ]; then
		while IFS=$'\t' read -r p r why || [ -n "${p:-}" ]; do
			case "${p:-}" in ''|'#'*) continue ;; esac
			if [ -z "${r:-}" ] || [ -z "${why:-}" ]; then
				echo "MALFORMED allowlist entry (path, rule and reason required): $p" >&2; found=1; continue
			fi
			allow_path+=("$p"); allow_rule+=("$r"); used+=(0)
		done < "$allow"
	fi
	is_allowed() { # file rule
		local i
		for i in "${!allow_path[@]}"; do
			if [[ "$1" =~ ${allow_path[$i]} ]] && [ "${allow_rule[$i]}" = "$2" ]; then used[$i]=1; return 0; fi
		done
		return 1
	}
	local f
	while IFS= read -r -d '' f; do
		if [[ "$f" =~ $FORBIDDEN_NAMES ]] && ! [[ "$f" =~ $TEMPLATE_NAMES ]]; then
			if is_allowed "$f" forbidden-file; then continue; fi
			echo "FINDING $f: forbidden-file (tracked file name that normally holds secrets)"; found=1
		fi
	done < <(git ls-files -z)
	# One git grep per rule (fast). Only "file:line" is kept, the matched text is never printed.
	local entry id re file line
	for entry in "${RULES[@]}"; do
		id="${entry%%|*}"; re="${entry#*|}"
		while IFS=: read -r file line; do
			[ -n "$file" ] || continue
			if is_allowed "$file" "$id"; then continue; fi
			echo "FINDING $file:$line: $id"; found=1
		done < <(git grep -I -n -E --no-color -e "$re" 2>/dev/null | cut -d: -f1,2 || true)
	done
	local i
	for i in "${!allow_path[@]}"; do
		if [ "${used[$i]}" = 0 ]; then echo "STALE allowlist entry: ${allow_path[$i]} ${allow_rule[$i]}"; found=1; fi
	done
	return $found
}

if [ "$SELF_TEST" = 1 ]; then
	T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
	fail=0
	expect() { # description expected-exit actual-exit
		if [ "$2" != "$3" ]; then echo "SELF-TEST FAIL: $1 (expected $2, got $3)"; fail=1; else echo "self-test ok: $1"; fi
	}
	git -C "$T" init -q
	printf 'clean file\n' > "$T/ok.txt"
	git -C "$T" add -A
	set +e; (scan "$T" /nonexistent) >/dev/null; expect "clean tree" 0 $?
	# Samples are assembled at run time so this script does not contain a literal secret itself.
	printf -- '-----BEGIN %s KEY-----\n' 'RSA PRIVATE' > "$T/k.txt"
	printf 'token=%s%s\n' 'ghp_' "$(printf 'a%.0s' $(seq 1 36))" > "$T/t.txt"
	printf 'id=%s%s\n' 'AKIA' 'ABCDEFGHIJKLMNOP' > "$T/a.txt"
	printf 'db=%s%s\n' 'mysql://user:' 'hunter2hunter@db.example.org/x' > "$T/u.txt"
	printf 'x\n' > "$T/.env"
	printf 'x\n' > "$T/.env.example"
	git -C "$T" add -A
	out="$( (scan "$T" /nonexistent) )"; rc=$?
	expect "findings give exit 1" 1 "$rc"
	for id in private-key github-token aws-access-key url-credentials forbidden-file; do
		if grep -q ": $id" <<<"$out"; then echo "self-test ok: detects $id"; else echo "SELF-TEST FAIL: $id not detected"; fail=1; fi
	done
	if grep -q 'env.example' <<<"$out"; then echo "SELF-TEST FAIL: template name flagged"; fail=1; else echo "self-test ok: template name tolerated"; fi
	if grep -q 'ghp_a' <<<"$out"; then echo "SELF-TEST FAIL: secret printed"; fail=1; else echo "self-test ok: matches are not printed"; fi
	printf '^k\\.txt$\tprivate-key\tsynthetic\n^t\\.txt$\tgithub-token\tsynthetic\n^a\\.txt$\taws-access-key\tsynthetic\n^u\\.txt$\turl-credentials\tsynthetic\n^\\.env$\tforbidden-file\tsynthetic\n' > "$T/allow.tsv"
	(scan "$T" "$T/allow.tsv") >/dev/null; expect "allowlist suppresses reviewed findings" 0 $?
	printf '^nothing$\tprivate-key\tsynthetic\n' >> "$T/allow.tsv"
	out="$( (scan "$T" "$T/allow.tsv") )"; rc=$?
	expect "stale allowlist entry fails" 1 "$rc"
	set -e
	[ "$fail" = 0 ] && echo "secret-scan self-test OK" && exit 0
	echo "secret-scan self-test FAILED"; exit 1
fi

[ -n "$REPO" ] || REPO="$(cd "$HERE/../../.." && pwd)"
git -C "$REPO" rev-parse --is-inside-work-tree >/dev/null 2>&1 || { echo "not a Git work tree: $REPO" >&2; exit 2; }
if scan "$REPO" "$ALLOW"; then
	echo "secret-scan OK: no findings in tracked files (fallback scan, no history scan)"
else
	echo "secret-scan FAILED: see FINDING/STALE lines above" >&2
	exit 1
fi
