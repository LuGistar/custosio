# Apache 2.4 and PHP-FPM for the isolated Playwright browser lab.
ARG PHP_VERSION="8.4"
FROM php:${PHP_VERSION}-fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends apache2 curl unzip \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-install -j"$(nproc)" mysqli

COPY --from=assets php.ini /usr/local/etc/php/conf.d/php.ini

RUN a2enmod proxy proxy_fcgi rewrite setenvif \
    && a2dissite 000-default

COPY --from=webserver panopticon-fpm.conf /etc/apache2/sites-available/panopticon.conf
RUN a2ensite panopticon

COPY --from=webserver docker-entrypoint-fpm.sh /usr/local/bin/docker-entrypoint-fpm.sh
RUN chmod +x /usr/local/bin/docker-entrypoint-fpm.sh

COPY unpack-test-zip.sh /usr/local/bin/unpack-test-zip.sh

ENTRYPOINT ["bash", "/usr/local/bin/unpack-test-zip.sh"]
