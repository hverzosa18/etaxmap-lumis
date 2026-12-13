# Production web image: builds the Vue app and serves it with Nginx.
FROM node:22-alpine AS build
WORKDIR /app
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci
COPY frontend/ ./
RUN npm run build

# Filament admin panel assets, published from the backend's Composer packages.
FROM composer:2 AS filament
WORKDIR /app
COPY backend/ ./
RUN composer install --no-dev --no-scripts --prefer-dist --no-interaction --ignore-platform-reqs \
    && php artisan filament:assets

FROM nginx:1.27-alpine
COPY infra/nginx/prod.conf /etc/nginx/conf.d/default.conf
COPY infra/nginx/security-headers.conf /etc/nginx/snippets/security-headers.conf
COPY --from=build /app/dist /usr/share/nginx/html
COPY --from=filament /app/public/css/filament /var/www/html/public/css/filament
COPY --from=filament /app/public/js/filament /var/www/html/public/js/filament
COPY --from=filament /app/public/fonts/filament /var/www/html/public/fonts/filament
