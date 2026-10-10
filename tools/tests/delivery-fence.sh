#!/usr/bin/env bash
# B1.2 per-consumer fence proof. Disposable database only. Never a dev DSN.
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
roles=$(php tools/bin/db roles | php -r '$p=json_decode(stream_get_contents(STDIN),true); foreach ($p["roles"] as $r) if ($r["login"]) echo $r["role"],"\n";') || exit 2
for role in $roles; do
  var="EDUFY_DB_PASSWORD_${role^^}"
  [ -n "${!var:-}" ] || export "$var=$(php -r 'echo bin2hex(random_bytes(18));')"
done
php tools/bin/db provision
php tools/bin/db migrate school
php tools/bin/db migrate notifications
php tools/bin/db migrate files
php tools/tests/delivery-fence.php
exit $?
