FROM composer/composer:2-bin AS composer

# ---------------------------------------------------------------------
# Base PHP image
# ---------------------------------------------------------------------
# Keep the embedded Go runtime and x/net patched in the upstream server binary.
FROM dunglas/frankenphp:1.14.2-php8.3-trixie@sha256:5f8d5ae528ef306f7627412821677e1f2c018027bdfa9db997b3a1075f815d55 AS base

# Check CLI and the PHP embedded in the HTTP server; neither may regress.
RUN php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 3 && PHP_VERSION_ID >= 80338 && PHP_ZTS ? 0 : 1);' \
    && frankenphp php-cli -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 3 && PHP_VERSION_ID >= 80338 && PHP_ZTS ? 0 : 1);'

RUN set -eux; \
    for attempt in 1 2 3 4 5; do \
        if apt-get update \
            && apt-get install -y --no-install-recommends unzip ffmpeg; then \
            break; \
        fi; \
        if [ "$attempt" = "5" ]; then exit 1; fi; \
        echo "APT install attempt $attempt failed, retrying in 5s..." >&2; \
        sleep 5; \
    done; \
    rm -rf /var/lib/apt/lists/*; \
    ffmpeg -version; \
    ffprobe -version

RUN install-php-extensions \
    opcache \
    mbstring \
    intl \
    dom \
    ctype \
    curl \
    phar \
    openssl \
    xml \
    xmlwriter \
    simplexml \
    pdo \
    pdo_pgsql \
    pcntl

RUN php -r 'exit(function_exists("pcntl_signal") ? 0 : 1);'

# Apply Debian security fixes after compiling PHP extensions.
RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && dpkg --compare-versions "$(dpkg-query -W -f='${Version}' apt)" ge '3.0.4' \
    && rm -rf /var/lib/apt/lists/*

ENV LC_ALL=C.UTF-8

COPY docker/php/security.ini /usr/local/etc/php/conf.d/zz-security.ini


# ---------------------------------------------------------------------
# Development image
# ---------------------------------------------------------------------
FROM base AS dev

ARG USER_ID=10001
ARG GROUP_ID=10001
ARG USER_NAME=appuser
ARG GROUP_NAME=appuser

RUN install-php-extensions \
    xdebug

COPY --from=composer /composer /usr/bin/composer

RUN \
    groupadd --gid ${GROUP_ID} ${GROUP_NAME} \
    && useradd \
    --create-home \
    --gid ${GROUP_ID} \
    --uid ${USER_ID} \
    ${USER_NAME} \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && mkdir -p /home/${USER_NAME}/.cache/composer \
    && chown -R ${USER_NAME}:${GROUP_NAME} \
    /home/${USER_NAME} \
    /data/caddy \
    /config/caddy

USER ${USER_NAME}

COPY docker/php/dev.ini /usr/local/etc/php/conf.d/zz-dev.ini
COPY docker/dev/Caddyfile /etc/frankenphp/Caddyfile

FROM dev AS local

USER root
WORKDIR /app
RUN mkdir -p /app/runtime/cache/ro /app/runtime/logs \
    && chown -R ${USER_ID}:${GROUP_ID} /app
USER ${USER_NAME}

COPY --chown=${USER_ID}:${GROUP_ID} . .
RUN --mount=type=cache,target=/home/appuser/.cache/composer,uid=10001,gid=10001 \
    composer install --no-interaction --prefer-dist --no-scripts
RUN composer yii-config-rebuild --no-interaction


# ---------------------------------------------------------------------
# Production dependency builder
# ---------------------------------------------------------------------
FROM base AS prod-builder

COPY --from=composer /composer /usr/bin/composer

WORKDIR /app

COPY . /app

RUN --mount=type=cache,target=/tmp/cache \
    for attempt in 1 2 3; do \
        COMPOSER_CACHE_DIR=/tmp/cache composer install \
            --no-dev \
            --no-progress \
            --no-interaction \
            --prefer-dist \
            --classmap-authoritative && break || { \
                if [ "$attempt" -eq 3 ]; then exit 1; fi; \
                echo "Composer install attempt $attempt failed, retrying in 5s..." >&2; \
                sleep 5; \
            }; \
    done \
    && rm composer.lock composer.json


# Compose and CI provide --build-context server-notices=infra/licenses.
# Reserve the name locally so a missing context cannot trigger a registry pull.
FROM scratch AS server-notices

# ---------------------------------------------------------------------
# Production image
# ---------------------------------------------------------------------
FROM base AS prod

ENV APP_ENV=prod

COPY docker/php/production.ini /usr/local/etc/php/conf.d/zz-production.ini

WORKDIR /app

COPY docker/Caddyfile /etc/frankenphp/Caddyfile

COPY --from=prod-builder \
    --chown=www-data:www-data \
    /app \
    /app

RUN mkdir -p /data/caddy /config/caddy /app/runtime/cache/ro /app/runtime/logs \
    && chown -R www-data:www-data /data /config /app/runtime

# The dev target still compiles Xdebug; remove compiler headers only from prod.
RUN apt-get purge -y linux-libc-dev

COPY --from=server-notices /frankenphp.txt /usr/local/share/licenses/frankenphp.txt

USER www-data
