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

RUN apk add --no-cache --virtual .gd-build-deps $PHPIZE_DEPS freetype-dev libjpeg-turbo-dev libpng-dev libwebp-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install gd \
    && apk add --no-cache freetype libjpeg-turbo libpng libwebp \
    && apk del .gd-build-deps

RUN printf '%s\n' \
        'opcache.enable=1' \
        'opcache.enable_cli=1' \
        'opcache.memory_consumption=128' \
        'opcache.interned_strings_buffer=16' \
        'opcache.max_accelerated_files=20000' \
        'opcache.validate_timestamps=0' \
        > /usr/local/etc/php/conf.d/opcache-recommended.ini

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
CMD ["sh", "-c", "php artisan optimize && exec php artisan serve --host=0.0.0.0 --port=8000 --no-reload"]
