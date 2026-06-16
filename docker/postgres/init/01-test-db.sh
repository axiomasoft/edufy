#!/bin/sh
# Creates a second database edufy_test — the foundation for test isolation
# (phpunit.xml: DB_DATABASE=edufy_test). Runs only on the FIRST creation of the
# pgsql_data volume. For an already existing volume, create it manually.
set -eu

psql -v ON_ERROR_STOP=1 \
  --username "${POSTGRES_USER}" \
  --dbname "${POSTGRES_DB}" \
  -c "CREATE DATABASE \"${POSTGRES_DB}_test\" OWNER \"${POSTGRES_USER}\";"
