#!/bin/sh
# Trusts the throw-away stub certificate in THIS container's system CA store only, then runs the command.
set -e
if [ -f /certs/stub.crt ]; then
	cp /certs/stub.crt /usr/local/share/ca-certificates/forkdev-endoflife-stub.crt
	update-ca-certificates >/dev/null 2>&1
fi
exec "$@"
