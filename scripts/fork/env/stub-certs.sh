#!/usr/bin/env bash
# Creates (once) a throw-away self-signed certificate for the endoflife.date stub in the private volume
# panopticon-forkdev-stubcerts. The dev container trusts the certificate (dev-entrypoint.sh, in that container only).
source "$(dirname "$0")/_common.sh"
docker volume create "$CERT_VOLUME" >/dev/null
docker run --rm --network none -v "$CERT_VOLUME:/certs" "$IMAGE" sh -c '
  if [ ! -f /certs/stub.crt ]; then
    openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=endoflife.date" \
      -addext "subjectAltName=DNS:endoflife.date" -keyout /certs/stub.key -out /certs/stub.crt 2>/dev/null
    chmod 644 /certs/stub.key /certs/stub.crt
  fi
  openssl x509 -in /certs/stub.crt -noout -subject -enddate -fingerprint -sha256'
