# Worker/test image. faketime = real clock skew per process; procps = ps for the harness.
ARG PHP=8.5
FROM php:${PHP}-cli
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libpq-dev faketime procps \
 && docker-php-ext-install -j4 pdo_mysql pdo_pgsql pcntl \
 && rm -rf /var/lib/apt/lists/*
ARG PCOV=v1.0.12
RUN git clone -q --depth 1 --branch ${PCOV} https://github.com/krakjoe/pcov.git /tmp/pcov && cd /tmp/pcov && phpize && ./configure --enable-pcov && make -j4 && make install && docker-php-ext-enable pcov && rm -rf /tmp/pcov
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/composer-cache
RUN printf 'memory_limit=512M\npcov.enabled=0\n' > /usr/local/etc/php/conf.d/zz.ini
WORKDIR /app
