#!/bin/bash
# A4.2 — independent work of modules, reproducible proof (01-A.md A4.2 1–4). Runs in the `test` compose service
# (profile db) next to a disposable PostgreSQL, like tools/tests/test-runner.sh:
#   TEST_RUN_ID=<id> docker compose -f docker/compose.tools.yaml -p edufy-test-<id> --profile db run --rm --no-deps -T \
#     -e TEST_RUN_ID -e OUT_DIR --entrypoint bash test tools/tests/module-independence.sh
# Needs apps/{school,government}/vendor. Traces (tools/bin/test --out) go to $OUT_DIR (default: a temp dir).
#   P1  Journal and Government integration in parallel, each in its own app/database/storage; Government composes no
#       school code, Journal no government/commerce/ai code (trace providers + JournalRunsAloneTest/GovernmentRunsAloneTest)
#   P2  two parallel Journal runs with different TEST_RUN_IDs: overlapping windows, disjoint databases/storage, both green
#   P3  Journal integration on the real school schema: Contingent/SchoolOrg migrations installed, Journal->SchoolOrg and
#       Journal->Contingent foreign keys (asserted in-test), only school tables; executed files only under the Journal
#       module; nothing written in the work tree outside the removed run storage
#   P4  Journal and Government application suites (narrowed composition) green in parallel
#   N1–N5 dev DSN, foreign TEST_RUN_ID database, foreign run storage, selection without tests, other service's module
# Prints one line per check; exit 1 when any check fails.
set -u
base=${TEST_RUN_ID:?TEST_RUN_ID required}; base=${base:0:16}
out=${OUT_DIR:-$(mktemp -d)}; mkdir -p "$out"
pass=0; failn=0
ok() { echo "ok   $1"; pass=$((pass+1)); }
bad() { echo "FAIL $1"; failn=$((failn+1)); }
check() { if [ "$2" = "$3" ] && [ "${4:-0}" = 0 ]; then ok "$1 (exit $3)"; else bad "$1 (expected exit $2, got $3, extra=${4:-0})"; fi; }
run() { # id-suffix log args...
  local id=${base}_$1 log=$2; shift 2
  TEST_RUN_ID=$id php tools/bin/test "$@" > "$out/$log.log" 2>&1; echo $? > "$out/$log.exit"; }
sql() { php -r '$p=new PDO("pgsql:host=pgsql;port=5432;dbname=postgres",getenv("DB_USERNAME"),getenv("DB_PASSWORD"));$p->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$r=$p->query($argv[1]);echo $r?($r->fetchColumn() ?? ""):"";' "$1"; }
marker=$(mktemp); sleep 1

# P1 + P2: three runs at once.
run j1 journal-1 module Journal --suite integration --filter=JournalRunsAloneTest --out="$out/journal-1.json" &
run j2 journal-2 module Journal --suite integration --filter=JournalRunsAloneTest --out="$out/journal-2.json" &
run g1 government module Government --suite integration --filter=GovernmentRunsAloneTest --out="$out/government.json" &
wait
# P4: application suites at once.
run ja journal-app module Journal --suite application --filter=JournalRunsAloneTest --out="$out/journal-app.json" &
run ga government-app module Government --suite application --filter=GovernmentRunsAloneTest --out="$out/government-app.json" &
wait
for r in journal-1 journal-2 government journal-app government-app; do check "run $r green" 0 "$(cat "$out/$r.exit")"; done

php -r '
$o = $argv[1]; $base = $argv[2]; $fails = 0;
$j = static fn (string $n): array => json_decode((string) file_get_contents("$o/$n.json"), true, 512, JSON_THROW_ON_ERROR);
$say = static function (bool $ok, string $what) use (&$fails): void { echo ($ok ? "ok   " : "FAIL ").$what.PHP_EOL; $fails += $ok ? 0 : 1; };
$providersOf = static function (array $services): array { $out = [];
    foreach ($services as $s) { foreach (glob("modules/$s/*/composer.json") as $f) {
        foreach (json_decode(file_get_contents($f), true)["extra"]["laravel"]["providers"] ?? [] as $p) { $out[] = $p; } } }
    return $out; };
$runs = ["journal-1" => "j1", "journal-2" => "j2", "government" => "g1", "journal-app" => "ja", "government-app" => "ga"];
$t = []; foreach ($runs as $n => $id) { $t[$n] = $j($n); }
foreach ($runs as $n => $id) {
    $db = $t[$n]["trace"]["database"]["endpoint"] ?? "";
    $say($db === "pgsql:5432/edufy_{$base}_{$id}_test" && str_ends_with($t[$n]["trace"]["storage"], "/runs/{$base}_{$id}")
        && ($t[$n]["trace"]["application"]["database"]["database"] ?? "") === "edufy_{$base}_{$id}_test", "$n used only its own database/storage ($db)");
}
$ends = array_map(static fn (array $x): string => $x["trace"]["database"]["endpoint"], $t);
$say(count(array_unique($ends)) === count($ends), "five runs, five distinct databases");
$w1 = $t["journal-1"]["trace"]["window"]; $w2 = $t["journal-2"]["trace"]["window"]; $wg = $t["government"]["trace"]["window"];
$say($w1["started"] < $w2["finished"] && $w2["started"] < $w1["finished"], sprintf("P2 Journal runs overlapped in time (%.1fs common)", min($w1["finished"], $w2["finished"]) - max($w1["started"], $w2["started"])));
$say($w1["started"] < $wg["finished"] && $wg["started"] < $w1["finished"], "P1 Journal and Government runs overlapped in time");
foreach (["journal-1", "journal-2", "journal-app"] as $n) {
    $leak = array_values(array_intersect($t[$n]["trace"]["application"]["providers"], $providersOf(["government", "commerce", "ai"])));
    $say($leak === [] && $t[$n]["trace"]["application"]["service"] === "school", "$n composed no government/commerce/ai provider");
    $say(($t[$n]["files"]["modules/school/Journal/tests/Feature/Isolation/JournalRunsAloneTest.php"]["passed"] ?? 0) === 4, "$n JournalRunsAloneTest 4/4 (closure, no foreign code, own schema, FKs)");
    $outside = array_values(array_filter(array_keys($t[$n]["files"] ?? []), static fn (string $f): bool => ! str_starts_with($f, "modules/school/Journal/")));
    $say($outside === [] && ($t[$n]["files"] ?? []) !== [], "$n executed only Journal module tests");
}
foreach (["government", "government-app"] as $n) {
    $leak = array_values(array_intersect($t[$n]["trace"]["application"]["providers"], $providersOf(["school"])));
    $say($leak === [] && $t[$n]["trace"]["application"]["service"] === "government", "$n composed no school provider");
    $say(($t[$n]["files"]["modules/government/Government/tests/Feature/Isolation/GovernmentRunsAloneTest.php"]["passed"] ?? 0) === 3, "$n GovernmentRunsAloneTest 3/3");
    $say($t[$n]["trace"]["database"]["schemas_with_tables"] === ["government"], "$n database holds only schema government");
}
foreach (["journal-1", "journal-2"] as $n) {
    $m = $t[$n]["trace"]["database"]["migrations"]["names"];
    $say(in_array("2026_09_13_020140_add_homeroom_staff_fk_to_org_classes_table", $m, true) && in_array("2026_09_13_040109_add_scale_fk_to_idt_class_subjects_table", $m, true)
        && $t[$n]["trace"]["database"]["schemas_with_tables"] === ["school"], "P3 $n: real school schema (".count($m)." migrations incl. the local FK migrations), only schema school");
    $say($t[$n]["trace"]["application"]["composition"] === "whole application", "P3 $n: whole school application");
}
$say($t["journal-app"]["trace"]["application"]["composition"] === "narrowed" && $t["journal-app"]["trace"]["database"]["migrations"]["count"] < $t["journal-1"]["trace"]["database"]["migrations"]["count"],
    "P4 journal-app: narrowed composition migrates fewer migrations (".$t["journal-app"]["trace"]["database"]["migrations"]["count"]." < ".$t["journal-1"]["trace"]["database"]["migrations"]["count"].")");
$say($t["journal-1"]["trace"]["inputs"]["sha256"] === $t["journal-2"]["trace"]["inputs"]["sha256"], "both Journal runs saw the same inputs (".substr($t["journal-1"]["trace"]["inputs"]["sha256"], 0, 12).")");
exit($fails === 0 ? 0 : 1);
' "$out" "$base" | tee "$out/assertions.txt"
pass=$((pass+$(grep -c '^ok' "$out/assertions.txt"))); failn=$((failn+$(grep -c '^FAIL' "$out/assertions.txt")))

left=$(sql "SELECT count(*) FROM pg_database WHERE datname LIKE 'edufy_${base}_%'")
[ "$left" = 0 ] && ok "every run dropped its own database" || bad "databases left: $left"
[ -z "$(ls -d apps/*/storage/framework/testing/runs/${base}_* 2>/dev/null)" ] && ok "every run removed its own storage" || bad "run storage left"
written=$(find apps modules packages tools architecture docker -newer "$marker" -type f -not -path '*/vendor/*' -not -path 'apps/*/storage/*' 2>/dev/null | head -5)
[ -z "$written" ] && ok "P3 no file written in the work tree outside run storage (bootstrap caches included)" || bad "work tree written: $written"

# Negatives (01-A.md A4.2 4).
check "N1 dev DSN refused" 2 "$(DB_HOST=db TEST_RUN_ID=${base}_n1 php tools/bin/test module Journal --suite integration >/dev/null 2>&1; echo $?)"
sql "CREATE DATABASE edufy_${base}_n2_test" >/dev/null; sql "COMMENT ON DATABASE edufy_${base}_n2_test IS 'edufy-test-run:${base}_j1'" >/dev/null
rc=$(TEST_RUN_ID=${base}_n2 php tools/bin/test module Journal --suite integration >/dev/null 2>&1; echo $?)
kept=$(sql "SELECT shobj_description(oid,'pg_database') FROM pg_database WHERE datname='edufy_${base}_n2_test'")
check "N2 database of another TEST_RUN_ID refused and untouched" 2 "$rc" "$([ "$kept" = "edufy-test-run:${base}_j1" ] && echo 0 || echo 1)"
sql "DROP DATABASE edufy_${base}_n2_test" >/dev/null
st=apps/school/storage/framework/testing/runs/${base}_n3; mkdir -p $st; echo "${base}_j2" > $st/.edufy-test-run
check "N3 run storage of another TEST_RUN_ID refused and untouched" 2 "$(TEST_RUN_ID=${base}_n3 php tools/bin/test module Journal --suite application >/dev/null 2>&1; echo $?)" "$([ "$(cat $st/.edufy-test-run)" = "${base}_j2" ] && echo 0 || echo 1)"
rm -rf $st
rc=$(TEST_RUN_ID=${base}_n4 php tools/bin/test module Journal --suite application --filter=NoSuchTestAnywhereA42 > "$out/n4.log" 2>&1; echo $?)
check "N4 selection without tests is no-tests, never passed" 3 "$rc" "$(grep -q ': no-tests' "$out/n4.log" && echo 0 || echo 1)"
probe=modules/school/ZzA42GovernmentProbe; trap 'rm -rf $probe' EXIT; mkdir -p $probe
printf '{"name":"edufy/zz-government-dependency-probe","require":{"edufy/government":"dev-main"}}\n' > $probe/composer.json
rc=$(TEST_RUN_ID=${base}_n5 php tools/bin/test module ZzA42GovernmentProbe --suite unit > "$out/n5.log" 2>&1; echo $?)
check "N5 school module requiring a government module refused" 2 "$rc" "$(grep -q 'other services are not available' "$out/n5.log" && echo 0 || echo 1)"
rm -rf $probe; rm -f "$marker"

echo "module-independence: $pass passed, $failn failed (traces: $out)"
[ $failn = 0 ]
