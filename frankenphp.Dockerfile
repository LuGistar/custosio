# Base image, pinned by digest (FrankenPHP 1.14.3, PHP 8.5.14). See "Base images" in assets/Docker Build.md.
FROM dunglas/frankenphp:1-php8.5@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb

# Removes compilers and headers, see the script
COPY assets/docker-slim.sh /usr/local/sbin/panopticon-docker-slim

# Update the image, install CRON and the PHP extensions (sockets: hostname resolution through the system resolver), then
# remove everything only the build needed. One RUN, so no layer added here contains build packages.
RUN apt-get update \
    && apt-get upgrade -y --with-new-pkgs --no-install-recommends \
    && apt-get install -y --no-install-recommends cron netbase \
    && install-php-extensions \
        bcmath \
        gmp \
        intl \
        mysqli \
        opcache \
        pdo_mysql \
        redis \
        sockets \
        zip \
    && sh /usr/local/sbin/panopticon-docker-slim

# Update the CA roots
RUN curl -s -O https://curl.haxx.se/ca/cacert.pem && mv cacert.pem /usr/local/share/ca-certificates \
    && update-ca-certificates

# Copy the custom php.ini file
COPY assets/php.ini /usr/local/etc/php/php.ini

# Copy the application files
COPY . /app/public

# The version the image reports, e.g. --build-arg PANOPTICON_VERSION=3.0.0-beta.1. Without it the image is a development
# build (0.0.0-dev), whatever version.php of the build context says.
ARG PANOPTICON_VERSION=""
RUN version="${PANOPTICON_VERSION:-0.0.0-dev}" \
    && { printf '%s' "$version" | tr -c '0-9a-z.-' '!' \
        | grep -Eqx '0\.0\.0-dev|[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc)\.[1-9][0-9]*|-fork\.[0-9]+)?' \
        || { echo "Invalid PANOPTICON_VERSION: $version" >&2; exit 1; }; } \
    && sed -i -E "s/^(const AKEEBA_PANOPTICON_VERSION +=) '[^']*';/\1 '$version';/" /app/public/version.php \
    && grep -qx "const AKEEBA_PANOPTICON_VERSION  = '$version';" /app/public/version.php

# Persistent directories (mount points in the Compose files), and an identifier of the program files which the
# entrypoint compares. No VOLUME on the program directory: it would keep the old code running after an upgrade.
RUN mkdir -p /app/public/cache/db_backups /app/public/cache/extension_install \
    && find /app/public -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1 \
        > /usr/local/share/panopticon-build-id \
    && cp /usr/local/share/panopticon-build-id /app/public/.panopticon-build-id

# Add a user for Apache
RUN useradd panopticon

ENV PANOPTICON_DB_HOST="mysql"
ENV PANOPTICON_DB_PREFIX="pnptc_"
ENV MYSQL_DATABASE="panopticon"
ENV MYSQL_USER="panopticon"
ENV ADMIN_USERNAME="admin"
ENV ADMIN_NAME="Super Administrator"
ENV ADMIN_EMAIL="admin@example.com"

# Web server rules: only the front controller and static assets are public
COPY assets/Caddyfile /etc/caddy/Caddyfile

# Copy the custom entrypoint file and tell Docker to use it
COPY assets/docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh

# File permissions
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

ENTRYPOINT ["bash", "/usr/local/bin/docker-entrypoint.sh"]