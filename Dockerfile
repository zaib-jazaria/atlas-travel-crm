FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
RUN npm run build

FROM composer:2 AS composer

FROM php:8.5-cli-alpine
WORKDIR /var/www/html

RUN apk add --no-cache --virtual .php-build-deps $PHPIZE_DEPS postgresql-dev oniguruma-dev \
    && docker-php-ext-install pdo_pgsql mbstring bcmath \
    && apk add --no-cache libpq oniguruma \
    && apk del .php-build-deps

COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

COPY . .
COPY --from=assets /app/public/build ./public/build
RUN composer dump-autoload --no-dev --optimize --no-interaction

RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/app/private/atlas-payment-proofs storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data
EXPOSE 8000
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
