# Shared source-free basis. Owner source is admitted only by the artifact builder.
FROM serversideup/php:8.6-fpm-nginx@sha256:672d413df0ca56e163a35fa7a9a30b5d70e62ea70f5e03bdbd04318d955f3d40 AS runtime
USER root
RUN echo 'Acquire::ForceIPv4 "true";' > /etc/apt/apt.conf.d/99force-ipv4 \
    && sed -i 's#http://nginx.org/#https://nginx.org/#' /etc/apt/sources.list.d/nginx.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends libatomic1 \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions intl bcmath gd exif sockets pcntl pdo_pgsql pgsql zip sodium
WORKDIR /var/www/html
COPY --chmod=644 docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --chmod=644 docker/php/php.ini /usr/local/etc/php/conf.d/zzz-upload.ini
COPY --chmod=755 docker/php/entrypoint.d/20-init-storage-permissions.sh /etc/entrypoint.d/20-init-storage-permissions.sh
RUN ln -sf /dev/stderr /var/log/nginx/error.log \
    && mkdir -p storage/framework/sessions storage/framework/views storage/framework/cache/data \
    storage/app/public storage/app/private storage/logs bootstrap/cache public/media /var/cache/php-opcache \
    && chown -R www-data:www-data /var/www/html /var/cache/php-opcache \
    && chmod 755 /var/cache/php-opcache
USER www-data

FROM node:26.13.1-bookworm-slim@sha256:0042e17d232a87a2cd485be1da7900fca4d10a4ad11b29e9285da1d2e54798c9 AS node
FROM runtime AS node-runtime
USER root
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx
USER www-data

# The analysis and fixture runners use bind-mounted source and CLI tools.
FROM node-runtime AS tools
USER root
RUN apt-get update \
    && apt-get install -y --no-install-recommends git jq python3 ripgrep rsync \
    && rm -rf /var/lib/apt/lists/* \
    && printf '%s\n' 'opcache.file_cache_read_only=0' 'opcache.file_cache=' 'opcache.validate_timestamps=1' \
        > /usr/local/etc/php/conf.d/zzzz-tools.ini
USER www-data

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
FROM node-runtime AS development
