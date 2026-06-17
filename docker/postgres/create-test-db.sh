#!/usr/bin/env bash
set -euo pipefail

# Создаёт БД edufy_test в работающем контейнере Postgres (если том уже существует и init
# в /docker-entrypoint-initdb.d не запускался) и включает в ней pgvector. Идемпотентно.
# Использование (из корня репозитория):
#   bash docker/postgres/create-test-db.sh
#   bash docker/postgres/create-test-db.sh prod

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "${ROOT}"

mode="${1:-dev}"
if [[ "${mode}" == "prod" ]]; then
  COMPOSE=(docker compose -f compose.prod.yaml)
else
  COMPOSE=(docker compose)
fi

"${COMPOSE[@]}" exec -T pgsql sh -lc '
set -eu
db="${POSTGRES_DB}_test"
if ! psql -U "$POSTGRES_USER" -d postgres -Atq -c "SELECT 1 FROM pg_database WHERE datname = '"'"'$db'"'"'" | grep -qx 1; then
  psql -U "$POSTGRES_USER" -d postgres -v ON_ERROR_STOP=1 -c "CREATE DATABASE \"$db\" OWNER \"$POSTGRES_USER\";"
  echo "Created database $db."
else
  echo "$db already exists."
fi
psql -U "$POSTGRES_USER" -d "$db" -v ON_ERROR_STOP=1 -c "CREATE EXTENSION IF NOT EXISTS vector;"
psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -c "CREATE EXTENSION IF NOT EXISTS vector;"
echo "pgvector ensured in $POSTGRES_DB and $db."
'
