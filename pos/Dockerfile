FROM node:24.22.1-slim AS assets

WORKDIR /app
COPY package.json package-lock.json .npmrc vite.config.js ./
RUN npm ci
COPY resources ./resources
RUN npm run build

FROM serversideup/php:8.5.12-fpm-nginx

# The runtime image ships without dev dependencies. CI builds the test image with COMPOSER_FLAGS="".
ARG COMPOSER_FLAGS="--no-dev"

USER root
RUN install-php-extensions pdo_pgsql
# takar:backup and takar:restore need pg_dump and pg_restore 18, from the PostgreSQL apt repository for this Debian release.
RUN curl -fsSL https://www.postgresql.org/media/keys/ACCC4CF8.asc -o /usr/share/keyrings/pgdg.asc \
    && . /etc/os-release \
    && echo "deb [signed-by=/usr/share/keyrings/pgdg.asc] https://apt.postgresql.org/pub/repos/apt ${VERSION_CODENAME}-pgdg main" > /etc/apt/sources.list.d/pgdg.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends postgresql-client-18 \
    && rm -rf /var/lib/apt/lists/*
USER www-data

WORKDIR /var/www/html

COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-interaction --no-scripts --no-autoloader $COMPOSER_FLAGS

COPY --chown=www-data:www-data . .
COPY --chown=www-data:www-data --from=assets /app/public/build ./public/build

# .env lives on a volume so that app, worker and scheduler share one APP_KEY.
RUN composer dump-autoload --optimize $COMPOSER_FLAGS \
    && mkdir -p storage/app/env \
    && ln -sf storage/app/env/.env .env
