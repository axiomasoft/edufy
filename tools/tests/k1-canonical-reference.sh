#!/usr/bin/env bash
# B2.2 K1 canonical-reference proof. Disposable database only. Never a dev DSN.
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
if command -v php8.5 >/dev/null 2>&1; then
  PHP=php8.5
elif php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 5 ? 0 : 1);'; then
  PHP=php
else
  echo "k1: PHP 8.5 is required" >&2
  exit 2
fi
roles=$("$PHP" tools/bin/db roles | "$PHP" -r '$p=json_decode(stream_get_contents(STDIN),true); foreach ($p["roles"] as $r) if ($r["login"]) echo $r["role"],"\n";') || exit 2
for role in $roles; do
  var="EDUFY_DB_PASSWORD_${role^^}"
  [ -n "${!var:-}" ] || export "$var=$("$PHP" -r 'echo bin2hex(random_bytes(18));')"
done
"$PHP" tools/bin/db provision
"$PHP" -r '$p=new PDO("pgsql:host=".getenv("EDUFY_DB_HOST").";port=".(getenv("EDUFY_DB_PORT")?:5432).";dbname=postgres", getenv("EDUFY_DB_ADMIN_USER"), getenv("EDUFY_DB_ADMIN_PASSWORD")); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $p->exec("COMMENT ON DATABASE \"".getenv("EDUFY_DB_DATABASE")."\" IS ".$p->quote("edufy-test-run:".getenv("TEST_RUN_ID")));' || exit $?
# School migrates before identity (same order as db-clean-install). Triggers must not insert.
"$PHP" tools/bin/db migrate school
"$PHP" tools/bin/db migrate identity
"${SQL_PHP:-$PHP}" tools/tests/k1-canonical-reference.php
exit $?
