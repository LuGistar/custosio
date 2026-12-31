#!/usr/bin/env bash
# PHASE 1 for the web-server tests (P01-03a): builds the app image (Apache + PHP) from the work volume
# (composer install --with-scripts already done there) using the UNCHANGED upstream Dockerfiles in tests/WebServer/docker.
# Needs network (apt, Docker Hub, read-only, no credentials). Usage: build-webserver-image.sh --sapi=fpm|modphp [--php-version=8.4]
source "$(dirname "$0")/_common.sh"
SAPI=fpm; PHPV=8.4
for a in "$@"; do case "$a" in --sapi=*) SAPI="${a#*=}";; --php-version=*) PHPV="${a#*=}";; *) echo "unknown option $a" >&2; exit 2;; esac; done
case "$SAPI" in fpm|modphp) ;; *) echo "invalid sapi" >&2; exit 2;; esac
[[ "$PHPV" =~ ^[0-9]+\.[0-9]+$ ]] || { echo "invalid php version" >&2; exit 2; }
TAG="panopticon-fork-web:${SAPI}-${PHPV}"
# A stdin tar context does NOT honour .dockerignore (the app would then wrongly detect "not docker" and
# contain .env*, docs, ...). So the work volume is unpacked into a scratch dir on the host, where the
# build honours .dockerignore like the stock build. The scratch dir is deleted afterwards.
CTX="$(mktemp -d)"
trap 'rm -rf "$CTX"' EXIT
docker run --rm -v "$WORK_VOLUME:/work:ro" "$IMAGE" tar -C /work -cf - . | tar -C "$CTX" -xf -
WCTX="$(cygpath -m "$CTX" 2>/dev/null || echo "$CTX")"
docker build --progress=plain -f "$WCTX/tests/WebServer/docker/Dockerfile.${SAPI}" \
  --build-context "webserver=$HOST_REPO/tests/WebServer/docker" \
  --build-arg "PHP_VERSION=$PHPV" -t "$TAG" "$WCTX"
echo "built $TAG"
