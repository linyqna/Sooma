FROM php:8.2-apache

RUN apt-get update && apt-get install -y libpq-dev \
    && docker-php-ext-install pgsql pdo_pgsql calendar \
    && rm -rf /var/lib/apt/lists/*

COPY . /var/www/html/
EXPOSE 80