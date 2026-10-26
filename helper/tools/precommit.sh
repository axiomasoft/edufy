#!/usr/bin/env bash
# Gate before EVERY commit (STRATEGY §4):
#  1. workspace check + pint + contracts compat (+ wire-unit/negatives when contracts/operations change) (ci-local steps) + php -l of changed PHP files;
#  2. filtered integration tests of every touched module: registry/boot/provider tests + the changed test files
#     (a registry-load breakage fails every test of the module, so a small filter catches it). Touched packages/*
#     add the Platform and Moderation registry/boot filters. Runs through par-suites (snapshot, own groups).
#  3. a module whose filter finds no tests falls back to class-loading its changed classes (never a silent skip).
# Candidate = current working tree, including nonignored new files, against HEAD.
# No generators or index writes. A no-tests class-load is reported as smoke only.
set -uo pipefail
cd "$(dirname "$0")/../.."
# Run as a git hook: git exports GIT_INDEX_FILE/GIT_DIR, which redirect the ci-local snapshot index -> no steps ran.
unset GIT_INDEX_FILE GIT_DIR GIT_WORK_TREE GIT_PREFIX
changed=$( { git diff --name-only HEAD; git ls-files --others --exclude-standard; } | sort -u)
steps='workspace/check|workspace/manifest|quality/pint|contracts/compat'
export COMPOSE_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID="${EDUFY_TOOLS_UID:-$(id -u)}" EDUFY_TOOLS_GID="${EDUFY_TOOLS_GID:-$(id -g)}"
precommit_run="pc$(date +%H%M%S)${BASHPID}_$(printf '%04x' "$RANDOM")"
precommit_project="edufy-precommit-${precommit_run//_/-}"
precommit_logs="storage/helper-logs/precommit-$precommit_run"
mkdir -p "$precommit_logs" || exit 1
precommit_release_tools() {
  docker compose -f docker/compose.tools.yaml -p "$precommit_project" down -v --remove-orphans >> "$precommit_logs/cleanup.log" 2>&1
}
precommit_cleanup() {
  local check_rc=$? cleanup_rc=0
  trap - EXIT
  precommit_release_tools || cleanup_rc=1
  [ "$check_rc" != 0 ] || check_rc=$cleanup_rc
  exit "$check_rc"
}
trap precommit_cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
# The operation count is pinned on purpose (wire ContractsTest, contracts-negatives) and broke twice (139, 135):
# any change to contracts, operation metadata or the wire package runs both guards.
if echo "$changed" | grep -qE '^contracts/|/service\.json$|/contracts/|^packages/wire/|^tools/tests/contracts-negatives\.sh$|^tools/bin/contracts'; then
  steps="$steps|contracts/wire-unit|contracts/negatives"
fi
rc=0
out=$(CI_LIGHT=1 CI_LOCAL_DIR="$precommit_logs/static" CI_ONLY="^($steps)\$" helper/tools/ci-local.sh static 2>&1) || rc=1
printf '%s\n' "$out" > "$precommit_logs/static-output.log"
echo "$out" | grep '^CI '
echo "$out" | grep -q '^CI .*: FAIL' && rc=1
# Every selected step must report (a hook env with GIT_INDEX_FILE once produced no step lines = silent PASS).
for st in ${steps//|/ }; do echo "$out" | grep -q "^CI $st: " || { echo "CI $st: FAIL (no result: step did not run)"; rc=1; }; done
# Compile-time fatals (e.g. a static property in a readonly class, gdet2) only surface when a test loads the class:
# lint every changed PHP file so they cannot pass a narrow test filter.
# Host php is 8.4, the apps require 8.5: lint and class-load run in the tools container.
phpt() { docker compose -f docker/compose.tools.yaml -p "$precommit_project" run --rm -T --no-deps --entrypoint php tools "$@" </dev/null; }
# V2-class wire checks (contracts check + export --check): compat alone missed service.json provides.events drift.
for contract_step in check export; do
  contract_args=(tools/bin/contracts "$contract_step")
  [ "$contract_step" != export ] || contract_args+=(--check)
  if phpt "${contract_args[@]}" > "$precommit_logs/contracts-$contract_step.log" 2>&1; then
    echo "CI contracts/$contract_step: OK"
  else
    echo "CI contracts/$contract_step: FAIL ($precommit_logs/contracts-$contract_step.log)"; rc=1
  fi
done
lint=0
php_files=()
while IFS= read -r f; do [[ "$f" != *.php ]] || [ ! -f "$f" ] || php_files+=("$f"); done <<< "$changed"
if [ "${#php_files[@]}" -gt 0 ]; then
  lout=$(phpt -r 'foreach (array_slice($argv, 1) as $f) { exec("php -l ".escapeshellarg($f)." 2>&1", $o, $r); if ($r) { echo "FAIL $f: ".implode(" ", $o)."\n"; $b = 1; } $o = []; } exit($b ?? 0);' "${php_files[@]}" 2>&1) || { echo "CI php/lint: FAIL"; echo "$lout" | grep FAIL | head -3; lint=1; }
fi
[ $lint = 0 ] && echo "CI php/lint: OK" || rc=1
# Release the tools-only network before suites allocate their own disposable projects.
# A later no-tests class-load may recreate it; EXIT cleanup handles that instance.
if ! precommit_release_tools; then
  echo "CI harness/release-tools: FAIL ($precommit_logs/cleanup.log)"
  exit 1
fi
declare -A filt
# Class-name filters (method-name matches like DomainEventsTest::test_registry_* pull in owner-runtime fixtures that
# only the full service runner provides).
base='EventRegistryIntegrityTest|PlatformCoreTest|ServiceProviderTest|BootTest'
while read -r f; do
  case "$f" in
    modules/*/*/*) IFS=/ read -r _ svc mod rest <<<"$f"; k="$svc:$mod"; filt[$k]=${filt[$k]:-$base}
      [[ "$f" == */tests/*Test.php ]] && filt[$k]+="|$(basename "$f" .php)";;
    packages/*) filt[platform:Platform]=${filt[platform:Platform]:-$base}; filt[moderation:Moderation]=${filt[moderation:Moderation]:-$base|PolicySnapshotInvariantsTest};;
  esac
done <<<"$changed"
# Shared carrier code (policy snapshot + its test fixture) is consumed by most services; a 5.4 change passed every
# narrow filter and broke 30 AiCore tests in V6. Changing it selects, in every consumer module, the tests that touch
# the snapshot directly or through a module policy fixture (tests/Support/*Policy).
if echo "$changed" | grep -qE '^packages/outbox/src/(PolicySnapshot|ReadsPolicySnapshot|PolicySnapshotInvalidator)\.php$|^packages/testing/src/PolicySnapshotFixture\.php$'; then
  for m in modules/*/*; do
    [ -d "$m/tests" ] || continue
    sup=$(rg -l 'PolicySnapshotFixture|PolicySnapshot::class' "$m/tests/Support" 2>/dev/null | xargs -r -n1 basename | sed 's/\.php$//' | paste -sd'|')
    # one transitive level: support helpers that seed through a policy fixture (AiCore SchoolRef -> AiPolicy)
    [ -n "$sup" ] && sup=$( { echo "$sup" | tr '|' '\n'; rg -l "\\b($sup)::" "$m/tests/Support" 2>/dev/null | xargs -r -n1 basename | sed 's/\.php$//'; } | sort -u | paste -sd'|')
    pat='PolicySnapshotFixture|ReadsPolicySnapshot|PolicySnapshot::class'; [ -n "$sup" ] && pat="$pat|\\b($sup)::"
    t=$(rg -l "$pat" "$m/tests" -g '*Test.php' 2>/dev/null | xargs -r -n1 basename | sed 's/\.php$//' | sort -u | paste -sd'|')
    [ -n "$t" ] || continue
    IFS=/ read -r _ svc mod <<<"$m"; k="$svc:$mod"; filt[$k]="${filt[$k]:-$base}|$t"
  done
  echo "precommit: shared policy-snapshot change -> consumer modules: $(printf '%s ' "${!filt[@]}")"
fi
specs=(); for k in "${!filt[@]}"; do [ -d "apps/${k%%:*}" ] && specs+=("$k:integration:${filt[$k]}"); done
if [ ${#specs[@]} -gt 0 ]; then
  par_rc=0
  par_out=$(helper/tools/par-suites.sh "$precommit_run" "${specs[@]}" 2>&1) || par_rc=$?
  printf '%s\n' "$par_out" > "$precommit_logs/suites-output.log"
  res=$(printf '%s\n' "$par_out" | grep '^RESULT') || res=
  echo "$res" | cut -c1-200
  case "$par_rc" in 0|3) ;; *) echo "CI suites/process: FAIL (rc=$par_rc)"; rc=1 ;; esac
  if [ "$par_rc" = 3 ] && ! printf '%s\n' "$res" | grep -q ' rc=3$'; then
    echo 'CI suites/process: FAIL (no-tests exit without no-tests result)'; rc=1
  fi
  for spec in "${specs[@]}"; do
    IFS=: read -r svc mod suite filter <<< "$spec"
    count=$(printf '%s\n' "$res" | grep -Ec "^RESULT $svc $mod $suite rc=(0|3)$") || count=0
    [ "$count" = 1 ] || { echo "CI suites/$svc/$mod/$suite: FAIL (missing, duplicate or failed result)"; rc=1; }
  done
  echo "$res" | grep -Ev ' rc=(0|3)$' | grep -q . && rc=1
  # rc=3 (filter found no tests) is never a silent skip: class-load the module's changed src classes (or, with only
  # test changes, its service provider) through the app autoloader; a fatal or missing class fails the gate.
  while read -r svc k; do
    [ -n "$k" ] || continue
    classes=$(echo "$changed" | grep "^modules/$svc/$k/src/.*\.php$" | while read -r f; do
      [ -f "$f" ] && echo "$(sed -n 's/^namespace \(.*\);/\1/p' "$f" | head -1)\\$(basename "$f" .php)"; done)
    [ -n "$classes" ] || classes="$k\\${k}ServiceProvider"
    if out=$(phpt -d display_errors=stderr -r '
      require $argv[1]; $bad = 0;
      // The app vendor holds an install-time copy/classmap of the module: load its classes from the working tree.
      spl_autoload_register(function (string $c) use ($argv): void { $p = $argv[2]."\\"; if (str_starts_with($c, $p)) { $f = $argv[3]."/".str_replace("\\", "/", substr($c, strlen($p))).".php"; if (is_file($f)) { require $f; } } }, true, true);
      foreach (array_slice($argv, 4) as $c) { if (!class_exists($c) && !interface_exists($c) && !trait_exists($c) && !enum_exists($c)) { fwrite(STDERR, "missing $c\n"); $bad = 1; } }
      exit($bad);' "apps/$svc/vendor/autoload.php" "$k" "modules/$svc/$k/src" $classes 2>&1); then
      echo "CI smoke/$k: OK (no-tests; class-load $(echo $classes | wc -w), no behavioral proof)"
    else echo "CI smoke/$k: FAIL"; echo "$out" | head -3; rc=1; fi
  done < <(echo "$res" | awk '/ rc=3$/{print $2, $3}' | sort -u)
fi
exit $rc
