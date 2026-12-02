FROM node:22-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY resources ./resources
COPY vite.config.js ./
RUN npm run build

FROM php:8.2-apache-bookworm
ENV PORT=10000
WORKDIR /var/www/html

RUN apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg libfreetype6-dev libicu-dev libjpeg62-turbo-dev libonig-dev libpng-dev libpq-dev libwebp-dev libzip-dev unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" gd intl mbstring opcache pcntl pdo_mysql pdo_pgsql zip \
    && php -r 'exit(extension_loaded("pcntl") && defined("SIGINT") && defined("SIGTERM") ? 0 : 1);' \
    && ffmpeg -version >/dev/null && ffprobe -version >/dev/null \
    && a2enmod rewrite proxy proxy_http \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY . .
COPY --from=assets /app/public/build ./public/build

RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress \
    && composer check-platform-reqs --no-dev \
    && php artisan filament:assets \
    && chown -R www-data:www-data storage bootstrap/cache

COPY deploy/render/apache.conf /etc/apache2/sites-available/000-default.conf
RUN printf 'Listen ${PORT}\n' > /etc/apache2/ports.conf

EXPOSE 10000
CMD ["bash", "deploy/render/start.sh"]
