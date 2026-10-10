#!/usr/bin/env bash
# A3.1/A3.2 clean install of every owner schema with the LOGIN role model on a NEW disposable PostgreSQL 16 database
# (run inside the tools container next to a disposable pgsql: docker/compose.tools.yaml profile "db", or the CI service).
# Never point it at a dev/prod database.
# Env: EDUFY_DB_HOST/PORT/ADMIN_USER/ADMIN_PASSWORD, TEST_RUN_ID; apps/*/vendor installed. LOGIN passwords
# (EDUFY_DB_PASSWORD_<ROLE>) are generated per run in memory when not given; they are never written to disk.
# Checks: C1 provision + migrate of every service (reverse order), C2 tools/bin/db verify (V1-V6), C3 school-local FKs,
# C4 re-migrating one service leaves every other schema byte-identical, C5 migrator isolation, C6 verify negatives,
# C7 privilege matrix under the real LOGINs (+ negatives: a broad grant / a membership make it fail),
# C8 maintenance DDL only with the maintenance credential, C9 worker connection hygiene under the runtime LOGIN,
# C10 (B1.1) transport catalog compiled + published idempotently, C12 transport flow under the real LOGINs, C11 (B1.1) owner-local audit partitions are maintenance DDL.
set -uo pipefail
cd "$(dirname "$0")/../.."
: "${TEST_RUN_ID:?TEST_RUN_ID required}"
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

as_role school_migrator 'CREATE TABLE identity.a31_probe (id int)'; [ $? -ne 0 ]; ok $? "C5 school_migrator cannot create in identity"
as_role school_migrator 'SELECT 1 FROM identity.users LIMIT 1'; [ $? -ne 0 ]; ok $? "C5 school_migrator cannot read identity.users"
as_role school_migrator 'CREATE TABLE public.a31_probe (id int)'; [ $? -ne 0 ]; ok $? "C5 school_migrator cannot create in public"

# C8 before the matrix: ai partitions — the runtime LOGIN is refused the DDL, the maintenance credential creates them
as_runtime ai php apps/ai/artisan ai:ensure-partitions > "$out/maintenance-as-runtime.log" 2>&1; rc=$?
[ $rc -ne 0 ] && grep -qiE 'permission denied|must be owner' "$out/maintenance-as-runtime.log"; ok $? "C8 ai:ensure-partitions as ai_runtime is denied by PostgreSQL"
php tools/bin/db maintenance ai ai:ensure-partitions > "$out/maintenance-ai.log" 2>&1; ok $? "C8 ai:ensure-partitions via db maintenance (ai_maintenance)"

# C10 (B1.1): the transport catalog (contracts/<owner>/events × service.json consumes.events × producer registries) is
# published by platform_maintenance before the matrix (its integration group checks the published recipients); a second
# publication of the same catalog is idempotent (same version).
php tools/bin/db transport-catalog --out="$out/transport-catalog.json" > "$out/transport-catalog.log" 2>&1; ok $? "C10 transport catalog compiles (0 errors)"
php tools/bin/db transport-publish > "$out/transport-publish.log" 2>&1; ok $? "C10 transport catalog published as platform_maintenance"
php tools/bin/db transport-publish > "$out/transport-republish.log" 2>&1 && [ "$(grep -o 'version [0-9]*' "$out/transport-publish.log")" = "$(grep -o 'version [0-9]*' "$out/transport-republish.log")" ]; ok $? "C10 re-publishing the same catalog keeps the version"
# C12 (B1.1): transport semantics under the real LOGINs (idempotent append, refusals, lease fencing, new/retired subscriber)
php tools/tests/transport-flow.php > "$out/transport-flow.log" 2>&1; rc=$?; tail -1 "$out/transport-flow.log"; ok $rc "C12 transport flow (append/claim/ack/retry/backfill/tombstone) under the real LOGINs"
# C11 (B1.1): monthly audit_log partitions of an owner-local carrier are DDL — refused to the runtime LOGIN, created by maintenance
as_runtime school php apps/school/artisan outbox:audit-partitions --months=4 > "$out/audit-partitions-as-runtime.log" 2>&1; rc=$?
[ $rc -ne 0 ] && grep -qiE 'permission denied|must be owner' "$out/audit-partitions-as-runtime.log"; ok $? "C11 outbox:audit-partitions as school_runtime is denied by PostgreSQL"
php tools/bin/db maintenance school outbox:audit-partitions --months=4 > "$out/audit-partitions-school.log" 2>&1; ok $? "C11 outbox:audit-partitions via db maintenance (school_maintenance)"

php tools/bin/db matrix --out="$out/matrix.json" > "$out/matrix.log" 2>&1; rc=$?; tail -1 "$out/matrix.log"; ok $rc "C7 privilege matrix under the real LOGINs"
matrix_neg() { psql_admin "$1"; php tools/bin/db matrix --out="$out/matrix-neg-$2.json" > /dev/null 2>&1; local rc=$?
  php -r '$m=json_decode(file_get_contents($argv[1]),true); foreach ($m["misses"] as $x) if ($x["group"]===$argv[2]) exit(0); exit(1);' "$out/matrix-neg-$2.json" "$2"; local hit=$?; psql_admin "$3"; [ $rc -ne 0 ] && [ $hit = 0 ]; }
matrix_neg 'GRANT USAGE ON SCHEMA identity TO school_runtime; GRANT SELECT ON identity.users TO school_runtime' foreign 'REVOKE SELECT ON identity.users FROM school_runtime; REVOKE USAGE ON SCHEMA identity FROM school_runtime'; ok $? "C7 matrix fails on a broad foreign grant"
matrix_neg 'GRANT school_owner TO school_runtime' membership 'REVOKE school_owner FROM school_runtime'; ok $? "C7 matrix fails on a runtime role membership"
matrix_neg 'GRANT SELECT ON integration.int_events TO school_runtime' foreign 'REVOKE SELECT ON integration.int_events FROM school_runtime'; ok $? "C7 matrix fails on a table grant in the technical schema integration (B1.1)"
matrix_neg 'GRANT USAGE ON SCHEMA school TO PUBLIC' public 'REVOKE USAGE ON SCHEMA school FROM PUBLIC'; ok $? "C7 matrix fails on a PUBLIC grant"

as_runtime school php tools/tests/db-connection-hygiene.php school > "$out/hygiene.log" 2>&1; rc=$?; grep -c '^PASS' "$out/hygiene.log" | sed 's/^/  hygiene assertions passed: /'; ok $rc "C9 worker connection hygiene under school_runtime"

inject() { psql_admin "$1"; php tools/bin/db catalog --out="$out/neg.json" && php tools/bin/db verify --catalog="$out/neg.json" --out="$out/neg-$2.json" > /dev/null; local rc=$?
  php -r '$v=json_decode(file_get_contents($argv[1]),true); exit(isset($v["violations_by_rule"][$argv[2]])?0:1);' "$out/neg-$2.json" "$2"; local hit=$?; psql_admin "$3"; [ $rc -ne 0 ] && [ $hit = 0 ]; }
inject 'CREATE TABLE content.a31_neg_fk (user_id uuid REFERENCES identity.users(id))' V3 'DROP TABLE content.a31_neg_fk'; ok $? "C6 verify fails on a cross-schema FK (V3)"
inject 'CREATE TABLE public.a31_neg_stray (id int)' V2 'DROP TABLE public.a31_neg_stray'; ok $? "C6 verify fails on an object outside owner schemas (V2)"
inject 'CREATE TABLE school.a31_neg_unclassified (id int)' V1 'DROP TABLE school.a31_neg_unclassified'; ok $? "C6 verify fails on an unclassified object (V1)"
inject 'DROP TABLE platform.cache_locks' V5 'SET ROLE platform_owner; CREATE TABLE platform.cache_locks (key varchar(255) PRIMARY KEY, owner varchar(255) NOT NULL, expiration integer NOT NULL); RESET ROLE'; ok $? "C6 verify fails on a missing owner object (V5)"
inject "ALTER TABLE school.cache OWNER TO $EDUFY_DB_ADMIN_USER" V6 'ALTER TABLE school.cache OWNER TO school_owner'; ok $? "C6 verify fails on an object not owned by the schema owner (V6)"
php tools/bin/db grants platform > /dev/null && php tools/bin/db grants school > /dev/null && php tools/bin/db catalog --out="$out/catalog-final.json" && php tools/bin/db verify --catalog="$out/catalog-final.json" > /dev/null \
  && php tools/bin/db matrix --out="$out/matrix-final.json" > /dev/null; ok $? "C6/C7 catalog and matrix clean again after negatives"

echo "db-clean-install: $pass passed, $fail failed ($EDUFY_DB_DATABASE)"
[ "$fail" = 0 ]
