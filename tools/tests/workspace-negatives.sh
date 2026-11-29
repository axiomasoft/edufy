#!/usr/bin/env bash
# Negatives for tools/bin/workspace check: each mutation of a disposable copy of the workspace metadata
# must fail with a precise message; the unmodified copy must pass. Never mutates the repository.
# Optional COMPOSER_NEGATIVE=1 also proves that Composer itself cannot resolve a foreign module for an app
# (needs composer + network/cache; run inside the tools container).
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
pass=0; fail=0

source "$ROOT/tools/tests/lib/workspace-copy.sh"
copy() {
  local d
  d=$(workspace_copy) || return
  if [ -f "$ROOT/tools/vendor/autoload.php" ]; then
    ln -s "$ROOT/tools/vendor" "$d/tools/vendor" || return
  fi
  echo "$d"
}

source "$(dirname "${BASH_SOURCE[0]}")/lib/case-watchdog.sh"
expect() { # name, expected exit, regex, workspace dir
  local name="$1" want="$2" re="$3" d="$4" out code
  out="$(php "$d/tools/bin/workspace" check 2>&1)"; code=$?; case_beat "$name"
  if [ "$code" = "$want" ] && grep -Eq -- "$re" <<<"$out"; then
    pass=$((pass+1)); echo "PASS $name (exit $code)"
  else
    fail=$((fail+1)); echo "FAIL $name: exit $code (want $want), output:"; echo "$out" | head -20
  fi
}

jq_edit() { # file, php expression on $j
  php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); '"$2"'; file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$1"
}

service_edit() { # preserve empty process objects: {} is distinct from [] in JSON Schema
  php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f)); '"$2"'; file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$1"
}

d=$(copy); expect "baseline copy passes" 0 "workspace check: OK" "$d"

d=$(copy); service_edit "$d/apps/school/service.json" '$j->criticality="tier-4";'
expect "invalid service manifest (W11)" 1 'W11 apps/school/service.json \$.criticality: value is not in enum' "$d"

d=$(copy); service_edit "$d/apps/admin/service.json" 'unset($j->display_name);'
expect "missing service display name (W11)" 1 'W11 apps/admin/service.json \$.display_name: required property is missing' "$d"

d=$(copy); service_edit "$d/apps/school/service.json" '$j->data->classifications[]="unknown";'
expect "invalid data classification (W11)" 1 'W11 apps/school/service.json \$.data.classifications\[3\]: value is not in enum' "$d"

d=$(copy); printf '{"id":' > "$d/apps/school/service.json"
expect "malformed service JSON (W11)" 1 'W11 apps/school/service.json: invalid JSON:' "$d"

d=$(copy); jq_edit "$d/modules/school/Journal/composer.json" '$j["extra"]["edufy"]["short"]="Invalid-Short";'
expect "invalid module metadata (W11)" 1 'W11 modules/school/Journal/composer.json \$.extra.edufy.short: string does not match pattern' "$d"

d=$(copy); jq_edit "$d/apps/government/composer.json" '$j["require"]["edufy/journal"]="dev-main";'
expect "module in two apps / app requires foreign module" 1 "W4 apps/government: require names edufy/journal owned by 'school'.*|W5 edufy/journal is required by more than one app" "$d"

d=$(copy); jq_edit "$d/apps/government/composer.json" '$j["repositories"][]=["type"=>"path","url"=>"../../modules/school/*","options"=>["reference"=>"config","versions"=>["edufy/journal"=>"dev-main"]]];'
expect "app path repository of another service" 1 "W4 apps/government: path repository '../../modules/school/\*' is outside the service" "$d"

d=$(copy); jq_edit "$d/apps/government/composer.json" 'unset($j["repositories"][0]["options"]["versions"]["edufy/kernel"]);'
expect "path repo without explicit version" 1 "W4 apps/government: repository '../../packages/\*' serves edufy/kernel without options.versions" "$d"

d=$(copy); jq_edit "$d/apps/government/composer.json" '$j["repositories"][0]["options"]["symlink"]=true;'
expect "path repo forcing symlink" 1 "W4 apps/government: repositories\[0\] sets options.symlink" "$d"

d=$(copy); jq_edit "$d/packages/kernel/composer.json" '$j["require"]["edufy/journal"]="dev-main";'
expect "package requires module" 1 "W3 packages/kernel: require names edufy/journal" "$d"

d=$(copy); printf '<?php\nnamespace Edufy\\Kernel;\nuse Journal\\Domain\\Foo;\n' > "$d/packages/kernel/src/Leak.php"
expect "package source names module namespace" 1 "W3 packages/kernel/src/Leak.php: names module namespace" "$d"

d=$(copy); printf '<?php\nnamespace Edufy\\Runtime;\nfinal class Leak { const C = '"'"'Clubs\\\\Domain\\\\Detectors\\\\'"'"'; }\n' > "$d/packages/runtime/src/Leak.php"
expect "package source names a module class in a literal (review A F1)" 1 "W3 packages/runtime/src/Leak.php: names module class in a literal" "$d"

d=$(copy); printf '<?php\nnamespace Edufy\\Runtime;\nfinal class Leak { const T = "org_school_event_participants"; }\n' > "$d/packages/runtime/src/Leak.php"
expect "package source names an owned table (review A F1)" 1 "W3 packages/runtime/src/Leak.php: names owned table 'org_school_event_participants'" "$d"

d=$(copy); jq_edit "$d/modules/school/Journal/composer.json" '$j["require"]["edufy/government"]="dev-main";'
expect "module requires module of other service" 1 "W2 modules/school/Journal: require names edufy/government of service 'government'" "$d"

d=$(copy); jq_edit "$d/modules/school/Journal/composer.json" '$j["extra"]["edufy"]["service"]="government";'
expect "module declares wrong owner service" 1 "W1 modules/school/Journal: extra.edufy.service 'government' != owner directory 'school'" "$d"

d=$(copy); jq_edit "$d/modules/government/Government/composer.json" '$j["require"]["brick/math"]="^0.18";'
expect "stale lock after module composer.json change" 1 "W6 apps/government: composer.lock is stale for edufy/government" "$d"

d=$(copy); jq_edit "$d/apps/platform/composer.json" '$j["require"]["brick/math"]="^0.17";'
expect "stale lock after app composer.json change" 1 "W6 apps/platform: composer.lock is stale \(content-hash" "$d"

d=$(copy); php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); foreach ($j["packages"] as &$p) { if ($p["name"]==="nesbot/carbon") { $p["version"]="3.0.0"; } } file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$d/apps/government/composer.lock"
expect "third-party version mismatch across apps" 1 "W7 nesbot/carbon versions differ across apps: .*3\.0\.0 \(government\)" "$d"

d=$(copy); service_edit "$d/apps/admin/service.json" '$j->modules=["Journal"];'
expect "bff owning a module" 1 "W1 apps/admin: kind bff must not own modules" "$d"

d=$(copy); mv "$d/modules/school/Journal/database/migrations/2026_09_13_040109_add_scale_fk_to_idt_class_subjects_table.php" "$d/modules/school/SchoolOrg/database/migrations/"
expect "migration references a table of a module it does not require" 1 "W9 modules/school/SchoolOrg/database/migrations/2026_09_13_040109_add_scale_fk_to_idt_class_subjects_table.php: references jrn_grade_scales created by Journal" "$d"

d=$(copy); service_edit "$d/apps/government/service.json" 'unset($j->processes->scheduler);'
expect "generated manifest drift after service.json change" 1 "W8 architecture/manifests/profiles.json is out of date" "$d"

d=$(copy); jq_edit "$d/architecture/generated/dependencies.json" '$j["edges"]=[];'
expect "generated dependency graph drift (W8)" 1 "W8 architecture/generated/dependencies.json is out of date" "$d"

d=$(copy); rm "$d/architecture/generated/modules/Journal.json"
expect "missing module card (W8)" 1 "W8 architecture/generated/modules/Journal.json is out of date" "$d"

d=$(copy); cp "$d/architecture/generated/modules/Journal.json" "$d/architecture/generated/modules/Removed.json"
expect "obsolete module card (W8)" 1 "W8 architecture/generated/modules/Removed.json is obsolete" "$d"

d=$(copy); php -r '$f=$argv[1]; $t=file_get_contents($f); file_put_contents($f, str_replace("<!-- generated:contracts -->\n", "<!-- generated:contracts -->\n- `journal.hand.edited`\n", $t));' "$d/modules/school/Journal/CONTEXT.md"
expect "hand edit of the generated:contracts passport block (W8)" 1 "W8 modules/school/Journal/CONTEXT.md is out of date" "$d"

d=$(copy); php -r '$f=$argv[1]; file_put_contents($f, str_replace("## Non-goals", "## Goals", file_get_contents($f)));' "$d/modules/school/Journal/CONTEXT.md"
expect "passport without the 17 fixed sections (W8)" 1 "W8 modules/school/Journal/CONTEXT.md: sections must be exactly" "$d"

# P13: a hand edit of a generated app file is W10 drift against tools/bin/new-service.
d=$(copy); echo "// hand edit" >> "$d/apps/school/bootstrap/app.php"
expect "generated app file drift (W10)" 1 "W10 apps/school/bootstrap/app.php" "$d"

d=$(copy); sed -i '/^services:/a\  svc-school:\n    image: postgres:18' "$d/compose.yaml"
expect "legacy Compose service (W10)" 1 'W10 compose\.yaml.*forbidden legacy' "$d"

d=$(copy); sed -i '/^  pgsql:/a\    working_dir: /home/user/packages' "$d/compose.yaml"
expect "hardcoded Compose host path (W10)" 1 'W10 compose\.yaml.*host path' "$d"

# K1/K2 SQL capability policy negatives (missing consumer, unauthorized extra consumer).
d=$(copy); service_edit "$d/apps/school/service.json" '$j->db->sql_capability_consumes=["K1"];'
expect "missing required SQL capability consumer K2 on school (W11)" 1 'W11 apps/school/service\.json db\.sql_capability_consumes: missing required consumer capability K2' "$d"

d=$(copy); service_edit "$d/apps/commerce/service.json" '$j->db->sql_capability_consumes=[];'
expect "missing required SQL capability consumer K1 on commerce (W11)" 1 'W11 apps/commerce/service\.json db\.sql_capability_consumes: missing required consumer capability K1' "$d"

d=$(copy); service_edit "$d/apps/files/service.json" '$j->db->sql_capability_consumes=["K1","K2"];'
expect "unauthorized SQL capability consumer K2 on files (W11)" 1 'W11 apps/files/service\.json db\.sql_capability_consumes: unauthorized consumer capability K2' "$d"

d=$(copy); service_edit "$d/apps/admin/service.json" '$j->db->sql_capability_consumes=["K1"];'
expect "unauthorized SQL capability consumer K1 on bff admin (W11)" 1 'W11 apps/admin/service\.json db\.sql_capability_consumes: unauthorized consumer capability K1' "$d"

# Missing-manifest fixture: tools/bin/new-service creates a schema-valid service.json with policy-derived SQL capabilities.
d=$(copy)
rm "$d/apps/government/service.json" "$d/apps/admin/service.json"
out="$(php "$d/tools/bin/new-service" government 2>&1)"; code=$?; case_beat "new-service missing-manifest creation"
out_admin="$(php "$d/tools/bin/new-service" admin 2>&1)"; code_admin=$?
schema_out="$(php -r '
require $argv[1]."/tools/bin/lib/workspace.php";
$schema = json_decode(file_get_contents($argv[1]."/architecture/schemas/service.schema.json"), false, 512, JSON_THROW_ON_ERROR);
foreach (["government" => [[], ["K1", "K2"]], "admin" => [[], []]] as $id => [$expectedProvides, $expectedConsumes]) {
    $doc = json_decode(file_get_contents($argv[1]."/apps/".$id."/service.json"), false, 512, JSON_THROW_ON_ERROR);
    $errs = EdufyTools\validateJsonSchema($doc, $schema, "\$");
    if ($errs !== []) {
        fwrite(STDERR, $id.": ".implode("; ", $errs)."\n");
        exit(1);
    }
    if ($doc->db->sql_capabilities !== $expectedProvides || $doc->db->sql_capability_consumes !== $expectedConsumes) {
        fwrite(STDERR, $id.": unexpected sql capabilities ".json_encode($doc->db)."\n");
        exit(1);
    }
}
' "$d" 2>&1)"; schema_code=$?
if [ "$code" = 0 ] && [ "$code_admin" = 0 ] && [ "$schema_code" = 0 ] \
  && grep -q "created apps/government/service.json" <<<"$out" \
  && grep -q "created apps/admin/service.json" <<<"$out_admin"; then
  pass=$((pass+1)); echo "PASS missing-manifest fixture creates schema-valid service.json with policy sql_capability_consumes"
else
  fail=$((fail+1)); echo "FAIL missing-manifest fixture: codes=$code/$code_admin/$schema_code"; echo "$out"; echo "$out_admin"; echo "$schema_out"
fi

if [ "${COMPOSER_NEGATIVE:-0}" = "1" ]; then
  d=$(copy); cp -r "$ROOT/modules" "$d/" 2>/dev/null; cp -r "$ROOT/packages" "$d/" 2>/dev/null
  mkdir -p "$d/.private"; cp -r "$ROOT/.private/azguard-private" "$d/.private/" 2>/dev/null
  jq_edit "$d/apps/government/composer.json" '$j["require"]["edufy/journal"]="dev-main";'
  out="$(COMPOSER_MIRROR_PATH_REPOS=1 composer -d "$d/apps/government" update --dry-run --no-interaction --no-scripts 2>&1)"; code=$?
  if [ "$code" != 0 ] && grep -q "edufy/journal" <<<"$out" && grep -qiE "could not be found|no matching package" <<<"$out"; then
    pass=$((pass+1)); echo "PASS composer cannot resolve a foreign module for apps/government (exit $code)"
  else
    fail=$((fail+1)); echo "FAIL composer foreign-module negative: exit $code"; echo "$out" | tail -15
  fi
fi

echo "workspace negatives: $pass pass, $fail fail"
[ "$fail" = 0 ]
