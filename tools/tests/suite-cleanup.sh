#!/usr/bin/env bash
# Exercise the real suite script in a tiny disposable repository. Docker is always a PATH mock.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
# Docker's /tmp tmpfs can be noexec; the PATH mock needs an executable workspace mount.
mkdir -p "$ROOT/storage/hybrid"
TMP="$(mktemp -d "$ROOT/storage/hybrid/suite-cleanup.XXXXXX")"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/repo/tools/bin/lib" "$TMP/repo/tools/tests" "$TMP/repo/apps/school" \
  "$TMP/repo/modules/school/Journal" "$TMP/mock"
cp "$ROOT/tools/bin/suite" "$TMP/repo/tools/bin/suite"
cp "$ROOT/tools/bin/lib/heavy-run.sh" "$TMP/repo/tools/bin/lib/heavy-run.sh"
cp "$ROOT/tools/bin/lib/timing."{php,sh} "$TMP/repo/tools/bin/lib/"
printf '<?php exit(0);\n' > "$TMP/repo/tools/bin/lib/suite-preflight.php"
printf '%s\n' '{"modules":["Journal"]}' > "$TMP/repo/apps/school/service.json"
# A fresh fixture forces the Composer path without touching real vendor snapshots.
cat > "$TMP/repo/tools/bin/lib/vendor-sync.php" <<'PHP'
<?php
$log = getenv('MOCK_VENDOR_LOG');
$normalized = $argv[1] === 'sync' && in_array('mark '.$argv[2], file($log, FILE_IGNORE_NEW_LINES), true);
file_put_contents(getenv('MOCK_VENDOR_LOG'), $argv[1].' '.$argv[2]."\n", FILE_APPEND);
$exit = getenv('MOCK_'.($normalized ? 'NORMALIZE' : strtoupper($argv[1])).'_EXIT');
exit($exit === false ? ($argv[1] === 'sync' && ! $normalized ? 2 : 0) : (int) $exit);
PHP
cat > "$TMP/repo/tools/tests/owner-fixture-apps.php" <<'PHP'
<?php
file_put_contents(getenv('MOCK_VENDOR_LOG'), "owners\n", FILE_APPEND);
echo getenv('MOCK_OWNERS') ?: '';
exit((int) getenv('MOCK_OWNERS_EXIT'));
PHP
cat > "$TMP/mock/docker" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\t' "$@" >> "$MOCK_LOG"
printf '\n' >> "$MOCK_LOG"
[[ "$1" = compose && "$2" = -f && "$3" = docker/compose.tools.yaml && "$4" = -p ]]
[[ "$5" = "edufy-suite-$TEST_RUN_ID" && "$TEST_RUN_ID" = s* ]]
shift 5
if [[ "$*" = '--profile db down -v --remove-orphans' || "$*" = 'down -v --remove-orphans' ]]; then
  exit "${MOCK_DOWN_EXIT:-0}"
elif [[ "$1" = run && "$*" = *'--entrypoint composer'* ]]; then
  exit "${MOCK_INSTALL_EXIT:-0}"
elif [[ "$*" = '--profile db up -d --wait pgsql' ]]; then
  exit "${MOCK_UP_EXIT:-0}"
elif [[ "$1 $2 $3" = '--profile db run' || "$1" = run ]]; then
  if [[ -n "${MOCK_SIGNAL:-}" ]]; then
    # The foreground mock returns immediately: Bash can handle its pending trap without a hung child.
    kill -s "$MOCK_SIGNAL" "$PPID"
  fi
  exit "${MOCK_RUN_EXIT:-0}"
fi
exit 99
MOCK
chmod +x "$TMP/mock/docker"
export PATH="$TMP/mock:$PATH" MOCK_LOG="$TMP/docker.log" MOCK_VENDOR_LOG="$TMP/vendor.log"
# Keep this fixture independent of an operator's real heavy run or inherited admission.
export EDUFY_HEAVY_LOCK="$TMP/heavy.lock"
pass=0
run_case() {
  local name=$1 want=$2 calls=$3 contour=$4 rc
  shift 4
  : > "$MOCK_LOG"
  : > "$MOCK_VENDOR_LOG"
  local args=(school Journal "$contour" '--filter=example space|named[data]')
  [ "$contour" != service ] || args=(school)
  rc=0
  timeout --signal=KILL 10 env "$@" bash "$TMP/repo/tools/bin/suite" "${args[@]}" \
    > "$TMP/output" 2>&1 || rc=$?
  if [[ "$rc" != "$want" ]]; then
    printf 'FAIL %s: exit %s (want %s)\n' "$name" "$rc" "$want"
    php -r 'fwrite(STDERR, file_get_contents($argv[1]));' "$TMP/output"
    return 1
  fi
  # Verify exact argv and one project across every call; no global/default-project cleanup is allowed.
  php -r '
    $rows = array_map(fn ($s) => explode("\t", rtrim($s, "\t")), file($argv[1], FILE_IGNORE_NEW_LINES));
    if (count($rows) !== (int) $argv[2]) exit(1);
    $project = $rows[0][4];
    if (!preg_match("/^edufy-suite-s[0-9]+$/D", $project)) exit(1);
    $previous = is_file($argv[4]) ? file($argv[4], FILE_IGNORE_NEW_LINES) : [];
    if (in_array($project, $previous, true)) exit(1);
    file_put_contents($argv[4], $project."\n", FILE_APPEND);
    $run = substr($project, strlen("edufy-suite-"));
    $unit = $argv[3] === "unit";
    $down = 0;
    foreach ($rows as $row) {
        if (array_slice($row, 0, 5) !== ["compose", "-f", "docker/compose.tools.yaml", "-p", $project]) exit(1);
        if (in_array("down", $row, true)) {
            $expected = array_merge($unit ? [] : ["--profile", "db"], ["down", "-v", "--remove-orphans"]);
            if (array_slice($row, 5) !== $expected) exit(1);
            $down++;
        }
        if ($unit && (in_array("pgsql", $row, true) || in_array("--profile", $row, true))) exit(1);
        if (in_array("module", $row, true) || in_array("tools/tests/service-suites.sh", $row, true)) {
            $expected = array_merge($unit ? [] : ["--profile", "db"], ["run", "--rm", "--no-deps", "-T", "-e", "TEST_RUN_ID=".$run]);
            $expected = array_merge($expected, $argv[3] === "service"
                ? ["-e", "SUITES_OUT=storage/hybrid/suite/".$run, "--entrypoint", "bash", "test", "tools/tests/service-suites.sh", "school"]
                : array_merge($unit ? ["tools", "tools/bin/test"] : ["test"], ["module", "Journal", "--suite", $argv[3], "--filter=example space|named[data]", "--out=storage/hybrid/suite/".$run.".json"]));
            if (array_slice($row, 5) !== $expected) exit(1);
        }
    }
    if ($down !== 1 || !in_array("down", $rows[count($rows)-1], true)) exit(1);
  ' "$MOCK_LOG" "$calls" "$contour" "$TMP/projects"
  pass=$((pass+1)); printf 'PASS %s (exit %s, project cleanup once)\n' "$name" "$rc"
}
run_case success 0 4 application
run_case 'Composer failure' 17 2 application MOCK_INSTALL_EXIT=17
run_case 'database startup failure' 18 3 application MOCK_UP_EXIT=18
run_case 'test failure' 1 4 application MOCK_RUN_EXIT=1
run_case 'no-tests status preserved' 3 4 application MOCK_RUN_EXIT=3
run_case 'environment refusal preserved' 2 4 application MOCK_RUN_EXIT=2
run_case 'cleanup failure preserves test failure' 19 4 application MOCK_RUN_EXIT=19 MOCK_DOWN_EXIT=20
run_case 'cleanup failure fails closed after successful tests' 20 4 application MOCK_DOWN_EXIT=20
run_case HUP 129 4 application MOCK_SIGNAL=HUP
run_case INT 130 4 application MOCK_SIGNAL=INT
run_case TERM 143 4 application MOCK_SIGNAL=TERM
run_case 'integration keeps database' 0 4 integration
run_case 'service keeps database and canonical service wrapper' 0 4 service suite=unit
run_case 'unit uses canonical runner without database or owners' 0 3 unit MOCK_OWNERS=identity MOCK_OWNERS_EXIT=91
diff -u <(printf '%s\n' 'sync school' 'mark school' 'sync school' 'check school') "$MOCK_VENDOR_LOG"
run_case 'unit sync keeps own vendor check' 0 2 unit MOCK_SYNC_EXIT=0
diff -u <(printf '%s\n' 'sync school' 'check school') "$MOCK_VENDOR_LOG"
run_case 'unit refuses own vendor drift' 1 2 unit MOCK_CHECK_EXIT=1
run_case 'unit sync error never installs' 1 1 unit MOCK_SYNC_EXIT=1
run_case 'unknown sync error never installs' 7 1 unit MOCK_SYNC_EXIT=7
diff -u <(printf '%s\n' 'sync school') "$MOCK_VENDOR_LOG"
run_case 'unit Composer failure' 17 2 unit MOCK_INSTALL_EXIT=17
run_case 'unit mark failure' 8 2 unit MOCK_MARK_EXIT=8
for normalize_rc in 1 2 7 127 255; do
  run_case "unit post-install sync $normalize_rc refuses without reinstall" "$normalize_rc" 2 unit MOCK_NORMALIZE_EXIT="$normalize_rc"
  diff -u <(printf '%s\n' 'sync school' 'mark school' 'sync school') "$MOCK_VENDOR_LOG"
done
run_case 'unit failure preserved' 1 3 unit MOCK_RUN_EXIT=1
run_case 'unit no-tests preserved' 3 3 unit MOCK_RUN_EXIT=3
run_case 'unit environment refusal preserved' 2 3 unit MOCK_RUN_EXIT=2
run_case 'unit cleanup failure preserves test failure' 19 3 unit MOCK_RUN_EXIT=19 MOCK_DOWN_EXIT=20
run_case 'unit cleanup failure fails closed after successful tests' 20 3 unit MOCK_DOWN_EXIT=20
run_case 'unit HUP' 129 3 unit MOCK_SIGNAL=HUP
run_case 'unit INT' 130 3 unit MOCK_SIGNAL=INT
run_case 'unit TERM' 143 3 unit MOCK_SIGNAL=TERM
run_case 'DB contours still prepare and check owner vendors' 0 5 application MOCK_OWNERS=identity
diff -u <(printf '%s\n' owners 'sync school' 'mark school' 'sync school' 'sync identity' 'mark identity' 'sync identity' 'check school' 'check identity') "$MOCK_VENDOR_LOG"
run_case 'missing owner fixture plan refuses before DB and install' 2 1 application MOCK_OWNERS_EXIT=2
for args in 'school Missing unit' 'school Journal missing' 'missing' 'school Journal unit --unknown'; do
  : > "$MOCK_LOG"; : > "$MOCK_VENDOR_LOG"; rc=0
  read -r -a argv <<<"$args"
  bash "$TMP/repo/tools/bin/suite" "${argv[@]}" > "$TMP/output" 2>&1 || rc=$?
  [[ "$rc" = 64 && ! -s "$MOCK_LOG" && ! -s "$MOCK_VENDOR_LOG" ]]
  pass=$((pass+1)); printf 'PASS usage refusal before mutations: %s\n' "$args"
done
printf 'suite cleanup: %s pass\n' "$pass"
