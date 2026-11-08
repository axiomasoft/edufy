#!/usr/bin/env bash
# Proves release-acceptance.sh on a fake inventory and fake commands.
# A fake docker command covers default delegation; no real suite or container runs.
set -u

root=$(cd "$(dirname "$0")/../.." && pwd)
runner=$root/tools/tests/release-acceptance.sh
inventory=$root/tools/tests/release-acceptance.json
fail=0

ok() { printf 'ok %s\n' "$1"; }
bad() { printf 'FAIL %s\n' "$1"; fail=1; }

bash -n "$runner" || bad "runner syntax"
bash -n "$root/tools/tests/release-acceptance-selftest.sh" || bad "selftest syntax"
bash "$root/tools/tests/release-acceptance-receipts.sh" || bad "per-scenario raw receipt isolation"

if grep -E 'tools/bin/suite' "$runner" >/dev/null; then
  bad "runner names the suite wrapper"
else
  ok "runner does not name the suite wrapper"
fi

tmp=$(mktemp -d "${TMPDIR:-/tmp}/release-acceptance-selftest.XXXXXX") || exit 2
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/path"
printf '%s\n' '#!/bin/bash' 'echo "$*" >> "$DOCKER_CALLS"' 'echo DOCKER-CALLED >&2' 'exit 99' >"$tmp/path/docker"
printf '%s\n' '#!/bin/bash' 'echo SUITE-CALLED >&2' 'exit 99' >"$tmp/path/suite"
chmod +x "$tmp/path/docker" "$tmp/path/suite"
export PATH="$tmp/path:$PATH"
export MARKER="$tmp/marker"
export DOCKER_CALLS="$tmp/docker.calls"
touch "$tmp/proof.php"

cat >"$tmp/pass.sh" <<'EOF'
#!/bin/bash
printf '%s\n' '{"status":"passed","tests":2,"passed":2,"failed":0,"skipped":0}' > "$1"
exit 0
EOF
cat >"$tmp/skip.sh" <<'EOF'
#!/bin/bash
printf '%s\n' '{"status":"skipped","tests":1,"passed":0,"failed":0,"skipped":1}' > "$1"
exit 1
EOF
cat >"$tmp/notests.sh" <<'EOF'
#!/bin/bash
printf '%s\n' '{"status":"no-tests","tests":0,"passed":0,"failed":0,"skipped":0}' > "$1"
exit 3
EOF
cat >"$tmp/empty.sh" <<'EOF'
#!/bin/bash
: > "$1"
exit 0
EOF
cat >"$tmp/mapped.sh" <<'EOF'
#!/bin/bash
printf '%s\n' '{"status":"mapped","tests":4,"passed":4,"failed":0,"skipped":0}' > "$1"
exit 0
EOF
cat >"$tmp/zero.sh" <<'EOF'
#!/bin/bash
printf '%s\n' '{"status":"passed","tests":0,"passed":0,"failed":0,"skipped":0}' > "$1"
exit 0
EOF
cat >"$tmp/mark.sh" <<'EOF'
#!/bin/bash
echo RAN >> "$MARKER"
printf '%s\n' '{"status":"passed","tests":1,"passed":1,"failed":0,"skipped":0}' > "$1"
exit 0
EOF
cat >"$tmp/k2ok.sh" <<'EOF'
#!/bin/bash
echo "k2-binding: 3 passed, 0 failed"
exit 0
EOF
cat >"$tmp/k2zero.sh" <<'EOF'
#!/bin/bash
echo "k2-binding: 0 passed, 0 failed"
exit 0
EOF
chmod +x "$tmp"/*.sh

write_inv() {
  local file=$1 body=$2
  printf '%s\n' "{\"contours\":[{\"contour\":\"01\",\"scenarios\":[${body}]}]}" >"$file"
}

run_case() {
  local name=$1 want=$2 file=$3 needle=$4
  local out rc
  out=$(mktemp)
  rc=0
  : >"$MARKER"
  bash "$runner" "$file" >"$out" 2>&1 || rc=$?
  if [ "$rc" != "$want" ]; then
    bad "$name exit ${rc} want ${want}"
    cat "$out"
  elif [ -n "$needle" ] && ! grep -F -q "$needle" "$out"; then
    bad "$name missing ${needle}"
    cat "$out"
  elif grep -E -q 'DOCKER-CALLED|SUITE-CALLED' "$out"; then
    bad "$name called a forbidden tool"
    cat "$out"
  else
    ok "$name"
  fi
  rm -f "$out"
}

# A copied runner with a fake default inventory proves host delegation safely.
mkdir -p "$tmp/tools/tests"
cp "$runner" "$tmp/tools/tests/release-acceptance.sh"
write_inv "$tmp/tools/tests/release-acceptance.json" "{\"scenario\":\"fake-default\",\"selector\":\"Fake\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/pass.sh {receipt}\"}"
default_out="$tmp/default.out"
default_rc=0
bash "$tmp/tools/tests/release-acceptance.sh" >"$default_out" 2>&1 || default_rc=$?
if [ "$default_rc" -eq 0 ] || ! grep -F -q 'DOCKER-CALLED' "$default_out" \
    || ! grep -F -q ' up -d --wait ' "$DOCKER_CALLS" \
    || ! grep -F -q ' down -v --remove-orphans' "$DOCKER_CALLS"; then
  bad "default inventory did not delegate to the disposable container"
else
  ok "default inventory delegates to the disposable container"
fi

write_inv "$tmp/good.json" "{\"scenario\":\"good\",\"selector\":\"GoodTest\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/pass.sh {receipt}\"}"
run_case "non-empty receipt passes" 0 "$tmp/good.json" "verdict PASS 01 good :: tests=2"

write_inv "$tmp/two.json" "{\"scenario\":\"one\",\"selector\":\"One\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/pass.sh {receipt}\"},{\"scenario\":\"two\",\"selector\":\"Two\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/pass.sh {receipt}\"}"
run_case "every required scenario passes" 0 "$tmp/two.json" "release-acceptance: scenarios=2 failed=0"

write_inv "$tmp/skip.json" "{\"scenario\":\"skipped-row\",\"selector\":\"Skipped\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/skip.sh {receipt}\"}"
run_case "skipped fails" 1 "$tmp/skip.json" "verdict FAIL 01 skipped-row :: skipped"

write_inv "$tmp/none.json" "{\"scenario\":\"notests-row\",\"selector\":\"None\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/notests.sh {receipt}\"}"
run_case "no-tests fails" 1 "$tmp/none.json" "verdict FAIL 01 notests-row :: no-tests"

write_inv "$tmp/empty.json" "{\"scenario\":\"empty-row\",\"selector\":\"Empty\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/empty.sh {receipt}\"}"
run_case "empty receipt fails" 1 "$tmp/empty.json" "verdict FAIL 01 empty-row :: empty-receipt"

write_inv "$tmp/zero.json" "{\"scenario\":\"zero-row\",\"selector\":\"Zero\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/zero.sh {receipt}\"}"
run_case "passed with zero tests fails" 1 "$tmp/zero.json" "verdict FAIL 01 zero-row :: empty-receipt"

write_inv "$tmp/mapped.json" "{\"scenario\":\"mapped-row\",\"selector\":\"Mapped\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/mapped.sh {receipt}\"}"
run_case "mapped receipt is not a pass" 1 "$tmp/mapped.json" "verdict FAIL 01 mapped-row :: mapped"

write_inv "$tmp/planned.json" "{\"scenario\":\"planned-row\",\"selector\":\"Planned\",\"disposition\":\"planned\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/mark.sh {receipt}\"}"
run_case "planned fails" 1 "$tmp/planned.json" "verdict FAIL 01 planned-row :: planned"
if [ -s "$MARKER" ]; then
  bad "planned executed a command"
else
  ok "planned does not execute"
fi

write_inv "$tmp/uncovered.json" "{\"scenario\":\"uncovered-row\",\"selector\":\"Uncovered\",\"disposition\":\"uncovered\",\"path\":\"\",\"command\":\"bash ${tmp}/mark.sh {receipt}\"}"
run_case "uncovered fails" 1 "$tmp/uncovered.json" "verdict FAIL 01 uncovered-row :: uncovered"
if [ -s "$MARKER" ]; then
  bad "uncovered executed a command"
else
  ok "uncovered does not execute"
fi

write_inv "$tmp/missing.json" "{\"scenario\":\"missing-row\",\"selector\":\"Missing\",\"disposition\":\"mapped\",\"path\":\"${tmp}/absent.php\",\"command\":\"bash ${tmp}/mark.sh {receipt}\"}"
run_case "missing path fails" 1 "$tmp/missing.json" "verdict FAIL 01 missing-row :: missing-path"
if [ -s "$MARKER" ]; then
  bad "missing path executed a command"
else
  ok "missing path does not execute"
fi

write_inv "$tmp/partial.json" "{\"scenario\":\"good\",\"selector\":\"Good\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/pass.sh {receipt}\"},{\"scenario\":\"skipped-row\",\"selector\":\"Skipped\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/skip.sh {receipt}\"}"
run_case "one skipped scenario fails the run" 1 "$tmp/partial.json" "verdict FAIL 01 skipped-row :: skipped"

write_inv "$tmp/k2.json" "{\"scenario\":\"k2\",\"selector\":\"k2-binding\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/k2ok.sh\"}"
run_case "non-empty k2 receipt passes" 0 "$tmp/k2.json" "verdict PASS 01 k2 :: tests=3"

write_inv "$tmp/k2zero.json" "{\"scenario\":\"k2zero\",\"selector\":\"k2-binding\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/k2zero.sh\"}"
run_case "empty k2 execution fails" 1 "$tmp/k2zero.json" "verdict FAIL 01 k2zero :: failed"

cat >"$tmp/check-inventory.php" <<'PHP'
<?php
declare(strict_types=1);
$inventory = $argv[1];
$root = $argv[2];
$data = json_decode((string) file_get_contents($inventory), true, 512, JSON_THROW_ON_ERROR);
$contours = $data['contours'] ?? null;
$ids = [];
if (!is_array($contours)) {
    fwrite(STDERR, "inventory contours missing\n");
    exit(1);
}
foreach ($contours as $contour) {
    $id = (string) ($contour['contour'] ?? '');
    $ids[] = $id;
    foreach ($contour['scenarios'] ?? [] as $scenario) {
        foreach (['scenario', 'selector', 'command', 'path'] as $key) {
            if (!is_string($scenario[$key] ?? null) || $scenario[$key] === '') {
                fwrite(STDERR, "contour {$id} missing {$key}\n");
                exit(1);
            }
        }
        if (($scenario['disposition'] ?? '') !== 'mapped') {
            fwrite(STDERR, "contour {$id} disposition is not mapped\n");
            exit(1);
        }
        if (!is_file($root.'/'.$scenario['path'])) {
            fwrite(STDERR, "missing {$scenario['path']}\n");
            exit(1);
        }
        if ($id === '07') {
            $blob = json_encode($scenario, JSON_UNESCAPED_SLASHES);
            if (str_contains((string) $blob, 'ContourTest')) {
                fwrite(STDERR, "contour 07 names ContourTest\n");
                exit(1);
            }
            $files = str_starts_with($scenario['path'], 'modules/files/Files/tests/');
            $k2 = $scenario['path'] === 'tools/tests/k2-binding.php' && $scenario['command'] === 'bash tools/tests/k2-binding.sh';
            if (!$files && !$k2) {
                fwrite(STDERR, "contour 07 path is not Files or k2: {$scenario['path']}\n");
                exit(1);
            }
        } else {
            if (!str_starts_with($scenario['command'], 'php tools/bin/test module ')) {
                fwrite(STDERR, "contour {$id} command is not a module suite\n");
                exit(1);
            }
            if (!str_contains($scenario['command'], '--filter '.$scenario['selector'].' --out {receipt}')) {
                fwrite(STDERR, "contour {$id} selector is not in the command\n");
                exit(1);
            }
        }
        if (str_contains($scenario['command'], 'tools/bin/suite') || str_contains($scenario['command'], 'docker')) {
            fwrite(STDERR, "command names a forbidden tool\n");
            exit(1);
        }
    }
}
if ($ids !== ['01', '02', '03', '04', '05', '06', '07', '08']) {
    fwrite(STDERR, 'contours '.implode(',', $ids)."\n");
    exit(1);
}
echo "inventory ok\n";
PHP
php "$tmp/check-inventory.php" "$inventory" "$root"
inventory_rc=$?
if [ "$inventory_rc" -ne 0 ]; then
  bad "checked-in inventory"
else
  ok "checked-in inventory"
fi

if [ "$fail" -ne 0 ]; then
  echo "release-acceptance-selftest: FAIL" >&2
  exit 1
fi
echo "release-acceptance-selftest: PASS"
exit 0
