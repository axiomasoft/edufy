# Service image per Service_Monorepo_Standard §7. Build with tools/bin/image build <service>:
# the build context is a staged copy that contains ONLY packages/ (chassis), contracts/{_shared,<service>,<consumed owners>}/,
# modules/<service>/, apps/<service>/, pinned .private/ checkouts and runtime assets from docker/php/ and docker/nginx/.
# BASE_IMAGE must be pinned by digest (registry digest or local image id); there is no default on purpose.
ARG BASE_IMAGE

FROM ${BASE_IMAGE} AS build
ARG SERVICE
# strict (default): artisan package:discover must succeed. record: failure is written to
# /repo/build-report/package-discover.txt instead; each discovery failure is recorded
# by tools/bin/image and never treated as a pass.
ARG BOOT_PROBE=strict
USER root
WORKDIR /repo
COPY packages/ packages/
# contracts subset staged by tools/bin/image: _shared + own + owners named in service.json consumes
COPY contracts/ contracts/
COPY modules/${SERVICE}/ modules/${SERVICE}/
COPY apps/${SERVICE}/ apps/${SERVICE}/
COPY .private/ .private/
ENV COMPOSER_MIRROR_PATH_REPOS=1 COMPOSER_ALLOW_SUPERUSER=1
ARG COMPOSER_OFFLINE=0
RUN --mount=type=bind,source=.composer-cache,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache COMPOSER_CACHE_READ_ONLY=1 COMPOSER_DISABLE_NETWORK=${COMPOSER_OFFLINE} \
    composer -d apps/${SERVICE} install --no-dev --no-scripts --prefer-dist \
      --classmap-authoritative --no-interaction --no-progress
RUN mkdir -p build-report \
 && if php apps/${SERVICE}/artisan package:discover > build-report/package-discover.txt 2>&1; then \
      echo ok > build-report/package-discover.status; \
    elif [ "${BOOT_PROBE}" = "record" ]; then \
      echo failed > build-report/package-discover.status; \
    else cat build-report/package-discover.txt; exit 1; fi \
 && rm -rf apps/${SERVICE}/tests apps/${SERVICE}/phpunit.xml apps/${SERVICE}/.env apps/${SERVICE}/.env.*

FROM ${BASE_IMAGE} AS runtime
ARG SERVICE
ARG GIT_SHA=unknown
ARG LOCK_HASH=unknown
ARG BASE_DIGEST=unknown
COPY --from=build --chown=www-data:www-data /repo/apps/${SERVICE}/ /var/www/html/
COPY --from=build --chown=www-data:www-data /repo/contracts/ /var/www/html/contracts/
COPY --from=build --chown=www-data:www-data /repo/build-report/ /var/www/html/var/edufy-build/
COPY --chmod=755 docker/php/init-storage.php /usr/local/lib/edufy/init-storage.php
ENV APP_ENV=production APP_DEBUG=false PHP_OPCACHE_ENABLE=1 AUTORUN_ENABLED=false
# The production HTTP role starts with a read-only root filesystem.
RUN S6_INITIALIZED=true /etc/entrypoint.d/10-init-webserver-config.sh \
 && test -s /etc/nginx/nginx.conf && test -s /etc/nginx/site-opts.d/http.conf \
 && test -s /etc/nginx/site-opts.d/https.conf && test -s /etc/nginx/sites-available/ssl-full
USER root
COPY --chmod=644 docker/php/php.ini /usr/local/etc/php/conf.d/zzzz-edufy.ini
COPY --chmod=755 docker/php/warm-opcache.php /usr/local/lib/edufy/warm-opcache.php
# Load the per-role memory limit after the base image's zzz-upload.ini.
RUN sed -i 's/^memory_limit = 256M$/memory_limit = ${PHP_MEMORY_LIMIT:-256M}/' /usr/local/etc/php/conf.d/zzzz-edufy.ini \
 && mkdir -p /var/cache/php-opcache \
 && php -d opcache.enable_cli=1 \
        -d opcache.file_cache=/var/cache/php-opcache \
        -d opcache.file_cache_only=0 \
        -d opcache.file_cache_read_only=0 \
        -d opcache.validate_timestamps=0 \
        -d opcache.file_update_protection=0 \
        /usr/local/lib/edufy/warm-opcache.php \
 && chown -R root:root /var/cache/php-opcache \
 && chmod -R a=rX /var/cache/php-opcache
RUN --mount=type=bind,source=docker/nginx/files-internal.conf,target=/tmp/files-internal.conf \
    if [ "${SERVICE}" = "files" ]; then \
      install -D -m 644 /tmp/files-internal.conf /etc/nginx/edufy-snippets/files-internal.conf \
      && sed -i '/^server {/a\    include /etc/nginx/edufy-snippets/files-internal.conf;' /etc/nginx/conf.d/default.conf \
      && grep -Fq 'include /etc/nginx/edufy-snippets/files-internal.conf;' /etc/nginx/conf.d/default.conf \
      && printf '%s\n' '[www]' 'env[FILES_X_ACCEL_REDIRECT] = ${FILES_X_ACCEL_REDIRECT:-1}' > /usr/local/etc/php-fpm.d/zz-files-accel.conf; \
    fi
LABEL net.edufy.service="${SERVICE}" \
      net.edufy.runtime-secret-files="1" \
      org.opencontainers.image.revision="${GIT_SHA}" \
      net.edufy.composer-lock-hash="${LOCK_HASH}" \
      net.edufy.base-digest="${BASE_DIGEST}"
USER www-data
RUN if [ "${SERVICE}" = "files" ]; then php-fpm -t && nginx -t; fi

FROM runtime AS identity-with-documentation
USER root
RUN --mount=type=bind,source=private-documentation,target=/tmp/private-documentation \
    mkdir -p /var/www/html/var \
    && cp -R /tmp/private-documentation /var/www/html/var/private-documentation \
    && chmod -R a=rX /var/www/html/var/private-documentation
RUN install -d -m 755 /etc/nginx/edufy-snippets
COPY --chmod=644 docker/nginx/documentation-internal.conf /etc/nginx/edufy-snippets/documentation-internal.conf
RUN sed -i '/location \^~ \/documentation\//i\    include /etc/nginx/edufy-snippets/documentation-internal.conf;' /etc/nginx/conf.d/default.conf \
    && grep -Fq 'include /etc/nginx/edufy-snippets/documentation-internal.conf;' /etc/nginx/conf.d/default.conf
ENV IDENTITY_DOCS_X_ACCEL_REDIRECT=1
USER www-data
RUN nginx -t

# The default target also serves non-Identity applications.
FROM runtime AS service
