#!/bin/sh
# Removes the compilers, headers and libraries which only the image build needs, including the ones the base image ships.
# Call it in the RUN instruction which installs packages, so that no layer added here contains them.
set -eu

BUILD_PACKAGES='^(autoconf|binutils(-.*)?|cpp(-.*)?|g\+\+(-.*)?|gcc(-[0-9]+)?(-.+-linux-gnu.*)?|dpkg-dev|file|m4|make|patch|pkg-config|pkgconf(-bin)?|re2c|rpcsvc-proto|.+-dev(-bin)?)$'

# Every step is a plain assignment: set -e stops on a failing command substitution there, not on one used as an argument
# or in a pipeline, so the commands which may fail come first.
installed() {
	status=$(dpkg-query -W -f '${db:Status-Abbrev} ${Package}\n')
	printf '%s\n' "$status" | awk '$1 == "ii" { print $2 }'
}

# ldd fails for scripts and static files, so its exit status says nothing; an empty result does.
binaries() {
	for dir in /usr/local /usr/lib/apache2; do
		[ ! -d "$dir" ] || find "$dir" -type f \( -name '*.so*' -o -perm -u+x \) -exec ldd '{}' + 2> /dev/null || true
	done
}

require() {
	if [ -z "$2" ]; then
		echo "Nothing found: $1" >&2
		exit 1
	fi
}

# Libraries stay only if a package depends on them, or a program or PHP extension outside the packages links to them.
packages=$(installed)
libraries=$(printf '%s\n' "$packages" | grep '^lib' | grep -v -- '-bin$')
linked=$(binaries)
require 'linked libraries' "$linked"
paths=$(printf '%s\n' "$linked" \
	| awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) next; gsub("^/(usr/)?", "", so); print "*" so }')
paths=$(printf '%s\n' "$paths" | sort -u)
require 'library paths' "$paths"
owners=$(printf '%s\n' "$paths" | xargs -r dpkg-query --search)
needed=$(printf '%s\n' "$owners" | grep -v '^diversion ' | cut -d: -f1 | sort -u)
require 'packages of the linked libraries' "$needed"
apt-mark auto $libraries > /dev/null
apt-mark manual $needed > /dev/null

build=$(printf '%s\n' "$packages" | grep -E "$BUILD_PACKAGES")
apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false \
	-o APT::AutoRemove::SuggestsImportant=false $build
apt-get clean

# Fail the build rather than ship an incomplete image
packages=$(installed)
require 'installed packages' "$packages"
if printf '%s\n' "$packages" | grep -E "$BUILD_PACKAGES"; then
	echo "Build packages are still installed" >&2
	exit 1
fi
linked=$(binaries)
require 'linked libraries' "$linked"
if printf '%s\n' "$linked" | grep 'not found'; then
	echo "Missing shared libraries" >&2
	exit 1
fi
errors=$(php -m 2>&1 > /dev/null)
if [ -n "$errors" ]; then
	echo "$errors" >&2
	exit 1
fi
