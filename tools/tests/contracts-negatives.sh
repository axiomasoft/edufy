#!/usr/bin/env bash
# Negatives for tools/bin/contracts check: each mutation of a disposable copy of contracts/, service.json,
# consumer port declarations and adapter sources must fail with a precise message; the unmodified copy must pass.
# Never mutates the repository. Needs tools/vendor (composer -d tools install); run in the tools container or CI.
set -uo pipefail
selection=all
if [ "$#" -gt 0 ]; then
  if [ "$#" -ne 1 ]; then
    echo "Usage: $0 [--only-retirement|--only-cutover-events]" >&2
    exit 64
  fi
  case "$1" in
    --only-retirement) selection=retirement ;;
    --only-cutover-events) selection=cutover-events ;;
    *) echo "Usage: $0 [--only-retirement|--only-cutover-events]" >&2; exit 64 ;;
  esac
fi
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
pass=0; fail=0

BASE="$TMP/base"; mkdir -p "$BASE/tools"
(cd "$ROOT" && cp -r --parents contracts packages/wire/src tools/bin architecture/schemas/cutover.schema.json \
    architecture/schemas/unavailable-capabilities.schema.json architecture/manifests/unavailable-capabilities.json \
    docs/architecture/decisions/service-cells.md "$BASE"/ \
  && find apps -maxdepth 2 -name service.json -print0 | xargs -0 -I{} cp --parents {} "$BASE"/ \
  && find modules -mindepth 3 -maxdepth 3 -name composer.json -print0 | xargs -0 -I{} cp --parents {} "$BASE"/ \
  && find modules -path 'modules/*/*/src/Application/Ports/*' -name '*.php' -print0 | xargs -0 -I{} cp --parents {} "$BASE"/ \
  && find modules -path 'modules/*/*/src/Contracts/*.php' -print0 | xargs -0 -I{} cp --parents {} "$BASE"/ \
  && find modules -path 'modules/*/*/src/Infrastructure/Unavailable/*.php' -print0 | xargs -0 -I{} cp --parents {} "$BASE"/ \
  && find modules \( -path 'modules/*/*/src/*ServiceProvider.php' -o -path 'modules/*/*/src/Infrastructure/Providers/*ServiceProvider*.php' \) -print0 | xargs -0 -r cp --parents -t "$BASE"/ \
  && cp --parents modules/commerce/Marketplace/src/Domain/Market/Services/CourseCompleteness.php "$BASE"/ \
  && cp --parents modules/ai/AiCore/src/Infrastructure/ControLLM/EdufyTarifflerQuotaDebitAdapter.php modules/ai/AiCore/src/Infrastructure/ControLLM/CommerceWireQuotaDebitAdapter.php "$BASE"/ \
  && { find modules -path 'modules/*/*/src/Infrastructure/Clients/*/*.php' -print0 | xargs -0 -r -I{} cp --parents {} "$BASE"/; true; })
ln -s "$ROOT/tools/vendor" "$BASE/tools/vendor"
# The N2 adapter fixtures are written into SchoolOrg's Unavailable tree; P4.3 retired its last real adapter there.
mkdir -p "$BASE/modules/school/SchoolOrg/src/Infrastructure/Unavailable"
copy() { local d="$TMP/ws"; rm -rf "$d"; cp -a "$BASE" "$d"; echo "$d"; }

expect() { # name, expected exit, regex, workspace dir
  local name="$1" want="$2" re="$3" d="$4" out code
  out="$(php "$d/tools/bin/contracts" check 2>&1)"; code=$?
  last_check_output="$out"
  if [ "$code" = "$want" ] && grep -Eq -- "$re" <<<"$out"; then
    pass=$((pass+1)); echo "PASS $name (exit $code)"
  else
    fail=$((fail+1)); echo "FAIL $name: exit $code (want $want), output:"; echo "$out" | head -20
  fi
}
jq_edit() { # file, php expression on $j (writes a new inode)
  php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); '"$2"'; $t=$f.".tmp"; file_put_contents($t, json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n"); rename($t,$f);' "$1"
}

compat() { # name, expected exit, regex, workspace dir, optional baseline contracts dir
  local name="$1" want="$2" re="$3" d="$4" out code
  out="$(php "$d/tools/bin/contracts" compat --base-dir="${5:-$BASE/contracts}" --dir="$d/contracts" 2>&1)"; code=$?
  if [ "$code" = "$want" ] && grep -Eq -- "$re" <<<"$out"; then
    pass=$((pass+1)); echo "PASS compat: $name (exit $code)"
  else
    fail=$((fail+1)); echo "FAIL compat: $name: exit $code (want $want), output:"; echo "$out" | head -20
  fi
}
CUTOVER=contracts/_cutover/adr-007.json

if [ "$selection" = all ]; then
d=$(copy); expect "baseline copy passes" 0 '"errors":0' "$d"

# Current owner catalog: 171 operations (exact identity match with apps/*/service.json provides.http).
d=$(copy); expect "domain metadata accepted" 0 '"operations":171,.*"errors":0' "$d"

# Independent oracle: the existing owner service declarations, never the catalog under test.
# Compare exact identities as well as cardinality, so an equal-size substitution cannot pass.
inventory() {
  php -r '
    $expected=[]; $actual=[];
    foreach (glob($argv[1]."/apps/*/service.json") as $file) {
        $service=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        array_push($expected,...$service["provides"]["http"]);
    }
    foreach (glob($argv[2]."/contracts/*/http/v1/operations.json") as $file) {
        $catalog=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        array_push($actual,...array_column($catalog["operations"],"id"));
    }
    sort($expected); sort($actual);
    $added=array_values(array_diff($actual,$expected)); $removed=array_values(array_diff($expected,$actual));
    echo json_encode(["added"=>$added,"removed"=>$removed],JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(count($expected)===171 && count(array_unique($expected))===171 && $actual===$expected ? 0 : 1);
  ' "$ROOT" "$1"
}
d=$(copy)
if out=$(inventory "$d"); then
  pass=$((pass+1)); echo "PASS exact operation inventory from owner declarations: $out"
else
  fail=$((fail+1)); echo "FAIL exact operation inventory from owner declarations: $out"
fi
d=$(copy)
jq_edit "$d/contracts/platform/http/v1/operations.json" '$i=array_search("platform.transcript_cleanup.authorize",array_column($j["operations"],"id"),true); if($i===false)exit(1); $j["operations"][$i]["id"]="platform.transcript_cleanup.substituted";'
if out=$(inventory "$d"); then
  fail=$((fail+1)); echo "FAIL inventory accepted an equal-size substituted operation"
elif [ "$out" = '{"added":["platform.transcript_cleanup.substituted"],"removed":["platform.transcript_cleanup.authorize"]}' ]; then
  pass=$((pass+1)); echo "PASS inventory rejects equal-size substitution: $out"
else
  fail=$((fail+1)); echo "FAIL inventory substitution diagnostics: $out"
fi

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$i=array_search("government.territories.read", array_column($j["operations"], "id"), true); if($i===false)exit(1); unset($j["operations"][$i]["implemented_in"]);'
expect "missing implementation reference" 1 "government.territories.read: implemented_in must equal contract:government.territories.read" "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$i=array_search("government.territories.read", array_column($j["operations"], "id"), true); if($i===false)exit(1); $j["operations"][$i]["implemented_in"]="C2.1";'
expect "legacy schedule on current input" 1 "government.territories.read: implemented_in must equal contract:government.territories.read" "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$i=array_search("government.territories.read", array_column($j["operations"], "id"), true); if($i===false)exit(1); $j["operations"][$i]["implemented_in"]="contract:government.unknown.read";'
expect "unknown contract reference" 1 "government.territories.read: implemented_in must equal contract:government.territories.read" "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$i=array_search("government.territories.read", array_column($j["operations"], "id"), true); if($i===false)exit(1); $j["operations"][$i]["implemented_in"]="contract:identity.account_reader.exists";'
expect "foreign operation reference" 1 "government.territories.read: implemented_in must equal contract:government.territories.read" "$d"

# ---- Derived consumer ports (no migration inputs) --------------------------------------------------------------
edit_port() { # disposable workspace, PHP expression on the real SchoolOrg consumer port
  jq_edit "$1/contracts/government/http/v1/operations.json" '$i=array_search("government.territories.read", array_column($j["operations"], "id"), true); if($i===false)exit(1); $p=&$j["operations"][$i]["ports"][0]; '"$2"
}
PORT=modules/school/SchoolOrg/src/Application/Ports/Government/TerritoryReader.php
COMPOSER=modules/school/SchoolOrg/composer.json

d=$(copy); [ ! -e "$d/architecture/ledger" ] && [ ! -e "$d/architecture/archive" ] && [ ! -e "$d/plans" ] || exit 1
expect "consumer checks need no migration or plan tree" 0 '"consumer_ports":[1-9][0-9]*,.*"errors":0' "$d"

for field in consumer_service consumer_module port method; do
  d=$(copy); edit_port "$d" 'unset($p["'"$field"'"]);'
  expect "consumer port requires $field" 1 "government.territories.read ports\\[0\\]: $field" "$d"
done

d=$(copy); edit_port "$d" '$p["consumer_service"]="nosuch";'
expect "consumer service must exist" 1 "consumer_service must name an existing service" "$d"

d=$(copy); edit_port "$d" '$p["consumer_module"]="AiCore";'
expect "module must belong to its consumer service" 1 "consumer_module must belong to apps/school/service.json modules" "$d"

d=$(copy); rm "$d/$COMPOSER"
expect "consumer module requires composer metadata" 1 "cannot read module composer.json" "$d"

d=$(copy); jq_edit "$d/$COMPOSER" '$j["autoload"]["psr-4"]=[];'
expect "port must resolve through production PSR-4" 1 "port must resolve to an interface file through module PSR-4" "$d"

d=$(copy); rm "$d/$PORT"
expect "port interface file must exist" 1 "port must resolve to an interface file through module PSR-4" "$d"

d=$(copy); php -r '$f=$argv[1]; file_put_contents($f,str_replace("interface TerritoryReader","class TerritoryReader",file_get_contents($f)));' "$d/$PORT"
expect "port file must declare the named interface" 1 "is not an interface" "$d"

d=$(copy); edit_port "$d" '$p["method"]="read";'
expect "method must be declared in the interface" 1 "method must be declared in interface" "$d"

d=$(copy); printf '<?php\nnamespace SchoolOrg\\Application\\Ports\\Government;\ninterface TerritoryReader {\n/** public function activePair(); */\npublic const NOTE = "function activePair(";\n}\n' > "$d/$PORT"
expect "comments and strings cannot declare a port method" 1 "method must be declared in interface" "$d"

d=$(copy); mkdir "$d/modules/school/SchoolOrg/ports"
mv "$d/$PORT" "$d/modules/school/SchoolOrg/ports/TerritoryReader.php"
jq_edit "$d/$COMPOSER" '$j["autoload"]["psr-4"]["SchoolOrg\\Application\\Ports\\Government\\"]=["missing/","ports/"];'
expect "specific PSR-4 prefix and directory arrays resolve without loading code" 0 '"errors":0' "$d"

for adapter in '"SchoolOrg\\Infrastructure\\Unavailable\\TerritoryReader"' '""' 'null'; do
  d=$(copy); edit_port "$d" '$p["unavailable_adapter"]='"$adapter"';'
  expect "unavailable adapter must resolve ($adapter)" 1 "unavailable_adapter must resolve to an existing file through module PSR-4" "$d"
done

# N2: a reference accounts for an adapter only inside this module's Unavailable tree,
# and only when nominal ancestry reaches the declared interface. No fixture code is loaded.
ADAPTER=modules/school/SchoolOrg/src/Infrastructure/Unavailable/TerritoryReader.php
adapter_fixture() {
  printf '<?php\nnamespace SchoolOrg\\Infrastructure\\Unavailable;\n%s\n' "$2" > "$1/$ADAPTER"
  edit_port "$1" '$p["unavailable_adapter"]="SchoolOrg\\Infrastructure\\Unavailable\\TerritoryReader";'
}
d=$(copy); adapter_fixture "$d" 'final class TerritoryReader implements \SchoolOrg\Application\Ports\Government\TerritoryReader {}'
expect "operation adapter implements its declared port" 0 '"errors":0' "$d"
d=$(copy); adapter_fixture "$d" 'final class TerritoryReader implements \SchoolOrg\Application\Ports\Identity\AccountGrants {}'
expect "operation adapter cannot account for the wrong port" 1 'unavailable_adapter must implement its declared port' "$d"
d=$(copy); adapter_fixture "$d" 'interface TerritoryReader extends \SchoolOrg\Application\Ports\Government\TerritoryReader {}'
expect "operation adapter must declare a class" 1 'unavailable_adapter must implement its declared port' "$d"
d=$(copy); adapter_fixture "$d" 'final class TerritoryReader implements \SchoolOrg\Application\Ports\Government\TerritoryReader {}'
mkdir -p "$d/modules/school/SchoolOrg/src/Infrastructure/Clients/Government"
mv "$d/$ADAPTER" "$d/modules/school/SchoolOrg/src/Infrastructure/Clients/Government/TerritoryReader.php"
jq_edit "$d/$COMPOSER" '$j["autoload"]["psr-4"]["SchoolOrg\\Infrastructure\\Unavailable\\"]="src/Infrastructure/Clients/Government/";'
expect "PSR-4 cannot move an operation adapter outside Unavailable" 1 'unavailable_adapter must resolve inside the consumer module src/Infrastructure/Unavailable' "$d"
d=$(copy); adapter_fixture "$d" 'final class TerritoryReader implements \SchoolOrg\Application\Ports\Government\ChildTerritoryReader {}'
printf '%s\n' '<?php namespace SchoolOrg\Application\Ports\Government; use SchoolOrg\Application\Ports\Government\TerritoryReader as BasePort; interface ChildTerritoryReader extends BasePort {}' > "$d/modules/school/SchoolOrg/src/Application/Ports/Government/ChildTerritoryReader.php"
expect "adapter inherits its declared port through an aliased child interface" 0 '"errors":0' "$d"
d=$(copy); adapter_fixture "$d" 'class ParentTerritoryReader implements \SchoolOrg\Application\Ports\Government\TerritoryReader {}'
mv "$d/$ADAPTER" "$d/modules/school/SchoolOrg/src/Infrastructure/Unavailable/ParentTerritoryReader.php"
printf '%s\n' '<?php namespace SchoolOrg\Infrastructure\Unavailable; final class TerritoryReader extends ParentTerritoryReader {}' > "$d/$ADAPTER"
edit_port "$d" '$p["unavailable_adapter"]="SchoolOrg\\Infrastructure\\Unavailable\\ParentTerritoryReader";'
# Account for both actual files with existing port entries; no operation is fabricated.
jq_edit "$d/contracts/government/http/v1/operations.json" '$i=array_search("government.territories.read",array_column($j["operations"],"id"),true); $p=$j["operations"][$i]["ports"][0]; $p["unavailable_adapter"]="SchoolOrg\\Infrastructure\\Unavailable\\TerritoryReader"; $j["operations"][$i]["ports"][]=$p;'
expect "adapter inherits its declared port through a parent class" 0 '"errors":0' "$d"
d=$(copy); adapter_fixture "$d" 'final class TerritoryReader implements \SchoolOrg\Application\Ports\Government\TerritoryReader {}'
mv "$d/modules/school/SchoolOrg/src/Infrastructure/Unavailable" "$d/modules/school/SchoolOrg/foreign-unavailable"
ln -s ../../foreign-unavailable "$d/modules/school/SchoolOrg/src/Infrastructure/Unavailable"
expect "a symlink cannot move the Unavailable directory outside src" 1 'unavailable_adapter must resolve inside the consumer module src/Infrastructure/Unavailable' "$d"
d=$(copy); adapter_fixture "$d" 'final class TerritoryReader implements \SchoolOrg\Application\Ports\Government\ChildTerritoryReader {}'
printf '%s\n' '<?php namespace SchoolOrg\Application\Ports\Government; interface ChildTerritoryReader extends ChildTerritoryReader {}' > "$d/modules/school/SchoolOrg/src/Application/Ports/Government/ChildTerritoryReader.php"
expect "cyclic interface ancestry cannot satisfy a port" 1 'unavailable_adapter must implement its declared port' "$d"

d=$(copy); printf '<?php\nclass Rogue { public function first() { throw new CapabilityUnavailable("school.government.secret_port.read", "government", "wire_not_configured"); } public function second() { throw new CapabilityUnavailable("school.government.secret_port.read", "government", "wire_not_configured"); } }\n' > "$d/modules/school/SchoolOrg/src/Infrastructure/Unavailable/Rogue.php"
expect "unreferenced unavailable adapter blocks the gate" 1 'Rogue.php: unavailable adapter is not referenced' "$d"

for body in 'throw new \Edufy\Runtime\CapabilityUnavailable("x", "school", "pending");' \
  'throw new Missing("x");' 'return true;' ''; do
  d=$(copy); printf '<?php class Rogue { public function read() { %s } }\n' "$body" > "$d/modules/school/SchoolOrg/src/Infrastructure/Unavailable/Rogue.php"
  expect "orphan blocks regardless of throw syntax ($body)" 1 'Rogue.php: unavailable adapter is not referenced' "$d"
done

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$i=array_search("government.territories.read",array_column($j["operations"],"id"),true); unset($j["operations"][$i]["ports"]);'
expect "absent ports mean an empty consumer list" 0 '"errors":0' "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$j["operations"][0]["ports"]=null;'
expect "explicit null ports are invalid" 1 'ports must be a list' "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$j["operations"][0]["ports"]="invalid";'
expect "ports must be a list" 1 "ports must be a list" "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$j["operations"][0]["ports"]=[null];'
expect "port entries must be objects" 1 "port entry must be an object" "$d"

# ---- Service declarations and wire schemas ---------------------------------------------------------------------

d=$(copy); jq_edit "$d/apps/school/service.json" '$j["consumes"]["http"][]="government.jurisdictions.purge";'
expect "consumes an op the owner does not provide" 1 "consumes government.jurisdictions.purge which government does not provide" "$d"

d=$(copy); jq_edit "$d/apps/government/service.json" 'array_pop($j["provides"]["http"]);'
expect "provides drifts from operations.json" 1 "apps/government/service.json provides.http differs" "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$j["operations"][0]["examples"]["request"]["payload"]["unexpected"]=1;'
expect "example outside the owner schema" 1 "request example invalid" "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$j["operations"][0]["path"]="/rpc/Government/TerritoryReader::activePair";'
expect "operation path outside /internal/v1 (no RPC by class/method)" 1 "outside /internal/v1" "$d"

d=$(copy); mkdir -p "$d/modules/school/SchoolOrg/src/Infrastructure/Clients/Government"
printf "<?php\n\$client->call('government.jurisdictions.change', [], \$ctx);\n" > "$d/modules/school/SchoolOrg/src/Infrastructure/Clients/Government/Rogue.php"
expect "client calls an op not declared in consumes" 1 "calls government.jurisdictions.change which apps/school does not declare" "$d"

d=$(copy); jq_edit "$d/contracts/_shared/errors.json" 'array_pop($j["errors"]);'
expect "error catalogue drift" 1 "errors.json codes differ" "$d"

# ---- N/N-1 compatibility (tools/bin/contracts compat --base-dir=<N-1> --dir=<N>) ----------------------------------
GV=contracts/government/http/v1
d=$(copy); compat "unchanged contracts are compatible" 0 '"breaking":0' "$d"
d=$(copy); jq_edit "$d/$GV/territories.read.response.schema.json" '$j["properties"]["data"]["properties"]["result"]["required"]=["country_id","region_id","country_code"]; unset($j["properties"]["data"]["properties"]["result"]["properties"]["region_code"]);'
compat "response field dropped (N-1 consumer needs it)" 1 "government.territories.read response .*property region_code" "$d"
d=$(copy); jq_edit "$d/$GV/territories.read.response.schema.json" '$j["properties"]["data"]["properties"]["result"]["properties"]["country_id"]["type"]="integer";'
compat "response field type changed" 1 "territories.read response /properties/data/properties/result/properties/country_id: .*type integer" "$d"
d=$(copy); jq_edit "$d/$GV/territories.read.request.schema.json" '$j["properties"]["payload"]["required"][]="district_code"; $j["properties"]["payload"]["properties"]["district_code"]=["type"=>"string"];'
compat "request gains a required field" 1 "territories.read request .*property district_code became required" "$d"
d=$(copy); jq_edit "$d/$GV/territories.read.request.schema.json" '$j["properties"]["payload"]["required"]=["country_code"];'
compat "request widening (field becomes optional) is compatible" 0 '"breaking":0' "$d"
d=$(copy); jq_edit "$d/$GV/operations.json" '$j["operations"]=array_values(array_filter($j["operations"], fn($o)=>$o["id"]!=="government.territories.read"));'
compat "operation removed" 1 "government.territories.read: operation removed" "$d"
d=$(copy); jq_edit "$d/$GV/operations.json" '$j["operations"]=array_values(array_filter($j["operations"], fn($o)=>$o["id"]!=="government.territories.read")); $j["breaking_changes"]=[["operation"=>"government.territories.read","reason"=>"negative probe","change_id"=>"draft-compatibility:government.territories.read"]];'
compat "draft operation removed with an owner waiver" 0 '"waived":1' "$d"
WAIVER="$TMP/waiver"; cp -a "$d" "$WAIVER"
for identity in missing empty malformed foreign legacy; do
  d=$(copy); cp "$WAIVER/$GV/operations.json" "$d/$GV/operations.json"
  jq_edit "$d/$GV/operations.json" 'if ("'"$identity"'"==="missing") { unset($j["breaking_changes"][0]["change_id"]); } elseif ("'"$identity"'"==="legacy") { unset($j["breaking_changes"][0]["change_id"]); $j["breaking_changes"][0]["iteration"]="C2.1"; } else { $j["breaking_changes"][0]["change_id"]=match("'"$identity"'") { "empty"=>"", "malformed"=>"draft-compatibility:", default=>"draft-compatibility:government.jurisdictions.purge" }; }'
  compat "waiver rejects $identity change identity" 1 "government.territories.read: operation removed" "$d"
done
for reason in missing empty; do
  d=$(copy); cp "$WAIVER/$GV/operations.json" "$d/$GV/operations.json"
  jq_edit "$d/$GV/operations.json" 'if ("'"$reason"'"==="missing") { unset($j["breaking_changes"][0]["reason"]); } else { $j["breaking_changes"][0]["reason"]=""; }'
  compat "waiver rejects $reason reason" 1 "government.territories.read: operation removed" "$d"
done
d=$(copy); cp "$WAIVER/$GV/operations.json" "$d/$GV/operations.json"
jq_edit "$d/$GV/operations.json" '$j["breaking_changes"][0]["operation"]="government.jurisdictions.purge";'
compat "waiver cannot authorize another operation" 1 "government.territories.read: operation removed" "$d"
NON_DRAFT="$TMP/non-draft"; cp -a "$BASE/contracts" "$NON_DRAFT"
jq_edit "$NON_DRAFT/government/http/v1/operations.json" 'foreach ($j["operations"] as &$op) { if ($op["id"]==="government.territories.read") { $op["status"]="implemented"; } }'
d=$(copy); cp "$WAIVER/$GV/operations.json" "$d/$GV/operations.json"
compat "waiver cannot retire a non-draft operation" 1 "government.territories.read: operation removed" "$d" "$NON_DRAFT"
d=$(copy); jq_edit "$d/contracts/school/events/contingent.class_enrollment.reassigned/v1.schema.json" '$j["properties"]["payload"]["properties"]["student_id"]["format"]="date";'
compat "event payload format changed" 1 "event school/events/contingent.class_enrollment.reassigned/v1.schema.json .*format changed" "$d"
d=$(copy); jq_edit "$d/contracts/_shared/command.schema.json" '$j["required"][]="tenant";'
compat "shared command envelope gains a required field" 1 "_shared/command.schema.json .*tenant became required" "$d"

# ---- ADR-007 cutover: exact identities, reverse checks, and lossless event moves --------------------------------
cutover_operation() {
  jq_edit "$1/$CUTOVER" '$j["operations"][]=["operation"=>"government.territories.read","replacement"=>null,"reason"=>"cutover probe"];'
}
remove_cutover_operation() {
  jq_edit "$1/$GV/operations.json" '$j["operations"]=array_values(array_filter($j["operations"], fn($o)=>$o["id"]!=="government.territories.read"));'
}
ACTIVE="$TMP/active"; cp -a "$BASE/contracts" "$ACTIVE"
jq_edit "$ACTIVE/government/http/v1/operations.json" 'foreach ($j["operations"] as &$op) { if ($op["id"]==="government.territories.read") { $op["status"]="active"; } }'
d=$(copy); remove_cutover_operation "$d"
compat "active operation removal requires a cutover entry" 1 "government.territories.read: operation removed" "$d" "$ACTIVE"
d=$(copy); remove_cutover_operation "$d"; cutover_operation "$d"
compat "active operation removal with a cutover entry" 0 '"waived":1' "$d" "$ACTIVE"
d=$(copy); remove_cutover_operation "$d"; cutover_operation "$d"
compat "draft operation removal with a cutover entry" 0 '"waived":1' "$d"
d=$(copy); cutover_operation "$d"
expect "cutover entry cannot name a surviving operation" 1 "cutover operation government.territories.read still exists" "$d"
compat "cutover cannot waive changes to a surviving active operation" 1 "cutover operation government.territories.read still exists" "$d" "$ACTIVE"
d=$(copy); remove_cutover_operation "$d"; cutover_operation "$d"
jq_edit "$d/$CUTOVER" '$i=array_search("government.territories.read", array_column($j["operations"], "operation"), true); if($i===false)exit(1); $j["operations"][$i]["replacement"]="government.territories.read";'
expect "cutover replacement must exist" 1 "cutover replacement government.territories.read does not exist" "$d"
d=$(copy); remove_cutover_operation "$d"; cutover_operation "$d"
jq_edit "$d/$CUTOVER" '$i=array_search("government.territories.read", array_column($j["operations"], "operation"), true); if($i===false)exit(1); $j["operations"][$i]["replacement"]="government.jurisdictions.change";'
compat "cutover accepts an existing replacement" 0 '"waived":1' "$d" "$ACTIVE"
d=$(copy); remove_cutover_operation "$d"; cutover_operation "$d"
jq_edit "$d/$CUTOVER" '$j["operations"][]=["operation"=>"government.territories.read","replacement"=>null,"reason"=>"different reason"];'
expect "cutover rejects duplicate operation identities" 1 "duplicate cutover operations entry government.territories.read" "$d"
compat "duplicate cutover operation cannot bypass compat" 1 "duplicate cutover operations entry government.territories.read" "$d" "$ACTIVE"
d=$(copy); remove_cutover_operation "$d"; cutover_operation "$d"
cp "$d/$CUTOVER" "$d/contracts/_cutover/duplicate.json"
jq_edit "$d/contracts/_cutover/duplicate.json" '$j["owners_removed"]=[]; $j["events"]=[]; $j["operations"]=array_values(array_filter($j["operations"], fn($o)=>$o["operation"]==="government.territories.read")); if(count($j["operations"])!==1)exit(1);'
expect "cutover rejects duplicate identities across registry files" 1 "duplicate cutover operations entry government.territories.read" "$d"
d=$(copy); remove_cutover_operation "$d"; cutover_operation "$d"
mv "$d/$CUTOVER" "$d/contracts/_cutover/extra.json"
compat "cutover loads every registry file" 0 '"waived":1' "$d" "$ACTIVE"

for mutation in \
  '$j["unexpected"]=true;' \
  'unset($j["events"]);' \
  '$j["operations"]=(object)[];' \
  '$j["owners_removed"]=["school"];' \
  '$j["operations"]=[["operation"=>"government.territories.read","replacement"=>null,"reason"=>" "]];' \
  '$j["operations"]=[["operation"=>"government.territories.read","replacement"=>null,"reason"=>"probe","unexpected"=>true]];' \
  '$j["events"]=[["from"=>"../school/events/contingent.class_enrollment.reassigned/v1.schema.json","to"=>null,"reason"=>"probe"]];' \
  '$j["events"]=[["from"=>"school/events/contingent.class_enrollment.reassigned/v1.schema.json","to"=>null,"reason"=>"probe","unexpected"=>true]];'; do
  d=$(copy); jq_edit "$d/$CUTOVER" "$mutation"
  expect "cutover schema rejects $mutation" 1 "invalid cutover registry" "$d"
done
d=$(copy); printf '{broken' > "$d/$CUTOVER"
expect "cutover rejects invalid JSON" 1 "invalid cutover registry" "$d"
for adr in missing unlinked; do
  d=$(copy)
  if [ "$adr" = missing ]; then
    rm "$d/docs/architecture/decisions/service-cells.md"
  else
    printf 'ADR-007\n' > "$d/docs/architecture/decisions/service-cells.md"
  fi
  expect "cutover requires a linked ADR ($adr)" 1 "ADR missing or does not reference" "$d"
done
fi

if [ "$selection" != retirement ]; then
# The original event cases share one independent baseline and an active target
# owner. Existing owner/operation/event cutovers remain intact in every copy.
EVENT_FROM=school/events/contingent.class_enrollment.reassigned/v1.schema.json
EVENT_TO=content/events/contingent.class_enrollment.reassigned/v1.schema.json
event_owner=content
EVENT_BASE="$TMP/event-base"
cp -a "$BASE" "$EVENT_BASE" || exit 1
event_copy() {
  local d="$TMP/event-ws"
  rm -rf "$d"
  cp -a "$EVENT_BASE" "$d" || return 1
  echo "$d"
}
cutover_event() {
  php -r '$p=$argv[1]; $j=json_decode(file_get_contents($p),true); $j["events"][]=["from"=>$argv[2],"to"=>$argv[3]==="null"?null:$argv[3],"reason"=>"cutover probe"]; file_put_contents($p,json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$1/$CUTOVER" "$EVENT_FROM" "$2"
}
move_cutover_event() {
  mkdir -p "$(dirname "$1/contracts/$EVENT_TO")" || return 1
  mv "$1/contracts/$EVENT_FROM" "$1/contracts/$EVENT_TO" || return 1
  php /dev/stdin "$1" "$EVENT_FROM" "$EVENT_TO" "$event_owner" <<'PHP' || return 1
<?php
$root = $argv[1];
[$sourceOwner, , $name] = explode('/', $argv[2]);
$targetOwner = $argv[4];
$file = $root.'/contracts/'.$argv[3];
$schema = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$schema['$id'] = 'https://contracts.edufy.internal/'.$argv[3];
$schema['properties']['producer']['const'] = $targetOwner;
foreach ($schema['examples'] as &$example) {
    $example['producer'] = $targetOwner;
}
file_put_contents($file, json_encode($schema, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
foreach ([$sourceOwner, $targetOwner] as $owner) {
    $file = $root.'/apps/'.$owner.'/service.json';
    $service = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $events = array_values(array_filter($service['provides']['events'], static fn ($event) => $event !== $name));
    if ($owner === $targetOwner) {
        $events[] = $name;
    }
    sort($events);
    $service['provides']['events'] = $events;
    file_put_contents($file, json_encode($service, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
}
PHP
  cutover_event "$1" "$EVENT_TO"
}
event_controls() {
  # Controls use the real assertions and stay outside the original 102 cases.
  local pass=0 fail=0 d
  expect "event fixture baseline passes" 0 '"operations":[1-9][0-9]*,.*"events":[1-9][0-9]*,.*"errors":0' "$EVENT_BASE"
  compat "event fixture baseline is compatible" 0 '"base_events":[1-9][0-9]*,.*"breaking":0,"waived":0.*"errors":0' "$EVENT_BASE" "$EVENT_BASE/contracts"
  d=$(event_copy) || return 1
  move_cutover_event "$d" || return 1
  expect "event move fixture passes" 0 '"events":[1-9][0-9]*,.*"errors":0' "$d"
  echo "event fixture controls: $pass pass, $fail fail"
  [ "$pass" = 3 ] && [ "$fail" = 0 ]
}
event_controls || exit 1
d=$(event_copy) || exit 1; rm "$d/contracts/$EVENT_FROM"
compat "event removal requires a cutover entry" 1 "event $EVENT_FROM removed" "$d"
d=$(event_copy) || exit 1; rm "$d/contracts/$EVENT_FROM"; cutover_event "$d" null
compat "event removal with an exact cutover entry" 0 '"waived":1' "$d"
d=$(event_copy) || exit 1; move_cutover_event "$d"
jq_edit "$d/contracts/$EVENT_TO" '$j["properties"]["payload"]["properties"]["student_id"]["format"]="date";'
compat "cutover move rejects changed event payload" 1 "schema differs beyond producer" "$d"
d=$(event_copy) || exit 1; move_cutover_event "$d"
compat "cutover move permits only producer and location changes" 0 '"waived":1' "$d"
d=$(event_copy) || exit 1; move_cutover_event "$d"
jq_edit "$d/contracts/$EVENT_TO" '$j=array_reverse($j,true); $j["properties"]=array_reverse($j["properties"],true); $j["examples"][0]=array_reverse($j["examples"][0],true);'
compat "cutover event comparison canonicalizes object keys" 0 '"waived":1' "$d"
d=$(event_copy) || exit 1; move_cutover_event "$d"
jq_edit "$d/contracts/$EVENT_TO" '$j["examples"][0]["payload"]["student_id"]="01920000-0000-7000-8000-000000000002";'
compat "cutover move preserves example payloads" 1 "schema differs beyond producer" "$d"
d=$(event_copy) || exit 1; move_cutover_event "$d"
jq_edit "$d/contracts/$EVENT_TO" '$j["properties"]["payload"]["properties"]["producer"]=["type"=>"string"];'
compat "cutover does not ignore payload producer fields" 1 "schema differs beyond producer" "$d"
d=$(event_copy) || exit 1; cutover_event "$d" null
expect "cutover source event must be removed" 1 "cutover event $EVENT_FROM still exists" "$d"
d=$(event_copy) || exit 1; move_cutover_event "$d"; rm "$d/contracts/$EVENT_TO"
expect "cutover event target must exist" 1 "cutover event target $EVENT_TO does not exist" "$d"
compat "cutover missing target cannot waive event removal" 1 "cutover event target $EVENT_TO does not exist" "$d"
d=$(event_copy) || exit 1; rm "$d/contracts/$EVENT_FROM"; cutover_event "$d" null
jq_edit "$d/$CUTOVER" '$matches=array_values(array_filter($j["events"], fn($event)=>$event["from"]==="school/events/contingent.class_enrollment.reassigned/v1.schema.json")); if(count($matches)!==1)exit(1); $duplicate=$matches[0]; $duplicate["reason"]="different reason"; $j["events"][]=$duplicate;'
expect "cutover rejects duplicate source event identities" 1 "duplicate cutover events entry $EVENT_FROM" "$d"
fi

# Historical cutover identities are built inside the disposable copy, keeping the
# live-source cells search useful after these owners have actually been removed.
retired_owner=learn""ing
retirement_fixture() {
  local fixture="$1"
  cp -a "$BASE" "$fixture" || return 1
  rm -rf "$fixture/contracts/$retired_owner" "$fixture/contracts/_cutover"
  mkdir -p "$fixture/contracts/$retired_owner/http/v1" "$fixture/contracts/_cutover" "$fixture/apps/$retired_owner"
  # PHP source is literal; fixture paths and the historical owner are data arguments.
  php /dev/stdin "$fixture" "$retired_owner" <<'PHP'
<?php
$root = $argv[1];
$owner = $argv[2];
$id = $owner.'.capabilities.discover';
$write = static function (string $path, array $data) use ($root): void {
    if (file_put_contents($root.'/'.$path, json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n") === false) {
        exit(1);
    }
};
$service = 'apps/'.$owner.'/service.json';
$metadata = is_file($root.'/'.$service) ? json_decode(file_get_contents($root.'/'.$service), true, 512, JSON_THROW_ON_ERROR) : ['id' => $owner, 'modules' => []];
$metadata['provides'] = ['http' => [$id], 'events' => []];
$metadata['consumes'] = ['http' => [], 'events' => []];
$write($service, $metadata);
$write('contracts/_cutover/adr-007.json', [
    'adr' => 'docs/architecture/decisions/service-cells.md',
    'owners_removed' => [], 'operations' => [], 'events' => [],
]);
$uuid = '01920000-0000-7000-8000-000000000001';
$write('contracts/'.$owner.'/http/v1/operations.json', [
    'owner' => $owner, 'version' => 'v1', 'operations' => [[
        'id' => $id, 'method' => 'POST', 'path' => '/internal/v1/capabilities/discover',
        'kind' => 'query', 'idempotent' => true, 'idempotency_retention_days' => 7,
        'timeout_class' => 'default', 'status' => 'active', 'implemented_in' => 'contract:'.$id,
        'request' => 'capabilities.discover.request.schema.json',
        'responses' => ['200' => 'capabilities.discover.response.schema.json', 'error' => '../../../_shared/error.schema.json'],
        'ports' => [], 'examples' => [
            'request' => ['operation_id' => $uuid, 'correlation_id' => $uuid, 'causation_id' => null,
                'actor_credential' => null, 'scope' => ['type' => 'school', 'owner' => $owner, 'id' => $uuid, 'purpose' => 'capabilities.discover'],
                'payload' => new stdClass],
            'response' => ['operation_id' => $uuid, 'status' => 'done', 'revision' => null, 'data' => new stdClass],
        ],
    ]],
]);
foreach (['request' => 'command', 'response' => 'success'] as $side => $envelope) {
    $path = $owner.'/http/v1/capabilities.discover.'.$side.'.schema.json';
    $write('contracts/'.$path, [
        '$schema' => 'https://json-schema.org/draft/2020-12/schema',
        '$id' => 'https://contracts.edufy.internal/'.$path,
        '$ref' => 'https://contracts.edufy.internal/_shared/'.$envelope.'.schema.json',
    ]);
}
PHP
}
retirement_controls() {
  # Reuse the real assertions, but keep controls out of the original 102-case count.
  local pass=0 fail=0
  expect "retirement fixture baseline passes" 0 '"operations":[1-9][0-9]*,.*"errors":0' "$RETIREMENT_BASE"
  compat "retirement fixture baseline is compatible" 0 '"base_operations":[1-9][0-9]*,.*"breaking":0,"waived":0.*"errors":0' "$RETIREMENT_BASE" "$RETIREMENT_BASE/contracts"
  echo "retirement fixture controls: $pass pass, $fail fail"
  [ "$pass" = 2 ] && [ "$fail" = 0 ]
}
retirement_copy() {
  local d="$TMP/retirement-ws"
  rm -rf "$d"
  cp -a "$RETIREMENT_BASE" "$d" || return 1
  echo "$d"
}
if [ "$selection" != cutover-events ]; then
RETIREMENT_BASE="$TMP/retirement-base"
retirement_fixture "$RETIREMENT_BASE" || exit 1
retirement_controls || exit 1
d=$(retirement_copy) || exit 1
jq_edit "$d/$CUTOVER" '$j["owners_removed"]=['"\"$retired_owner\""'];'
expect "cutover owner must be removed" 1 "cutover owner learning still exists" "$d"
d=$(retirement_copy) || exit 1
jq_edit "$d/$CUTOVER" '$j["owners_removed"]=['"\"$retired_owner\""','"\"$retired_owner\""'];'
expect "cutover rejects duplicate owner entries" 1 "invalid cutover registry" "$d"
d=$(retirement_copy) || exit 1
rm -rf "$d/contracts/$retired_owner"
jq_edit "$d/$CUTOVER" '$j["operations"][]=["operation"=>"learning.capabilities.discover","replacement"=>null,"reason"=>"cutover probe"];'
compat "operation entry alone cannot retire an owner" 1 "owner learning removed" "$d" "$RETIREMENT_BASE/contracts"
jq_edit "$d/$CUTOVER" '$j["owners_removed"]=['"\"$retired_owner\""'];'
compat "cutover permits a listed owner and its listed operation" 0 '"waived":2' "$d" "$RETIREMENT_BASE/contracts"
d=$(retirement_copy) || exit 1
rm -rf "$d/contracts/$retired_owner"
jq_edit "$d/$CUTOVER" '$j["owners_removed"]=['"\"$retired_owner\""'];'
compat "owner entry alone cannot retire its operations" 1 "learning.capabilities.discover: operation removed" "$d" "$RETIREMENT_BASE/contracts"
fi

echo "contracts negatives: $pass pass, $fail fail"
case "$selection" in
  all) expected_cases=104 ;; # Original 102 + exact inventory positive + equal-size substitution negative.
  retirement) expected_cases=5 ;;
  cutover-events) expected_cases=11 ;;
  *) exit 64 ;;
esac
[ "$((pass+fail))" = "$expected_cases" ] && [ "$fail" = 0 ]
