#!/usr/bin/env bash
# A3.1 clean install of every owner schema on a NEW disposable PostgreSQL 16 database (run inside the tools container
# next to a disposable pgsql: docker/compose.tools.yaml profile "db"). Never point it at a dev/prod database.
# Env: EDUFY_DB_HOST/PORT/ADMIN_USER/ADMIN_PASSWORD, EDUFY_DB_MIGRATOR_PASSWORD, TEST_RUN_ID; apps/*/vendor installed.
# Checks: C1 provision + migrate of every service (reverse order: no cross-service install order), C2 tools/bin/db verify
# (V1-V5: catalog vs data-ownership, nothing outside owner schemas, zero cross-schema FKs), C3 school-local FKs kept,
# C4 resetting + re-migrating one service leaves every other schema byte-identical (catalog digests), C5 a migrator
# cannot create in / read from another schema, C6 verify really fails on injected V1/V2/V3 violations.
set -uo pipefail
cd "$(dirname "$0")/../.."
: "${TEST_RUN_ID:?TEST_RUN_ID required}"
export EDUFY_DB_DATABASE="edufy_clean_${TEST_RUN_ID//[^a-z0-9_]/_}" EDUFY_DB_DISPOSABLE=1
out=${DB_TEST_OUT:-storage/hybrid/db-clean-install/$TEST_RUN_ID}; mkdir -p "$out"
pass=0; fail=0
ok() { if [ "$1" = 0 ]; then pass=$((pass+1)); echo "PASS $2"; else fail=$((fail+1)); echo "FAIL $2"; fi; }
psql_admin() { php -r '$p=new PDO("pgsql:host=".getenv("EDUFY_DB_HOST").";port=".(getenv("EDUFY_DB_PORT")?:5432).";dbname=".getenv("EDUFY_DB_DATABASE"),getenv("EDUFY_DB_ADMIN_USER"),getenv("EDUFY_DB_ADMIN_PASSWORD"));$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$p->exec($argv[1]);' "$1"; }
as_role() { php -r '$p=new PDO("pgsql:host=".getenv("EDUFY_DB_HOST").";port=".(getenv("EDUFY_DB_PORT")?:5432).";dbname=".getenv("EDUFY_DB_DATABASE"),$argv[1],getenv("EDUFY_DB_MIGRATOR_PASSWORD"));$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$p->exec($argv[2]);' "$1" "$2" 2>/dev/null; }
services=$(php -r 'foreach (glob("apps/*/service.json") as $f) { $j=json_decode(file_get_contents($f),true); if (($j["db"]["schema"]??null)!==null) echo $j["id"],"\n"; }' | sort -r)

php tools/bin/db provision > "$out/provision.log" 2>&1; ok $? "C1 provision $EDUFY_DB_DATABASE"
for s in $services; do php tools/bin/db migrate "$s" > "$out/migrate-$s.log" 2>&1; ok $? "C1 migrate $s"; done
php tools/bin/db catalog --out="$out/catalog.json" && php tools/bin/db verify --catalog="$out/catalog.json" --out="$out/verify.json"; ok $? "C2 verify catalog"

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

inject() { psql_admin "$1"; php tools/bin/db catalog --out="$out/neg.json" && php tools/bin/db verify --catalog="$out/neg.json" --out="$out/neg-$2.json" > /dev/null; local rc=$?
  php -r '$v=json_decode(file_get_contents($argv[1]),true); exit(isset($v["violations_by_rule"][$argv[2]])?0:1);' "$out/neg-$2.json" "$2"; local hit=$?; psql_admin "$3"; [ $rc -ne 0 ] && [ $hit = 0 ]; }
inject 'CREATE TABLE content.a31_neg_fk (user_id uuid REFERENCES identity.users(id))' V3 'DROP TABLE content.a31_neg_fk'; ok $? "C6 verify fails on a cross-schema FK (V3)"
inject 'CREATE TABLE public.a31_neg_stray (id int)' V2 'DROP TABLE public.a31_neg_stray'; ok $? "C6 verify fails on an object outside owner schemas (V2)"
inject 'CREATE TABLE school.a31_neg_unclassified (id int)' V1 'DROP TABLE school.a31_neg_unclassified'; ok $? "C6 verify fails on an unclassified object (V1)"
inject 'DROP TABLE platform.cache_locks' V5 'CREATE TABLE platform.cache_locks (key varchar(255) PRIMARY KEY, owner varchar(255) NOT NULL, expiration integer NOT NULL)'; ok $? "C6 verify fails on a missing owner object (V5)"
php tools/bin/db catalog --out="$out/catalog-final.json" && php tools/bin/db verify --catalog="$out/catalog-final.json" > /dev/null; ok $? "C6 catalog clean again after negatives"

echo "db-clean-install: $pass passed, $fail failed ($EDUFY_DB_DATABASE)"
[ "$fail" = 0 ]
