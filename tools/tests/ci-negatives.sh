#!/usr/bin/env bash
# A5.2 intentional breakages (01-A.md A5.2 step 4): each breakage must (1) be attributed by tools/bin/impact to the
# service whose blocking job runs the gate and (2) make exactly that gate fail with a precise message.
#   B1 foreign class import  -> impact: school;            gate: isolation school (PHPStan unknown class) + deptrac layers
#   B2 response schema break -> impact: government+school; gate: contracts compat (N/N-1)
#   B3 impact attribution    -> unknown/foreign paths select everything, an unresolvable base fails closed,
#                               a consumer call missing from consumes is refused by contracts check
#   B4 stale lock            -> impact: school;            gate: workspace check W6
#   B5 formatting            -> pint --test on the changed file fails
#   B7 test ledger           -> tools/bin/test ledger refuses a pending:<iteration> that already ran
#   B6 static architecture   -> tools/tests/static-arch/run.php (ported root tests/Arch rules) fails on a forbidden import
# Never edits tracked files: mutations go to disposable copies; B1 drops one probe file into the ignored mirror
# apps/school/vendor/edufy/school-org/src (removed on exit). Needs: tools container (PHP 8.5), tools/vendor,
# apps/school/vendor. Run: docker compose -f docker/compose.tools.yaml run --rm -T --entrypoint bash tools tools/tests/ci-negatives.sh
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
TMP="$(mktemp -d)"
PROBE=apps/school/vendor/edufy/school-org/src/Infrastructure/A52ForeignProbe.php
trap 'rm -rf "$TMP"; rm -f "$ROOT/$PROBE"' EXIT
pass=0; fail=0
ok() { pass=$((pass+1)); echo "PASS $1"; }
ko() { fail=$((fail+1)); echo "FAIL $1"; [ -n "${2:-}" ] && echo "$2" | head -20; }
check() { # name, want-exit, got-exit, regex, output
  if [ "$2" = "$3" ] && grep -Eq -- "$4" <<<"$5"; then ok "$1 (exit $3)"; else ko "$1: exit $3 (want $2)" "$5"; fi
}
impact() { printf '%s\n' "$@" | php tools/bin/impact --files=- 2>/dev/null; }
services_of() { php -r '$j=json_decode(stream_get_contents(STDIN),true); echo implode(",", $j["services"]), $j["full"] ? " full" : "";'; }

# ---- B1 foreign class import ------------------------------------------------------------------------------------
sel=$(impact modules/school/SchoolOrg/src/Infrastructure/A52ForeignProbe.php | services_of)
check "B1 impact selects only school" 0 0 '^school$' "$sel"
[ -d "$(dirname "$PROBE")" ] || { ko "B1 apps/school/vendor missing (composer -d apps/school install)"; }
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
check "B1 isolation gate (school) fails on a government class" 1 $rc 'isolation-gate school: FAIL.*|unknown_class_refs=[1-9]' "$out"
grep -q 'Government\\\\Domain\\\\Models\\\\Country\|Government\\Domain\\Models\\Country' "$TMP/iso/school.json" && ok "B1 report names Government\\Domain\\Models\\Country (owner government)" || ko "B1 report does not name the foreign class" "$(head -c 1500 "$TMP/iso/school.json")"
rm -f "$PROBE"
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
check "B2 impact selects owner government and its consumers" 0 0 '^government,notifications,school$' "$sel"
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
sel=$(impact docs/03_Dev/Test_Strategy.md | services_of)
check "B3 docs-only change selects no service" 0 0 '^$' "$sel"
sel=$(printf '"plans/2026.10.08-\\342\\204\\2262-EDUFY-HYBRID/handoff.md"\n' | php tools/bin/impact --files=- 2>/dev/null | services_of)
check "B3 git-quoted non-ASCII docs path is docs, not unknown" 0 0 '^$' "$sel"
out=$(php tools/bin/impact 0000000000000000000000000000000000000000 2>&1); rc=$?
check "B3 unresolvable base fails closed" 2 $rc 'impact: (ref .* is not a commit|git is not available)' "$out"
out=$(printf '' | php tools/bin/impact --files=- 2>&1); rc=$?
check "B3 empty change list fails closed" 2 $rc 'never assumed' "$out"
# a consumer that calls an owner op without declaring it would escape impact selection -> contracts check refuses it
mkdir -p "$TMP/cc/tools" "$TMP/cc/architecture/ledger"
cp -r --parents contracts packages/wire/src tools/bin "$TMP/cc"/
find apps -maxdepth 2 -name service.json -exec cp --parents {} "$TMP/cc"/ \;
cp architecture/ledger/code-links.json architecture/ledger/data-links.json architecture/ledger/hybrid-progress.json "$TMP/cc/architecture/ledger/"
find modules -path 'modules/*/*/src/Infrastructure/Unavailable/*.php' -exec cp --parents {} "$TMP/cc"/ \;
find modules -path 'modules/*/*/src/Infrastructure/Clients/*/*.php' -exec cp --parents {} "$TMP/cc"/ \;
ln -s "$ROOT/tools/vendor" "$TMP/cc/tools/vendor"
mkdir -p "$TMP/cc/modules/academy/Clubs/src/Infrastructure/Clients/Government"
printf "<?php\n\$client->call('government.territories.read', [], \$ctx);\n" > "$TMP/cc/modules/academy/Clubs/src/Infrastructure/Clients/Government/Rogue.php"
out=$(php "$TMP/cc/tools/bin/contracts" check 2>&1); rc=$?
check "B3 undeclared consumer (academy) refused by contracts check" 1 $rc 'calls government.territories.read which apps/academy does not declare' "$out"

# ---- B4 stale lock ----------------------------------------------------------------------------------------------
sel=$(impact apps/school/composer.json | services_of)
check "B4 impact selects school" 0 0 '^school$' "$sel"
source tools/tests/lib/workspace-copy.sh
d=$(workspace_copy)
php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); $j["require"]["brick/math"]="^0.17"; file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$d/apps/school/composer.json"
out=$(php "$d/tools/bin/workspace" check 2>&1); rc=$?
check "B4 workspace check fails on the stale school lock" 1 $rc 'W6 apps/school: composer.lock is stale' "$out"

# ---- B5 formatting ----------------------------------------------------------------------------------------------
mkdir -p "$TMP/pint"; printf '<?php\nfunction a52_probe( $x ){ return  $x ;}\n' > "$TMP/pint/Probe.php"
out=$(tools/vendor/bin/pint --test "$TMP/pint/Probe.php" 2>&1); rc=$?
check "B5 pint --test fails on a badly formatted changed file" 1 $rc 'FAIL' "$out"

# ---- B6 workspace static architecture rules (ported root tests/Arch) ---------------------------------------------
mkdir -p "$TMP/sa"
find modules -mindepth 3 -maxdepth 3 -type d -name src -exec cp -r --parents {} "$TMP/sa"/ \;
cp -r --parents packages/kernel/src "$TMP/sa"/
out=$(STATIC_ARCH_ROOT="$TMP/sa" php tools/tests/static-arch/run.php 2>&1); rc=$?
check "B6 static-arch copy passes" 0 $rc 'static-arch: [0-9]+ rules, 0 failed, 0 errors' "$out"
printf '<?php\n\nnamespace Journal\\Application;\n\nuse OpenAI\\Client;\n\nfinal class A52LlmProbe {}\n' > "$TMP/sa/modules/school/Journal/src/Application/A52LlmProbe.php"
out=$(STATIC_ARCH_ROOT="$TMP/sa" php tools/tests/static-arch/run.php 2>&1); rc=$?
check "B6 LLM SDK import outside AiCore Infrastructure/Llm fails" 1 $rc 'FAIL AiCoreLlmBoundaryTest.php.*' "$out"
out=$(STATIC_ARCH_ROOT="$TMP/nowhere" php tools/tests/static-arch/run.php 2>&1); rc=$?
check "B6 scanning a missing tree is an error, not a pass" 2 $rc 'does not exist' "$out"

# ---- B7 test-migration ledger: a deferral must not outlive its iteration ---------------------------------------
mkdir -p "$TMP/tl/architecture/ledger"
cp -r --parents tools/bin tests "$TMP/tl"/
find modules -mindepth 3 -maxdepth 3 -type d -name tests -exec cp -r --parents {} "$TMP/tl"/ \;
cp architecture/ledger/test-migration.json "$TMP/tl/architecture/ledger/"
out=$(TEST_RUN_ID=ci_neg_ledger php "$TMP/tl/tools/bin/test" ledger 2>&1); rc=$?
check "B7 ledger copy is complete" 0 $rc 'violations 0' "$out"
php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); $j["a5_2"]["files"][0]["status"]="pending:A5.2"; file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n");' "$TMP/tl/architecture/ledger/test-migration.json"
out=$(TEST_RUN_ID=ci_neg_ledger php "$TMP/tl/tools/bin/test" ledger 2>&1); rc=$?
check "B7 pending on an iteration that already ran is a violation" 1 $rc "pending on 'A5.2' \(not an iteration after A5.2\)" "$out"

[ ! -e "$ROOT/$PROBE" ] && ok "probe removed from the vendor mirror" || ko "probe left behind"
echo "ci negatives: $pass pass, $fail fail"
[ "$fail" = 0 ]
