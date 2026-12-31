# Base image, pinned by digest (PHP 8.5.14). See "Base images" in assets/Docker Build.md before changing it.
ARG PHP_IMAGE="php:8.5-apache@sha256:482f5e761acf3dae9115046094165205ec33f6492de9d0f1fc714a634f2b2d5e"
FROM ${PHP_IMAGE}

# Removes compilers and headers, see the script
COPY assets/docker-slim.sh /usr/local/sbin/panopticon-docker-slim

# Update the image, install CRON and the PHP extensions, then remove everything only the build needed. One RUN, so no
# layer added here contains build packages. The extensions are the same set as in frankenphp.Dockerfile. gmp/bcmath:
# passkeys and Web Push; sockets: hostname resolution through the system resolver; redis: the optional Redis cache
# adapter. OPcache is built in.
RUN apt-get update \
    && apt-get upgrade -y --with-new-pkgs --no-install-recommends \
    && apt-get install -y --no-install-recommends cron netbase libgmp-dev libicu-dev libzip-dev \
    && docker-php-ext-install -j12 bcmath gmp intl mysqli pdo_mysql sockets zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /tmp/pear \
    && sh /usr/local/sbin/panopticon-docker-slim

# Update the CA roots
RUN curl -s -O https://curl.haxx.se/ca/cacert.pem && mv cacert.pem /usr/local/share/ca-certificates \
    && update-ca-certificates

# Copy the custom php.ini file
COPY assets/php.ini /usr/local/etc/php/conf.d/php.ini

# Copy the application files
COPY . /var/www/html

# The version the image reports, e.g. --build-arg PANOPTICON_VERSION=3.0.0-beta.1. Without it the image is a development
# build (0.0.0-dev), whatever version.php of the build context says.
ARG PANOPTICON_VERSION=""
RUN version="${PANOPTICON_VERSION:-0.0.0-dev}" \
    && { printf '%s' "$version" | tr -c '0-9a-z.-' '!' \
        | grep -Eqx '0\.0\.0-dev|[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc)\.[1-9][0-9]*|-fork\.[0-9]+)?' \
        || { echo "Invalid PANOPTICON_VERSION: $version" >&2; exit 1; }; } \
    && sed -i -E "s/^(const AKEEBA_PANOPTICON_VERSION +=) '[^']*';/\1 '$version';/" /var/www/html/version.php \
    && grep -qx "const AKEEBA_PANOPTICON_VERSION  = '$version';" /var/www/html/version.php

# Persistent directories (mount points in the Compose files), and an identifier of the program files which the
# entrypoint compares. No VOLUME on the program directory: it would keep the old code running after an upgrade.
RUN mkdir -p /var/www/html/cache/db_backups /var/www/html/cache/extension_install \
    && find /var/www/html -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1 \
        > /usr/local/share/panopticon-build-id \
    && cp /usr/local/share/panopticon-build-id /var/www/html/.panopticon-build-id

# Web server rules. They live outside the web root, so they also apply with a mounted web root. htaccess.txt is
# wrapped for the server configuration; panopticon-docker.conf adds restrictions on top of it.
COPY assets/apache-panopticon.conf /etc/apache2/conf-available/panopticon-docker.conf
RUN a2enmod rewrite headers \
    && { echo '<Directory /var/www/html>'; cat /var/www/html/htaccess.txt; echo; echo '</Directory>'; } \
        > /etc/apache2/conf-available/panopticon-htaccess.conf \
    && a2enconf panopticon-htaccess panopticon-docker \
    && apache2ctl configtest

# Add a user for Apache
RUN useradd panopticon

ENV APACHE_RUN_USER="panopticon"
ENV APACHE_RUN_GROUP="panopticon"

# Copy the custom entrypoint file and tell Docker to use it
COPY assets/docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh

RUN chmod +x /usr/local/bin/docker-entrypoint.sh

ENTRYPOINT ["bash", "/usr/local/bin/docker-entrypoint.sh"]
