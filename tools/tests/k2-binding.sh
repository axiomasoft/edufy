#!/usr/bin/env bash
# K2 binding proof. Disposable database only. Never a dev DSN.
set -uo pipefail
cd "$(dirname "$0")/../.."
: "${TEST_RUN_ID:?TEST_RUN_ID required}"
export EDUFY_DB_HOST="${EDUFY_DB_HOST:-pgsql}"
export EDUFY_DB_PORT="${EDUFY_DB_PORT:-5432}"
export EDUFY_DB_ADMIN_USER="${EDUFY_DB_ADMIN_USER:-edufy_baseline}"
export EDUFY_DB_ADMIN_PASSWORD="${EDUFY_DB_ADMIN_PASSWORD:-disposable-baseline-only}"
export EDUFY_DB_DATABASE="edufy_${TEST_RUN_ID}_test"
export EDUFY_DB_DISPOSABLE=1
unset DB_URL REDIS_URL
if command -v php8.6 >/dev/null 2>&1; then
  PHP=php8.6
elif php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 6 ? 0 : 1);'; then
  PHP=php
else
  echo "k2: PHP 8.6 is required" >&2
  exit 2
fi

# A cluster that already holds an unmarked database is not a safe place for LOGIN roles.
# Start a fresh compose project instead of touching it. Inside that project the check passes.
if [ "${K2_COMPOSE_INNER:-}" != "1" ]; then
  unmarked=$("$PHP" tools/tests/k2-binding.php preflight 2>/dev/null || true)
  if [ -n "$unmarked" ]; then
    if ! command -v docker >/dev/null 2>&1; then
      echo "k2: cluster holds an unmarked database and docker is unavailable" >&2
      echo "$unmarked" >&2
      exit 2
    fi
    export K2_COMPOSE_INNER=1
    export EDUFY_TOOLS_UID="${EDUFY_TOOLS_UID:-$(id -u)}"
    export EDUFY_TOOLS_GID="${EDUFY_TOOLS_GID:-$(id -g)}"
    exec docker compose -f docker/compose.tools.yaml -p "edufy-k2-${TEST_RUN_ID}" --profile db run --rm -e K2_COMPOSE_INNER=1 -e K2_RECEIPT_OUT --entrypoint bash test tools/tests/k2-binding.sh
  fi
fi

roles=$("$PHP" tools/bin/db roles | "$PHP" -r '$p=json_decode(stream_get_contents(STDIN),true); foreach ($p["roles"] as $r) if ($r["login"]) echo $r["role"],"\n";') || exit 2
for role in $roles; do
  var="EDUFY_DB_PASSWORD_${role^^}"
  [ -n "${!var:-}" ] || export "$var=$("$PHP" -r 'echo bin2hex(random_bytes(18));')"
done
"$PHP" tools/bin/db provision || exit $?
"$PHP" -r '$p=new PDO("pgsql:host=".getenv("EDUFY_DB_HOST").";port=".(getenv("EDUFY_DB_PORT")?:5432).";dbname=postgres", getenv("EDUFY_DB_ADMIN_USER"), getenv("EDUFY_DB_ADMIN_PASSWORD")); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $p->exec("COMMENT ON DATABASE \"".getenv("EDUFY_DB_DATABASE")."\" IS ".$p->quote("edufy-test-run:".getenv("TEST_RUN_ID")));' || exit $?
"$PHP" tools/bin/db migrate identity || exit $?
"$PHP" tools/bin/db migrate files || exit $?
"$PHP" tools/bin/db migrate school || exit $?
"${SQL_PHP:-$PHP}" tools/tests/k2-binding.php
exit $?
