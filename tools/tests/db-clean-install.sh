#!/usr/bin/env bash
# Owner-schema clean install of every owner schema with the LOGIN role model on a NEW disposable PostgreSQL 19 database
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
[ -n "${TENANT_QUEUE_SIGNING_KEY:-}" ] || export TENANT_QUEUE_SIGNING_KEY="$(php -r 'echo bin2hex(random_bytes(24));')"
[ "${QUEUE_CONNECTION:-}" != "sync" ] || export QUEUE_CONNECTION=database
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
php -r '$c=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); $f=array_values(array_filter($c["functions"],static fn($f)=>$f["schema"]==="integration" && $f["name"]==="reconcilerecipients")); exit(count($f)===1 && $f[0]["owner"]==="integration_owner" && $f[0]["args"]==="p_producer text, p_name text, p_version integer, p_recipients text[], p_apply boolean" ? 0 : 1);' "$out/catalog.json"
ok $? "C2 canonical reconciliation function exists with its technical owner"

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
[ "$rc" -ne 0 ] && grep -Fq 'ai_runtime is refused before partition DDL.' "$out/maintenance-as-runtime.log" &&
  as_runtime ai php -r '
    $pdo = new PDO("pgsql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"));
    $pdo->beginTransaction();
    try { $pdo->exec("CREATE TABLE ai.c8_runtime_probe PARTITION OF ai.ai_task_payloads FOR VALUES FROM (\x272100-01-01\x27) TO (\x272100-02-01\x27)"); }
    catch (PDOException $e) { exit($e->getCode() === "42501" ? 0 : 1); }
    exit(1);
  '; ok $? "C8 ai_runtime refused by maintenance command and denied partition DDL by PostgreSQL"
php tools/bin/db maintenance ai ai:ensure-partitions > "$out/maintenance-ai.log" 2>&1; ok $? "C8 ai:ensure-partitions via db maintenance (ai_maintenance)"

php tools/bin/db matrix --out="$out/matrix.json" > "$out/matrix.log" 2>&1; rc=$?; tail -1 "$out/matrix.log"; ok $rc "C7 privilege matrix under the real LOGINs"
matrix_neg() {
  local case_id=${4:-$2} expected_id=${5:-} expected_detail=${6:-}
  psql_admin "$1" > "$out/matrix-neg-$case_id-inject.log" 2>&1; local injected=$?
  php tools/bin/db matrix --out="$out/matrix-neg-$case_id.json" > "$out/matrix-neg-$case_id.log" 2>&1; local rc=$?
  php -r '$m=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); foreach ($m["misses"] as $x) if ($x["group"]===$argv[2] && ($argv[3]==="" || $x["id"]===$argv[3]) && ($argv[4]==="" || str_contains($x["detail"],$argv[4]))) exit(0); exit(1);' "$out/matrix-neg-$case_id.json" "$2" "$expected_id" "$expected_detail"; local hit=$?
  psql_admin "$3" > "$out/matrix-neg-$case_id-restore.log" 2>&1; local restored=$?
  [ "$injected" = 0 ] && [ "$rc" = 1 ] && [ "$hit" = 0 ] && [ "$restored" = 0 ]
}
matrix_neg 'GRANT USAGE ON SCHEMA identity TO school_runtime; GRANT SELECT ON identity.users TO school_runtime' foreign 'REVOKE SELECT ON identity.users FROM school_runtime'; ok $? "C7 matrix fails on a broad foreign grant"
matrix_neg 'GRANT school_owner TO school_runtime' membership 'REVOKE school_owner FROM school_runtime'; ok $? "C7 matrix fails on a runtime role membership"
matrix_neg 'GRANT USAGE ON SCHEMA school TO PUBLIC' public 'REVOKE USAGE ON SCHEMA school FROM PUBLIC'; ok $? "C7 matrix fails on a PUBLIC grant"

reconciliation_fn='integration.reconcilerecipients(text,text,integer,text[],boolean)'
matrix_neg "REVOKE EXECUTE ON FUNCTION $reconciliation_fn FROM school_maintenance" reconciliation \
  "GRANT EXECUTE ON FUNCTION $reconciliation_fn TO school_maintenance" reconciliation-required \
  'school_maintenance reconciliation execute=yes'; ok $? "C7 reconciliation requires the existing maintenance grant"
for role in school_runtime school_migrator ai_maintenance; do
  matrix_neg "GRANT EXECUTE ON FUNCTION $reconciliation_fn TO $role" foreign \
    "REVOKE EXECUTE ON FUNCTION $reconciliation_fn FROM $role" "reconciliation-$role" \
    "$role has no privilege outside ${role%_*}" 'integration.reconcilerecipients'
  ok $? "C7 canonical reconciliation grant to $role remains a foreign privilege"
done
matrix_neg "SET ROLE integration_owner; CREATE FUNCTION integration.reconcilerecipients(text) RETURNS text LANGUAGE sql AS 'SELECT \$1'; RESET ROLE; GRANT EXECUTE ON FUNCTION integration.reconcilerecipients(text) TO school_maintenance" foreign \
  'DROP FUNCTION integration.reconcilerecipients(text)' reconciliation-overload \
  'school_maintenance has no privilege outside school' 'integration.reconcilerecipients'; ok $? "C7 same-name overload is outside the maintenance exception"
matrix_neg "GRANT EXECUTE ON FUNCTION $reconciliation_fn TO PUBLIC" public \
  "REVOKE EXECUTE ON FUNCTION $reconciliation_fn FROM PUBLIC" reconciliation-public \
  'PUBLIC has no privilege on database/schemas/relations/functions' 'integration.reconcilerecipients'; ok $? "C7 canonical reconciliation EXECUTE to PUBLIC remains forbidden"
matrix_neg "ALTER FUNCTION $reconciliation_fn SECURITY INVOKER" reconciliation \
  "ALTER FUNCTION $reconciliation_fn SECURITY DEFINER" reconciliation-definer \
  "$reconciliation_fn exists with its isolated definer contract"; ok $? "C7 reconciliation requires SECURITY DEFINER"
matrix_neg "ALTER FUNCTION $reconciliation_fn SET search_path = pg_catalog, public" reconciliation \
  "ALTER FUNCTION $reconciliation_fn SET search_path = pg_catalog, pg_temp" reconciliation-search-path \
  "$reconciliation_fn exists with its isolated definer contract"; ok $? "C7 reconciliation requires exactly the trusted search path"
# With the canonical signature absent, its null OID must not mask a granted overload.
matrix_neg "ALTER FUNCTION $reconciliation_fn RENAME TO unclassified_object_probe; SET ROLE integration_owner; CREATE FUNCTION integration.reconcilerecipients(text) RETURNS text LANGUAGE sql AS 'SELECT \$1'; RESET ROLE; GRANT EXECUTE ON FUNCTION integration.reconcilerecipients(text) TO school_maintenance" reconciliation \
  'DROP FUNCTION integration.reconcilerecipients(text); ALTER FUNCTION integration.unclassified_object_probe(text,text,integer,text[],boolean) RENAME TO reconcilerecipients' reconciliation-missing \
  "$reconciliation_fn exists with its isolated definer contract"; ok $? "C7 reconciliation requires the canonical signature to exist"
php -r '$m=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); foreach ($m["misses"] as $x) if ($x["group"]==="foreign" && $x["id"]==="school_maintenance has no privilege outside school" && str_contains($x["detail"],"integration.reconcilerecipients")) exit(0); exit(1);' "$out/matrix-neg-reconciliation-missing.json"
ok $? "C7 absent canonical signature cannot hide a foreign overload grant"

as_runtime school php tools/tests/db-connection-hygiene.php school > "$out/hygiene.log" 2>&1; rc=$?; grep -c '^PASS' "$out/hygiene.log" | sed 's/^/  hygiene assertions passed: /'; ok $rc "C9 worker connection hygiene under school_runtime"

inject() {
  local case_id=${4:-$2} expected_object=${5:-}
  psql_admin "$1" > "$out/neg-$case_id-inject.log" 2>&1; local injected=$?
  php tools/bin/db catalog --out="$out/neg-$case_id-catalog.json" && php tools/bin/db verify --catalog="$out/neg-$case_id-catalog.json" --out="$out/neg-$case_id.json" > "$out/neg-$case_id.log" 2>&1; local rc=$?
  php -r '$v=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); foreach ($v["violations"] as $x) if ($x["rule"]===$argv[2] && ($argv[3]==="" || str_starts_with($x["object"],$argv[3]))) exit(0); exit(1);' "$out/neg-$case_id.json" "$2" "$expected_object"; local hit=$?
  psql_admin "$3" > "$out/neg-$case_id-restore.log" 2>&1; local restored=$?
  [ "$injected" = 0 ] && [ "$rc" = 1 ] && [ "$hit" = 0 ] && [ "$restored" = 0 ]
}
inject 'CREATE TABLE content.foreign_fk_probe (user_id uuid REFERENCES identity.users(id))' V3 'DROP TABLE content.foreign_fk_probe'; ok $? "C6 verify fails on a cross-schema FK (V3)"
inject 'CREATE TABLE public.stray_object_probe (id int)' V2 'DROP TABLE public.stray_object_probe'; ok $? "C6 verify fails on an object outside owner schemas (V2)"
inject 'CREATE TABLE school.unclassified_object_probe (id int)' V1 'DROP TABLE school.unclassified_object_probe'; ok $? "C6 verify fails on an unclassified object (V1)"
inject 'DROP TABLE platform.cache_locks' V5 'SET ROLE platform_owner; CREATE TABLE platform.cache_locks (key varchar(255) PRIMARY KEY, owner varchar(255) NOT NULL, expiration integer NOT NULL); RESET ROLE'; ok $? "C6 verify fails on a missing owner object (V5)"
inject "ALTER TABLE school.cache OWNER TO $EDUFY_DB_ADMIN_USER" V6 'ALTER TABLE school.cache OWNER TO school_owner'; ok $? "C6 verify fails on an object not owned by the schema owner (V6)"
inject "SET ROLE integration_owner; CREATE FUNCTION integration.unclassified_object_probe() RETURNS integer LANGUAGE sql AS 'SELECT 1'; RESET ROLE" V1 \
  'DROP FUNCTION integration.unclassified_object_probe()' reconciliation-unclassified 'integration.unclassified_object_probe('; ok $? "C6 correctly owned unclassified technical function still fails V1"
for mode in missing owner; do
  php -r '$c=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); $n=0; foreach ($c["functions"] as $i=>&$f) if ($f["schema"]==="integration" && $f["name"]==="reconcilerecipients") { $n++; if ($argv[3]==="missing") unset($c["functions"][$i]); else $f["owner"]=$argv[4]; } unset($f); if ($n!==1) exit(1); $c["functions"]=array_values($c["functions"]); file_put_contents($argv[2],json_encode($c,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));' \
    "$out/catalog.json" "$out/catalog-neg-reconciliation-$mode.json" "$mode" "$EDUFY_DB_ADMIN_USER"; generated=$?
  php tools/bin/db verify --catalog="$out/catalog-neg-reconciliation-$mode.json" --out="$out/neg-reconciliation-$mode.json" > "$out/neg-reconciliation-$mode.log" 2>&1; rc=$?
  rule=V5; [ "$mode" != owner ] || rule=V6
  php -r '$v=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR); foreach ($v["violations"] as $x) if ($x["rule"]===$argv[2] && ($argv[2]==="V5" ? $x["object"]==="integration.reconcilerecipients" : str_starts_with($x["object"],"integration.reconcilerecipients("))) exit(0); exit(1);' "$out/neg-reconciliation-$mode.json" "$rule"; hit=$?
  [ "$generated" = 0 ] && [ "$rc" = 1 ] && [ "$hit" = 0 ]; ok $? "C6 reconciliation catalog $mode fails $rule without editing the manifest"
done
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

as_runtime ai php tools/tests/carrier-scope.php > "$out/carrier-scope.log" 2>&1; rc=$?; [ "$rc" = 0 ] && grep -q '^carrier-scope: PASS ' "$out/carrier-scope.log"; ok $? "C11 real shared writer/relay/receiver preserve school and explicit platform scope"
psql_admin "DO \$scope\$ BEGIN IF (SELECT count(*) FROM integration.publications p JOIN integration.deliveries d ON d.event_id = p.event_id AND d.producer = p.producer WHERE p.name = 'aicore.scope_fixture_legacy' AND d.consumer_key = 'aicore.scope_fixture' AND NOT p.explicit_platform AND d.state = 'dead' AND d.disposition = 'quarantined' AND d.last_error = 'origin_scope_unavailable') <> 2 THEN RAISE EXCEPTION 'Expected two retained legacy origin quarantines'; END IF; END \$scope\$" > "$out/carrier-scope-quarantine.log" 2>&1; ok $? "C12 legacy ambiguous origins retained without ACK or provenance upgrade"

as_runtime ai php tools/tests/producer-identity.php > "$out/producer-identity.log" 2>&1; ok $? "C13 authenticated sender/name and consumer owner across all append ABIs"
psql_admin "UPDATE integration.publications SET publisher_role = NULL WHERE event_id = '01920000-0000-7000-8000-0000faceffff'" > "$out/producer-identity-legacy-prepare.log" 2>&1 \
  && as_runtime ai php tools/tests/producer-identity.php legacy > "$out/producer-identity-legacy.log" 2>&1; ok $? "C14 unauthenticated legacy publication cannot reach handler or ACK"
psql_admin "DO \$sender\$ BEGIN IF (SELECT count(*) FROM integration.publications p JOIN integration.deliveries d ON d.event_id = p.event_id AND d.producer = p.producer WHERE p.event_id = '01920000-0000-7000-8000-0000faceffff' AND p.publisher_role IS NULL AND d.state = 'dead' AND d.disposition = 'quarantined' AND d.last_error = 'producer_identity_unavailable') <> 1 THEN RAISE EXCEPTION 'Expected retained legacy publisher quarantine without provenance upgrade'; END IF; END \$sender\$" > "$out/producer-identity-legacy-quarantine.log" 2>&1; ok $? "C15 publisher quarantine retained; no duplicate provenance upgrade"

echo "db-clean-install: $pass passed, $fail failed ($EDUFY_DB_DATABASE)"
[ "$fail" = 0 ]
