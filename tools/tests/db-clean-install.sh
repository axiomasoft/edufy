#!/usr/bin/env bash
# Owner-schema clean install of every owner schema with the LOGIN role model on a NEW disposable PostgreSQL 16 database
# (run inside the tools container next to a disposable pgsql: docker/compose.tools.yaml profile "db", or the CI service).
# Never point it at a dev/prod database.
# Env: EDUFY_DB_HOST/PORT/ADMIN_USER/ADMIN_PASSWORD, TEST_RUN_ID; apps/*/vendor installed. LOGIN passwords
# (EDUFY_DB_PASSWORD_<ROLE>) are generated per run in memory when not given; they are never written to disk.
# Checks: C1 provision + migrate of every service (reverse order), C2 tools/bin/db verify (V1-V6), C3 school-local FKs,
# C4 re-migrating one service leaves every other schema byte-identical, C5 migrator isolation, C6 verify negatives,
# C7 privilege matrix under the real LOGINs (+ negatives: a broad grant / a membership make it fail),
# C8 maintenance DDL only with the maintenance credential, C9 worker connection hygiene under the runtime LOGIN,
# C10 (rollback custody) every down() works: migrate:reset of DB_ROLLBACK_SERVICES (default all) empties the schema and re-migrating
# reproduces the same catalog.
set -uo pipefail
cd "$(dirname "$0")/../.."
: "${TEST_RUN_ID:?TEST_RUN_ID required}"
[[ "$TEST_RUN_ID" =~ ^[a-z][a-z0-9_]{0,31}$ ]] || { echo 'db-clean-install: invalid TEST_RUN_ID'; exit 2; }
export EDUFY_DB_DATABASE="edufy_clean_${TEST_RUN_ID//[^a-z0-9_]/_}" EDUFY_DB_DISPOSABLE=1
out=${DB_TEST_OUT:-storage/hybrid/db-clean-install/$TEST_RUN_ID}; mkdir -p "$out"
pass=0; fail=0
ok() { if [ "$1" = 0 ]; then pass=$((pass+1)); echo "PASS $2"; else fail=$((fail+1)); echo "FAIL $2"; fi; }
roles=$(php tools/bin/db roles | php -r '$p=json_decode(stream_get_contents(STDIN),true); foreach ($p["roles"] as $r) if ($r["login"]) echo $r["role"],"\n";') && [ -n "$roles" ] || { echo "db-clean-install: tools/bin/db roles failed"; exit 2; }
for role in $roles; do
  var="EDUFY_DB_PASSWORD_${role^^}"; [ -n "${!var:-}" ] || export "$var=$(php -r 'echo bin2hex(random_bytes(18));')"
done
pdo_exec() { php -r '$p=new PDO("pgsql:host=".getenv("EDUFY_DB_HOST").";port=".(getenv("EDUFY_DB_PORT")?:5432).";dbname=".getenv("EDUFY_DB_DATABASE"),$argv[1],getenv($argv[2]));$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$p->exec($argv[3]);' "$@"; }
psql_admin() { pdo_exec "$EDUFY_DB_ADMIN_USER" EDUFY_DB_ADMIN_PASSWORD "$1"; }
as_role() { pdo_exec "$1" "EDUFY_DB_PASSWORD_${1^^}" "$2" 2>/dev/null; }
# as_runtime <schema> <cmd...>: run a command as the schema's runtime LOGIN (credential only in the child environment)
as_runtime() { local schema=$1 var="EDUFY_DB_PASSWORD_${1^^}_RUNTIME"; shift
  ( export DB_CONNECTION=pgsql DB_HOST="$EDUFY_DB_HOST" DB_PORT="${EDUFY_DB_PORT:-5432}" DB_DATABASE="$EDUFY_DB_DATABASE" \
      DB_USERNAME="${schema}_runtime" DB_PASSWORD="${!var}" DB_SCHEMA="$schema"
    unset EDUFY_DB_ADMIN_USER EDUFY_DB_ADMIN_PASSWORD $(compgen -v EDUFY_DB_PASSWORD_); "$@" ); }
services=$(php -r 'foreach (glob("apps/*/service.json") as $f) { $j=json_decode(file_get_contents($f),true); if (($j["db"]["schema"]??null)!==null) echo $j["id"],"\n"; }' | sort -r)

php tools/bin/db provision > "$out/provision.log" 2>&1; ok $? "C1 provision $EDUFY_DB_DATABASE (roles, schemas, default privileges)"
psql_admin "COMMENT ON DATABASE \"$EDUFY_DB_DATABASE\" IS 'edufy-test-run:$TEST_RUN_ID'"; ok $? "C1 mark run-owned database"
for s in $services; do php tools/bin/db migrate "$s" > "$out/migrate-$s.log" 2>&1; ok $? "C1 migrate $s as its migrator"; done
php tools/bin/db catalog --out="$out/catalog.json" && php tools/bin/db verify --catalog="$out/catalog.json" --out="$out/verify.json"; ok $? "C2 verify catalog (V1-V6)"

php -r '$c=json_decode(file_get_contents($argv[1]),true); $n=0; foreach ($c["foreign_keys"] as $k) { if ($k["schema"]==="school" && $k["ref_schema"]==="school" && $k["table"]==="idt_school_enrollments" && $k["ref_table"]==="org_schools") $n++; } exit($n>0?0:1);' "$out/catalog.json"
ok $? "C3 school-local FK Contingent idt_school_enrollments -> SchoolOrg org_schools kept"

schemas=$(php -r 'foreach (glob("apps/*/service.json") as $f) { $j=json_decode(file_get_contents($f),true); if (($j["db"]["schema"]??null)!==null) echo $j["db"]["schema"]," "; }')
php tools/bin/db digest $schemas > "$out/digest-before.txt"
php tools/bin/db reset school > "$out/reset-school.log" 2>&1 && php tools/bin/db migrate school > "$out/remigrate-school.log" 2>&1; ok $? "C4 reset + re-migrate school"
php tools/bin/db digest $schemas > "$out/digest-after.txt"
diff <(grep -v '^school ' "$out/digest-before.txt") <(grep -v '^school ' "$out/digest-after.txt") > /dev/null; ok $? "C4 other schemas unchanged by school migrate"
diff <(grep '^school ' "$out/digest-before.txt") <(grep '^school ' "$out/digest-after.txt") > /dev/null; ok $? "C4 school re-install reproduces the same catalog"

as_role school_migrator 'CREATE TABLE identity.catalog_probe (id int)'; [ $? -ne 0 ]; ok $? "C5 school_migrator cannot create in identity"
as_role school_migrator 'SELECT 1 FROM identity.users LIMIT 1'; [ $? -ne 0 ]; ok $? "C5 school_migrator cannot read identity.users"
as_role school_migrator 'CREATE TABLE public.catalog_probe (id int)'; [ $? -ne 0 ]; ok $? "C5 school_migrator cannot create in public"

# C8 before the matrix: ai partitions — the runtime LOGIN is refused the DDL, the maintenance credential creates them
as_runtime ai php apps/ai/artisan ai:ensure-partitions > "$out/maintenance-as-runtime.log" 2>&1; rc=$?
[ $rc -ne 0 ] && grep -qiE 'permission denied|must be owner' "$out/maintenance-as-runtime.log"; ok $? "C8 ai:ensure-partitions as ai_runtime is denied by PostgreSQL"
php tools/bin/db maintenance ai ai:ensure-partitions > "$out/maintenance-ai.log" 2>&1; ok $? "C8 ai:ensure-partitions via db maintenance (ai_maintenance)"

php tools/bin/db matrix --out="$out/matrix.json" > "$out/matrix.log" 2>&1; rc=$?; tail -1 "$out/matrix.log"; ok $rc "C7 privilege matrix under the real LOGINs"
matrix_neg() { psql_admin "$1"; php tools/bin/db matrix --out="$out/matrix-neg-$2.json" > /dev/null 2>&1; local rc=$?
  php -r '$m=json_decode(file_get_contents($argv[1]),true); foreach ($m["misses"] as $x) if ($x["group"]===$argv[2]) exit(0); exit(1);' "$out/matrix-neg-$2.json" "$2"; local hit=$?; psql_admin "$3"; [ $rc -ne 0 ] && [ $hit = 0 ]; }
matrix_neg 'GRANT USAGE ON SCHEMA identity TO school_runtime; GRANT SELECT ON identity.users TO school_runtime' foreign 'REVOKE SELECT ON identity.users FROM school_runtime'; ok $? "C7 matrix fails on a broad foreign grant"
matrix_neg 'GRANT school_owner TO school_runtime' membership 'REVOKE school_owner FROM school_runtime'; ok $? "C7 matrix fails on a runtime role membership"
matrix_neg 'GRANT USAGE ON SCHEMA school TO PUBLIC' public 'REVOKE USAGE ON SCHEMA school FROM PUBLIC'; ok $? "C7 matrix fails on a PUBLIC grant"

as_runtime school php tools/tests/db-connection-hygiene.php school > "$out/hygiene.log" 2>&1; rc=$?; grep -c '^PASS' "$out/hygiene.log" | sed 's/^/  hygiene assertions passed: /'; ok $rc "C9 worker connection hygiene under school_runtime"

inject() { psql_admin "$1"; php tools/bin/db catalog --out="$out/neg.json" && php tools/bin/db verify --catalog="$out/neg.json" --out="$out/neg-$2.json" > /dev/null; local rc=$?
  php -r '$v=json_decode(file_get_contents($argv[1]),true); exit(isset($v["violations_by_rule"][$argv[2]])?0:1);' "$out/neg-$2.json" "$2"; local hit=$?; psql_admin "$3"; [ $rc -ne 0 ] && [ $hit = 0 ]; }
inject 'CREATE TABLE content.foreign_fk_probe (user_id uuid REFERENCES identity.users(id))' V3 'DROP TABLE content.foreign_fk_probe'; ok $? "C6 verify fails on a cross-schema FK (V3)"
inject 'CREATE TABLE public.stray_object_probe (id int)' V2 'DROP TABLE public.stray_object_probe'; ok $? "C6 verify fails on an object outside owner schemas (V2)"
inject 'CREATE TABLE school.unclassified_object_probe (id int)' V1 'DROP TABLE school.unclassified_object_probe'; ok $? "C6 verify fails on an unclassified object (V1)"
inject 'DROP TABLE platform.cache_locks' V5 'SET ROLE platform_owner; CREATE TABLE platform.cache_locks (key varchar(255) PRIMARY KEY, owner varchar(255) NOT NULL, expiration integer NOT NULL); RESET ROLE'; ok $? "C6 verify fails on a missing owner object (V5)"
inject "ALTER TABLE school.cache OWNER TO $EDUFY_DB_ADMIN_USER" V6 'ALTER TABLE school.cache OWNER TO school_owner'; ok $? "C6 verify fails on an object not owned by the schema owner (V6)"
php tools/bin/db grants platform > /dev/null && php tools/bin/db grants school > /dev/null && php tools/bin/db catalog --out="$out/catalog-final.json" && php tools/bin/db verify --catalog="$out/catalog-final.json" > /dev/null \
  && php tools/bin/db matrix --out="$out/matrix-final.json" > /dev/null; ok $? "C6/C7 catalog and matrix clean again after negatives"

schema_tables() { php -r '$p=new PDO("pgsql:host=".getenv("EDUFY_DB_HOST").";port=".(getenv("EDUFY_DB_PORT")?:5432).";dbname=".getenv("EDUFY_DB_DATABASE"),getenv("EDUFY_DB_ADMIN_USER"),getenv("EDUFY_DB_ADMIN_PASSWORD")); $s=$p->prepare("SELECT count(*) FROM pg_tables WHERE schemaname = ? AND tablename <> ?"); $s->execute([$argv[1], "migrations"]); echo $s->fetchColumn();' "$1"; }
for s in ${DB_ROLLBACK_SERVICES:-$services}; do
  schema=$(php -r '$j=json_decode(file_get_contents("apps/".$argv[1]."/service.json"),true); echo $j["db"]["schema"] ?? "";' "$s"); [ -n "$schema" ] || continue
  php tools/bin/db digest "$schema" > "$out/digest-rb-before-$s.txt"
  php tools/bin/db maintenance "$s" migrate:reset --force --no-interaction > "$out/reset-$s.log" 2>&1; rc=$?
  left=$(schema_tables "$schema"); [ "$rc" = 0 ] && [ "$left" = 0 ]; ok $? "C10 $s: every down() runs, migrate:reset leaves no table in $schema (exit $rc, left $left)"
  # ai partitions are maintenance DDL (C8), not migrations: recreate them as before the reset.
  php tools/bin/db migrate "$s" > "$out/remigrate-rb-$s.log" 2>&1 \
    && { [ "$s" != ai ] || php tools/bin/db maintenance ai ai:ensure-partitions >> "$out/remigrate-rb-$s.log" 2>&1; } && php tools/bin/db digest "$schema" > "$out/digest-rb-after-$s.txt" \
    && diff "$out/digest-rb-before-$s.txt" "$out/digest-rb-after-$s.txt" > /dev/null; ok $? "C10 $s: re-migrate after reset reproduces the catalog"
done

as_runtime ai php tools/tests/carrier-scope.php > "$out/carrier-scope.log" 2>&1; ok $? "C11 real shared writer/relay/receiver preserve school and explicit platform scope"
psql_admin "DO \$scope\$ BEGIN IF (SELECT count(*) FROM integration.publications p JOIN integration.deliveries d ON d.event_id = p.event_id AND d.producer = p.producer WHERE p.name = 'aicore.scope_fixture_legacy' AND d.consumer_key = 'aicore.scope_fixture' AND NOT p.explicit_platform AND d.state = 'dead' AND d.disposition = 'quarantined' AND d.last_error = 'origin_scope_unavailable') <> 2 THEN RAISE EXCEPTION 'Expected two retained legacy origin quarantines'; END IF; END \$scope\$" > "$out/carrier-scope-quarantine.log" 2>&1; ok $? "C12 legacy ambiguous origins retained without ACK or provenance upgrade"

as_runtime ai php tools/tests/producer-identity.php > "$out/producer-identity.log" 2>&1; ok $? "C13 authenticated sender/name and consumer owner across all append ABIs"
psql_admin "UPDATE integration.publications SET publisher_role = NULL WHERE event_id = '01920000-0000-7000-8000-0000faceffff'" > "$out/producer-identity-legacy-prepare.log" 2>&1 \
  && as_runtime ai php tools/tests/producer-identity.php legacy > "$out/producer-identity-legacy.log" 2>&1; ok $? "C14 unauthenticated legacy publication cannot reach handler or ACK"
psql_admin "DO \$sender\$ BEGIN IF (SELECT count(*) FROM integration.publications p JOIN integration.deliveries d ON d.event_id = p.event_id AND d.producer = p.producer WHERE p.event_id = '01920000-0000-7000-8000-0000faceffff' AND p.publisher_role IS NULL AND d.state = 'dead' AND d.disposition = 'quarantined' AND d.last_error = 'producer_identity_unavailable') <> 1 THEN RAISE EXCEPTION 'Expected retained legacy publisher quarantine without provenance upgrade'; END IF; END \$sender\$" > "$out/producer-identity-legacy-quarantine.log" 2>&1; ok $? "C15 publisher quarantine retained; no duplicate provenance upgrade"

echo "db-clean-install: $pass passed, $fail failed ($EDUFY_DB_DATABASE)"
[ "$fail" = 0 ]
