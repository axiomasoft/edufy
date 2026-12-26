#!/usr/bin/env bash
# Owner transport disposable proof. Run inside the tools container next to profile "db".
# Never points at a dev database.
set -uo pipefail
cd "$(dirname "$0")/../.."
: "${TEST_RUN_ID:?TEST_RUN_ID required}"
export EDUFY_DB_HOST="${EDUFY_DB_HOST:-pgsql}"
export EDUFY_DB_PORT="${EDUFY_DB_PORT:-5432}"
export EDUFY_DB_ADMIN_USER="${EDUFY_DB_ADMIN_USER:-edufy_baseline}"
export EDUFY_DB_ADMIN_PASSWORD="${EDUFY_DB_ADMIN_PASSWORD:-disposable-baseline-only}"
export EDUFY_DB_DATABASE="edufy_transport_${TEST_RUN_ID//[^a-zA-Z0-9_]/_}"
export EDUFY_DB_DISPOSABLE=1
roles=$(php tools/bin/db roles | php -r '$p=json_decode(stream_get_contents(STDIN),true); foreach ($p["roles"] as $r) if ($r["login"]) echo $r["role"],"\n";') || exit 2
for role in $roles; do
  var="EDUFY_DB_PASSWORD_${role^^}"
  [ -n "${!var:-}" ] || export "$var=$(php -r 'echo bin2hex(random_bytes(18));')"
done
[ -n "${TENANT_QUEUE_SIGNING_KEY:-}" ] || export TENANT_QUEUE_SIGNING_KEY="$(php -r 'echo bin2hex(random_bytes(24));')"
php tools/bin/db provision
php tools/bin/db migrate notifications
php tools/bin/db migrate school
php tools/tests/outbox-transport.php
php_status=$?
# Worker takes one database job that names the outbox publication.
export DB_CONNECTION=pgsql DB_HOST="$EDUFY_DB_HOST" DB_PORT="$EDUFY_DB_PORT" DB_DATABASE="$EDUFY_DB_DATABASE"
export DB_USERNAME=school_runtime DB_PASSWORD="$EDUFY_DB_PASSWORD_SCHOOL_RUNTIME" DB_SCHEMA=school
export QUEUE_CONNECTION=database APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
php -r '
require "apps/school/vendor/autoload.php";
$app = require "apps/school/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Edufy\Outbox\Jobs\OutboxPublishedJob::dispatch("22222222-2222-7222-8222-222222222222");
echo "dispatched\n";
'
php apps/school/artisan queue:work --once --stop-when-empty --queue=school
worker=$?
left=$(php -r '$p=new PDO("pgsql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); echo (int)$p->query("select count(*) from jobs")->fetchColumn();')
echo "worker_exit=$worker jobs_left=$left"
[ "$php_status" = 0 ] && [ "$worker" = 0 ] && [ "$left" = 0 ]
exit $?
