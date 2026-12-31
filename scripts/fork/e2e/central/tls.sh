#!/bin/sh
# Throwaway CA and server certificates, written into the lab volume. Only the lab containers trust this CA.
set -eu
d=/srv/tls
mkdir -p "$d"
cd "$d"
key() { openssl req -newkey rsa:2048 -nodes "$@" 2>/dev/null; }
key -x509 -days 30 -subj "/CN=pnpt e2e lab CA" -keyout ca.key -out ca.crt
cert() {
	name=$1
	san=$2
	key -subj "/CN=$name" -keyout "$name.key" -out "$name.csr"
	printf 'subjectAltName=%s\nbasicConstraints=CA:FALSE\n' "$san" > "$name.ext"
	openssl x509 -req -in "$name.csr" -CA ca.crt -CAkey ca.key -CAcreateserial -days 30 -extfile "$name.ext" -out "$name.crt" 2>/dev/null
}
cert lab "DNS:feeds.lab,DNS:sums.lab,DNS:update.joomla.org,DNS:downloads.joomla.org,DNS:endoflife.date,DNS:getpanopticon.com,DNS:github.com,DNS:moved.lab,DNS:other.lab"
cert joomla "DNS:joomla.lab"
rm ca.key
chmod 644 ./*.key
