# Toolchain image: PHP with both PDO drivers, pcov for the mutation tests, and faketime to skew the clock of a single process.
ARG PHP=8.5
FROM php:${PHP}-cli
# 8.6 images ship without mbstring, and Composer does not notice; asking for it is harmless on 8.5.
RUN apt-get update \
 && apt-get install -y --no-install-recommends faketime git libonig-dev libpq-dev procps unzip \
 && docker-php-ext-install -j4 mbstring pcntl pdo_mysql pdo_pgsql \
 && rm -rf /var/lib/apt/lists/*
# Only the mutation tests need it, and they run on 8.5: this version does not compile on 8.6.
ARG PCOV=v1.0.12
RUN if php -r 'exit(PHP_VERSION_ID < 80600 ? 0 : 1);'; then \
    git clone -q https://github.com/krakjoe/pcov.git /tmp/pcov && cd /tmp/pcov && git checkout -q ${PCOV} \
 && phpize && ./configure --enable-pcov && make -j4 && make install && docker-php-ext-enable pcov && rm -rf /tmp/pcov; fi
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache
RUN printf 'memory_limit=1G\npcov.enabled=0\n' > /usr/local/etc/php/conf.d/zz-dev.ini
WORKDIR /app
