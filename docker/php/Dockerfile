# Shared source-free basis. Owner source is admitted only by the artifact builder.
FROM serversideup/php:8.5-fpm-nginx@sha256:185968e90401e65990a6f822225c46f1c79658e43bdf602f9cd13188f7af6295 AS runtime
USER root
RUN echo 'Acquire::ForceIPv4 "true";' > /etc/apt/apt.conf.d/99force-ipv4 \
    && sed -i 's#http://nginx.org/#https://nginx.org/#' /etc/apt/sources.list.d/nginx.list \
    && install-php-extensions intl bcmath gd exif sockets pcntl pdo_pgsql pgsql zip
WORKDIR /var/www/html
COPY --chmod=644 docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --chmod=644 docker/php/php.ini /usr/local/etc/php/conf.d/zzz-upload.ini
COPY --chmod=755 docker/php/entrypoint.d/20-init-storage-permissions.sh /etc/entrypoint.d/20-init-storage-permissions.sh
RUN ln -sf /dev/stderr /var/log/nginx/error.log \
    && mkdir -p storage/framework/sessions storage/framework/views storage/framework/cache/data \
    storage/app/public storage/app/private storage/logs bootstrap/cache public/media \
    && chown -R www-data:www-data /var/www/html
USER www-data

FROM node:24.20.0-bookworm-slim@sha256:ba849c60be29959425b8734d57b8b4b7d56f98edd9504c9af091d5281095a71e AS node
FROM runtime AS application
ARG APP_REVISION
ARG APP_RUNTIME
ARG DEPENDENCY_PROVENANCE
LABEL org.opencontainers.image.revision=$APP_REVISION \
    net.edufy.runtime=$APP_RUNTIME \
    net.edufy.dependency-provenance=$DEPENDENCY_PROVENANCE
ENV APP_ENV=production APP_DEBUG=false PHP_OPCACHE_ENABLE=1 AUTORUN_ENABLED=false
# Named context is an already-verified positive tree; no full source ancestor.
COPY --chown=www-data:www-data --from=owner_artifact / /var/www/html/
USER www-data

# Default target keeps the existing development Compose contract.
FROM runtime AS development
USER root
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx
USER www-data
