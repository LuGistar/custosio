#!/usr/bin/env bash
# Verifies a fork release ZIP in a throw-away container WITHOUT network and without configuration:
# name, mandatory/forbidden entries, no composer dev packages, php -l on all application PHP files,
# `php cli/panopticon.php list`. Usage: verify-zip.sh <zip> [expected-version]
#
# Host side (before the container): the sibling <name>.build-info.txt must exist and contain every field written by
# package.sh (commit, epoch, sha256, manifest_sha256, orchestrator and tool blob hashes, tools_dirty, release_eligible);
# sha256, manifest hash and epoch are checked against the ZIP, the sibling <name>.manifest.txt and the commit; the tool
# blob hashes are compared with the blobs of the build commit and release_eligible must be consistent with
# tools_dirty / tools_match_build_commit (yes only if tools_dirty=no and tools_match_build_commit=yes). The tracked tree of that commit and its package-rules.txt /
# package-zip.php are extracted with git into a temporary directory.
# Container side: the ZIP entry list must equal (tracked files of the build commit filtered by package-rules.txt)
# plus the documented generated paths (see verify-compare.php); every mtime equals SOURCE_DATE_EPOCH, modes are
# 0644/0755 (directories 0755), no owner or extra fields; tracked files equal their git blobs, all files equal the
# build manifest, vendor/** is limited to the packages of installed.json/composer.lock.
# A release build (build-info "build: release") must additionally carry a release version and a trust anchor without
# placeholders; a test build ("build: test") is never release-eligible.
set -euo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
IMAGE="${PANOPTICON_FORKBUILD_IMAGE:-}"
[[ "$IMAGE" =~ ^sha256:[a-f0-9]{64}$ ]] || { echo "Set PANOPTICON_FORKBUILD_IMAGE to the reviewed local image ID." >&2; exit 2; }
ZIP="${1:?usage: verify-zip.sh <zip> [expected-version]}"
[[ -f "$ZIP" ]] || { echo "No such file: $ZIP" >&2; exit 2; }
host_path() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
ZDIR="$(host_path "$(cd "$(dirname "$ZIP")" && pwd)")"
ZNAME="$(basename "$ZIP")"
fail() { echo "FAIL $*" >&2; exit 1; }

# --- build-info -------------------------------------------------------------------------------------------------
INFO="$ZDIR/${ZNAME%.zip}.build-info.txt"
[[ -f "$INFO" ]] || fail "build-info missing: $INFO"
info() { local value; value="$(sed -n "s/^$1: //p" "$INFO" | head -n 1 | tr -d '\r')"; [[ -n "$value" ]] || fail "build-info field missing or empty: $1"; printf '%s' "$value"; }
for key in file sha256 commit version build source_date_epoch image orchestrator_commit tools_dirty tools_match_build_commit release_eligible manifest_sha256 \
	tool_blob_package_sh tool_blob_package_zip_php tool_blob_inner_phase1_sh tool_blob_inner_phase2_sh tool_blob_check_build_config_sh tool_blob_package_rules_txt tool_blob_check_release_anchor_php; do
	info "$key" >/dev/null
done
[[ "$(info file)" == "$ZNAME" ]] || fail "build-info file field does not name this ZIP"
[[ "$(info sha256)" =~ ^[0-9a-f]{64}$ && "$(info sha256)" == "$(sha256sum "$ZDIR/$ZNAME" | cut -d' ' -f1)" ]] || fail "ZIP sha256 differs from the build-info"
[[ "$(info commit)" =~ ^[0-9a-f]{40,64}$ && "$(info orchestrator_commit)" =~ ^[0-9a-f]{40,64}$ ]] || fail "build-info commit fields are not object IDs"
[[ "$(info source_date_epoch)" =~ ^[0-9]+$ ]] || fail "build-info source_date_epoch is not numeric"
for key in tools_dirty tools_match_build_commit release_eligible; do [[ "$(info $key)" =~ ^(yes|no)$ ]] || fail "build-info $key must be yes or no"; done
for key in tool_blob_package_sh tool_blob_package_zip_php tool_blob_inner_phase1_sh tool_blob_inner_phase2_sh tool_blob_check_build_config_sh tool_blob_package_rules_txt tool_blob_check_release_anchor_php; do
	[[ "$(info $key)" =~ ^[0-9a-f]{40,64}$ ]] || fail "build-info $key is not a blob hash"
done
[[ "$(info manifest_sha256)" =~ ^[0-9a-f]{64}$ ]] || fail "build-info manifest_sha256 is not a SHA-256"
MANIFEST="$ZDIR/${ZNAME%.zip}.manifest.txt"
[[ -f "$MANIFEST" ]] || fail "manifest missing: $MANIFEST"
[[ "$(info manifest_sha256)" == "$(sha256sum "$MANIFEST" | cut -d' ' -f1)" ]] || fail "manifest sha256 differs from the build-info"
COMMIT="$(info commit)"
EPOCH="$(info source_date_epoch)"
TOOL_ROOT="$(host_path "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")"
REPO_ROOT="$(git -C "$TOOL_ROOT" rev-parse --show-toplevel)"
git -C "$REPO_ROOT" cat-file -e "$COMMIT^{commit}" 2>/dev/null || fail "build commit $COMMIT is not in this repository"
[[ "$(git -C "$REPO_ROOT" show -s --format=%ct "$COMMIT")" == "$EPOCH" ]] || fail "source_date_epoch does not equal the commit time of $COMMIT"
# The tool blob hashes must be the blobs of the build commit; release_eligible must follow from the other fields.
ACTUAL_MATCH=yes
for tool in package.sh package-zip.php inner-phase1.sh inner-phase2.sh check-build-config.sh package-rules.txt check-release-anchor.php; do
	field="tool_blob_${tool//[.-]/_}"
	commit_blob="$(git -C "$REPO_ROOT" rev-parse --verify --quiet "$COMMIT:scripts/fork/build/$tool" || true)"
	[[ -n "$commit_blob" ]] || fail "$tool is not in the build commit"
	if [[ "$(info "$field")" != "$commit_blob" ]]; then
		ACTUAL_MATCH=no
		echo "WARN $field differs from the blob in the build commit"
	fi
done
[[ "$(info tools_match_build_commit)" == "$ACTUAL_MATCH" ]] || fail "build-info tools_match_build_commit=$(info tools_match_build_commit) contradicts the tool blobs of the build commit ($ACTUAL_MATCH)"
BUILD="$(info build)"
[[ "$BUILD" =~ ^(test|release)$ ]] || fail "build-info build must be test or release"
VERSION="$(info version)"
[[ "$ZNAME" == "panopticon-$VERSION.zip" ]] || fail "build-info version does not match the ZIP name"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc)\.[1-9][0-9]*)?$ ]] ||
	[[ "$BUILD" == test && "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+-fork\.[0-9]+$ ]] ||
	fail "version $VERSION is not allowed for a $BUILD build"
if [[ "$BUILD" == release && "$(info tools_dirty)" == no && "$ACTUAL_MATCH" == yes ]]; then WANT_ELIGIBLE=yes; else WANT_ELIGIBLE=no; fi
[[ "$(info release_eligible)" == "$WANT_ELIGIBLE" ]] || fail "build-info release_eligible=$(info release_eligible) contradicts tools_dirty=$(info tools_dirty) / tools_match_build_commit=$ACTUAL_MATCH"
echo "ok build-info: $BUILD build, commit $COMMIT, epoch $EPOCH, tools_dirty=$(info tools_dirty), release_eligible=$(info release_eligible)"
[[ "$(info release_eligible)" == yes ]] || echo "WARN this ZIP is NOT release-eligible (test build, dirty tools or tools differ from the build commit)"

# Expected entries from git, using the rules and tool of the BUILD commit (not the working tree).
EXPECT_DIR="$(mktemp -d)"
trap 'rm -rf "$EXPECT_DIR"' EXIT
git -C "$REPO_ROOT" ls-tree -r -z "$COMMIT" > "$EXPECT_DIR/lstree"
for f in package-rules.txt package-zip.php check-release-anchor.php; do
	git -C "$REPO_ROOT" show "$COMMIT:scripts/fork/build/$f" > "$EXPECT_DIR/$f" || fail "$f not in the build commit"
done
cp -- "$MANIFEST" "$EXPECT_DIR/manifest.txt"
EXPECT_MOUNT="$(host_path "$EXPECT_DIR")"

docker run --rm --pull never --network none -v "$ZDIR/$ZNAME:/in/$ZNAME:ro" -v "$EXPECT_MOUNT:/expect:ro" -v "$TOOL_ROOT:/tools:ro" \
	-e ZNAME="$ZNAME" -e EXPECTED="${2:-}" -e EPOCH="$EPOCH" -e BUILD="$BUILD" -e TZ=UTC "$IMAGE" sh -ec '
	printf "%s\n" "$ZNAME" | grep -Eq "^panopticon-[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z][0-9A-Za-z.]*)?\.zip$"
	V="${ZNAME#panopticon-}"; V="${V%.zip}"
	[ -z "$EXPECTED" ] || [ "$EXPECTED" = "$V" ] || { echo "FAIL version in name $V != $EXPECTED"; exit 1; }
	php -r "
		\$archive = new ZipArchive();
		if (\$archive->open(\$argv[1], ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) { fwrite(STDERR, \"FAIL: libzip consistency check (CHECKCONS) rejected the ZIP\" . PHP_EOL); exit(1); }
		\$seen = [];
		for (\$i = 0; \$i < \$archive->numFiles; \$i++) {
			\$name = \$archive->getNameIndex(\$i);
			if (\$name === false) { fwrite(STDERR, \"FAIL: unreadable entry name at index \" . \$i . PHP_EOL); exit(1); }
			\$key = mb_strtolower(rtrim(\$name, \"/\"), \"UTF-8\");
			if (\$key === \"\" || preg_match(\"#(^/|(^|/)\\\\.{1,2}(/|\$)|[\\\\x00-\\\\x1f\\\\x7f:]|//)#\", \$name)
				|| str_contains(\$name, chr(92)) || isset(\$seen[\$key]) || !\$archive->getExternalAttributesIndex(\$i, \$system, \$attributes)
				|| \$system !== ZipArchive::OPSYS_UNIX
				|| ((\$attributes >> 16) & 0170000) !== (str_ends_with(\$name, \"/\") ? 0040000 : 0100000)) {
				fwrite(STDERR, \"Invalid or duplicate ZIP entry: \" . json_encode(\$name) . PHP_EOL);
				exit(1);
			}
			\$seen[\$key] = true;
		}
	" "/in/$ZNAME"
	php /expect/package-zip.php --match-list=/expect/lstree --rules=/expect/package-rules.txt --list=/tmp/expected.txt
	php /tools/verify-compare.php "/in/$ZNAME" /tmp/expected.txt "$EPOCH" /expect/manifest.txt
	echo "ok exact entry list, git blobs, manifest, vendor packages, mtime, modes and extra fields"
	mkdir /x
	cd /x
	unzip -q "/in/$ZNAME"
	test -f LICENSE.txt
	test -f version.php
	grep -Fq "AKEEBA_PANOPTICON_VERSION  = $(printf \\047)$V$(printf \\047);" version.php
	echo "ok version.php = $V"
	php /tools/verify-licences.php /x
	[ "$BUILD" != release ] || php /expect/check-release-anchor.php /x
	for p in scripts docker docs templates/fork tests build assets .github .claude node_modules config config.php .env vendor/phpunit vendor/bin; do
		test ! -e "$p" || { echo "FAIL forbidden path present: $p"; exit 1; }
	done
	for path in .env.* user_code/* user_code/.[!.]* user_code/..?*; do
		[ "$path" != .env.dist ] || continue
		test ! -e "$path" || { echo "FAIL forbidden path present: $path"; exit 1; }
	done
	for path in cache log tmp; do
		test -f "$path/.htaccess"
		test -f "$path/web.config"
		find "$path" -mindepth 1 ! -name .htaccess ! -name web.config -print > /tmp/runtime-files
		test ! -s /tmp/runtime-files || { cat /tmp/runtime-files; exit 1; }
	done
	for path in includes/bootstrap.php languages/en-GB.ini src/Application.php src/schema/mysql.xml vendor/autoload.php; do
		test -f "$path"
	done
	echo "ok runtime files and forbidden paths"
	php -r "
	\$lock = json_decode(file_get_contents(\"/x/composer.lock\"), true, 512, JSON_THROW_ON_ERROR);
	\$dev = array_column(\$lock[\"packages-dev\"], \"name\");
	\$inst = json_decode(file_get_contents(\"/x/vendor/composer/installed.json\"), true, 512, JSON_THROW_ON_ERROR);
	\$names = array_column(\$inst[\"packages\"], \"name\");
	\$bad = array_intersect(\$dev, \$names);
	\$prod = array_column(\$lock[\"packages\"], \"name\");
	\$missing = array_diff(\$prod, \$names);
	\$unexpected = array_diff_assoc(array_column(\$inst[\"packages\"], \"version\", \"name\"), array_column(\$lock[\"packages\"], \"version\", \"name\"));
	printf(\"lock packages=%d packages-dev=%d installed=%d dev-in-installed=%d prod-missing=%d\n\", count(\$prod), count(\$dev), count(\$names), count(\$bad), count(\$missing));
	exit(\$bad || \$missing || \$unexpected || count(\$names) !== count(\$prod) || \$inst[\"dev\"] !== false ? 1 : 0);
	"
	n=0; f=0; b=0
	find src cli includes ViewTemplates templates patches defines.php index.php version.php -type f -name "*.php" > /tmp/lint-files
	while IFS= read -r file; do
		n=$((n+1))
		case "$file" in
			*.blade.php)
				b=$((b+1))
				if ! php -r "
					define(\"AKEEBA\", 1);
					define(\"AKEEBA_CLI\", 1);
					require \"defines.php\";
					require \"version.php\";
					require \"vendor/autoload.php\";
					\$compiled = \\Akeeba\\Panopticon\\Factory::getContainer()->blade->compile(\$argv[1]);
					if (\$compiled === \"\" || file_put_contents(\"/tmp/compiled-blade.php\", \$compiled) !== strlen(\$compiled)) { exit(1); }
				" "$file" || ! php -l /tmp/compiled-blade.php >/tmp/lint-error.txt 2>&1; then
					f=$((f+1))
					echo "Blade compile or lint FAIL $file"
				fi
				;;
			*)
				php -l "$file" >/tmp/lint-error.txt 2>&1 || { f=$((f+1)); echo "lint FAIL $file"; }
				;;
		esac
	done < /tmp/lint-files
	echo "php -l: $n files, $b compiled Blade templates, $f failures"; [ "$f" = 0 ]
	php cli/panopticon.php list >/tmp/cli-list.txt 2>&1 || { cat /tmp/cli-list.txt; exit 1; }
	head -12 /tmp/cli-list.txt
	test ! -e config.php
	echo "ok no config.php created"
'
