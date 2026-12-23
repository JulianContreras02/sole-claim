# Toolchain image: PHP with both PDO drivers, and faketime to skew the clock of a single process.
ARG PHP=8.5
FROM php:${PHP}-cli
# 8.6 images ship without mbstring, and Composer does not notice; asking for it is harmless on 8.5.
RUN apt-get update \
 && apt-get install -y --no-install-recommends faketime git libonig-dev libpq-dev procps unzip \
 && docker-php-ext-install -j4 mbstring pcntl pdo_mysql pdo_pgsql \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache
RUN echo 'memory_limit=1G' > /usr/local/etc/php/conf.d/zz-dev.ini
WORKDIR /app
