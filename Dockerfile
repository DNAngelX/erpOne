FROM composer:2@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 AS composer
FROM php:8.3-cli-bookworm@sha256:ab657f49471efd8ec265ce14ee20a855e19aee3f3ed3c55910528dab9fa3ffd8
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libzip-dev \
    && docker-php-ext-install pdo_mysql pcntl bcmath zip \
    && pecl install redis-6.2.0 \
    && docker-php-ext-enable redis
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /workspace
