# Isolated development/test image for the Panopticon community fork (P01-01).
# Contains PHP 8.3 CLI, Composer, Node/npm, git, zip, unzip.
# It contains NO credentials and NO application source; the source is copied in at run time.
FROM php:8.3-cli-bookworm

ENV DEBIAN_FRONTEND=noninteractive \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/tmp/composer \
    COMPOSER_NO_INTERACTION=1

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git zip unzip curl ca-certificates rsync nodejs npm \
        libzip-dev libxml2-dev libonig-dev libcurl4-openssl-dev libssl-dev \
    && docker-php-ext-install -j"$(nproc)" zip mysqli pdo_mysql \
    && apt-get clean && rm -rf /var/lib/apt/lists/*
# dom, simplexml, mbstring, curl, openssl, json are built into / compiled with the base image;
# verified at build time below.

# Composer from the official image (pinned tag)
COPY --from=composer:2.8.12 /usr/bin/composer /usr/local/bin/composer

RUN php -r 'foreach (["curl","dom","json","mbstring","openssl","simplexml","zip","mysqli"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "missing ext $e\n"); exit(1); } }'

WORKDIR /work
