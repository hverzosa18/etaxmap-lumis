# eTaxMap / LUMIS — PHP application image
# One image runs the API (php-fpm), the queue worker (Horizon) and the scheduler.
# GDAL (ogr2ogr) is included for Shapefile / DXF / KML import and export.

FROM php:8.4-fpm-bookworm AS base

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# pg_dump must match the database's major version (PostGIS 16) for backups, so the client
# comes from the PostgreSQL project's own repository rather than Debian's (15).
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl gnupg \
    && install -d /usr/share/postgresql-common/pgdg \
    && curl -fsSL -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc \
    && echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt bookworm-pgdg main" \
        > /etc/apt/sources.list.d/pgdg.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends gdal-bin postgresql-client-16 unzip git \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pdo_pgsql pgsql redis gd exif zip intl bcmath pcntl opcache

COPY infra/php/conf.d/app.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY infra/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-pool.conf

WORKDIR /var/www/html

# ---------------------------------------------------------------- development
# Source is bind-mounted by compose.yaml; dependencies are installed at start-up.
FROM base AS dev
COPY infra/php/conf.d/dev.ini /usr/local/etc/php/conf.d/zz-dev.ini
CMD ["php-fpm"]

# ---------------------------------------------------------------- production
FROM base AS prod
COPY infra/php/conf.d/prod.ini /usr/local/etc/php/conf.d/zz-prod.ini
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY backend/ ./
RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && php artisan filament:assets \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data
CMD ["php-fpm"]
