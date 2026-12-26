#!/usr/bin/env bash
# Real installer, owner HTTP endpoints and Platform audit delivery on freshly migrated PG19 schemas.
# Requires current app vendors, Docker Compose, psql, OpenSSL, socat, rg and PHP with pdo_pgsql.
set -euo pipefail
cd "$(dirname "$0")/../.."
repo=$PWD
php=$(command -v "${PHP_BIN:-php}")
work=$(mktemp -d /tmp/edufy-install-XXXXXXXX)
container=''
servers=()
cleanup() {
    for pid in "${servers[@]}"; do kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; done
    [[ -z "$container" ]] || docker stop --time 1 "$container" >/dev/null
    rm -rf -- "$work"
}
trap cleanup EXIT
for key in $(compgen -e); do
    case "$key" in APP_*|DB_*|PG*|EDUFY_*|SCHOOL_*|IDENTITY_*|GOVERNMENT_*) unset "$key";; esac
done
export APP_ENV=production CACHE_STORE=array SESSION_DRIVER=array LOG_CHANNEL=stderr
[ -n "${TENANT_QUEUE_SIGNING_KEY:-}" ] || export TENANT_QUEUE_SIGNING_KEY="$(php -r 'echo bin2hex(random_bytes(24));')"
export EDUFY_SECRETS_DIR="$work/secrets" EDUFY_SECRET_MODE=files EDUFY_DB_HOST=127.0.0.1
export EDUFY_DB_ADMIN_USER=fixture_admin EDUFY_DB_DATABASE=bootstrap_fixture
export EDUFY_WIRE_CONTRACTS="$repo/contracts"
"$php" tools/bin/secrets init >/dev/null
pg_image=$(EDUFY_TOOLS_UID=$(id -u) EDUFY_TOOLS_GID=$(id -g) docker compose -f docker/compose.tools.yaml --profile db config --images pgsql)
[[ $pg_image =~ @sha256:[0-9a-f]{64}$ ]] || { echo 'Tools PostgreSQL image requires a pinned digest' >&2; exit 1; }
container=$(docker run --rm -d --tmpfs /var/lib/postgresql -p 127.0.0.1::5432 \
    -e POSTGRES_USER=fixture_admin -e POSTGRES_PASSWORD_FILE=/run/secrets/password \
    --mount "type=bind,source=$EDUFY_SECRETS_DIR/pgsql/POSTGRES_PASSWORD,target=/run/secrets/password,readonly" "$pg_image")
EDUFY_DB_PORT=$(docker port "$container" 5432/tcp | cut -d: -f2)
export EDUFY_DB_PORT
sql() {
    PGHOST=127.0.0.1 PGPORT="$EDUFY_DB_PORT" PGUSER=fixture_admin PGPASSWORD="$(cat "$EDUFY_SECRETS_DIR/pgsql/POSTGRES_PASSWORD")" \
        PGDATABASE="${2:-bootstrap_fixture}" psql -XAtq -v ON_ERROR_STOP=1 -c "$1"
}
for _ in {1..100}; do if sql 'SELECT 1' postgres >/dev/null 2>&1; then break; fi; sleep 0.2; done
version=$(sql 'SHOW server_version_num' postgres)
[[ $version == 19* ]]
"$php" tools/bin/db provision >/dev/null
for owner in identity government school platform; do
    "$php" tools/bin/db migrate "$owner" >"$work/migrate.log" || { tail -30 "$work/migrate.log" >&2; exit 1; }
    cat > "$work/$owner" <<'RUN'
#!/usr/bin/env bash
set -eu
owner=${0##*/}
export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="$EDUFY_DB_PORT" DB_DATABASE="$EDUFY_DB_DATABASE"
export DB_USERNAME="${owner}_runtime" DB_SCHEMA="$owner"
DB_PASSWORD=$(cat "$EDUFY_SECRETS_DIR/$owner/DB_PASSWORD")
APP_KEY=$(cat "$EDUFY_SECRETS_DIR/$owner/APP_KEY")
export APP_KEY DB_PASSWORD
unset EDUFY_DB_ADMIN_USER EDUFY_SECRETS_DIR EDUFY_SECRET_MODE
if [[ $1 == --http ]]; then
    exec "$fixture_php" -S 127.0.0.1:0 -t "$fixture_repo/apps/$owner/public"
fi
exec "$fixture_php" -d "curl.cainfo=$fixture_ca" -d "openssl.cafile=$fixture_ca" "$fixture_repo/apps/$owner/artisan" "$@"
RUN
    chmod 0700 "$work/$owner"
done
export fixture_php="$php" fixture_repo="$repo" fixture_ca="$work/cert.pem"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=127.0.0.1 -addext subjectAltName=IP:127.0.0.1 \
    -keyout "$work/key.pem" -out "$fixture_ca" >/dev/null 2>&1
export EDUFY_IDENTITY_ARTISAN="$work/identity" EDUFY_SCHOOL_ARTISAN="$work/school"
printf 'PostgreSQL %s, four migrated schemas, separate runtime logins\n' "$version"
"$work/government" db:seed '--class=Government\Database\Seeders\TerritoryReferenceSeeder' --force --no-interaction
for owner in government identity; do
    token=$(openssl rand -hex 32)
    digest=$(printf %s "$token" | sha256sum | cut -d' ' -f1)
    export "SCHOOL_${owner^^}_CREDENTIAL=$token"
    env -u SCHOOL_GOVERNMENT_CREDENTIAL -u SCHOOL_IDENTITY_CREDENTIAL "${owner^^}_SCHOOL_CREDENTIAL_SHA256=$digest" "$work/$owner" --http >"$work/$owner.log" 2>&1 &
    servers+=("$!")
    for _ in {1..100}; do if rg -q 'http://127\.0\.0\.1:' "$work/$owner.log"; then break; fi; sleep .05; done
    url=$(rg -o 'http://127\.0\.0\.1:[0-9]+' "$work/$owner.log" | head -1)
    socat -d -d "OPENSSL-LISTEN:0,bind=127.0.0.1,fork,cert=$fixture_ca,key=$work/key.pem,verify=0" \
        "TCP4:${url#http://}" >"$work/$owner-tls.log" 2>&1 &
    servers+=("$!")
    for _ in {1..100}; do if rg -q 'listening on AF=2' "$work/$owner-tls.log"; then break; fi; sleep .05; done
    address=$(rg -o '127\.0\.0\.1:[0-9]+' "$work/$owner-tls.log" | head -1)
    export "SCHOOL_${owner^^}_URL=https://$address"
done
(umask 077; openssl rand -hex 32 >"$work/credential")
state="$work/state"
install=(tools/bin/install --admin-email=admin@example.invalid "--credential-file=$work/credential"
    --country=RU --region=RU-MOW --school-key=integration-school '--school-name=Integration School' "--state=$state")
counts() {
    sql "SELECT (SELECT count(*) FROM identity.users WHERE is_platform_admin),
        (SELECT count(*) FROM school.org_schools), (SELECT count(*) FROM school.carrier_audit WHERE action = 'admin.school.create'),
        (SELECT count(*) FROM school.carrier_outbox WHERE payload->>'action' = 'admin.school.create')"
}
for owner in government identity; do
    if env "SCHOOL_${owner^^}_CREDENTIAL=$(openssl rand -hex 32)" "${install[@]}" >"$work/failure" 2>&1; then exit 1; fi
    rg -q '^admin_id=[a-f0-9-]{36}$' "$state"
    rg -qx 'school_id=' "$state"
    rg -qF '[401]: POST /internal/v1/' "$work/$owner.log"
    [[ $(counts) == '1|0|0|0' ]]
    printf 'Invalid %s credential left zero schools, school audits and school outbox rows\n' "$owner"
done
admin_id=$(sed -n 's/^admin_id=//p' "$state")
if "$work/school" school:onboard --actor-id="$admin_id" --country=RU --region=RU-ZZ --school-key=missing-region \
    >"$work/failure" 2>&1; then exit 1; fi
rg -qF 'Country and region must be an active reference pair.' "$work/failure"
if "$work/school" school:onboard --actor-id=bbbbbbbb-bbbb-4bbb-abbb-bbbbbbbbbbbb --country=RU --region=RU-MOW \
    --school-key=unauthorized-creation >"$work/failure" 2>&1; then exit 1; fi
rg -qF 'The actor cannot create a school.' "$work/failure"
[[ $(counts) == '1|0|0|0' ]]
echo 'Unknown territory and unauthorized actor were refused before any school writes'
if APP_ENV=testing "${install[@]}" --fail-after=school >"$work/failure" 2>&1; then exit 1; fi
if ! rg -qF 'Injected fault after school.' "$work/failure"; then
    cat "$work/failure" >&2
    for owner in government identity; do rg '\[[45][0-9]{2}\]|Exception|ERROR' "$work/$owner.log" | head -4 >&2 || true; done
    exit 1
fi
[[ $(counts) == '1|0|0|0' ]]
echo 'Injected exception rolled back school, audit and outbox'
# Independently checkpointed installers can target the same stable school key.
"${install[@]}" "--state=$work/parallel" >"$work/parallel.log" 2>&1 &
other=$!
"${install[@]}"
if ! wait "$other"; then cat "$work/parallel.log" >&2; exit 1; fi
cmp "$state" "$work/parallel"
rg -qF '[200]: POST /internal/v1/territories/read' "$work/government.log"
rg -qF '[200]: POST /internal/v1/global-grants/evaluate' "$work/identity.log"
original=$(cat "$state")
[[ $(counts) == '1|1|1|1' && $(stat -c %a "$state") == 600 ]]
for mode in resume restart; do
    args=()
    if [[ $mode == restart ]]; then args+=(--restart); fi
    "${install[@]}" "${args[@]}"
    [[ $(cat "$state") == "$original" && $(counts) == '1|1|1|1' ]]
done
echo 'Concurrent creation, resume and restart returned the same IDs with one admin, school, school audit and outbox row'
"$work/school" --http >"$work/school-http.log" 2>&1 &
servers+=("$!")
for _ in {1..100}; do if rg -q 'Development Server' "$work/school-http.log"; then break; fi; sleep .05; done
school_url=$(rg -o 'http://127\.0\.0\.1:[0-9]+' "$work/school-http.log" | head -1)
check_readiness() {
    local status
    status=$(curl --silent --show-error --output "$work/readiness.json" --write-out '%{http_code}' "$school_url/ready")
    [[ $status == "$1" ]]
    "$php" -r '$result=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
        exit($result["checks"][$argv[2]]["status"] === $argv[3] ? 0 : 1);' "$work/readiness.json" "$2" "$3"
}
sql "UPDATE school.carrier_outbox SET occurred_at = now() - interval '10 minutes' WHERE name = 'schoolorg.school.creation_audited'"
check_readiness 503 outbox_age fail
QUEUE_CONNECTION=sync "$work/school" edufy:outbox:sweep
[[ $(sql "SELECT count(*) FROM school.carrier_outbox o
    JOIN school.carrier_audit a ON a.id = (o.payload->>'audit_id')::bigint
    JOIN integration.publications p ON p.event_id = o.id
    JOIN integration.deliveries d ON d.event_id = p.event_id AND d.producer = p.producer
    WHERE o.name = 'schoolorg.school.creation_audited' AND p.name = o.name AND o.relayed_at IS NOT NULL
      AND a.action = 'admin.school.create' AND a.school_id = p.school_id
      AND p.publisher_role = 'school_runtime' AND p.producer = 'schoolorg'
      AND d.consumer_key = 'platform.audit.project' AND d.state = 'pending'") == 1 ]]
echo 'School published its committed creation audit under its authenticated producer identity'
for pass in 1 2; do
    QUEUE_CONNECTION=sync "$work/platform" relay:sweep
    [[ $(sql "SELECT count(*) FROM integration.publications p
        JOIN integration.deliveries d ON d.event_id = p.event_id AND d.producer = p.producer
        JOIN platform.audit_projection a ON a.event_id = p.event_id
        WHERE p.name = 'schoolorg.school.creation_audited' AND d.consumer_key = 'platform.audit.project'
          AND d.state = 'completed' AND a.producer = 'school' AND a.action = p.payload->>'action'
          AND a.scope_type = 'region' AND a.scope_id::text = p.payload->>'scope_id' AND a.payload = p.payload") == 1 ]]
done
echo 'Platform completed delivery with one matching audit projection across repeated sweeps'
check_readiness 200 outbox_age ok
sql "INSERT INTO school.carrier_outbox (id, name, schema_version, owner_module, actor_type, payload, occurred_at, status, relayed_at, next_attempt_at)
    VALUES (gen_random_uuid(), 'fixture.dead.audit', 1, 'fixture', 'system', '{}'::jsonb, now(), 'dead', now(), now())"
check_readiness 503 outbox_dead fail
echo 'Readiness detects overdue local work and dead letters, and clears after real owner handoff'
