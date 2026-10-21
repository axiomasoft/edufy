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
printf '%s\n' '{"modules":["Journal"]}' > "$TMP/repo/apps/school/service.json"
# A fresh fixture forces the Composer path without touching real vendor snapshots.
printf '<?php exit($argv[1] === "sync" ? 2 : 0);\n' > "$TMP/repo/tools/bin/lib/vendor-sync.php"
printf '<?php echo "";\n' > "$TMP/repo/tools/tests/owner-fixture-apps.php"
cat > "$TMP/mock/docker" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\t' "$@" >> "$MOCK_LOG"
printf '\n' >> "$MOCK_LOG"
[[ "$1" = compose && "$2" = -f && "$3" = docker/compose.tools.yaml && "$4" = -p ]]
[[ "$5" = "edufy-suite-$TEST_RUN_ID" && "$TEST_RUN_ID" = s* ]]
shift 5
if [[ "$*" = '--profile db down -v --remove-orphans' ]]; then
  exit "${MOCK_DOWN_EXIT:-0}"
elif [[ "$1" = run && "$*" = *'--entrypoint composer'* ]]; then
  exit "${MOCK_INSTALL_EXIT:-0}"
elif [[ "$*" = '--profile db up -d --wait pgsql' ]]; then
  exit "${MOCK_UP_EXIT:-0}"
elif [[ "$1 $2 $3" = '--profile db run' ]]; then
  if [[ -n "${MOCK_SIGNAL:-}" ]]; then
    # The foreground mock returns immediately: Bash can handle its pending trap without a hung child.
    kill -s "$MOCK_SIGNAL" "$PPID"
  fi
  exit "${MOCK_RUN_EXIT:-0}"
fi
exit 99
MOCK
chmod +x "$TMP/mock/docker"
export PATH="$TMP/mock:$PATH" MOCK_LOG="$TMP/docker.log"
pass=0
run_case() {
  local name=$1 want=$2 calls=$3 rc
  shift 3
  : > "$MOCK_LOG"
  rc=0
  timeout --signal=KILL 10 env "$@" bash "$TMP/repo/tools/bin/suite" school Journal unit '--filter=example' \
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
    $down = 0;
    foreach ($rows as $row) {
        if (array_slice($row, 0, 5) !== ["compose", "-f", "docker/compose.tools.yaml", "-p", $project]) exit(1);
        if (in_array("down", $row, true)) {
            if (array_slice($row, 5) !== ["--profile", "db", "down", "-v", "--remove-orphans"]) exit(1);
            $down++;
        }
    }
    if ($down !== 1 || !in_array("down", $rows[count($rows)-1], true)) exit(1);
  ' "$MOCK_LOG" "$calls"
  pass=$((pass+1)); printf 'PASS %s (exit %s, project cleanup once)\n' "$name" "$rc"
}
run_case success 0 4
run_case 'Composer failure' 17 2 MOCK_INSTALL_EXIT=17
run_case 'database startup failure' 18 3 MOCK_UP_EXIT=18
run_case 'test failure' 1 4 MOCK_RUN_EXIT=1
run_case 'no-tests status preserved' 3 4 MOCK_RUN_EXIT=3
run_case 'environment refusal preserved' 2 4 MOCK_RUN_EXIT=2
run_case 'cleanup failure preserves test failure' 19 4 MOCK_RUN_EXIT=19 MOCK_DOWN_EXIT=20
run_case 'cleanup failure preserves success' 0 4 MOCK_DOWN_EXIT=20
run_case HUP 129 4 MOCK_SIGNAL=HUP
run_case INT 130 4 MOCK_SIGNAL=INT
run_case TERM 143 4 MOCK_SIGNAL=TERM
printf 'suite cleanup: %s pass\n' "$pass"
