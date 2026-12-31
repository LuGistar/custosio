#!/bin/sh
# Runs as root inside the disposable Joomla container: unpack the official full package, trust the lab CA, serve HTTPS.
set -eu
cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
cp /srv/tls/ca.crt /usr/local/share/ca-certificates/pnpt-e2e.crt
update-ca-certificates >/dev/null 2>&1
printf 'openssl.cafile=/etc/ssl/certs/ca-certificates.crt\ncurl.cainfo=/etc/ssl/certs/ca-certificates.crt\n' > "$PHP_INI_DIR/conf.d/zz-pnpt.ini"
php -r '$z = new ZipArchive(); $z->open("/srv/joomla/full.zip") === true && $z->extractTo("/var/www/html") || exit(1);'
chown -R www-data:www-data /var/www/html
cat > /etc/apache2/sites-enabled/pnpt-tls.conf <<CONF
<VirtualHost *:443>
	ServerName joomla.lab
	DocumentRoot /var/www/html
	SSLEngine on
	SSLCertificateFile /srv/tls/joomla.crt
	SSLCertificateKeyFile /srv/tls/joomla.key
	CustomLog /tmp/pnpt-access.log "%>s %m %U"
</VirtualHost>
CONF
a2enmod -q ssl
touch /tmp/pnpt-ready
exec apache2-foreground
