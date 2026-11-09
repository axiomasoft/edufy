#!/usr/bin/env bash
# Release acceptance for contours 01–08.
# disposition=mapped is inventory only and is never a pass.
# Exit 0 only when every scenario was executed and its receipt is a non-empty pass.
# no-tests, skipped, planned, uncovered, skeleton, and a missing path fail the run.
# Not wired into CI. Does not call the module suite wrapper.
set -u

root=$(cd "$(dirname "$0")/../.." && pwd)
if [ $# -gt 1 ]; then
  echo "usage: tools/tests/release-acceptance.sh [inventory.json]" >&2
  exit 64
fi
# The checked-in inventory needs the pinned PHP runtime and a disposable database.
# Custom inventories stay local so the runner self-test can exercise fake commands.
if [ $# -eq 0 ] && [ "${EDUFY_RELEASE_IN_CONTAINER:-}" != 1 ]; then
  cd "$root"
  export TEST_RUN_ID="${TEST_RUN_ID:-ra$(date -u +%H%M%S)$$}"
  export EDUFY_TOOLS_UID="${EDUFY_TOOLS_UID:-$(id -u)}" EDUFY_TOOLS_GID="${EDUFY_TOOLS_GID:-$(id -g)}"
  project="edufy-release-${TEST_RUN_ID}-$RANDOM"
  compose=(docker compose --env-file /dev/null -f docker/compose.tools.yaml -p "$project" --profile db)
  cleanup_release() {
    local rc=$?
    trap - EXIT
    "${compose[@]}" down -v --remove-orphans >/dev/null 2>&1 || rc=2
    exit "$rc"
  }
  trap cleanup_release EXIT
  "${compose[@]}" up -d --wait --wait-timeout 75 --no-build --pull never pgsql || exit $?
  "${compose[@]}" run --rm --no-deps -T --pull never -e EDUFY_RELEASE_IN_CONTAINER=1 --entrypoint bash test tools/tests/release-acceptance.sh
  exit $?
fi
if [ $# -eq 1 ]; then
  inventory=$1
  if [[ "$inventory" != /* ]]; then
    inventory="$(pwd)/$inventory"
  fi
else
  inventory=$root/tools/tests/release-acceptance.json
fi
cd "$root"
if [ -z "${TEST_RUN_ID:-}" ]; then
  export TEST_RUN_ID="ra${$}"
fi

if ! command -v php >/dev/null 2>&1; then
  echo "release-acceptance: php is required" >&2
  exit 2
fi

work=$(mktemp -d "${TMPDIR:-/tmp}/release-acceptance.XXXXXX") || exit 2
trap 'rm -rf "$work"' EXIT

cat >"$work/load.php" <<'PHP'
<?php
declare(strict_types=1);
$path = $argv[1] ?? '';
if ($path === '' || !is_file($path)) {
    fwrite(STDERR, "release-acceptance: inventory not found\n");
    exit(2);
}
try {
    $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    fwrite(STDERR, "release-acceptance: inventory is not json\n");
    exit(2);
}
$contours = $data['contours'] ?? null;
if (!is_array($contours)) {
    fwrite(STDERR, "release-acceptance: contours missing\n");
    exit(2);
}
foreach ($contours as $contour) {
    if (!is_array($contour)) {
        fwrite(STDERR, "release-acceptance: contour is not an object\n");
        exit(2);
    }
    $id = (string) ($contour['contour'] ?? '');
    $scenarios = $contour['scenarios'] ?? null;
    if ($id === '' || !is_array($scenarios)) {
        fwrite(STDERR, "release-acceptance: contour id or scenarios missing\n");
        exit(2);
    }
    foreach ($scenarios as $scenario) {
        if (!is_array($scenario)) {
            fwrite(STDERR, "release-acceptance: scenario is not an object\n");
            exit(2);
        }
        $fields = [
            $id,
            (string) ($scenario['scenario'] ?? ''),
            (string) ($scenario['selector'] ?? ''),
            (string) ($scenario['disposition'] ?? 'mapped'),
            (string) ($scenario['path'] ?? ''),
            (string) ($scenario['command'] ?? ''),
        ];
        foreach ($fields as $field) {
            if (str_contains($field, "\x1f") || str_contains($field, "\n")) {
                fwrite(STDERR, "release-acceptance: unsafe field\n");
                exit(2);
            }
        }
        if ($fields[1] === '') {
            fwrite(STDERR, "release-acceptance: scenario name is empty\n");
            exit(2);
        }
        echo implode("\x1f", $fields), "\n";
    }
}
PHP
rows=$(php "$work/load.php" "$inventory") || {
  echo "release-acceptance: cannot read inventory" >&2
  exit 2
}

cat >"$work/classify.php" <<'PHP'
<?php
declare(strict_types=1);
$file = $argv[1];
$exit = (int) $argv[2];
$raw = is_file($file) ? (string) file_get_contents($file) : '';
if (trim($raw) === '') {
    echo "fail empty-receipt\n";
    exit(0);
}
try {
    $json = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    $json = null;
}
if (is_array($json) && array_key_exists('status', $json)) {
    $status = (string) $json['status'];
    $tests = (int) ($json['tests'] ?? 0);
    $failed = (int) ($json['failed'] ?? 0);
    $skipped = (int) ($json['skipped'] ?? 0);
    $blocked = ['no-tests', 'skipped', 'planned', 'uncovered', 'skeleton', 'mapped', 'failed'];
    if (in_array($status, $blocked, true)) {
        echo "fail {$status}\n";
        exit(0);
    }
    if ($status !== 'passed' || $tests < 1 || $failed > 0 || $skipped > 0 || $exit !== 0) {
        echo $tests < 1 ? "fail empty-receipt\n" : "fail failed\n";
        exit(0);
    }
    echo "pass {$tests}\n";
    exit(0);
}
if (preg_match('/k2-binding: ([0-9]+) passed, ([0-9]+) failed/', $raw, $match) === 1) {
    $passed = (int) $match[1];
    $failed = (int) $match[2];
    if ($exit === 0 && $passed > 0 && $failed === 0) {
        echo "pass {$passed}\n";
        exit(0);
    }
    echo "fail failed\n";
    exit(0);
}
foreach (['no-tests', 'skipped', 'planned', 'uncovered'] as $status) {
    if (preg_match('/(^|[^a-z-])'.$status.'([^a-z-]|$)/', $raw) === 1) {
        echo "fail {$status}\n";
        exit(0);
    }
}
echo "fail bad-receipt\n";
PHP
classify() {
  php "$work/classify.php" "$1" "$2"
}

total=0
failed_n=0
while IFS=$'\x1f' read -r contour scenario selector disposition path command || [ -n "${contour:-}" ]; do
  [ -n "${contour:-}" ] || continue
  total=$((total + 1))
  disposition=${disposition:-mapped}
  reason=""
  case "$disposition" in
    planned) reason=planned ;;
    uncovered) reason=uncovered ;;
    mapped)
      if [ -z "$path" ] || [ ! -f "$path" ]; then
        reason=missing-path
      elif [ -z "$selector" ]; then
        reason=missing-selector
      elif [ -z "$command" ]; then
        reason=missing-command
      fi
      ;;
    *) reason=bad-disposition ;;
  esac
  if [ -n "$reason" ]; then
    failed_n=$((failed_n + 1))
    printf 'verdict FAIL %s %s :: %s\n' "$contour" "$scenario" "$reason"
    continue
  fi

  receipt="$work/receipt-$total.json"
  rm -rf "$receipt" "$receipt.raw"
  if [[ "$command" == *'{receipt}'* ]]; then
    cmd=${command//\{receipt\}/$receipt}
  else
    cmd=$command
  fi
  rc=0
  bash -c "$cmd" >"$work/cmd.out" 2>"$work/cmd.err" || rc=$?
  if [[ "$command" != *'{receipt}'* ]]; then
    cp "$work/cmd.out" "$receipt"
  fi
  result=$(classify "$receipt" "$rc") || result="fail bad-receipt"
  case "$result" in
    pass\ *)
      printf 'verdict PASS %s %s :: tests=%s\n' "$contour" "$scenario" "${result#pass }"
      ;;
    fail\ *)
      failed_n=$((failed_n + 1))
      printf 'verdict FAIL %s %s :: %s\n' "$contour" "$scenario" "${result#fail }"
      ;;
    *)
      failed_n=$((failed_n + 1))
      printf 'verdict FAIL %s %s :: bad-receipt\n' "$contour" "$scenario"
      ;;
  esac
done <<<"$rows"

if [ "$total" -eq 0 ]; then
  echo "release-acceptance: no scenarios" >&2
  exit 1
fi
printf 'release-acceptance: scenarios=%s failed=%s\n' "$total" "$failed_n"
[ "$failed_n" -eq 0 ]
