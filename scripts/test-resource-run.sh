#!/usr/bin/env bash
set -euo pipefail

mode="${1:-}"
shift || true
id="${TEST_RUN_ID:-}"

if [[ ! "$id" =~ ^[a-z][a-z0-9_]{0,31}$ ]]; then
  echo 'TEST_RUN_ID обязателен: задайте уникальный id из [a-z0-9_] и вызовите make test-env-create TEST_RUN_ID=<id>.' >&2
  exit 64
fi
if [[ -n "${DB_URL:-}" ]]; then
  echo 'DB_URL запрещён в test resource entrypoint.' >&2
  exit 64
fi

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
database="edufy_${id}_test"
run_root="$root/storage/framework/testing/runs/$id"
marker="$run_root/.edufy-test-run"
compose=(docker compose)
if [[ -n "${TEST_RESOURCE_COMPOSE:-}" ]]; then
  # A1 uses this existing guarded entrypoint against disposable legacy resources.
  # No arbitrary Compose file/project override may select the dev stack.
  if [[ "$TEST_RESOURCE_COMPOSE" != docker/compose.baseline.yaml
    || -L "$root/$TEST_RESOURCE_COMPOSE" || ! -O "$root/$TEST_RESOURCE_COMPOSE"
    || "${TEST_RESOURCE_PROJECT:-}" != "edufy-a1-${id//_/-}" ]]; then
    echo 'Baseline Compose override must be the owned project-relative file and run-specific project.' >&2
    exit 64
  fi
  python3 "$root/scripts/hybrid/run-baseline.py" validate-compose
  compose=(docker compose --project-directory "$root" --env-file /dev/null -f "$root/$TEST_RESOURCE_COMPOSE" -p "$TEST_RESOURCE_PROJECT")
elif [[ -f .env.docker ]]; then
  compose=(docker compose --env-file .env --env-file .env.docker)
fi

pg() {
  "${compose[@]}" exec -T -e TEST_RUN_ID="$id" -e TEST_DB_NAME="$database" pgsql sh -eu -c "$1"
}

app() {
  "${compose[@]}" exec -T -e TEST_RUN_ID="$id" -e TEST_QUEUE_MODE="${TEST_QUEUE_MODE:-sync}" -e TEST_CACHE_MODE="${TEST_CACHE_MODE:-array}" app "$@"
}

check_storage() {
  if [[ -L "$run_root" || ! -f "$marker" || "$(cat "$marker")" != "$id" ]]; then
    echo "Storage запуска $id отсутствует или не принадлежит ему; вызовите make test-env-create TEST_RUN_ID=$id." >&2
    exit 65
  fi
}

case "$mode" in
  create)
    if [[ -L "$root/storage/framework/testing/runs" || -L "$run_root" ]]; then
      echo 'Refusing symlinked test storage root.' >&2
      exit 65
    fi
    if [[ -e "$run_root" && ( ! -f "$marker" || "$(cat "$marker")" != "$id" ) ]]; then
      echo "Refusing unowned storage $run_root" >&2
      exit 65
    fi
    pg 'pg_isready -U "$POSTGRES_USER" -d postgres >/dev/null'
    pg '
      present="$(psql -U "$POSTGRES_USER" -d postgres -Atqc "SELECT 1 FROM pg_database WHERE datname = '\''$TEST_DB_NAME'\''")"
      if [ "$present" = 1 ]; then
        owner="$(psql -U "$POSTGRES_USER" -d postgres -Atqc "SELECT COALESCE(shobj_description(oid, '\''pg_database'\''), '\'''\'') FROM pg_database WHERE datname = '\''$TEST_DB_NAME'\''")"
        [ "$owner" = "edufy-test-run:$TEST_RUN_ID" ] || { echo "Refusing unowned database $TEST_DB_NAME" >&2; exit 65; }
      else
        createdb -U "$POSTGRES_USER" -O "$POSTGRES_USER" "$TEST_DB_NAME"
        psql -U "$POSTGRES_USER" -d postgres -v ON_ERROR_STOP=1 -q -c "COMMENT ON DATABASE \"$TEST_DB_NAME\" IS '\''edufy-test-run:$TEST_RUN_ID'\''"
      fi
      psql -U "$POSTGRES_USER" -d "$TEST_DB_NAME" -v ON_ERROR_STOP=1 -q -c "CREATE EXTENSION IF NOT EXISTS vector"
    '
    mkdir -p "$run_root/framework/testing" "$run_root/framework/cache/data" "$run_root/framework/sessions" "$run_root/framework/views" "$run_root/app/private" "$run_root/app/public" "$run_root/app/s3" "$run_root/logs"
    printf '%s\n' "$id" > "$marker"
    if command -v setfacl >/dev/null 2>&1; then
      find "$run_root" -type d -exec setfacl -m u:33:rwX -m d:u:33:rwX {} +
    fi
    echo "Created $database and $run_root"
    ;;
  preflight)
    check_storage
    app php scripts/test-resource-guard.php
    ;;
  test)
    check_storage
    for argument in "$@"; do
      if [[ "$argument" == --parallel || "$argument" == --parallel=* ]]; then
        echo '--parallel закрыт до проверки process-token isolation.' >&2
        exit 64
      fi
    done
    app php scripts/test-resource-guard.php
    app php scripts/test-artisan.php "$@"
    ;;
  artisan)
    check_storage
    app php scripts/test-resource-guard.php
    app php scripts/run-test-artisan.php "$@"
    ;;
  probe)
    check_storage
    app php scripts/test-resource-guard.php
    app php scripts/test-resource-probe.php "$@"
    ;;
  destroy)
    if [[ -e "$run_root" ]]; then
      check_storage
    fi
    pg '
      present="$(psql -U "$POSTGRES_USER" -d postgres -Atqc "SELECT 1 FROM pg_database WHERE datname = '\''$TEST_DB_NAME'\''")"
      if [ "$present" = 1 ]; then
        owner="$(psql -U "$POSTGRES_USER" -d postgres -Atqc "SELECT COALESCE(shobj_description(oid, '\''pg_database'\''), '\'''\'') FROM pg_database WHERE datname = '\''$TEST_DB_NAME'\''")"
        [ "$owner" = "edufy-test-run:$TEST_RUN_ID" ] || { echo "Refusing unowned database $TEST_DB_NAME" >&2; exit 65; }
        dropdb -U "$POSTGRES_USER" --force "$TEST_DB_NAME"
      fi
    '
    if [[ -e "$run_root" ]]; then
      app php scripts/test-resource-cleanup.php
    fi
    echo "Destroyed owned resources for $id"
    ;;
  *)
    echo 'Usage: TEST_RUN_ID=<id> scripts/test-resource-run.sh {create|preflight|test|artisan|probe|destroy} [arguments...]' >&2
    exit 64
    ;;
esac
