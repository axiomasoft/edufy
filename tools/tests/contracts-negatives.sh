#!/usr/bin/env bash
# Negatives for tools/bin/contracts check (A5.1): each mutation of a disposable copy of contracts/, service.json,
# ledgers and consumer adapter sources must fail with a precise message; the unmodified copy must pass.
# Never mutates the repository. Needs tools/vendor (composer -d tools install); run in the tools container or CI.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
pass=0; fail=0

BASE="$TMP/base"; mkdir -p "$BASE/tools" "$BASE/architecture/ledger"
(cd "$ROOT" && cp -r --parents contracts packages/wire/src tools/bin "$BASE"/ \
  && find apps -maxdepth 2 -name service.json -print0 | xargs -0 -I{} cp --parents {} "$BASE"/ \
  && cp architecture/ledger/code-links.json architecture/ledger/data-links.json architecture/ledger/hybrid-progress.json architecture/ledger/closed-iteration-debt.json "$BASE/architecture/ledger/" \
  && cp --parents plans/2026.10.08-№2-EDUFY-HYBRID/status.json "$BASE"/ \
  && find modules -path 'modules/*/*/src/Infrastructure/Unavailable/*.php' -print0 | xargs -0 -I{} cp --parents {} "$BASE"/ \
  && { find modules -path 'modules/*/*/src/Infrastructure/Clients/*/*.php' -print0 | xargs -0 -r -I{} cp --parents {} "$BASE"/; true; })
ln -s "$ROOT/tools/vendor" "$BASE/tools/vendor"
copy() { local d="$TMP/ws"; rm -rf "$d"; cp -a "$BASE" "$d"; echo "$d"; }

expect() { # name, expected exit, regex, workspace dir
  local name="$1" want="$2" re="$3" d="$4" out code
  out="$(php "$d/tools/bin/contracts" check 2>&1)"; code=$?
  if [ "$code" = "$want" ] && grep -Eq -- "$re" <<<"$out"; then
    pass=$((pass+1)); echo "PASS $name (exit $code)"
  else
    fail=$((fail+1)); echo "FAIL $name: exit $code (want $want), output:"; echo "$out" | head -20
  fi
}
jq_edit() { # file, php expression on $j (writes a new inode)
  php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); '"$2"'; $t=$f.".tmp"; file_put_contents($t, json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n"); rename($t,$f);' "$1"
}
HP=architecture/ledger/hybrid-progress.json

d=$(copy); expect "baseline copy passes" 0 '"errors":0' "$d"

d=$(copy); expect "domain metadata accepted" 0 '"operations":223,.*"errors":0' "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$i=array_search("government.territories.read", array_column($j["operations"], "id"), true); if($i===false)exit(1); unset($j["operations"][$i]["implemented_in"]);'
expect "missing implementation reference" 1 "government.territories.read: implemented_in must equal contract:government.territories.read" "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$i=array_search("government.territories.read", array_column($j["operations"], "id"), true); if($i===false)exit(1); $j["operations"][$i]["implemented_in"]="C2.1";'
expect "legacy schedule on current input" 1 "government.territories.read: implemented_in must equal contract:government.territories.read" "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$i=array_search("government.territories.read", array_column($j["operations"], "id"), true); if($i===false)exit(1); $j["operations"][$i]["implemented_in"]="contract:government.unknown.read";'
expect "unknown contract reference" 1 "government.territories.read: implemented_in must equal contract:government.territories.read" "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$i=array_search("government.territories.read", array_column($j["operations"], "id"), true); if($i===false)exit(1); $j["operations"][$i]["implemented_in"]="contract:identity.account_reader.exists";'
expect "foreign operation reference" 1 "government.territories.read: implemented_in must equal contract:government.territories.read" "$d"

d=$(copy); jq_edit "$d/$HP" 'array_shift($j["runtime_links"]["a5_1"]["links"]);'
expect "cross-service ledger link not marked" 1 "ledger link .* is not marked in a5_1" "$d"

d=$(copy); jq_edit "$d/$HP" '$j["runtime_links"]["a5_1"]["links"][0]["kind"]="later";'
expect "unknown link kind" 1 "kind later" "$d"

d=$(copy); jq_edit "$d/$HP" 'foreach($j["runtime_links"]["a5_1"]["links"] as $i=>$l){ if($l["kind"]==="api"){ $j["runtime_links"]["a5_1"]["links"][$i]["contract"]=["school.anything.goes"]; break; } }'
expect "api link with an undeclared contract op" 1 "unknown contract op school.anything.goes" "$d"

d=$(copy); jq_edit "$d/apps/school/service.json" '$j["consumes"]["http"][]="government.jurisdictions.purge";'
expect "consumes an op the owner does not provide" 1 "consumes government.jurisdictions.purge which government does not provide" "$d"

d=$(copy); jq_edit "$d/apps/government/service.json" 'array_pop($j["provides"]["http"]);'
expect "provides drifts from operations.json" 1 "apps/government/service.json provides.http differs" "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$j["operations"][0]["examples"]["request"]["payload"]["unexpected"]=1;'
expect "example outside the owner schema" 1 "request example invalid" "$d"

d=$(copy); jq_edit "$d/contracts/government/http/v1/operations.json" '$j["operations"][0]["path"]="/rpc/Government/TerritoryReader::activePair";'
expect "operation path outside /internal/v1 (no RPC by class/method)" 1 "outside /internal/v1" "$d"

d=$(copy); mkdir -p "$d/modules/school/SchoolOrg/src/Infrastructure/Unavailable"
printf "<?php\nthrow new CapabilityUnavailable('school.government.secret_port.read', 'government', 'pending:C2.1');\n" > "$d/modules/school/SchoolOrg/src/Infrastructure/Unavailable/Rogue.php"
expect "consumer port without ledger marking" 1 "unmarked consumer port school.government.secret_port.read" "$d"

d=$(copy); f="$d/modules/ai/AiCore/src/Infrastructure/Unavailable/CommerceEntitlementPort.php"
jq_edit "$d/plans/2026.10.08-№2-EDUFY-HYBRID/status.json" '$j["iterations"]["C4.1"]["status"]="done";'
php -r '$p=$argv[1]; $s=file_get_contents($p); $s=preg_replace("/(new CapabilityUnavailable\(\x27ai[.]commerce[.]entitlement_port[.]isAgentEnabled\x27, \x27commerce\x27, )\x27[^\x27]+\x27/", "$1\x27pending:C4.1\x27", $s, -1, $n); if ($n !== 1) { fwrite(STDERR, "closed-iteration fixture mutation must match exactly once\n"); exit(1); } file_put_contents($p, $s);' "$f" || exit 1
expect "consumer port unavailable on a closed iteration" 1 "closed-refs: ai.commerce.entitlement_port.isAgentEnabled is unavailable as pending:C4.1, but C4.1 is closed" "$d"

d=$(copy); jq_edit "$d/architecture/ledger/closed-iteration-debt.json" '$j["ops"]["ai.ghost.port.read"]="B2.1";'
expect "closed-iteration debt entry without code" 1 "debt entry ai.ghost.port.read => B2.1 no longer matches" "$d"

d=$(copy); mkdir -p "$d/modules/school/SchoolOrg/src/Infrastructure/Clients/Government"
printf "<?php\n\$client->call('government.jurisdictions.change', [], \$ctx);\n" > "$d/modules/school/SchoolOrg/src/Infrastructure/Clients/Government/Rogue.php"
expect "client calls an op not declared in consumes" 1 "calls government.jurisdictions.change which apps/school does not declare" "$d"

d=$(copy); jq_edit "$d/contracts/_shared/errors.json" 'array_pop($j["errors"]);'
expect "error catalogue drift" 1 "errors.json codes differ" "$d"

# ---- A5.2: N/N-1 compatibility (tools/bin/contracts compat --base-dir=<N-1> --dir=<N>) ------------------------------
compat() { # name, expected exit, regex, workspace dir
  local name="$1" want="$2" re="$3" d="$4" out code
  out="$(php "$d/tools/bin/contracts" compat --base-dir="$BASE/contracts" --dir="$d/contracts" 2>&1)"; code=$?
  if [ "$code" = "$want" ] && grep -Eq -- "$re" <<<"$out"; then
    pass=$((pass+1)); echo "PASS compat: $name (exit $code)"
  else
    fail=$((fail+1)); echo "FAIL compat: $name: exit $code (want $want), output:"; echo "$out" | head -20
  fi
}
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
d=$(copy); jq_edit "$d/$GV/operations.json" '$j["operations"]=array_values(array_filter($j["operations"], fn($o)=>$o["id"]!=="government.territories.read")); $j["breaking_changes"]=[["operation"=>"government.territories.read","reason"=>"negative probe","iteration"=>"C2.1"]];'
compat "draft operation removed with an owner waiver" 0 '"waived":1' "$d"
d=$(copy); jq_edit "$d/contracts/school/events/contingent.class_enrollment.reassigned/v1.schema.json" '$j["properties"]["payload"]["properties"]["student_id"]["format"]="date";'
compat "event payload format changed" 1 "event school/events/contingent.class_enrollment.reassigned/v1.schema.json .*format changed" "$d"
d=$(copy); jq_edit "$d/contracts/_shared/command.schema.json" '$j["required"][]="tenant";'
compat "shared command envelope gains a required field" 1 "_shared/command.schema.json .*tenant became required" "$d"

echo "contracts negatives: $pass pass, $fail fail"
[ "$fail" = 0 ]
