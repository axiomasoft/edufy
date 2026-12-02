#!/usr/bin/env bash
# Proves release-acceptance.sh on a fake inventory and fake commands.
# A fake docker command covers default delegation; no real suite or container runs.
set -u
unset EDUFY_RELEASE_RECEIPTS_DIR EDUFY_RELEASE_HOST_CLAIMED EDUFY_RELEASE_IN_CONTAINER TEST_RUN_ID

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
            $k2 = $scenario['path'] === 'tools/tests/k2-binding.php' && $scenario['command'] === 'php tools/bin/lib/probe-results.php k2-binding {receipt}';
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

# 1. --receipts-dir with spaces preserves raw receipts, stdout/stderr, K2, and provenance in summary.json.
cat >"$tmp/pass-raw.sh" <<'EOF'
#!/bin/bash
set -euo pipefail
receipt=$1
mkdir "$receipt.raw"
printf '%s\n' '{"status":"passed","tests":2,"passed":2,"failed":0,"skipped":0}' > "$receipt"
cp "$receipt" "$receipt.raw/receipt.json"
printf '%s\n' '<testsuite tests="2"/>' > "$receipt.raw/junit.xml"
echo "scenario-stdout-ok"
echo "scenario-stderr-note" >&2
EOF
cat >"$tmp/fail-raw.sh" <<'EOF'
#!/bin/bash
set -euo pipefail
receipt=$1
mkdir "$receipt.raw"
printf '%s\n' '{"status":"failed","tests":2,"passed":1,"failed":1,"skipped":0}' > "$receipt"
cp "$receipt" "$receipt.raw/receipt.json"
echo "runtime-fail-stdout"
echo "runtime-fail-stderr" >&2
exit 1
EOF
chmod +x "$tmp/pass-raw.sh" "$tmp/fail-raw.sh"

write_inv "$tmp/retain-pass.json" \
  "{\"scenario\":\"raw-pass\",\"selector\":\"RawPass\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/pass-raw.sh {receipt}\"},{\"scenario\":\"k2-pass\",\"selector\":\"k2-binding\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/k2ok.sh\"}"
space_dir="$tmp/receipts with spaces"
space_out="$tmp/retain-pass.out"
space_rc=0
TEST_RUN_ID="run_with_spaces_1" bash "$runner" --receipts-dir "$space_dir" "$tmp/retain-pass.json" >"$space_out" 2>&1 || space_rc=$?
space_run="$space_dir/run_with_spaces_1"
if [ "$space_rc" -ne 0 ] || [ ! -f "$space_run/summary.json" ]; then
  bad "receipts-dir with spaces failed (rc=$space_rc)"
  cat "$space_out"
else
  head_expected=$(git -C "$root" rev-parse HEAD 2>/dev/null || true)
  inv_sha_expected=$(sha256sum "$tmp/retain-pass.json" | awk '{print $1}')
  php -r '
    $runDir = $argv[1];
    $expectedHead = $argv[2];
    $expectedInvSha = $argv[3];
    $s = json_decode((string) file_get_contents($runDir . "/summary.json"), true, 512, JSON_THROW_ON_ERROR);
    if (($s["run_id"] ?? null) !== "run_with_spaces_1") { exit(1); }
    if (($s["completed"] ?? null) !== true) { exit(2); }
    if (($s["scenarios"] ?? null) !== 2 || ($s["failed"] ?? null) !== 0 || ($s["exit_code"] ?? null) !== 0) { exit(3); }
    if ($expectedHead !== "" && ($s["head_sha"] ?? null) !== $expectedHead) { exit(4); }
    if (($s["inventory_sha256"] ?? null) !== $expectedInvSha) { exit(5); }
    if (!array_key_exists("dirty_files_sha256", $s) || !is_array($s["dirty_files_sha256"])) { exit(6); }
    $keys = array_keys($s["dirty_files_sha256"]);
    $sorted = $keys;
    sort($sorted, SORT_STRING);
    if ($keys !== $sorted) { exit(7); }
    if (($s["runtime"]["php_version"] ?? null) !== PHP_VERSION || ($s["runtime"]["in_container"] ?? null) !== false) { exit(8); }
    $v = $s["verdicts"] ?? [];
    if (count($v) !== 2) { exit(9); }
    $req = ["contour","scenario","selector","disposition","command","exit_code","status","tests","reason","receipt_file","stdout_file","stderr_file"];
    foreach ($v as $entry) {
        foreach ($req as $k) {
            if (!array_key_exists($k, $entry)) { exit(10); }
        }
        if ($entry["status"] !== "passed" || $entry["reason"] !== null || $entry["exit_code"] !== 0) { exit(11); }
    }
    $r0 = $runDir . "/" . $v[0]["receipt_file"];
    if (!is_file($r0) || !is_file($r0 . ".raw/receipt.json") || !is_file($r0 . ".raw/junit.xml")) { exit(12); }
    if (strpos((string) file_get_contents($runDir . "/" . $v[0]["stdout_file"]), "scenario-stdout-ok") === false) { exit(13); }
    if (strpos((string) file_get_contents($runDir . "/" . $v[0]["stderr_file"]), "scenario-stderr-note") === false) { exit(14); }
    $r1 = $runDir . "/" . $v[1]["receipt_file"];
    if (!is_file($r1) || strpos((string) file_get_contents($r1), "k2-binding: 3 passed, 0 failed") === false) { exit(15); }
  ' "$space_run" "$head_expected" "$inv_sha_expected"
  if [ $? -eq 0 ]; then
    ok "receipts-dir with spaces retains receipts, raw artifacts, and provenance"
  else
    bad "receipts-dir with spaces summary verification failed"
    cat "$space_run/summary.json"
  fi
fi

# 2. Failure retention: runtime fail and pre-execution planned/missing-path failures.
write_inv "$tmp/retain-fail.json" \
  "{\"scenario\":\"rt-fail\",\"selector\":\"RtFail\",\"disposition\":\"mapped\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/fail-raw.sh {receipt}\"},{\"scenario\":\"pl-fail\",\"selector\":\"PlFail\",\"disposition\":\"planned\",\"path\":\"${tmp}/proof.php\",\"command\":\"bash ${tmp}/mark.sh {receipt}\"},{\"scenario\":\"ms-fail\",\"selector\":\"MsFail\",\"disposition\":\"mapped\",\"path\":\"${tmp}/absent.php\",\"command\":\"bash ${tmp}/mark.sh {receipt}\"}"
fail_dir="$tmp/fail receipts"
fail_out="$tmp/retain-fail.out"
fail_rc=0
TEST_RUN_ID="fail_run_1" bash "$runner" "--receipts-dir=$fail_dir" "$tmp/retain-fail.json" >"$fail_out" 2>&1 || fail_rc=$?
fail_run="$fail_dir/fail_run_1"
if [ "$fail_rc" -ne 1 ] || [ ! -f "$fail_run/summary.json" ]; then
  bad "failure retention exit/summary check (rc=$fail_rc)"
  cat "$fail_out"
else
  php -r '
    $runDir = $argv[1];
    $s = json_decode((string) file_get_contents($runDir . "/summary.json"), true, 512, JSON_THROW_ON_ERROR);
    if (($s["completed"] ?? null) !== true || ($s["scenarios"] ?? null) !== 3 || ($s["failed"] ?? null) !== 3 || ($s["exit_code"] ?? null) !== 1) { exit(1); }
    $v = $s["verdicts"] ?? [];
    if (count($v) !== 3) { exit(2); }
    if ($v[0]["status"] !== "failed" || $v[0]["exit_code"] !== 1 || $v[0]["reason"] !== "failed" || $v[0]["tests"] !== 2) { exit(3); }
    $r0 = $runDir . "/" . $v[0]["receipt_file"];
    if (!is_file($r0) || !is_file($r0 . ".raw/receipt.json")) { exit(4); }
    if (strpos((string) file_get_contents($runDir . "/" . $v[0]["stderr_file"]), "runtime-fail-stderr") === false) { exit(5); }
    if ($v[1]["status"] !== "failed" || $v[1]["exit_code"] !== null || $v[1]["reason"] !== "planned") { exit(6); }
    if (!is_file($runDir . "/" . $v[1]["stderr_file"]) || strpos((string) file_get_contents($runDir . "/" . $v[1]["stderr_file"]), "planned") === false) { exit(7); }
    if ($v[2]["status"] !== "failed" || $v[2]["exit_code"] !== null || $v[2]["reason"] !== "missing-path") { exit(8); }
    if (!is_file($runDir . "/" . $v[2]["stderr_file"]) || strpos((string) file_get_contents($runDir . "/" . $v[2]["stderr_file"]), "missing-path") === false) { exit(9); }
  ' "$fail_run"
  if [ $? -eq 0 ]; then
    ok "failure retention records runtime and pre-execution failures"
  else
    bad "failure retention summary verification failed"
    cat "$fail_run/summary.json"
  fi
fi

# 3. Directory collision fails closed without overwriting existing receipts.
if [ -f "$space_run/summary.json" ]; then
  before_sum=$(sha256sum "$space_run/summary.json" | awk '{print $1}')
  coll_out="$tmp/collision.out"
  coll_rc=0
  TEST_RUN_ID="run_with_spaces_1" bash "$runner" "--receipts-dir=$space_dir" "$tmp/good.json" >"$coll_out" 2>&1 || coll_rc=$?
  after_sum=$(sha256sum "$space_run/summary.json" | awk '{print $1}')
  if [ "$coll_rc" -eq 2 ] && [ "$before_sum" = "$after_sum" ]; then
    ok "directory collision fails closed without overwriting receipts"
  else
    bad "directory collision did not fail closed (rc=$coll_rc)"
    cat "$coll_out"
  fi
else
  bad "directory collision skipped because prior summary missing"
fi

# 4. Delegation preservation + Docker startup failure leaves completed: false on disk.
: >"$DOCKER_CALLS"
del_dir="$tmp/delegated receipts"
del_out="$tmp/delegated.out"
del_rc=0
TEST_RUN_ID="delegated_fail_1" bash "$tmp/tools/tests/release-acceptance.sh" "--receipts-dir=$del_dir" >"$del_out" 2>&1 || del_rc=$?
del_run="$del_dir/delegated_fail_1"
if [ "$del_rc" -ne 0 ] && grep -F -q 'DOCKER-CALLED' "$del_out" \
    && grep -F -q ' up -d --wait ' "$DOCKER_CALLS" \
    && [ -f "$del_run/summary.json" ]; then
  inv_def_sha=$(sha256sum "$tmp/tools/tests/release-acceptance.json" | awk '{print $1}')
  php -r '
    $s = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    if (($s["completed"] ?? null) !== false) { exit(1); }
    if (($s["run_id"] ?? null) !== "delegated_fail_1") { exit(2); }
    if (($s["inventory_sha256"] ?? null) !== $argv[2]) { exit(3); }
    if (($s["runtime"]["in_container"] ?? null) !== false) { exit(4); }
  ' "$del_run/summary.json" "$inv_def_sha"
  if [ $? -eq 0 ]; then
    ok "delegation with --receipts-dir invokes docker compose and writes completed=false before startup"
  else
    bad "delegated summary.json validation failed"
    cat "$del_run/summary.json"
  fi
else
  bad "delegation with --receipts-dir did not invoke docker or write initial summary (rc=$del_rc)"
  cat "$del_out"
fi

# Also verify EDUFY_RELEASE_RECEIPTS_DIR env triggers delegation and forwards /app/... to compose run,
# and verify container-side EDUFY_RELEASE_IN_CONTAINER=1 EDUFY_RELEASE_HOST_CLAIMED=1 handoff completes cleanly.
cat >"$tmp/path/docker" <<'EOF'
#!/bin/bash
echo "$*" >> "$DOCKER_CALLS"
echo DOCKER-CALLED >&2
if [[ "$*" == *" up -d "* || "$*" == *" down "* ]]; then
  exit 0
fi
exit 88
EOF
chmod +x "$tmp/path/docker"
: >"$DOCKER_CALLS"
php -r '
    $inventory = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    $host = $inventory["contours"][0];
    $host["scenarios"][0]["scenario"] = "fake-host";
    $inventory["host_contours"] = [$host];
    file_put_contents($argv[1], json_encode($inventory, JSON_THROW_ON_ERROR));
' "$tmp/tools/tests/release-acceptance.json" || exit 2
env_del_dir="$tmp/env delegated"
env_del_out="$tmp/env-del.out"
env_del_rc=0
EDUFY_RELEASE_RECEIPTS_DIR="$env_del_dir" TEST_RUN_ID="env_del_1" bash "$tmp/tools/tests/release-acceptance.sh" >"$env_del_out" 2>&1 || env_del_rc=$?
if [ "$env_del_rc" -eq 88 ] \
    && grep -F -q -- '-e EDUFY_RELEASE_IN_CONTAINER=1 -e EDUFY_RELEASE_HOST_CLAIMED=1' "$DOCKER_CALLS" \
    && grep -F -q -- '--receipts-dir=/app/env delegated' "$DOCKER_CALLS" \
    && [ -f "$env_del_dir/env_del_1/summary.json" ]; then
  # Simulate the container phase using the host-claimed run dir (locally inside $tmp).
  handoff_rc=0
  EDUFY_RELEASE_IN_CONTAINER=1 EDUFY_RELEASE_HOST_CLAIMED=1 TEST_RUN_ID="env_del_1" \
    bash "$tmp/tools/tests/release-acceptance.sh" "--receipts-dir=$env_del_dir" >"$tmp/handoff.out" 2>&1 || handoff_rc=$?
  if [ "$handoff_rc" -eq 0 ] && php -r '
    $s = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    if ($s["completed"] !== true || $s["runtime"]["in_container"] !== true || $s["failed"] !== 0 || $s["scenarios"] !== 2
        || array_column($s["verdicts"], "scenario") !== ["fake-host", "fake-default"]) { exit(1); }
    $receipts = array_column($s["verdicts"], "receipt_file");
    if (count(array_unique($receipts)) !== 2) { exit(2); }
    foreach ($receipts as $relative) {
        if (!is_file(dirname($argv[1])."/".$relative)) { exit(3); }
    }
  ' "$env_del_dir/env_del_1/summary.json"; then
    ok "delegation passes /app receipts path and host-claimed container handoff finalizes summary"
  else
    bad "host-claimed container handoff failed (rc=$handoff_rc)"
    cat "$tmp/handoff.out"
  fi
else
  bad "EDUFY_RELEASE_RECEIPTS_DIR delegation check failed (rc=$env_del_rc)"
  cat "$DOCKER_CALLS"
fi

# Restore mock docker for remaining tests.
printf '%s\n' '#!/bin/bash' 'echo "$*" >> "$DOCKER_CALLS"' 'echo DOCKER-CALLED >&2' 'exit 99' >"$tmp/path/docker"
chmod +x "$tmp/path/docker"

# 5. Rejects --receipts-dir outside repo root when delegating (exit 64) and unsafe TEST_RUN_ID (exit 64).
: >"$DOCKER_CALLS"
outside_dir=$(mktemp -d "${TMPDIR:-/tmp}/release-acceptance-outside.XXXXXX") || exit 2
outside_rc=0
TEST_RUN_ID="outside_check_1" bash "$tmp/tools/tests/release-acceptance.sh" "--receipts-dir=$outside_dir" >"$tmp/outside.out" 2>&1 || outside_rc=$?
rmdir "$outside_dir" 2>/dev/null || true
if [ "$outside_rc" -eq 64 ] && [ ! -s "$DOCKER_CALLS" ]; then
  ok "rejects --receipts-dir outside repo root when delegating (exit 64)"
else
  bad "outside --receipts-dir check failed (rc=$outside_rc)"
  cat "$tmp/outside.out"
fi

unsafe_ok=1
for bad_id in "../escape" "a/b" ".." "." "has space"; do
  u_rc=0
  TEST_RUN_ID="$bad_id" bash "$runner" "$tmp/good.json" >"$tmp/unsafe.out" 2>&1 || u_rc=$?
  if [ "$u_rc" -ne 64 ]; then
    bad "unsafe TEST_RUN_ID '$bad_id' returned $u_rc want 64"
    unsafe_ok=0
  fi
done
if [ "$unsafe_ok" -eq 1 ]; then
  ok "rejects unsafe TEST_RUN_ID values with exit 64"
fi

unk_rc=0
bash "$runner" --unknown-flag "$tmp/good.json" >"$tmp/unk.out" 2>&1 || unk_rc=$?
two_rc=0
bash "$runner" "$tmp/good.json" "$tmp/two.json" >"$tmp/two.out" 2>&1 || two_rc=$?
if [ "$unk_rc" -eq 64 ] && [ "$two_rc" -eq 64 ]; then
  ok "rejects unknown option and extra positional inventory with exit 64"
else
  bad "CLI option rejection failed (unk_rc=$unk_rc two_rc=$two_rc)"
fi

if [ "$fail" -ne 0 ]; then
  echo "release-acceptance-selftest: FAIL" >&2
  exit 1
fi
echo "release-acceptance-selftest: PASS"
exit 0
