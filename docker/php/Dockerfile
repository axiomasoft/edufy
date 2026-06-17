# edufy app-образ: PHP 8.5 (FPM+Nginx в одном контейнере, serversideup) + расширения + Node/npm.
# Тот же подход, что в sova; база подтянута под PHP 8.5.
# Если тег 8.5 ещё не опубликован — заменить на serversideup/php:8.4-fpm-nginx.
FROM serversideup/php:8.5-fpm-nginx

USER root

ENV DEBIAN_FRONTEND=noninteractive

# IPv6-egress к части зеркал в этом окружении нестабилен — форсируем IPv4 для apt.
RUN echo 'Acquire::ForceIPv4 "true";' > /etc/apt/apt.conf.d/99force-ipv4

RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    curl \
    ca-certificates \
    libicu-dev \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libpq-dev \
    libzip-dev \
    && curl -4 -fsSL https://deb.nodesource.com/setup_22.x | bash - \
    && apt-get install -y nodejs \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install intl bcmath gd exif sockets pcntl pdo_pgsql pgsql zip \
    && if ! php -m | grep -qi '^redis$'; then pecl install redis && docker-php-ext-enable redis; fi \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

RUN mkdir -p storage/framework/sessions \
    storage/framework/views \
    storage/framework/cache \
    storage/app/public \
    bootstrap/cache \
    && chown -R www-data:www-data /var/www/html

USER root
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY docker/php/entrypoint.d/20-init-storage-permissions.sh /etc/entrypoint.d/20-init-storage-permissions.sh
RUN chmod +x /etc/entrypoint.d/20-init-storage-permissions.sh
USER www-data
