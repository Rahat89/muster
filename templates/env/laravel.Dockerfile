# Built on the developer's machine by `muster env up` for a Laravel project. Nothing is published.
# The official PHP image has no MySQL driver and no Composer, and a Laravel app needs both.
ARG PHP_VERSION
FROM composer:2.8 AS composer
FROM php:${PHP_VERSION}-cli
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql
COPY --from=composer /usr/bin/composer /usr/bin/composer
WORKDIR /app
