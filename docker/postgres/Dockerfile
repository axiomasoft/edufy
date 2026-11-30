# Alpine-вариант для колонок vector в lib_embeddings.
FROM postgres:19-alpine

ARG PGVECTOR_VERSION=v0.8.7

RUN set -eux; \
    apk add --no-cache --virtual .build-deps build-base ${DOCKER_PG_LLVM_DEPS} git; \
    git clone --branch "${PGVECTOR_VERSION}" --depth 1 https://github.com/pgvector/pgvector.git /tmp/pgvector; \
    cd /tmp/pgvector; \
    make OPTFLAGS=""; \
    make install; \
    cd /; \
    rm -rf /tmp/pgvector; \
    apk del .build-deps
