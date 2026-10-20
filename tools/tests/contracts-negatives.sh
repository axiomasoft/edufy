#!/usr/bin/env bash
# Negatives for tools/bin/contracts check: each mutation of a disposable copy of contracts/, service.json,
# ledgers and consumer adapter sources must fail with a precise message; the unmodified copy must pass.
# Never mutates the repository. Needs tools/vendor (composer -d tools install); run in the tools container or CI.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
pass=0; fail=0

BASE="$TMP/base"; mkdir -p "$BASE/tools" "$BASE/architecture/ledger"
(cd "$ROOT" && cp -r --parents contracts packages/wire/src tools/bin architecture/schemas/cutover.schema.json \
    docs/03_Dev/ADR/ADR-007_service_cells_target_architecture.md "$BASE"/ \
  && find apps -maxdepth 2 -name service.json -print0 | xargs -0 -I{} cp --parents {} "$BASE"/ \
  && cp architecture/ledger/code-links.json architecture/ledger/data-links.json architecture/ledger/hybrid-progress.json architecture/ledger/closed-iteration-debt.json "$BASE/architecture/ledger/" \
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

d=$(copy); jq_edit "$d/$HP" 'unset($j["runtime_links"]["current"]);'
expect "current boundary input missing" 1 "hybrid-progress runtime_links.current missing" "$d"

d=$(copy); jq_edit "$d/$HP" '$j["runtime_links"]["current"]["schema_version"]="unknown";'
expect "unsupported current boundary schema" 1 "runtime_links.current invalid schema_version" "$d"

d=$(copy); jq_edit "$d/$HP" 'array_shift($j["runtime_links"]["current"]["links"]);'
expect "cross-service ledger link not marked" 1 "ledger link .* is not marked in current" "$d"

d=$(copy); jq_edit "$d/$HP" '$j["runtime_links"]["current"]["links"][0]["kind"]="later";'
expect "unknown link kind" 1 "kind later" "$d"

d=$(copy); jq_edit "$d/$HP" 'foreach($j["runtime_links"]["current"]["links"] as $i=>$l){ if($l["kind"]==="api"){ $j["runtime_links"]["current"]["links"][$i]["contract"]=["school.anything.goes"]; break; } }'
expect "api link with an undeclared contract op" 1 "unknown contract op school.anything.goes" "$d"

d=$(copy); jq_edit "$d/$HP" 'foreach($j["runtime_links"]["current"]["links"] as $i=>$l){ if($l["kind"]==="api"){ unset($j["runtime_links"]["current"]["links"][$i]["contract"]); break; } }'
expect "api link without a contract" 1 "api without contract" "$d"

d=$(copy); jq_edit "$d/$HP" 'foreach($j["runtime_links"]["current"]["links"] as $i=>$l){ if($l["kind"]==="event"){ $j["runtime_links"]["current"]["links"][$i]["contract"]=["contracts/school/events/unknown/v1.schema.json"]; break; } }'
expect "event link with a missing contract" 1 "missing event contract contracts/school/events/unknown/v1.schema.json" "$d"

for kind in api event K1 K2 removed blocked; do
  for mutation in missing empty wrong; do
    d=$(copy); jq_edit "$d/$HP" 'foreach($j["runtime_links"]["current"]["links"] as $i=>$l){ if($l["kind"]==="'"$kind"'"){ if("'"$mutation"'"==="missing"){unset($j["runtime_links"]["current"]["links"][$i]["implementation_obligation"]);}else{$j["runtime_links"]["current"]["links"][$i]["implementation_obligation"]="'"$mutation"'"==="empty"?" ":"link:another-edge";} break; } }'
    expect "$kind link $mutation obligation" 1 "implementation_obligation must equal link:" "$d"
  done
done

for kind in contract blocked removed; do
  for mutation in missing empty wrong; do
    d=$(copy); jq_edit "$d/$HP" 'foreach($j["runtime_links"]["current"]["ports"]["by_operation"] as $op=>$p){ if(($p["kind"]??"contract")==="'"$kind"'"){ if("'"$mutation"'"==="missing"){unset($j["runtime_links"]["current"]["ports"]["by_operation"][$op]["implementation_obligation"]);}else{$j["runtime_links"]["current"]["ports"]["by_operation"][$op]["implementation_obligation"]="'"$mutation"'"==="empty"?" ":"port:another-operation";} break; } }'
    expect "$kind port $mutation obligation" 1 "implementation_obligation must equal port:" "$d"
  done
done

d=$(copy); jq_edit "$d/$HP" 'unset($j["runtime_links"]["current"]["ports"]["by_operation"]["learning.ai.tutor_sessions.start"]);'
expect "required consumer port marking missing" 1 "unmarked consumer port learning.ai.tutor_sessions.start" "$d"

d=$(copy); jq_edit "$d/$HP" '$j["runtime_links"]["current"]["ports"]["by_operation"]["learning.ai.tutor_sessions.start"]["kind"]="later";'
expect "unknown port kind" 1 "port learning.ai.tutor_sessions.start: kind later" "$d"

d=$(copy); jq_edit "$d/$HP" '$j["runtime_links"]["current"]["ports"]["by_operation"]["school.government.territory_reader.activePair"]["contract"]="school.anything.goes";'
expect "port with an undeclared contract op" 1 "unknown contract op school.anything.goes" "$d"

d=$(copy); jq_edit "$d/$HP" '$j["runtime_links"]=array_reverse($j["runtime_links"],true); $j["runtime_links"]["historical_appendix"]=["links"=>[["id"=>"historical-only","kind"=>"later"]],"ports"=>["by_operation"=>[]]];'
expect "history ordering and additions cannot override current" 0 '"errors":0' "$d"

d=$(copy); jq_edit "$d/$HP" '$j["runtime_links"]=["current"=>$j["runtime_links"]["current"]];'
expect "current boundary input is independent of history" 0 '"errors":0' "$d"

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

DEBT=architecture/ledger/closed-iteration-debt.json
pending_entitlement() { # only the disposable fixture: production's wire_not_configured refusal stays unchanged
  jq_edit "$1/$DEBT" '$j["obligations"]["ai.commerce.entitlement_port.isAgentEnabled"]=["consumer"=>"ai","owner"=>"commerce","required"=>false];'
  php -r '$p=$argv[1]."/modules/ai/AiCore/src/Infrastructure/Unavailable/CommerceEntitlementPort.php"; $s=str_replace("\x27wire_not_configured\x27", "\x27pending:ai.commerce.entitlement_port.isAgentEnabled\x27", file_get_contents($p),$n); if($n!==1)exit(1); file_put_contents($p,$s);' "$1" || exit 1
}
d=$(copy); [ ! -e "$d/plans" ] || exit 1
expect "no temporary plan tree" 0 '"errors":0' "$d"

d=$(copy); rm "$d/$DEBT"
expect "missing permanent input" 1 "closed-refs: missing $DEBT" "$d"

d=$(copy); pending_entitlement "$d"; jq_edit "$d/$DEBT" '$j["obligations"]["ai.commerce.entitlement_port.isAgentEnabled"]["required"]=true;'
expect "required unavailable outside frozen debt" 1 "closed-refs: ai.commerce.entitlement_port.isAgentEnabled is unavailable for required obligation" "$d"

d=$(copy); jq_edit "$d/$DEBT" '$j["ops"]["ai.ghost.port.read"]=["obligation"=>"ai.ghost.port.read"];'
expect "stale exception without literal" 1 "debt entry ai.ghost.port.read no longer matches" "$d"

d=$(copy); pending_entitlement "$d"; jq_edit "$d/$DEBT" '$op="ai.commerce.entitlement_port.isAgentEnabled"; $j["obligations"][$op]["required"]=true; $j["ops"][$op]=["obligation"=>$op];'
expect "no growing debt" 1 "outside frozen debt baseline" "$d"

d=$(copy); pending_entitlement "$d"; jq_edit "$d/$DEBT" '$op="ai.commerce.entitlement_port.isAgentEnabled"; $j["obligations"][$op]["required"]=true; $j["ops"][$op]=["obligation"=>$op]; $j["baseline_ops"][]=$op; sort($j["baseline_ops"]);'
expect "registry cannot extend its own frozen baseline" 1 "outside frozen debt baseline" "$d"

d=$(copy); rm "$d/modules/academy/Clubs/src/Infrastructure/Unavailable/FilesReplaceAttachments.php"
expect "resolved literal with stale exception" 1 "debt entry academy.files.replace_attachments.replace no longer matches" "$d"

replace_pending() { # workspace, replacement reason; exact literal identity must occur once
  php -r '$p=$argv[1]."/modules/ai/AiCore/src/Infrastructure/Unavailable/CommerceEntitlementPort.php"; $s=file_get_contents($p); $old="\x27pending:ai.commerce.entitlement_port.isAgentEnabled\x27"; $s=str_replace($old,"\x27".$argv[2]."\x27",$s,$n); if($n!==1)exit(1); file_put_contents($p,$s);' "$1" "$2" || exit 1
}
d=$(copy); pending_entitlement "$d"; replace_pending "$d" 'pending:ai.commerce.entitlement_port.isVerificationEnabled'
expect "wrong pending obligation cannot bypass required debt" 1 "pending obligation does not match operation" "$d"

for reason in 'pending:' 'pending:C4.1' 'available' 'done'; do
  d=$(copy); pending_entitlement "$d"; replace_pending "$d" "$reason"
  expect "unsupported pending reason $reason" 1 "pending obligation does not match operation" "$d"
done

d=$(copy); pending_entitlement "$d"; expect "open pending remains unavailable, not accepted debt" 0 '"errors":0' "$d"

for mutation in \
  'unset($j["obligations"]["ai.commerce.entitlement_port.isAgentEnabled"]["required"]);' \
  '$j["obligations"]["ai.commerce.entitlement_port.isAgentEnabled"]["required"]="false";' \
  '$j["obligations"]["ai.commerce.entitlement_port.isAgentEnabled"]["owner"]="school";' \
  '$j["obligations"]["ai.commerce.entitlement_port.isAgentEnabled"]["consumer"]="content";' \
  'unset($j["obligations"]["ai.commerce.entitlement_port.isAgentEnabled"]);' \
  '$j["schema_version"]="1";' \
  '$j["ops"]["academy.files.replace_attachments.replace"]["obligation"]="ai.commerce.entitlement_port.isAgentEnabled";' \
  '$j["obligations"]["academy.files.replace_attachments.replace"]["required"]=false; unset($j["ops"]["academy.files.replace_attachments.replace"]);'; do
  d=$(copy); pending_entitlement "$d"; jq_edit "$d/$DEBT" "$mutation"
  expect "malformed permanent input: $mutation" 1 "closed-refs: invalid" "$d"
done

d=$(copy); pending_entitlement "$d"; php -r '$p=$argv[1]; $s=file_get_contents($p); $s=preg_replace("/(\x22ai[.]commerce[.]entitlement_port[.]isAgentEnabled\x22\\s*:\\s*\\{)/", "\x22ai.commerce.entitlement_port.isAgentEnabled\x22: {},$1", $s, 1, $n); if($n!==1)exit(1); file_put_contents($p,$s);' "$d/$DEBT" || exit 1
expect "duplicate obligation identity" 1 "closed-refs: invalid duplicate registry key" "$d"

d=$(copy); printf '{broken' > "$d/$DEBT"
expect "invalid permanent JSON" 1 "closed-refs: invalid debt registry JSON" "$d"

d=$(copy); mkdir -p "$d/modules/school/SchoolOrg/src/Infrastructure/Clients/Government"
printf "<?php\n\$client->call('government.jurisdictions.change', [], \$ctx);\n" > "$d/modules/school/SchoolOrg/src/Infrastructure/Clients/Government/Rogue.php"
expect "client calls an op not declared in consumes" 1 "calls government.jurisdictions.change which apps/school does not declare" "$d"

d=$(copy); jq_edit "$d/contracts/_shared/errors.json" 'array_pop($j["errors"]);'
expect "error catalogue drift" 1 "errors.json codes differ" "$d"

# ---- N/N-1 compatibility (tools/bin/contracts compat --base-dir=<N-1> --dir=<N>) ----------------------------------
compat() { # name, expected exit, regex, workspace dir, optional baseline contracts dir
  local name="$1" want="$2" re="$3" d="$4" out code
  out="$(php "$d/tools/bin/contracts" compat --base-dir="${5:-$BASE/contracts}" --dir="$d/contracts" 2>&1)"; code=$?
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
CUTOVER=contracts/_cutover/adr-007.json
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
jq_edit "$d/$CUTOVER" '$j["operations"][0]["replacement"]="government.territories.read";'
expect "cutover replacement must exist" 1 "cutover replacement government.territories.read does not exist" "$d"
d=$(copy); remove_cutover_operation "$d"; cutover_operation "$d"
jq_edit "$d/$CUTOVER" '$j["operations"][0]["replacement"]="government.jurisdictions.change";'
compat "cutover accepts an existing replacement" 0 '"waived":1' "$d" "$ACTIVE"
d=$(copy); remove_cutover_operation "$d"; cutover_operation "$d"
jq_edit "$d/$CUTOVER" '$j["operations"][]=["operation"=>"government.territories.read","replacement"=>null,"reason"=>"different reason"];'
expect "cutover rejects duplicate operation identities" 1 "duplicate cutover operations entry government.territories.read" "$d"
compat "duplicate cutover operation cannot bypass compat" 1 "duplicate cutover operations entry government.territories.read" "$d" "$ACTIVE"
d=$(copy); remove_cutover_operation "$d"; cutover_operation "$d"
cp "$d/$CUTOVER" "$d/contracts/_cutover/duplicate.json"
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
    rm "$d/docs/03_Dev/ADR/ADR-007_service_cells_target_architecture.md"
  else
    printf 'ADR-007\n' > "$d/docs/03_Dev/ADR/ADR-007_service_cells_target_architecture.md"
  fi
  expect "cutover requires a linked ADR ($adr)" 1 "ADR missing or does not reference" "$d"
done

EVENT_FROM=school/events/contingent.class_enrollment.reassigned/v1.schema.json
EVENT_TO=academy/events/contingent.class_enrollment.reassigned/v1.schema.json
cutover_event() {
  php -r '$p=$argv[1]; $j=json_decode(file_get_contents($p),true); $j["events"][]=["from"=>$argv[2],"to"=>$argv[3]==="null"?null:$argv[3],"reason"=>"cutover probe"]; file_put_contents($p,json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$1/$CUTOVER" "$EVENT_FROM" "$2"
}
move_cutover_event() {
  mkdir -p "$(dirname "$1/contracts/$EVENT_TO")"
  mv "$1/contracts/$EVENT_FROM" "$1/contracts/$EVENT_TO"
  jq_edit "$1/contracts/$EVENT_TO" '$j["\$id"]="https://contracts.edufy.internal/academy/events/contingent.class_enrollment.reassigned/v1.schema.json"; $j["properties"]["producer"]["const"]="academy"; foreach ($j["examples"] as &$ex) { $ex["producer"]="academy"; }'
  cutover_event "$1" "$EVENT_TO"
}
d=$(copy); rm "$d/contracts/$EVENT_FROM"
compat "event removal requires a cutover entry" 1 "event $EVENT_FROM removed" "$d"
d=$(copy); rm "$d/contracts/$EVENT_FROM"; cutover_event "$d" null
compat "event removal with an exact cutover entry" 0 '"waived":1' "$d"
d=$(copy); move_cutover_event "$d"
jq_edit "$d/contracts/$EVENT_TO" '$j["properties"]["payload"]["properties"]["student_id"]["format"]="date";'
compat "cutover move rejects changed event payload" 1 "schema differs beyond producer" "$d"
d=$(copy); move_cutover_event "$d"
compat "cutover move permits only producer and location changes" 0 '"waived":1' "$d"
d=$(copy); move_cutover_event "$d"
jq_edit "$d/contracts/$EVENT_TO" '$j=array_reverse($j,true); $j["properties"]=array_reverse($j["properties"],true); $j["examples"][0]=array_reverse($j["examples"][0],true);'
compat "cutover event comparison canonicalizes object keys" 0 '"waived":1' "$d"
d=$(copy); move_cutover_event "$d"
jq_edit "$d/contracts/$EVENT_TO" '$j["examples"][0]["payload"]["student_id"]="01920000-0000-7000-8000-000000000002";'
compat "cutover move preserves example payloads" 1 "schema differs beyond producer" "$d"
d=$(copy); move_cutover_event "$d"
jq_edit "$d/contracts/$EVENT_TO" '$j["properties"]["payload"]["properties"]["producer"]=["type"=>"string"];'
compat "cutover does not ignore payload producer fields" 1 "schema differs beyond producer" "$d"
d=$(copy); cutover_event "$d" null
expect "cutover source event must be removed" 1 "cutover event $EVENT_FROM still exists" "$d"
d=$(copy); move_cutover_event "$d"; rm "$d/contracts/$EVENT_TO"
expect "cutover event target must exist" 1 "cutover event target $EVENT_TO does not exist" "$d"
compat "cutover missing target cannot waive event removal" 1 "cutover event target $EVENT_TO does not exist" "$d"
d=$(copy); rm "$d/contracts/$EVENT_FROM"; cutover_event "$d" null
jq_edit "$d/$CUTOVER" '$j["events"][]=$j["events"][0]; $j["events"][1]["reason"]="different reason";'
expect "cutover rejects duplicate source event identities" 1 "duplicate cutover events entry $EVENT_FROM" "$d"

d=$(copy); jq_edit "$d/$CUTOVER" '$j["owners_removed"]=["learning"];'
expect "cutover owner must be removed" 1 "cutover owner learning still exists" "$d"
d=$(copy); jq_edit "$d/$CUTOVER" '$j["owners_removed"]=["learning","learning"];'
expect "cutover rejects duplicate owner entries" 1 "invalid cutover registry" "$d"
d=$(copy); rm -rf "$d/contracts/learning"
jq_edit "$d/$CUTOVER" '$j["operations"][]=["operation"=>"learning.capabilities.discover","replacement"=>null,"reason"=>"cutover probe"];'
compat "operation entry alone cannot retire an owner" 1 "owner learning removed" "$d"
jq_edit "$d/$CUTOVER" '$j["owners_removed"]=["learning"];'
compat "cutover permits a listed owner and its listed operation" 0 '"waived":2' "$d"
d=$(copy); rm -rf "$d/contracts/learning"
jq_edit "$d/$CUTOVER" '$j["owners_removed"]=["learning"];'
compat "owner entry alone cannot retire its operations" 1 "learning.capabilities.discover: operation removed" "$d"

echo "contracts negatives: $pass pass, $fail fail"
[ "$fail" = 0 ]
