#!/bin/sh
# Поднимает тестовую БД <db>_test (phpunit.xml: DB_DATABASE=edufy_test) и включает pgvector
# в обеих БД. Выполняется ТОЛЬКО при первом создании тома pgsql_data. Для существующего тома —
# создать вручную: bash docker/postgres/create-test-db.sh
set -eu

psql -v ON_ERROR_STOP=1 --username "${POSTGRES_USER}" --dbname "${POSTGRES_DB}" \
  -c "CREATE DATABASE \"${POSTGRES_DB}_test\" OWNER \"${POSTGRES_USER}\";"

# pgvector нужен для таблицы lib_embeddings (колонка vector). Образ обязан содержать расширение.
psql -v ON_ERROR_STOP=1 --username "${POSTGRES_USER}" --dbname "${POSTGRES_DB}" \
  -c "CREATE EXTENSION IF NOT EXISTS vector;"
psql -v ON_ERROR_STOP=1 --username "${POSTGRES_USER}" --dbname "${POSTGRES_DB}_test" \
  -c "CREATE EXTENSION IF NOT EXISTS vector;"
