# postgres:16-alpine (как в sova) + pgvector — для колонок vector в lib_embeddings.
# Собирает расширение из исходников на той же alpine-базе, что и остальные проекты.
# Требует сети при сборке (apk + git). Если версия clang/llvm не совпадёт с alpine базового
# образа — поправить clang19/llvm19-dev под текущий релиз alpine (см. docker/README.md).
# Альтернатива без сборки: image: pgvector/pgvector:pg16 в compose.
FROM postgres:16-alpine

ARG PGVECTOR_VERSION=v0.8.0

RUN set -eux; \
    apk add --no-cache --virtual .build-deps build-base clang19 llvm19-dev git; \
    git clone --branch "${PGVECTOR_VERSION}" --depth 1 https://github.com/pgvector/pgvector.git /tmp/pgvector; \
    cd /tmp/pgvector; \
    make; \
    make install; \
    cd /; \
    rm -rf /tmp/pgvector; \
    apk del .build-deps
