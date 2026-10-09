#!/usr/bin/env bash
# Negatives for tools/bin/workspace check (A2.3): each mutation of a disposable copy of the workspace metadata
# must fail with a precise message; the unmodified copy must pass. Never mutates the repository.
# Optional COMPOSER_NEGATIVE=1 also proves that Composer itself cannot resolve a foreign module for an app
# (needs composer + network/cache; run inside the tools container).
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
pass=0; fail=0

copy() {
  local d="$TMP/ws"; rm -rf "$d"; mkdir -p "$d"
  (cd "$ROOT" && find apps -maxdepth 2 \( -name composer.json -o -name composer.lock -o -name service.json \) -print0 \
      | xargs -0 -I{} cp --parents {} "$d"/ \
    && find apps -path 'apps/*/bootstrap/catalog/*.json' -print0 | xargs -0 -I{} cp --parents {} "$d"/ \
    && find modules -mindepth 3 -maxdepth 3 -name composer.json -print0 | xargs -0 -I{} cp --parents {} "$d"/ \
    && find packages -mindepth 2 -maxdepth 2 -name composer.json -print0 | xargs -0 -I{} cp --parents {} "$d"/ \
    && find modules -path 'modules/*/*/database/migrations/*.php' -print0 | xargs -0 -I{} cp --parents {} "$d"/ \
    && cp -r --parents packages/kernel/src packages/runtime/src packages/testing/src "$d"/ \
    && cp --parents architecture/manifests/private-packages.json architecture/manifests/profiles.json architecture/manifests/modules.json architecture/manifests/capabilities.json architecture/manifests/data-ownership.json "$d"/ \
    && { [ -f architecture/manifests/version-exceptions.json ] && cp --parents architecture/manifests/version-exceptions.json "$d"/ || true; } \
    && find .private -path '*/packages/core/composer.json' -print0 | xargs -0 -I{} cp --parents {} "$d"/ \
    && cp -r --parents tools/bin "$d"/)
  echo "$d"
}

expect() { # name, expected exit, regex, workspace dir
  local name="$1" want="$2" re="$3" d="$4" out code
  out="$(php "$d/tools/bin/workspace" check 2>&1)"; code=$?
  if [ "$code" = "$want" ] && grep -Eq -- "$re" <<<"$out"; then
    pass=$((pass+1)); echo "PASS $name (exit $code)"
  else
    fail=$((fail+1)); echo "FAIL $name: exit $code (want $want), output:"; echo "$out" | head -20
  fi
}

jq_edit() { # file, php expression on $j
  php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); '"$2"'; file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$1"
}

d=$(copy); expect "baseline copy passes" 0 "workspace check: OK" "$d"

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

d=$(copy); jq_edit "$d/modules/school/Journal/composer.json" '$j["require"]["edufy/government"]="dev-main";'
expect "module requires module of other service" 1 "W2 modules/school/Journal: require names edufy/government of service 'government'" "$d"

d=$(copy); jq_edit "$d/modules/school/Journal/composer.json" '$j["extra"]["edufy"]["service"]="academy";'
expect "module declares wrong owner service" 1 "W1 modules/school/Journal: extra.edufy.service 'academy' != owner directory 'school'" "$d"

d=$(copy); jq_edit "$d/modules/government/Government/composer.json" '$j["require"]["brick/math"]="^0.18";'
expect "stale lock after module composer.json change" 1 "W6 apps/government: composer.lock is stale for edufy/government" "$d"

d=$(copy); jq_edit "$d/apps/platform/composer.json" '$j["require"]["brick/math"]="^0.17";'
expect "stale lock after app composer.json change" 1 "W6 apps/platform: composer.lock is stale \(content-hash" "$d"

d=$(copy); php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); foreach ($j["packages"] as &$p) { if ($p["name"]==="nesbot/carbon") { $p["version"]="3.0.0"; } } file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$d/apps/government/composer.lock"
expect "third-party version mismatch across apps" 1 "W7 nesbot/carbon versions differ across apps: .*3\.0\.0 \(government\)" "$d"

d=$(copy); jq_edit "$d/apps/admin/service.json" '$j["modules"]=["Journal"];'
expect "bff owning a module" 1 "W1 apps/admin: kind bff must not own modules" "$d"

d=$(copy); mv "$d/modules/school/Journal/database/migrations/2026_09_13_040109_add_scale_fk_to_idt_class_subjects_table.php" "$d/modules/school/SchoolOrg/database/migrations/"
expect "migration references a table of a module it does not require (A4.1-3 layout)" 1 "W9 modules/school/SchoolOrg/database/migrations/2026_09_13_040109_add_scale_fk_to_idt_class_subjects_table.php: references jrn_grade_scales created by Journal" "$d"

d=$(copy); jq_edit "$d/apps/government/service.json" 'unset($j["processes"]["scheduler"]);'
expect "generated manifest drift after service.json change" 1 "W8 architecture/manifests/profiles.json is out of date" "$d"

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
