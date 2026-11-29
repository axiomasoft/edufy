#!/usr/bin/env bash
# Intentional validation breakages: each breakage must (1) be attributed by tools/bin/impact to the
# service whose blocking job runs the gate and (2) make exactly that gate fail with a precise message.
#   B1 foreign class import  -> impact: school;            gate: isolation school (PHPStan unknown class) + deptrac layers
#   B2 response schema break -> impact: government+school; gate: contracts compat (N/N-1)
#   B3 impact attribution    -> unknown/foreign paths select everything, an unresolvable base fails closed,
#                               a consumer call missing from consumes is refused by contracts check
#   B4 stale lock            -> impact: school;            gate: workspace check W6
#   B5 formatting            -> pint --test on the changed file fails
#   B7 test ledger           -> tools/bin/test ledger refuses invalid active domain dispositions
#   B6 static architecture   -> tools/tests/static-arch/run.php fails on a forbidden import or a foreign table (TableOwnership); a missing ownership manifest is an error, not a pass
#   B8 container sweep       -> tools/tests/container-sweep.php fails on a class whose port has no binding
#   B9 ci-gate               -> tools/tests/ci-gate.php (the one required check) fails on failed/cancelled/wrongly skipped jobs
# Never edits tracked files: mutations go to disposable copies; B1 drops one probe file into the ignored mirror
# apps/school/vendor/edufy/school-org/src (removed on exit). Needs: tools container (PHP 8.5), tools/vendor,
# apps/school/vendor. Run: docker compose -f docker/compose.tools.yaml run --rm -T --entrypoint bash tools tools/tests/ci-negatives.sh
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
TMP="$(mktemp -d)"
PROBE=apps/school/vendor/edufy/school-org/src/Infrastructure/A52ForeignProbe.php
SWEEP_PORT=apps/school/vendor/edufy/school-org/src/Application/A52UnboundPort.php
SWEEP_PROBE=apps/school/vendor/edufy/school-org/src/Application/A52UnboundProbe.php
trap 'rm -rf "$TMP"; rm -f "$ROOT/$PROBE" "$ROOT/$SWEEP_PORT" "$ROOT/$SWEEP_PROBE"' EXIT
pass=0; fail=0
source "$(dirname "${BASH_SOURCE[0]}")/lib/case-watchdog.sh"
ok() { pass=$((pass+1)); echo "PASS $1"; case_beat "$1"; }
ko() { fail=$((fail+1)); case_beat "$1"; echo "FAIL $1"; [ -n "${2:-}" ] && echo "$2" | head -20; }
check() { # name, want-exit, got-exit, regex, output
  if [ "$2" = "$3" ] && grep -Eq -- "$4" <<<"$5"; then ok "$1 (exit $3)"; else ko "$1: exit $3 (want $2)" "$5"; fi
}
impact() { printf '%s\n' "$@" | php tools/bin/impact --files=- 2>/dev/null; }
services_of() { php -r '$j=json_decode(stream_get_contents(STDIN),true); echo implode(",", $j["services"]), $j["full"] ? " full" : "";'; }

# ---- B1 foreign class import ------------------------------------------------------------------------------------
sel=$(impact modules/school/SchoolOrg/src/Infrastructure/A52ForeignProbe.php | services_of)
check "B1 impact selects only school" 0 0 '^school$' "$sel"
[ -d "$(dirname "$PROBE")" ] || { ko "B1 apps/school/vendor missing (composer -d apps/school install)"; }
# positive control: the same isolation + gate on the untouched tree must pass, otherwise the FAIL below proves nothing
php tools/bin/isolation school --out="$TMP/iso0" >/dev/null 2>&1
out=$(php tools/tests/isolation-gate.php "$TMP/iso0/school.json" 2>&1); rc=$?
check "B1 control: isolation gate (school) passes before the probe" 0 $rc 'isolation-gate school: OK' "$out"
cat > "$PROBE" <<'PHP'
<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use Government\Domain\Models\Country;

final class A52ForeignProbe
{
    public function country(): Country
    {
        return Country::query()->firstOrFail();
    }
}
PHP
php tools/bin/isolation school --out="$TMP/iso" >/dev/null 2>&1
out=$(php tools/tests/isolation-gate.php "$TMP/iso/school.json" 2>&1); rc=$?
check "B1 isolation gate (school) fails on a government class" 1 $rc 'unknown_class_refs=[1-9]' "$out"
grep -q 'Government\\\\Domain\\\\Models\\\\Country\|Government\\Domain\\Models\\Country' "$TMP/iso/school.json" && ok "B1 report names Government\\Domain\\Models\\Country (owner government)" || ko "B1 report does not name the foreign class" "$(head -c 1500 "$TMP/iso/school.json")"
rm -f "$PROBE"
# gate input is checked against apps/<service>/service.json, not trusted from the report (review F5)
mkdir -p "$TMP/gate"
gate_case() { # name, want-exit, regex, php-expression mutating $j (report), [file-name]
  local f="$TMP/gate/${5:-school}.json"
  php -r '$j=json_decode(file_get_contents($argv[1]),true); eval($argv[2]); file_put_contents($argv[3], json_encode($j));' "$TMP/iso0/school.json" "$4" "$f"
  out=$(php tools/tests/isolation-gate.php "$f" 2>&1); rc=$?
  check "$1" "$2" $rc "$3" "$out"
}
gate_case "B1 gate refuses an empty report of a service with modules" 1 'differ from service.json' '$j["modules"]=[]; unset($j["phpstan"]);'
gate_case "B1 gate refuses a report whose service is not its file" 1 "does not match the report file name" '$j["service"]="identity";'
gate_case "B1 gate refuses a report that dropped one module" 1 'differ from service.json' 'array_pop($j["modules"]);'
gate_case "B1 gate refuses a report without a PHPStan run" 1 'phpstan did not run' 'unset($j["phpstan"]);'
gate_case "B1 gate refuses a PHPStan run that analysed no files" 1 'analysed no PHP files' '$j["phpstan"]["scanned_php_files"]=0;'
gate_case "B1 gate refuses a report for a file without service manifest" 2 'no apps/nosuch/service.json' '$j["service"]="nosuch";' nosuch
# deptrac: Domain -> Infrastructure inside a module (copy of every module's src/, so the baseline matches exactly)
mkdir -p "$TMP/dep/tools/deptrac"
find modules -mindepth 3 -maxdepth 3 -type d -name src -exec cp -r --parents {} "$TMP/dep"/ \;
cp tools/deptrac/layers.yaml tools/deptrac/baseline.yaml "$TMP/dep/tools/deptrac/"
cat > "$TMP/dep/modules/school/SchoolOrg/src/Domain/A52LayerProbe.php" <<'PHP'
<?php

namespace SchoolOrg\Domain;

final class A52LayerProbe
{
    public function leak(): \SchoolOrg\Infrastructure\Clients\Government\HttpTerritoryReader
    {
        throw new \LogicException;
    }
}
PHP
out=$(cd "$TMP/dep/tools/deptrac" && "$ROOT/tools/vendor/bin/deptrac" analyse --config-file=layers.yaml --no-progress --cache-file="$TMP/dep.cache" 2>&1); rc=$?
check "B1 deptrac fails on Domain -> Infrastructure" 1 $rc 'A52LayerProbe must not depend on .*HttpTerritoryReader' "$out"
rm "$TMP/dep/modules/school/SchoolOrg/src/Domain/A52LayerProbe.php"
out=$(cd "$TMP/dep/tools/deptrac" && "$ROOT/tools/vendor/bin/deptrac" analyse --config-file=layers.yaml --no-progress --cache-file="$TMP/dep.cache" 2>&1); rc=$?
check "B1 deptrac baseline copy passes" 0 $rc 'Violations +0' "$out"

# ---- B2 response schema break ------------------------------------------------------------------------------------
sel=$(impact contracts/government/http/v1/territories.read.response.schema.json | services_of)
check "B2 impact selects owner government and its consumers" 0 0 '^files,government,identity,notifications,platform,school$' "$sel"
cp -r contracts "$TMP/c-new"
php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); unset($j["properties"]["data"]["properties"]["result"]["properties"]["region_code"]); $j["properties"]["data"]["properties"]["result"]["required"]=["country_id","region_id","country_code"]; file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$TMP/c-new/government/http/v1/territories.read.response.schema.json"
out=$(php tools/bin/contracts compat --base-dir=contracts --dir="$TMP/c-new" 2>&1); rc=$?
check "B2 contracts compat fails (N-1 consumer loses region_code)" 1 $rc 'government.territories.read response .*region_code' "$out"

# ---- B3 impact attribution ---------------------------------------------------------------------------------------
sel=$(impact some/new/top-level/file.txt | services_of)
check "B3 unknown path selects every service" 0 0 ' full$' "$sel"
sel=$(impact modules/nosuchservice/Foo/src/X.php | services_of)
check "B3 module dir of no service selects every service" 0 0 ' full$' "$sel"
sel=$(impact packages/wire/src/WireException.php | services_of)
check "B3 chassis package selects every service" 0 0 ' full$' "$sel"
sel=$(impact docs/development/testing/suites.md | services_of)
check "B3 docs-only change selects no PHP suite" 0 0 '^$' "$sel"
sel=$(impact docs/development/testing/suites.md | php -r 'echo implode(",",json_decode(stream_get_contents(STDIN), true)["image_services"]);')
check "B3 a page change rebuilds Identity" 0 0 '^identity$' "$sel"
sel=$(printf '"docs/fixtures/\\342\\204\\226-impact.md"\n' | php tools/bin/impact --files=- 2>/dev/null | services_of)
check "B3 git-quoted non-ASCII docs path is docs, not unknown" 0 0 '^$' "$sel"
out=$(php tools/bin/impact 0000000000000000000000000000000000000000 2>&1); rc=$?
check "B3 unresolvable base fails closed" 2 $rc 'impact: (ref .* is not a commit|git is not available)' "$out"
out=$(printf '' | php tools/bin/impact --files=- 2>&1); rc=$?
check "B3 empty change list fails closed" 2 $rc 'never assumed' "$out"
# a consumer that calls an owner op without declaring it would escape impact selection -> contracts check refuses it
mkdir -p "$TMP/cc/tools"
cp -r --parents contracts packages/wire/src tools/bin architecture/schemas/cutover.schema.json \
  docs/architecture/decisions/service-cells.md "$TMP/cc"/
find apps -maxdepth 2 -name service.json -exec cp --parents {} "$TMP/cc"/ \;
find modules -mindepth 3 -maxdepth 3 -name composer.json -exec cp --parents {} "$TMP/cc"/ \;
find modules \( -path 'modules/*/*/src/Application/Ports/*.php' -o -path 'modules/*/*/src/Contracts/*.php' \) -exec cp --parents {} "$TMP/cc"/ \;
find modules -path 'modules/*/*/src/Infrastructure/Unavailable/*.php' -exec cp --parents {} "$TMP/cc"/ \;
find modules -path 'modules/*/*/src/Infrastructure/Clients/*/*.php' -exec cp --parents {} "$TMP/cc"/ \;
ln -s "$ROOT/tools/vendor" "$TMP/cc/tools/vendor"
mkdir -p "$TMP/cc/modules/school/Clubs/src/Infrastructure/Clients/Government"
printf "<?php\n\$client->call('government.jurisdictions.change', [], \$ctx);\n" > "$TMP/cc/modules/school/Clubs/src/Infrastructure/Clients/Government/Rogue.php"
out=$(php "$TMP/cc/tools/bin/contracts" check 2>&1); rc=$?
check "B3 undeclared consumer (school) refused by contracts check" 1 $rc 'calls government.jurisdictions.change which apps/school does not declare' "$out"

# ---- B4 stale lock ----------------------------------------------------------------------------------------------
sel=$(impact apps/school/composer.json | services_of)
check "B4 impact selects school" 0 0 '^school$' "$sel"
source tools/tests/lib/workspace-copy.sh
d=$(workspace_copy)
php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); $j["require"]["brick/math"]="^0.17"; file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$d/apps/school/composer.json"
out=$(php "$d/tools/bin/workspace" check 2>&1); rc=$?
check "B4 workspace check fails on the stale school lock" 1 $rc 'W6 apps/school: composer.lock is stale' "$out"

# ---- B5 formatting ----------------------------------------------------------------------------------------------
mkdir -p "$TMP/pint"; printf '<?php\nfunction formatting_probe( $x ){ return  $x ;}\n' > "$TMP/pint/Probe.php"
out=$(tools/vendor/bin/pint --test "$TMP/pint/Probe.php" 2>&1); rc=$?
check "B5 pint --test fails on a badly formatted changed file" 1 $rc 'FAIL|"tool":"pint".*"result":"fail"' "$out"

# ---- B6 workspace static architecture rules (ported root tests/Arch + TableOwnership) -----------------------------
mkdir -p "$TMP/sa"
find modules -mindepth 2 -maxdepth 2 -type d -exec cp -r --parents {} "$TMP/sa"/ \;
cp -r --parents packages/kernel/src packages/runtime/src "$TMP/sa"/
# NoSharedRolePasswordRotationTest (8bdd6e79) scans apps/*/tests too; an absent apps/ root is an error by design.
for d in apps/*/tests; do [ -d "$d" ] && cp -r --parents "$d" "$TMP/sa"/; done
cp -r --parents tools/bin/capabilities architecture/manifests/capabilities.json "$TMP/sa"/
cp -r --parents architecture/manifests/data-ownership.json architecture/ledger/table-ownership-baseline.json architecture/ledger/test-migration.json "$TMP/sa"/
cp --parents docs/architecture/reference/module-map.md deptrac.yaml "$TMP/sa"/
out=$(STATIC_ARCH_ROOT="$TMP/sa" php tools/tests/static-arch/run.php 2>&1); rc=$?
check "B6 static-arch copy passes" 0 $rc 'static-arch: [0-9]+ rules, 0 failed, 0 errors' "$out"
printf '<?php\n\nnamespace Journal\\Application;\n\nuse OpenAI\\Client;\n\nfinal class A52LlmProbe {}\n' > "$TMP/sa/modules/school/Journal/src/Application/A52LlmProbe.php"
out=$(STATIC_ARCH_ROOT="$TMP/sa" php tools/tests/static-arch/run.php 2>&1); rc=$?
check "B6 LLM SDK import outside AiCore Infrastructure/Llm fails" 1 $rc 'FAIL AiCoreLlmBoundaryTest.php.*' "$out"
printf '<?php\n\ndeclare(strict_types=1);\n\nnamespace Journal\\Application;\n\nuse Illuminate\\Support\\Facades\\DB;\n\nfinal class A52ForeignTableProbe\n{\n    public function leak(): void\n    {\n        DB::table('\''users'\'');\n    }\n}\n' > "$TMP/sa/modules/school/Journal/src/Application/A52ForeignTableProbe.php"
out=$(STATIC_ARCH_ROOT="$TMP/sa" php tools/tests/static-arch/run.php 2>&1); rc=$?
check "B6 foreign DB::table() fails TableOwnership" 1 $rc 'not in baseline: modules/school/Journal/src/Application/A52ForeignTableProbe.php:users' "$out"
out=$(STATIC_ARCH_ROOT="$TMP/nowhere" php tools/tests/static-arch/run.php 2>&1); rc=$?
check "B6 scanning a missing tree is an error, not a pass" 2 $rc 'does not exist' "$out"
mkdir -p "$TMP/sa-empty/modules/school/Journal/src"
printf '<?php\n' > "$TMP/sa-empty/modules/school/Journal/src/Empty.php"
cp -r --parents packages/kernel/src packages/runtime/src "$TMP/sa-empty"/
out=$(STATIC_ARCH_ROOT="$TMP/sa-empty" php tools/tests/static-arch/run.php 2>&1); rc=$?
check "B6 TableOwnership refuses a scan with no ownership manifest" 2 $rc 'data-ownership.json does not exist' "$out"

# ---- B7 test dispositions: current domain obligations and fail-closed discovery -----------------------------------
mkdir -p "$TMP/tl/architecture/ledger"
cp -r --parents tools/bin tests "$TMP/tl"/
find modules -mindepth 3 -maxdepth 3 -type d -name tests -exec cp -r --parents {} "$TMP/tl"/ \;
cp architecture/ledger/test-migration.json "$TMP/tl-baseline.json"
ledger_case() { # name, expected exit, diagnostic, mutation of $j (disposable active snapshot only)
  cp "$TMP/tl-baseline.json" "$TMP/tl/architecture/ledger/test-migration.json"
  php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true,flags:JSON_THROW_ON_ERROR); $root=dirname($f,3); $pending=null; $moved=null; foreach ($j["active"]["files"] as $i=>$r) { if (str_starts_with($r["status"],"pending:") && is_file($root."/".$r["file"])) $pending ??= $i; if ($r["status"]==="moved" && str_starts_with($r["file"],"modules/") && is_file($root."/".$r["file"])) $moved ??= $i; } eval($argv[2]); file_put_contents($f,json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n");' "$TMP/tl/architecture/ledger/test-migration.json" "$4"
  out=$(php "$TMP/tl/tools/bin/test" ledger 2>&1); rc=$?
  check "$1" "$2" "$rc" "$3" "$out"
}
ledger_case "B7 active ledger copy is complete" 0 'violations 0' ''
ledger_case "B7 expired deferral is refused" 1 'pending on closed obligation' '$id=substr($j["active"]["files"][$pending]["status"],8); $j["active"]["obligations"][$id]["deferral_allowed"]=false;'
ledger_case "B7 unknown deferral is refused" 1 'unknown obligation' '$j["active"]["files"][$pending]["status"]="pending:unknown.owner-acceptance";'
ledger_case "B7 missing active input is refused" 1 'active test dispositions missing' 'unset($j["active"]);'
ledger_case "B7 duplicate active path is refused" 1 'duplicate test disposition' '$j["active"]["files"][]=$j["active"]["files"][0];'
ledger_case "B7 moved module needs its recorded runner result" 1 'moved module test without a runner result' '$j["active"]["files"][$moved]["runner_results"]=[];'
ledger_case "B7 empty replacement cannot discard assertions" 1 'requires a target or requirement' '$j["active"]["files"][$pending]["status"]="replaced_by: ";'
ledger_case "B7 empty requirement cannot discard assertions" 1 'requires a target or requirement' '$j["active"]["files"][$pending]["status"]="obsolete: ";'
ledger_case "B7 appended history cannot override active" 0 'violations 0' '$j["contradictory_history"]=["files"=>[["file"=>$j["active"]["files"][$pending]["file"],"status"=>"moved"]]];'
ledger_case "B7 historical and active row order is irrelevant" 0 'violations 0' '$j=array_reverse($j,true); $j["active"]["files"]=array_reverse($j["active"]["files"]);'
printf '<?php\n' > "$TMP/tl/tests/UnregisteredTest.php"
ledger_case "B7 unregistered discovered file is refused" 1 'UnregisteredTest.php: no ledger status' ''
rm "$TMP/tl/tests/UnregisteredTest.php"

# ---- B8 container sweep: a use case whose port has no binding must fail the sweep, not surface at run time ----------
out=$(php tools/tests/container-sweep.php school 2>&1); rc=$?
check "B8 control: container sweep (school) passes on the untouched tree" 0 $rc 'container-sweep school: .* OK' "$out"
printf '<?php\n\ndeclare(strict_types=1);\n\nnamespace SchoolOrg\\Application;\n\ninterface A52UnboundPort {}\n' > "$ROOT/$SWEEP_PORT"
printf '<?php\n\ndeclare(strict_types=1);\n\nnamespace SchoolOrg\\Application;\n\nfinal class A52UnboundProbe\n{\n    public function __construct(private A52UnboundPort $port) {}\n}\n' > "$ROOT/$SWEEP_PROBE"
out=$(php tools/tests/container-sweep.php school 2>&1); rc=$?
check "B8 container sweep fails on a class whose port is not bound" 1 $rc 'A52UnboundProbe: no binding for SchoolOrg.Application.A52UnboundPort' "$out"
rm -f "$ROOT/$SWEEP_PORT" "$ROOT/$SWEEP_PROBE"
printf '{"classes":{"school":{"SchoolOrg\\\\Application\\\\Anything":"Edufy\\\\Kernel\\\\StateMachine\\\\StateMachinePort"}}}\n' > "$TMP/sweep-known.json"
out=$(php tools/tests/container-sweep.php school --known="$TMP/sweep-known.json" 2>&1); rc=$?
check "B8 container sweep refuses a non-empty known list (closed baseline, owner decision R2)" 1 $rc 'must list no classes' "$out"
# ---- B9 ci-gate (review F4): the single required check must not pass on a failed, cancelled or wrongly skipped job ----
gate() { # name, want-exit, regex, impact-any, php-expression mutating $needs (all jobs start as success)
  local json
  # dependency-review is paused with REQUIRED; put it back in this list when the job returns.
  json=$(php -r '$n=[]; foreach (["impact","workspace","isolation","db-clean-install","test-contours","contracts","service-suites","quality","ci-negatives","composer-audit","secret-scan","target-architecture"] as $j) { $n[$j]=["result"=>"success","outputs"=>[]]; } eval($argv[1]); echo json_encode($n);' "$5")
  out=$(NEEDS="$json" IMPACT_ANY="$4" php tools/tests/ci-gate.php 2>&1); rc=$?
  check "$1" "$2" $rc "$3" "$out"
}
gate "B9 ci-gate passes when every job succeeded" 0 'ci-gate: OK' true ''
gate "B9 ci-gate fails on a failed job" 1 'workspace: failure' true '$n["workspace"]["result"]="failure";'
gate "B9 ci-gate fails when the contracts job fails" 1 'contracts: failure' false '$n["contracts"]["result"]="failure";'
gate "B9 ci-gate fails on a cancelled job" 1 'ci-negatives: cancelled' true '$n["ci-negatives"]["result"]="cancelled";'
gate "B9 ci-gate fails on a skipped matrix job although impact selected services" 1 'isolation: skipped' true '$n["isolation"]["result"]="skipped";'
gate "B9 ci-gate accepts a matrix job skipped because impact selected nothing" 0 'ci-gate: OK' false '$n["isolation"]["result"]="skipped"; $n["service-suites"]["result"]="skipped";'
gate "B9 ci-gate fails on a skipped non-matrix job even if impact selected nothing" 1 'workspace: skipped' false '$n["workspace"]["result"]="skipped";'
gate "B9 ci-gate fails when impact failed (its skipped dependants are not 'nothing to test')" 1 'impact: failure' '' '$n["impact"]["result"]="failure"; $n["isolation"]["result"]="skipped";'
gate "B9 ci-gate fails when a required job is missing from needs" 1 'quality: missing from needs' true 'unset($n["quality"]);'
gate "B9 ci-gate fails on a job it does not know" 1 'new-job: in needs but unknown' true '$n["new-job"]=["result"=>"success"];'
out=$(NEEDS='' IMPACT_ANY=true php tools/tests/ci-gate.php 2>&1); rc=$?
check "B9 ci-gate refuses empty input (exit 2)" 2 $rc 'NEEDS is missing' "$out"
# every job of the workflow must be gated by ci-gate (REQUIRED list == jobs of tests.yml except ci-gate == its needs)
out=$(php -r '
$yml = file_get_contents("'"$ROOT"'/.github/workflows/tests.yml");
preg_match_all("/^  ([a-z][a-z0-9-]*):\n/m", substr($yml, strpos($yml, "\njobs:")), $m);
$jobs = array_values(array_diff($m[1], ["ci-gate"]));
preg_match("/^  ci-gate:\n(?:.*\n)*?    needs: \[([^\]]*)\]/m", $yml, $n);
$needs = array_map("trim", explode(",", $n[1] ?? ""));
preg_match("/const REQUIRED = \[([^\]]*)\]/", file_get_contents("'"$ROOT"'/tools/tests/ci-gate.php"), $r);
$req = array_map(fn ($x) => trim($x, " \x27"), explode(",", $r[1] ?? ""));
sort($jobs); sort($needs); sort($req);
echo $jobs === $needs && $jobs === $req ? "ci-gate covers ".count($jobs)." jobs" : "MISMATCH jobs=".json_encode($jobs)." needs=".json_encode($needs)." required=".json_encode($req);')
check "B9 ci-gate needs == REQUIRED == every job of tests.yml" 0 0 'ci-gate covers [0-9]+ jobs' "$out"
out=$(php -r '
require $argv[1]."/tools/vendor/autoload.php";
$workflow = Symfony\Component\Yaml\Yaml::parseFile($argv[1]."/.github/workflows/tests.yml");
$contracts = $workflow["jobs"]["contracts"] ?? [];
$command = "bash tools/bin/lib/oasdiff-check.sh --base-dir=storage/hybrid/ci/contracts-base --head-dir=contracts";
foreach ($contracts["steps"] ?? [] as $step) {
    if (trim($step["run"] ?? "") === $command
        && ($step["continue-on-error"] ?? false) === false
        && ($contracts["continue-on-error"] ?? false) === false
        && ! isset($step["if"])
        && ! isset($contracts["if"])
    ) {
        echo "contracts has a blocking oasdiff step";
        exit(0);
    }
}
fwrite(STDERR, "contracts job must run the blocking oasdiff step\n");
exit(1);
' "$ROOT" 2>&1); rc=$?
check "B9 required contracts job runs oasdiff without continue-on-error" 0 "$rc" 'contracts has a blocking oasdiff step' "$out"
out=$(sed -n '/^contracts() {$/,/^}$/p' tools/bin/gate)
check "B9 local contracts gate chains oasdiff as a blocking command" 0 0 '^    && bash tools/bin/lib/oasdiff-check.sh --base-dir="\$nb" --head-dir=contracts$' "$out"
[ ! -e "$ROOT/$PROBE" ] && [ ! -e "$ROOT/$SWEEP_PROBE" ] && ok "probes removed from the vendor mirror" || ko "probe left behind"
echo "ci negatives: $pass pass, $fail fail"
[ "$fail" = 0 ]
