FROM composer/composer:2-bin AS composer

# ---------------------------------------------------------------------
# Base FrankenPHP image
# ---------------------------------------------------------------------
# Keep the embedded Go runtime and x/net patched in the upstream server binary.
FROM dunglas/frankenphp:1.14.2-php8.3-trixie@sha256:5f8d5ae528ef306f7627412821677e1f2c018027bdfa9db997b3a1075f815d55 AS base

# Check CLI and the PHP embedded in the HTTP server; neither may regress.
RUN php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 3 && PHP_VERSION_ID >= 80338 && PHP_ZTS ? 0 : 1);' \
    && frankenphp php-cli -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 3 && PHP_VERSION_ID >= 80338 && PHP_ZTS ? 0 : 1);'

RUN install-php-extensions \
    opcache \
    intl \
    pdo_pgsql \
    zip \
    pcntl

RUN php -r 'exit(function_exists("pcntl_signal") ? 0 : 1);'

# Apply available Debian fixes, then remove compiler headers from runtime images.
# PHP extensions are already compiled; test/Composer operations need no C++ toolchain.
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && apt-get upgrade -y --no-install-recommends \
    && apt-get purge -y linux-libc-dev \
    && dpkg --compare-versions "$(dpkg-query -W -f='${Version}' libbrotli1)" ge '1.1.0-2+deb13u1' \
    && rm -rf /var/lib/apt/lists/*

ENV LC_ALL=C.UTF-8

WORKDIR /app

# ---------------------------------------------------------------------
# Development / CI tools
# ---------------------------------------------------------------------
FROM base AS tools

COPY --from=composer /composer /usr/bin/composer

# ---------------------------------------------------------------------
# Production dependency builder
# ---------------------------------------------------------------------
FROM base AS prod-builder

COPY --from=composer /composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock /app/

RUN --mount=type=cache,target=/tmp/cache \
    for attempt in 1 2 3; do \
        COMPOSER_CACHE_DIR=/tmp/cache composer install \
            --no-dev \
            --no-progress \
            --no-interaction \
            --prefer-dist \
            --classmap-authoritative \
            --no-scripts && break || { \
                if [ "$attempt" -eq 3 ]; then exit 1; fi; \
                echo "Composer install attempt $attempt failed, retrying in 5s..." >&2; \
                sleep 5; \
            }; \
    done

COPY bin /app/bin
COPY config /app/config
COPY migrations /app/migrations
COPY public /app/public
COPY src /app/src

RUN COMPOSER_CACHE_DIR=/tmp/cache composer dump-autoload --no-dev --classmap-authoritative --no-interaction

# Compose and CI provide --build-context server-notices=infra/licenses.
# Reserve the name locally so a missing context cannot trigger a registry pull.
FROM scratch AS server-notices

# ---------------------------------------------------------------------
# Production image
# ---------------------------------------------------------------------
FROM base AS app

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    SERVER_NAME=:8000 \
    SERVER_ROOT=public/

WORKDIR /app

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --from=prod-builder \
    --chown=www-data:www-data \
    /app \
    /app

RUN mkdir -p /app/var/cache /app/var/log \
    && chown -R www-data:www-data /app/var \
    && mkdir -p /data/caddy /config/caddy \
    && chown -R www-data:www-data /data /config

COPY docker/Caddyfile /etc/frankenphp/Caddyfile
COPY --from=server-notices /frankenphp.txt /usr/local/share/licenses/frankenphp.txt

USER www-data

EXPOSE 8000

CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]

FROM app AS dev

USER root
RUN chown www-data:www-data /app
USER www-data

# Keep PSR-4 lookup enabled for classes added to the mounted checkout.
RUN --mount=type=bind,from=composer,source=/composer,target=/usr/bin/composer \
    COMPOSER_HOME=/tmp/composer composer dump-autoload --no-dev --no-interaction

ENV APP_DEBUG=1

# Isolated CI/test image; production remains --no-dev and non-root.
FROM base AS test

COPY --from=composer /composer /usr/bin/composer
COPY composer.json composer.lock /app/
RUN --mount=type=cache,target=/tmp/cache \
    --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH \
    for attempt in 1 2 3 4; do \
        COMPOSER_CACHE_DIR=/tmp/cache composer install --no-progress --no-interaction --prefer-dist --no-scripts && break || { \
            if [ "$attempt" -eq 4 ]; then exit 1; fi; \
            echo "Composer test install attempt $attempt failed, retrying in $((attempt * 5))s..." >&2; \
            sleep $((attempt * 5)); \
        }; \
    done
COPY . /app
RUN mkdir -p /app/var/cache /app/var/log \
    && chown -R www-data:www-data /app/var \
    && mkdir -p /data/caddy /config/caddy \
    && chown -R www-data:www-data /data /config
COPY docker/Caddyfile /etc/frankenphp/Caddyfile
ENV APP_ENV=test APP_DEBUG=0 SERVER_NAME=:8000 SERVER_ROOT=public/
USER www-data
EXPOSE 8000
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
