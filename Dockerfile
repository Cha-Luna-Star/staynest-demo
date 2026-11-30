FROM composer:2 AS composer
FROM php:8.3-cli
RUN apt-get update && apt-get install -y librdkafka-dev libonig-dev unzip \
    && docker-php-ext-install pdo_mysql mbstring bcmath \
    && pecl install rdkafka && docker-php-ext-enable rdkafka \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist
COPY . .
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
ENV PHP_CLI_SERVER_WORKERS=4
CMD ["php","-S","0.0.0.0:8000","-t","public","public/index.php"]
