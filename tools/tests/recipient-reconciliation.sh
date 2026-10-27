#!/usr/bin/env bash
# Focused SQL/CLI proof; run against this run's isolated PostgreSQL cluster, never dev.
set -euo pipefail
cd "$(dirname "$0")/../.."
: "${TEST_RUN_ID:?TEST_RUN_ID required}"
[[ "$TEST_RUN_ID" =~ ^[a-z][a-z0-9_]{0,31}$ ]] || exit 2
export EDUFY_DB_HOST="${EDUFY_DB_HOST:-pgsql}"
export EDUFY_DB_PORT="${EDUFY_DB_PORT:-5432}"
export EDUFY_DB_ADMIN_USER="${EDUFY_DB_ADMIN_USER:-edufy_baseline}"
export EDUFY_DB_ADMIN_PASSWORD="${EDUFY_DB_ADMIN_PASSWORD:-disposable-baseline-only}"
export EDUFY_DB_DATABASE="edufy_recipients_${TEST_RUN_ID}"
export EDUFY_DB_DISPOSABLE=1
roles=$(php tools/bin/db roles | php -r '$p=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR); foreach ($p["roles"] as $r) if ($r["login"]) echo $r["role"],"\n";')
for role in $roles; do
  var="EDUFY_DB_PASSWORD_${role^^}"
  export "$var=$(php -r 'echo bin2hex(random_bytes(18));')"
done
php tools/bin/db provision
php tools/tests/recipient-reconciliation.php
