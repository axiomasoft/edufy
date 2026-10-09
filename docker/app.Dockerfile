# syntax=docker/dockerfile:1
# Service image per Service_Monorepo_Standard §7 (A2.3). Build with tools/bin/image build <service>:
# the build context is a staged copy that contains ONLY packages/ (chassis), contracts/{_shared,<service>,<consumed owners>}/,
# modules/<service>/, apps/<service>/ and the .private/ checkouts pinned for <service>.
# BASE_IMAGE must be pinned by digest (registry digest or local image id); there is no default on purpose.
ARG BASE_IMAGE

FROM ${BASE_IMAGE} AS build
ARG SERVICE
# strict (default): artisan package:discover must succeed. record: failure is written to
# /repo/build-report/package-discover.txt instead (A2.3 only; boot of most services is known-broken
# until A2.4/A2.5 and is recorded by tools/bin/image, never treated as a pass).
ARG BOOT_PROBE=strict
USER root
WORKDIR /repo
COPY packages/ packages/
# contracts subset staged by tools/bin/image: _shared + own + owners named in service.json consumes (A5.1)
COPY contracts/ contracts/
COPY modules/${SERVICE}/ modules/${SERVICE}/
COPY apps/${SERVICE}/ apps/${SERVICE}/
COPY .private/ .private/
ENV COMPOSER_MIRROR_PATH_REPOS=1 COMPOSER_ALLOW_SUPERUSER=1
RUN composer -d apps/${SERVICE} install --no-dev --no-scripts --prefer-dist \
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
COPY --from=build --chown=www-data:www-data /repo/build-report/ /var/www/html/storage/edufy-build/
ENV APP_ENV=production APP_DEBUG=false PHP_OPCACHE_ENABLE=1 AUTORUN_ENABLED=false
LABEL net.edufy.service="${SERVICE}" \
      org.opencontainers.image.revision="${GIT_SHA}" \
      net.edufy.composer-lock-hash="${LOCK_HASH}" \
      net.edufy.base-digest="${BASE_DIGEST}"
USER www-data
