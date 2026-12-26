# syntax=docker/dockerfile:1
FROM dunglas/frankenphp:1-php8.4 AS php-builder

RUN apt-get update && \
    apt-get install -y --no-install-recommends git unzip && \
    rm -rf /var/lib/apt/lists/* && \
    install-php-extensions gd zip intl yaml pdo_mysql redis apcu

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /opt/openvk

COPY composer.json composer.lock /opt/openvk/

RUN composer install --no-dev --no-interaction --no-autoloader --no-scripts

COPY . /opt/openvk

RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction

FROM docker.io/node:20-slim AS nodejs

WORKDIR /opt/openvk/Web/static/js

COPY Web/static/js/package.json Web/static/js/package-lock.json ./

RUN npm ci --omit=dev

FROM dunglas/frankenphp:1-php8.4 AS runtime

RUN apt-get update && \
    apt-get install -y --no-install-recommends \
        ffmpeg \
        libsdl2-2.0-0 && \
    rm -rf /var/lib/apt/lists/* && \
    install-php-extensions \
        gd \
        zip \
        intl \
        yaml \
        pdo_mysql \
        imagick \
        redis \
        apcu \
        opcache

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY install/automated/docker/php-prod.ini /usr/local/etc/php/conf.d/99-openvk-prod.ini
COPY install/automated/docker/Caddyfile /etc/caddy/Caddyfile
COPY install/automated/docker/docker-openvk-frankenphp-entrypoint /usr/local/bin/docker-openvk-frankenphp-entrypoint
RUN sed -i 's/\r$//' /usr/local/bin/docker-openvk-frankenphp-entrypoint && chmod +x /usr/local/bin/docker-openvk-frankenphp-entrypoint

COPY --chown=www-data:www-data . /opt/openvk
COPY --from=php-builder --chown=www-data:www-data /opt/openvk/vendor /opt/openvk/vendor
COPY --from=nodejs --chown=www-data:www-data /opt/openvk/Web/static/js/node_modules /opt/openvk/Web/static/js/node_modules

RUN mkdir -p \
        /opt/openvk/tmp/locales \
        /opt/openvk/tmp/api-storage/audios \
        /opt/openvk/tmp/api-storage/photos \
        /opt/openvk/tmp/api-storage/videos \
        /opt/openvk/storage \
        /tmp/caddy/config \
        /tmp/caddy/data && \
    chown -R www-data:www-data /opt/openvk/tmp /opt/openvk/storage /tmp/caddy

ENV XDG_CONFIG_HOME=/tmp/caddy/config \
    XDG_DATA_HOME=/tmp/caddy/data

VOLUME [ "/opt/openvk/storage" ]
VOLUME [ "/opt/openvk/tmp/api-storage/audios" ]
VOLUME [ "/opt/openvk/tmp/api-storage/photos" ]
VOLUME [ "/opt/openvk/tmp/api-storage/videos" ]

USER www-data

WORKDIR /opt/openvk

EXPOSE 8080

ENTRYPOINT [ "docker-openvk-frankenphp-entrypoint" ]
CMD [ "frankenphp", "run", "--config", "/etc/caddy/Caddyfile" ]
