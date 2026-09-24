# All application inputs are exported from commits by docker/build-application.py.
FROM serversideup/php:8.5-fpm-nginx@sha256:185968e90401e65990a6f822225c46f1c79658e43bdf602f9cd13188f7af6295 AS runtime
USER root
RUN echo 'Acquire::ForceIPv4 "true";' > /etc/apt/apt.conf.d/99force-ipv4 \
    && install-php-extensions intl bcmath gd exif sockets pcntl pdo_pgsql pgsql zip
WORKDIR /var/www/html
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zzz-upload.ini
COPY --chmod=755 docker/php/entrypoint.d/20-init-storage-permissions.sh /etc/entrypoint.d/20-init-storage-permissions.sh
RUN mkdir -p storage/framework/sessions storage/framework/views storage/framework/cache/data \
    storage/app/public storage/app/private storage/logs bootstrap/cache public/media \
    && chown -R www-data:www-data /var/www/html
USER www-data

FROM node:24.20.0-bookworm-slim@sha256:ba849c60be29959425b8734d57b8b4b7d56f98edd9504c9af091d5281095a71e AS node
FROM node AS frontend
WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY resources resources
COPY vite.config.js ./
RUN npm run build

FROM runtime AS dependencies
USER root
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY --from=private_sources / /opt/
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts --no-autoloader
COPY app app
COPY Modules Modules
COPY bootstrap/app.php bootstrap/providers.php bootstrap/
COPY config config
COPY database database
COPY routes routes
COPY artisan ./
# ModuleRegistryReader consumes this registry during boot.
COPY docs/03_Dev/design/19_MODULE_MAP.md docs/03_Dev/design/19_MODULE_MAP.md
RUN composer dump-autoload --no-dev --optimize --no-interaction \
    && composer check-platform-reqs --no-dev

FROM runtime AS application
ARG APP_REVISION
ARG DEPENDENCY_PROVENANCE
LABEL org.opencontainers.image.revision=$APP_REVISION \
    net.edufy.dependency-provenance=$DEPENDENCY_PROVENANCE
ENV APP_ENV=production APP_DEBUG=false PHP_OPCACHE_ENABLE=1 AUTORUN_ENABLED=false
COPY --chown=www-data:www-data --from=dependencies /var/www/html/ /var/www/html/
COPY --chown=www-data:www-data resources resources
COPY --chown=www-data:www-data public public
COPY --chown=www-data:www-data --from=frontend /build/public/build public/build
COPY docker/application-sources.json /usr/share/edufy/application-sources.json
USER www-data

# Default target keeps the existing development Compose contract.
FROM runtime AS development
USER root
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx
USER www-data
