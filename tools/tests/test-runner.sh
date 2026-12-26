#!/bin/bash
# tools/bin/test negatives and positives. Runs in the `test` compose service (profile db) next to a disposable
# PostgreSQL: DB_HOST=pgsql, DB_USERNAME/DB_PASSWORD = the cluster's disposable admin, TEST_RUN_ID = a base id.
#   TEST_RUN_ID=<id> docker compose -f docker/compose.tools.yaml -p edufy-test-<id> --profile db run --rm --entrypoint bash test tools/tests/test-runner.sh
# Needs apps/{school,identity}/vendor and packages/testing/vendor. Prints one line per check; exit 1 when any check fails.
set -u
base=${TEST_RUN_ID:?TEST_RUN_ID required}; base=${base:0:16}
pass=0; failn=0
check() { # name expected-exit actual-exit [extra-condition 0/1]
  if [ "$2" = "$3" ] && [ "${4:-0}" = 0 ]; then echo "ok   $1 (exit $3)"; pass=$((pass+1)); else echo "FAIL $1 (expected exit $2, got $3, extra=${4:-0})"; failn=$((failn+1)); fi; }
t() {
  local rc
  TEST_RUN_ID=$1 php tools/bin/test "${@:2}" >/tmp/out.$$ 2>&1; rc=$?
  if [ -n "${report_root:-}" ]; then
    cp /tmp/out.$$ "$report_root/$1.log" || return 97
  fi
  echo "$rc"
}
sql() { php -r '$p=new PDO("pgsql:host=pgsql;port=5432;dbname=postgres",getenv("DB_USERNAME"),getenv("DB_PASSWORD"));$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$r=$p->query($argv[1]);echo $r?($r->fetchColumn() ?? ""):"";' "$1"; }

check "N1 TEST_RUN_ID missing" 2 "$(env -u TEST_RUN_ID php tools/bin/test module Journal --suite unit >/dev/null 2>&1; echo $?)"
check "N2 invalid TEST_RUN_ID" 2 "$(t Bad-Id module Identity --suite application)"
check "N3 dev DSN host" 2 "$(DB_HOST=db t ${base}_n3 module Identity --suite application)"
check "N4 DB_URL" 2 "$(DB_URL=pgsql://u:p@db/edufy t ${base}_n4 module Identity --suite application)"
check "N5 foreign DB_DATABASE" 2 "$(DB_DATABASE=edufy t ${base}_n5 module Identity --suite application)"
# N6: the run database exists with another run's marker (or none: a dev database) -> refused and left untouched.
sql "CREATE DATABASE edufy_${base}_n6_test" >/dev/null; sql "COMMENT ON DATABASE edufy_${base}_n6_test IS 'edufy-test-run:someone_else'" >/dev/null
rc=$(t ${base}_n6 module Identity --suite application)
left=$(sql "SELECT shobj_description(oid,'pg_database') FROM pg_database WHERE datname='edufy_${base}_n6_test'")
# ... and the refusal still removes the storage this run had created (cleanup runs on refusal too).
check "N6 foreign run database refused, untouched, own storage removed" 2 "$rc" "$([ "$left" = edufy-test-run:someone_else ] && [ ! -e apps/identity/storage/framework/testing/runs/${base}_n6 ] && echo 0 || echo 1)"
sql "DROP DATABASE edufy_${base}_n6_test" >/dev/null
# N7: storage of a live run (marker locked by another process) -> refused.
run=apps/school/storage/framework/testing/runs/${base}_n7; mkdir -p $run; echo ${base}_n7 > $run/.edufy-test-run
( exec 9<$run/.edufy-test-run; flock -x 9; sleep 20 ) & holder=$!; sleep 1
check "N7 live run storage refused" 2 "$(t ${base}_n7 module Journal --suite unit)" "$([ -f $run/.edufy-test-run ] && echo 0 || echo 1)"
kill $holder 2>/dev/null; wait $holder 2>/dev/null; rm -rf $run
# N8: storage of another run id under this id's directory name (marker mismatch) -> refused, untouched.
run=apps/school/storage/framework/testing/runs/${base}_n8; mkdir -p $run; echo other_run > $run/.edufy-test-run
check "N8 foreign storage marker refused" 2 "$(t ${base}_n8 module Journal --suite unit)" "$([ "$(cat $run/.edufy-test-run)" = other_run ] && echo 0 || echo 1)"
rm -rf $run
# N10b (review F7): the same empty discovery WITHOUT the `suites_absent` declaration in service.json is a failure
# (a renamed tests/ directory must not look like "no tests"); the declaration restores no-tests. Disposable copy of
# the metadata tools/bin/test reads; the app vendor is only linked.
w=$(mktemp -d)
mkdir -p $w/apps/school $w/modules/school/Clubs $w/architecture/ledger
mkdir -p $w/tools; cp -r tools/bin $w/tools/
cp apps/school/service.json apps/school/composer.json $w/apps/school/; ln -s "$PWD/apps/school/vendor" $w/apps/school/vendor
cp modules/school/Clubs/composer.json $w/modules/school/Clubs/; mkdir -p $w/modules/school/Clubs/tests/Feature
cp architecture/ledger/test-migration.json $w/architecture/ledger/
# N9/N10: the copy has no Unit files, independently of tests later added to Clubs.
php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); $j["suites_absent"][]="Clubs:unit"; file_put_contents($f, json_encode($j));' $w/apps/school/service.json
rc=$(TEST_RUN_ID=${base}_n9 php $w/tools/bin/test module Clubs --suite unit >/tmp/out.$$ 2>&1; echo $?)
check "N9 empty discovery = no-tests" 3 "$rc" "$(grep -q ': no-tests' /tmp/out.$$ && echo 0 || echo 1)"
rc=$(TEST_RUN_ID=${base}_n10 php $w/tools/bin/test module Clubs --suite unit --allow-empty >/tmp/out.$$ 2>&1; echo $?)
check "N10 --allow-empty on non-skeleton refused" 64 "$rc"
check "N10d --allow-empty on a populated non-skeleton refused" 64 "$(t ${base}_n10d module Clubs --suite unit --allow-empty)"
php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); $j["suites_absent"]=array_values(array_diff($j["suites_absent"], ["Clubs:unit"])); file_put_contents($f, json_encode($j));' $w/apps/school/service.json
rc=$(TEST_RUN_ID=${base}_n10b php $w/tools/bin/test module Clubs --suite unit >/tmp/out.$$ 2>&1; echo $?)
check "N10b empty discovery not declared in suites_absent = failed" 1 "$rc" "$(grep -q 'no test files discovered' /tmp/out.$$ && grep -q ': failed' /tmp/out.$$ && echo 0 || echo 1)"
php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); $j["suites_absent"][]="Clubs:unit"; file_put_contents($f, json_encode($j));' $w/apps/school/service.json
rc=$(TEST_RUN_ID=${base}_n10c php $w/tools/bin/test module Clubs --suite unit >/tmp/out.$$ 2>&1; echo $?)
check "N10c the same suite declared in suites_absent = no-tests" 3 "$rc" "$(grep -q ': no-tests' /tmp/out.$$ && echo 0 || echo 1)"
check "P1 skeleton + --allow-empty = skeleton" 0 "$(t ${base}_p1 module Tutoring --suite unit --allow-empty)" "$(grep -q ': skeleton' /tmp/out.$$ && echo 0 || echo 1)"
# N11: a module requiring another service's module is refused (temporary probe module, removed on exit).
probe=modules/school/ZzForeignProbe; trap 'rm -rf $probe $w' EXIT; mkdir -p $probe
printf '{"name":"edufy/zz-foreign-probe","require":{"edufy/identity":"dev-main"}}\n' > $probe/composer.json
check "N11 foreign-service module refused" 2 "$(t ${base}_n11 module ZzForeignProbe --suite unit)" "$(grep -q 'other services are not available' /tmp/out.$$ && echo 0 || echo 1)"
rm -rf $probe
# N12: unknown suite / module -> usage.
check "N12 unknown suite" 64 "$(t ${base}_n12 module Journal --suite e2e)"
# Chassis package database suite (packages/testing tests-pgsql; needs packages/testing/vendor): passes on a run-owned
# database that is dropped afterwards; an unknown package suite is usage.
check "P0 package testing --suite pgsql on a run-owned database" 0 "$(t ${base}_p0 package testing --suite pgsql)" "$(grep -q ': passed (tests 1' /tmp/out.$$ && [ -z "$(sql "SELECT datname FROM pg_database WHERE datname='edufy_${base}_p0_test'")" ] && [ ! -e packages/testing/storage/framework/testing/runs/${base}_p0 ] && echo 0 || echo 1)"
check "N12b unknown package suite" 64 "$(t ${base}_n12b package testing --suite unit)"
# P2: a green suite cleans only its own resources.
rc=$(t ${base}_p2 module Journal --suite unit)
gone=$([ ! -d apps/school/storage/framework/testing/runs/${base}_p2 ] && echo 0 || echo 1)
check "P2 Journal unit passes, own storage removed" 0 "$rc" "$gone"
rc=$(t ${base}_p3 module Identity --suite integration)
db=$(sql "SELECT count(*) FROM pg_database WHERE datname='edufy_${base}_p3_test'")
check "P3 Identity integration passes, own database dropped" 0 "$rc" "$([ "$db" = 0 ] && echo 0 || echo 1)"
check "P4 service boot" 0 "$(t ${base}_p4 service school --suite boot)"
# Original reports survive cleanup, including a real failing/terminated child. The temporary package test is
# run-owned, never installed vendor, and is removed by the existing exit trap even if a check fails.
report_root="${EDUFY_TEST_RUNNER_REPORT_DIR:-storage/hybrid/test-runner-${base}-reports}"
fixture="packages/testing/tests-pgsql/ReportRetentionChildTest.php"
[ ! -e "$report_root" ] && [ ! -e "$fixture" ] || { echo 'report fixture already exists'; exit 2; }
mkdir -p "$report_root"
trap 'rm -f "$fixture"; rm -rf "$probe" "$w"' EXIT
cat > "$fixture" <<'PHP'
<?php
final class ReportRetentionChildTest extends \PHPUnit\Framework\TestCase
{
    public function test_real_child_outcome(): void
    {
        if (getenv('EDUFY_REPORT_RETENTION_CASE') === 'abort') {
            $offset = array_search('--log-junit', $_SERVER['argv'], true);
            $report = $offset === false ? '' : ($_SERVER['argv'][$offset + 1] ?? '');
            self::assertStringContainsString('/runs/'.getenv('TEST_RUN_ID').'/', $report);
            self::assertSame('junit.xml', basename($report));
            if (is_file($report)) {
                unlink($report);
            }
            exit(23);
        }
        self::assertNotSame('fail', getenv('EDUFY_REPORT_RETENTION_CASE'));
    }
}
PHP
raw() { # summary/report SHA and original child exit, independent of runner classification
  php -r '
    $summary=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
    $receipt=json_decode(file_get_contents($argv[1].".raw/receipt.json"),true,flags:JSON_THROW_ON_ERROR);
    $xml=$argv[1].".raw/junit.xml";
    $ok=$receipt["run_id"]===$summary["run_id"] && $receipt["child_exit"]===(int)$argv[2]
        && $summary["runner_exit"]===(int)$argv[2] && $receipt["status"]===$argv[3];
    $binding = $summary["receipt_binding"] ?? [];
    $mode = $argv[4];
    $synthetic = $summary["synthetic_edges"] ?? null;
    $ok = $ok && $summary["binding_mode"] === $mode && $receipt["binding_mode"] === $mode
        && is_array($synthetic) && array_is_list($synthetic) && $receipt["synthetic_edges"] === $synthetic
        && ($mode === "live" ? $synthetic === [] : $synthetic !== [])
        && $receipt["receipt_binding"] === $binding && $binding["junit_sha256"] === $receipt["sha256"]
        && $binding["derived_by"] === "tools/bin/test" && preg_match("/^[0-9a-f]{64}$/D", $binding["input_digest_sha256"]) === 1;
    if ($argv[3]==="retained") {
        $doc=new DOMDocument; $doc->load($xml);
        $ok=$ok && hash_file("sha256",$xml)===$receipt["sha256"]
            && $doc->getElementsByTagName("testcase")->length===$summary["tests"];
    } else { $ok=$ok && !file_exists($xml) && $receipt["sha256"]===null; }
    exit($ok?0:1);
  ' "$1" "$2" "$3" "$4"
}
rc=$(t ${base}_r1 module Journal --suite unit --out="$report_root/module.json")
raw "$report_root/module.json" 0 retained double; extra=$?
check "R1 module original JUnit survives storage cleanup" 0 "$rc" "$([ "$extra" = 0 ] && [ ! -e apps/school/storage/framework/testing/runs/${base}_r1 ] && echo 0 || echo 1)"
rc=$(t ${base}_r2 service school --suite boot --out="$report_root/service.json")
raw "$report_root/service.json" 0 retained double; extra=$?
check "R2 service original JUnit survives storage cleanup" 0 "$rc" "$extra"
rc=$(EDUFY_REPORT_RETENTION_CASE=fail t ${base}_r3 package testing --suite pgsql --out="$report_root/failed.json")
raw "$report_root/failed.json" 1 retained live; extra=$?
check "R3 failed child keeps its original report and exit, drops own DB/storage" 1 "$rc" "$([ "$extra" = 0 ] && [ -z "$(sql "SELECT datname FROM pg_database WHERE datname='edufy_${base}_r3_test'")" ] && [ ! -e packages/testing/storage/framework/testing/runs/${base}_r3 ] && echo 0 || echo 1)"
rc=$(EDUFY_REPORT_RETENTION_CASE=abort t ${base}_r4 package testing --suite pgsql --out="$report_root/absent.json")
# Locked PHPUnit reports premature termination as child exit 2 via its shutdown handler.
raw "$report_root/absent.json" 2 absent live; extra=$?
check "R4 terminated child keeps actual exit and explicit absent XML" 1 "$rc" "$([ "$extra" = 0 ] && [ -z "$(sql "SELECT datname FROM pg_database WHERE datname='edufy_${base}_r4_test'")" ] && [ ! -e packages/testing/storage/framework/testing/runs/${base}_r4 ] && echo 0 || echo 1)"
mkdir "$report_root/foreign"; printf 'foreign report marker\n' > "$report_root/foreign/marker"
ln -s "$PWD/$report_root/foreign" "$report_root/refused.json.raw"
rc=$(t ${base}_r5 package testing --suite pgsql --out="$report_root/refused.json")
check "R5 refused report symlink preserves foreign destination and cleans own resources" 2 "$rc" "$([ "$(cat "$report_root/foreign/marker")" = 'foreign report marker' ] && [ "$(find "$report_root/foreign" -type f | wc -l)" = 1 ] && [ -z "$(sql "SELECT datname FROM pg_database WHERE datname='edufy_${base}_r5_test'")" ] && [ ! -e packages/testing/storage/framework/testing/runs/${base}_r5 ] && echo 0 || echo 1)"
rm -f "$fixture"
rm -f /tmp/out.$$
echo "test-runner: $pass passed, $failn failed"
[ $failn = 0 ]
