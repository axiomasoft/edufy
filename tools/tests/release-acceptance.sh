#!/usr/bin/env bash
# Release acceptance for contours 01–08.
# disposition=mapped is inventory only and is never a pass.
# Exit 0 only when every scenario was executed and its receipt is a non-empty pass.
# no-tests, skipped, planned, uncovered, skeleton, and a missing path fail the run.
# Not wired into CI. Does not call the module suite wrapper.
set -u

root=$(cd "$(dirname "$0")/../.." && pwd)
canon_root=$(realpath -m -- "$root") || exit 2

usage() {
  echo "usage: tools/tests/release-acceptance.sh [--receipts-dir=<dir>] [inventory.json]" >&2
}

if [ "${EDUFY_RELEASE_IN_CONTAINER:-}" != "1" ]; then
  unset EDUFY_RELEASE_HOST_CLAIMED
fi

receipts_dir=${EDUFY_RELEASE_RECEIPTS_DIR:-}
inventory_arg=""
has_inventory=0
parse_opts=1

while [ $# -gt 0 ]; do
  if [ "$parse_opts" -eq 1 ]; then
    case "$1" in
      --)
        parse_opts=0
        shift
        continue
        ;;
      --receipts-dir=*)
        receipts_dir=${1#--receipts-dir=}
        if [ -z "$receipts_dir" ]; then
          usage
          exit 64
        fi
        shift
        continue
        ;;
      --receipts-dir)
        if [ $# -lt 2 ] || [ -z "$2" ]; then
          usage
          exit 64
        fi
        receipts_dir=$2
        shift 2
        continue
        ;;
      -*)
        usage
        exit 64
        ;;
    esac
  fi
  if [ "$has_inventory" -ne 0 ] || [ -z "$1" ]; then
    usage
    exit 64
  fi
  inventory_arg=$1
  has_inventory=1
  shift
done

if [ -z "${TEST_RUN_ID:-}" ]; then
  export TEST_RUN_ID="ra$(date -u +%H%M%S)$$"
else
  export TEST_RUN_ID
fi
if [ "$TEST_RUN_ID" = "." ] || [[ "$TEST_RUN_ID" == *..* ]] || [[ "$TEST_RUN_ID" == */* ]] \
    || ! [[ "$TEST_RUN_ID" =~ ^[A-Za-z0-9._-]+$ ]]; then
  echo "release-acceptance: unsafe TEST_RUN_ID: $TEST_RUN_ID" >&2
  exit 64
fi

if [ "$has_inventory" -eq 1 ]; then
  inventory=$inventory_arg
  if [[ "$inventory" != /* ]]; then
    inventory="$(pwd)/$inventory"
  fi
else
  inventory=$canon_root/tools/tests/release-acceptance.json
fi

retaining=0
run_dir=""
container_receipts_dir=""
if [ -n "$receipts_dir" ]; then
  retaining=1
  canon_dest=$(realpath -m -- "$receipts_dir") || exit 2
  run_dir="$canon_dest/$TEST_RUN_ID"
fi

is_delegating=0
if [ "$has_inventory" -eq 0 ] && [ "${EDUFY_RELEASE_IN_CONTAINER:-}" != "1" ]; then
  is_delegating=1
fi

json_str() {
  local s=$1
  s=${s//\\/\\\\}
  s=${s//\"/\\\"}
  s=${s//$'\n'/\\n}
  s=${s//$'\r'/\\r}
  s=${s//$'\t'/\\t}
  s=${s//$'\b'/\\b}
  s=${s//$'\f'/\\f}
  printf '"%s"' "$s"
}

record_dirty_path() {
  local rel=$1
  local full="$canon_root/$rel"
  if [ -L "$full" ]; then
    local target h
    target=$(readlink -- "$full" 2>/dev/null || true)
    h=$(printf 'symlink:%s' "$target" | sha256sum | awk '{print $1}')
    dirty_map["$rel"]=$h
  elif [ -f "$full" ]; then
    existing_rel+=("$rel")
    existing_full+=("$full")
  elif [ -d "$full" ]; then
    :
  else
    dirty_map["$rel"]="<deleted>"
  fi
}

write_initial_summary() {
  local head_sha_json="null"
  local inv_sha_json="null"
  local php_ver_json="null"
  local in_container_json="false"
  local -A dirty_map=()
  local -a existing_rel=()
  local -a existing_full=()

  if [ "${EDUFY_RELEASE_IN_CONTAINER:-}" = "1" ]; then
    in_container_json="true"
  fi
  if [ "$is_delegating" -eq 0 ] && command -v php >/dev/null 2>&1; then
    local pv
    pv=$(php -r 'echo PHP_VERSION;' 2>/dev/null || true)
    if [ -n "$pv" ]; then
      php_ver_json=$(json_str "$pv")
    fi
  fi

  if command -v git >/dev/null 2>&1 && git -C "$canon_root" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    local head_sha
    head_sha=$(git -C "$canon_root" rev-parse HEAD 2>/dev/null || true)
    if [ -n "$head_sha" ]; then
      head_sha_json=$(json_str "$head_sha")
    fi

    local entry xy x y p orig_p candidate
    while IFS= read -r -d '' entry; do
      [ "${#entry}" -ge 4 ] || continue
      xy=${entry:0:2}
      x=${xy:0:1}
      y=${xy:1:1}
      p=${entry:3}
      if [ "$x" = "R" ] || [ "$x" = "C" ] || [ "$y" = "R" ] || [ "$y" = "C" ]; then
        IFS= read -r -d '' orig_p || orig_p=""
        for candidate in "$p" "$orig_p"; do
          [ -n "$candidate" ] || continue
          record_dirty_path "$candidate"
        done
      else
        record_dirty_path "$p"
      fi
    done < <(git -C "$canon_root" status --porcelain=v1 -uall -z 2>/dev/null)
  fi

  if [ "${#existing_full[@]}" -gt 0 ]; then
    local idx=0 sum_line hash rel_p
    while IFS= read -r -d '' sum_line; do
      hash=${sum_line%%  *}
      rel_p=${existing_rel[$idx]}
      dirty_map["$rel_p"]=$hash
      idx=$((idx + 1))
    done < <(printf '%s\0' "${existing_full[@]}" | xargs -0 sha256sum -z --)
  fi

  if [ -f "$inventory" ]; then
    local inv_sum
    inv_sum=$(sha256sum -- "$inventory" | awk '{print $1}')
    inv_sum=${inv_sum#\\}
    if [ -n "$inv_sum" ]; then
      inv_sha_json=$(json_str "$inv_sum")
    fi
  fi

  local tmp_summary="$run_dir/summary.json.tmp.$$"
  {
    printf '{\n'
    printf '  "run_id": %s,\n' "$(json_str "$TEST_RUN_ID")"
    printf '  "head_sha": %s,\n' "$head_sha_json"
    if [ "${#dirty_map[@]}" -eq 0 ]; then
      printf '  "dirty_files_sha256": {},\n'
    else
      local -a sorted_keys=()
      local k
      while IFS= read -r -d '' k; do
        sorted_keys+=("$k")
      done < <(printf '%s\0' "${!dirty_map[@]}" | LC_ALL=C sort -z)
      printf '  "dirty_files_sha256": {\n'
      local i last=$(( ${#sorted_keys[@]} - 1 ))
      for i in "${!sorted_keys[@]}"; do
        k=${sorted_keys[$i]}
        if [ "$i" -lt "$last" ]; then
          printf '    %s: %s,\n' "$(json_str "$k")" "$(json_str "${dirty_map[$k]}")"
        else
          printf '    %s: %s\n' "$(json_str "$k")" "$(json_str "${dirty_map[$k]}")"
        fi
      done
      printf '  },\n'
    fi
    printf '  "inventory_path": %s,\n' "$(json_str "$inventory")"
    printf '  "inventory_sha256": %s,\n' "$inv_sha_json"
    printf '  "runtime": {\n'
    printf '    "php_version": %s,\n' "$php_ver_json"
    printf '    "in_container": %s\n' "$in_container_json"
    printf '  },\n'
    printf '  "completed": false,\n'
    printf '  "scenarios": 0,\n'
    printf '  "failed": 0,\n'
    printf '  "exit_code": null,\n'
    printf '  "verdicts": []\n'
    printf '}\n'
  } > "$tmp_summary" || exit 2
  mv -f -- "$tmp_summary" "$run_dir/summary.json" || exit 2
}

if [ "$retaining" -eq 1 ]; then
  if [ "$is_delegating" -eq 1 ]; then
    if [ "$canon_dest" != "$canon_root" ] && [[ "$canon_dest" != "$canon_root/"* ]]; then
      echo "release-acceptance: --receipts-dir must be inside repository root ($canon_root) when delegating to Docker: $canon_dest" >&2
      exit 64
    fi
    if [ "$canon_dest" = "$canon_root" ]; then
      container_receipts_dir="/app"
    else
      container_receipts_dir="/app/${canon_dest#"$canon_root"/}"
    fi
  fi

  if [ "${EDUFY_RELEASE_IN_CONTAINER:-}" = "1" ] && [ "${EDUFY_RELEASE_HOST_CLAIMED:-}" = "1" ]; then
    if [ ! -d "$run_dir" ] || [ ! -f "$run_dir/summary.json" ]; then
      echo "release-acceptance: host-claimed run directory missing: $run_dir" >&2
      exit 2
    fi
    if ! mkdir -- "$run_dir/scenarios" 2>/dev/null; then
      echo "release-acceptance: scenarios directory already exists: $run_dir/scenarios" >&2
      exit 2
    fi
  else
    if [ -e "$canon_dest" ] && [ ! -d "$canon_dest" ]; then
      echo "release-acceptance: receipts destination is not a directory: $canon_dest" >&2
      exit 2
    fi
    mkdir -p -- "$canon_dest" || exit 2
    if ! mkdir -- "$run_dir" 2>/dev/null; then
      echo "release-acceptance: run directory already exists: $run_dir" >&2
      exit 2
    fi
    write_initial_summary
    if [ "$is_delegating" -eq 0 ]; then
      if ! mkdir -- "$run_dir/scenarios" 2>/dev/null; then
        echo "release-acceptance: scenarios directory already exists: $run_dir/scenarios" >&2
        exit 2
      fi
    fi
  fi
fi

# Run the module contours in the pinned PHP runtime with their disposable database.
delegate_release() (
  cd "$canon_root" || exit 2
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
  if [ "$retaining" -eq 1 ]; then
    "${compose[@]}" run --rm --no-deps -T --pull never \
      -e EDUFY_RELEASE_IN_CONTAINER=1 \
      -e EDUFY_RELEASE_HOST_CLAIMED=1 \
      --entrypoint bash test tools/tests/release-acceptance.sh "--receipts-dir=$container_receipts_dir"
  else
    "${compose[@]}" run --rm --no-deps -T --pull never \
      -e EDUFY_RELEASE_IN_CONTAINER=1 \
      --entrypoint bash test tools/tests/release-acceptance.sh
  fi
  exit $?
)
cd "$canon_root" || exit 2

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
$hostContours = $data['host_contours'] ?? [];
if (!is_array($hostContours)) {
    fwrite(STDERR, "release-acceptance: invalid host contours\n");
    exit(2);
}
$contours = match ($argv[2]) {
    'host' => $hostContours,
    'container' => $contours,
    default => array_merge($contours, $hostContours),
};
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
            (string) ($scenario['required_binding_mode'] ?? ''),
            json_encode($scenario['required_live_edges'] ?? [], JSON_THROW_ON_ERROR),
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
phase=local
scenario_group=scenarios
if [ "$is_delegating" -eq 1 ]; then
  phase=host
  scenario_group=host-scenarios
elif [ "$has_inventory" -eq 0 ]; then
  phase=container
fi
rows=$(php "$work/load.php" "$inventory" "$phase") || {
  echo "release-acceptance: cannot read inventory" >&2
  exit 2
}

if [ "$phase" = host ]; then
  if [ -z "$rows" ]; then
    delegate_release
    exit $?
  fi
  if [ "$retaining" -eq 1 ]; then
    mkdir -- "$run_dir/$scenario_group" || exit 2
  fi
fi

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
    if ($argv[3] !== '') {
        require getcwd().'/tools/bin/lib/probe-results.php';
        try {
            EdufyTools\Probe\validateBindingEvidence($json, $argv[3], json_decode($argv[4], true, flags: JSON_THROW_ON_ERROR),
                EdufyTools\Probe\acceptanceProbeRevision(getcwd()));
        } catch (Throwable $e) {
            fwrite(STDERR, $e->getMessage()."\n");
            echo "fail binding-evidence\n";
            exit(0);
        }
    }
    echo "pass {$tests}\n";
    exit(0);
}
if ($argv[3] === '' && preg_match('/k2-binding: ([0-9]+) passed, ([0-9]+) failed/', $raw, $match) === 1) {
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
  php "$work/classify.php" "$@"
}

if [ "$retaining" -eq 1 ]; then
  cat >"$work/verdict.php" <<'PHP'
<?php
declare(strict_types=1);
$entry = [
    'contour' => $argv[1],
    'scenario' => $argv[2],
    'selector' => $argv[3],
    'disposition' => $argv[4],
    'command' => $argv[5],
    'exit_code' => $argv[6] === '' ? null : (int) $argv[6],
    'status' => $argv[7],
    'tests' => (int) $argv[8],
    'reason' => $argv[9] === '' ? null : $argv[9],
    'receipt_file' => $argv[10] === '' ? null : $argv[10],
    'stdout_file' => $argv[11] === '' ? null : $argv[11],
    'stderr_file' => $argv[12] === '' ? null : $argv[12],
];
$absReceipt = $argv[13] ?? '';
if ($entry['tests'] === 0 && $absReceipt !== '' && is_file($absReceipt)) {
    $raw = (string) file_get_contents($absReceipt);
    try {
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (is_array($decoded) && isset($decoded['tests']) && is_int($decoded['tests'])) {
            $entry['tests'] = $decoded['tests'];
        }
    } catch (Throwable $e) {
    }
}
echo json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
PHP

  cat >"$work/finalize.php" <<'PHP'
<?php
declare(strict_types=1);
$summaryPath = $argv[1];
$verdictsPath = $argv[2];
$total = (int) $argv[3];
$failed = (int) $argv[4];
$inContainer = $argv[5] === '1';
$completed = $argv[6] !== 'host';

$summary = json_decode((string) file_get_contents($summaryPath), true, 512, JSON_THROW_ON_ERROR);
$verdicts = $summary['verdicts'];
$total += $summary['scenarios'];
$failed += $summary['failed'];
if (is_file($verdictsPath)) {
    $lines = file($verdictsPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines !== false) {
        foreach ($lines as $line) {
            $verdicts[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }
    }
}
$dirty = $summary['dirty_files_sha256'] ?? [];
$summary['dirty_files_sha256'] = is_array($dirty) && $dirty !== [] ? $dirty : (object) [];
$summary['runtime'] = [
    'php_version' => PHP_VERSION,
    'in_container' => $inContainer,
];
$summary['completed'] = $completed;
$summary['scenarios'] = $total;
$summary['failed'] = $failed;
$summary['exit_code'] = $completed ? (int) ($failed > 0) : null;
$summary['verdicts'] = $verdicts;

$json = json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
$tmp = $summaryPath . '.tmp.' . getmypid();
if (file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || ! rename($tmp, $summaryPath)) {
    @unlink($tmp);
    fwrite(STDERR, "release-acceptance: failed to finalize summary.json\n");
    exit(2);
}
echo "$total $failed\n";
PHP
  : >"$work/verdicts.jsonl" || exit 2
fi

total=0
failed_n=0
while IFS=$'\x1f' read -r contour scenario selector disposition path command required_mode required_edges || [ -n "${contour:-}" ]; do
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

  if [ "$retaining" -eq 1 ]; then
    scenario_rel_dir="$scenario_group/scenario-$total"
    scenario_dir="$run_dir/$scenario_rel_dir"
    mkdir -- "$scenario_dir" || exit 2
    stdout_file="$scenario_dir/stdout.log"
    stderr_file="$scenario_dir/stderr.log"
    rel_stdout="$scenario_rel_dir/stdout.log"
    rel_stderr="$scenario_rel_dir/stderr.log"
    if [[ "$command" == *'{receipt}'* ]]; then
      receipt="$scenario_dir/receipt.json"
      rel_receipt="$scenario_rel_dir/receipt.json"
    else
      receipt="$scenario_dir/receipt.txt"
      rel_receipt="$scenario_rel_dir/receipt.txt"
    fi
  else
    scenario_dir="$work/scenarios/scenario-$total"
    mkdir -p -- "$scenario_dir" || exit 2
    stdout_file="$scenario_dir/stdout.log"
    stderr_file="$scenario_dir/stderr.log"
    receipt="$scenario_dir/receipt.json"
    rel_stdout=""
    rel_stderr=""
    rel_receipt=""
  fi

  if [ -n "$reason" ]; then
    failed_n=$((failed_n + 1))
    printf 'verdict FAIL %s %s :: %s\n' "$contour" "$scenario" "$reason"
    if [ "$retaining" -eq 1 ]; then
      printf 'release-acceptance: pre-execution check failed: %s\n' "$reason" > "$stderr_file" || exit 2
      php "$work/verdict.php" "$contour" "$scenario" "$selector" "$disposition" "$command" \
        "" "failed" "0" "$reason" "" "" "$rel_stderr" >> "$work/verdicts.jsonl" || exit 2
    fi
    continue
  fi

  rm -rf "$receipt" "$receipt.raw"
  if [[ "$command" == *'{receipt}'* ]]; then
    cmd=${command//\"\{receipt\}\"/\"\$1\"}
    cmd=${cmd//\'\{receipt\}\'/\"\$1\"}
    cmd=${cmd//\{receipt\}/\"\$1\"}
  else
    cmd=$command
  fi
  rc=0
  bash -c "$cmd" _ "$receipt" >"$stdout_file" 2>"$stderr_file" || rc=$?
  if [[ "$command" != *'{receipt}'* ]]; then
    cp "$stdout_file" "$receipt"
  fi
  result=$(classify "$receipt" "$rc" "$required_mode" "$required_edges" 2>>"$stderr_file") || result="fail bad-receipt"
  case "$result" in
    pass\ *)
      tests_n=${result#pass }
      printf 'verdict PASS %s %s :: tests=%s\n' "$contour" "$scenario" "$tests_n"
      if [ "$retaining" -eq 1 ]; then
        actual_rel_receipt=""
        [ -f "$receipt" ] && actual_rel_receipt=$rel_receipt
        php "$work/verdict.php" "$contour" "$scenario" "$selector" "$disposition" "$command" \
          "$rc" "passed" "$tests_n" "" "$actual_rel_receipt" "$rel_stdout" "$rel_stderr" "$receipt" >> "$work/verdicts.jsonl" || exit 2
      fi
      ;;
    fail\ *)
      fail_reason=${result#fail }
      failed_n=$((failed_n + 1))
      printf 'verdict FAIL %s %s :: %s\n' "$contour" "$scenario" "$fail_reason"
      if [ "$retaining" -eq 1 ]; then
        actual_rel_receipt=""
        [ -f "$receipt" ] && actual_rel_receipt=$rel_receipt
        php "$work/verdict.php" "$contour" "$scenario" "$selector" "$disposition" "$command" \
          "$rc" "failed" "0" "$fail_reason" "$actual_rel_receipt" "$rel_stdout" "$rel_stderr" "$receipt" >> "$work/verdicts.jsonl" || exit 2
      fi
      ;;
    *)
      failed_n=$((failed_n + 1))
      printf 'verdict FAIL %s %s :: bad-receipt\n' "$contour" "$scenario"
      if [ "$retaining" -eq 1 ]; then
        actual_rel_receipt=""
        [ -f "$receipt" ] && actual_rel_receipt=$rel_receipt
        php "$work/verdict.php" "$contour" "$scenario" "$selector" "$disposition" "$command" \
          "$rc" "failed" "0" "bad-receipt" "$actual_rel_receipt" "$rel_stdout" "$rel_stderr" "$receipt" >> "$work/verdicts.jsonl" || exit 2
      fi
      ;;
  esac
done <<<"$rows"

if [ "$total" -eq 0 ]; then
  echo "release-acceptance: no scenarios" >&2
  exit 1
fi
if [ "$retaining" -eq 1 ]; then
  in_container_flag=0
  [ "${EDUFY_RELEASE_IN_CONTAINER:-}" = "1" ] && in_container_flag=1
  counts=$(php "$work/finalize.php" "$run_dir/summary.json" "$work/verdicts.jsonl" "$total" "$failed_n" "$in_container_flag" "$phase") || exit 2
  read -r total failed_n <<<"$counts"
fi
if [ "$phase" = host ]; then
  delegate_release || exit $?
else
  printf 'release-acceptance: scenarios=%s failed=%s\n' "$total" "$failed_n"
fi
[ "$failed_n" -eq 0 ]
