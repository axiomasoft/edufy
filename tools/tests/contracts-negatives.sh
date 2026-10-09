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
  && cp architecture/ledger/code-links.json architecture/ledger/data-links.json architecture/ledger/hybrid-progress.json "$BASE/architecture/ledger/" \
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

d=$(copy); mkdir -p "$d/modules/school/SchoolOrg/src/Infrastructure/Clients/Government"
printf "<?php\n\$client->call('government.jurisdictions.change', [], \$ctx);\n" > "$d/modules/school/SchoolOrg/src/Infrastructure/Clients/Government/Rogue.php"
expect "client calls an op not declared in consumes" 1 "calls government.jurisdictions.change which apps/school does not declare" "$d"

d=$(copy); jq_edit "$d/contracts/_shared/errors.json" 'array_pop($j["errors"]);'
expect "error catalogue drift" 1 "errors.json codes differ" "$d"

echo "contracts negatives: $pass pass, $fail fail"
[ "$fail" = 0 ]
