#!/usr/bin/env bash
# Gate before EVERY commit (STRATEGY §4):
#  1. workspace check + pint + contracts compat (+ wire-unit/negatives when contracts/operations change) (ci-local steps) + php -l of changed PHP files;
#  2. filtered integration tests of every touched module: registry/boot/provider tests + the changed test files
#     (a registry-load breakage fails every test of the module, so a small filter catches it). Touched packages/*
#     add the Platform and Moderation registry/boot filters. Runs through par-suites (snapshot, own groups).
#  3. a module whose filter finds no tests falls back to class-loading its changed classes (never a silent skip).
# Changes = HEAD vs @{push} + working tree. Exit 1 on any FAIL.
set -u
cd "$(dirname "$0")/../.."
php tools/bin/workspace manifest --write >/dev/null 2>&1
# Run as a git hook: git exports GIT_INDEX_FILE/GIT_DIR, which redirect the ci-local snapshot index -> no steps ran.
unset GIT_INDEX_FILE GIT_DIR GIT_WORK_TREE GIT_PREFIX
changed=$( { git diff --name-only '@{push}' 2>/dev/null; git diff --name-only HEAD; git ls-files --others --exclude-standard; } | sort -u)
steps='workspace/check|quality/pint|contracts/compat'
# The operation count is pinned on purpose (wire ContractsTest, contracts-negatives) and broke twice (139, 135):
# any change to contracts, operation metadata or the wire package runs both guards.
if echo "$changed" | grep -qE '^contracts/|/service\.json$|/contracts/|^packages/wire/|^tools/tests/contracts-negatives\.sh$|^tools/bin/contracts'; then
  steps="$steps|contracts/wire-unit|contracts/negatives"
fi
out=$(CI_LIGHT=1 COMPOSE_PROJECT_NAME=edufy-precommit-$$ CI_LOCAL_DIR=storage/helper-logs/precommit CI_ONLY="^($steps)\$" helper/tools/ci-local.sh static 2>&1)
echo "$out" | grep '^CI '
rc=0; echo "$out" | grep -q '^CI .*: FAIL' && rc=1
# Every selected step must report (a hook env with GIT_INDEX_FILE once produced no step lines = silent PASS).
for st in ${steps//|/ }; do echo "$out" | grep -q "^CI $st: " || { echo "CI $st: FAIL (no result: step did not run)"; rc=1; }; done
# Compile-time fatals (e.g. a static property in a readonly class, gdet2) only surface when a test loads the class:
# lint every changed PHP file so they cannot pass a narrow test filter.
# Host php is 8.4, the apps require 8.5: lint and class-load run in the tools container.
phpt() { COMPOSE_DISABLE_ENV_FILE=1 docker compose -f docker/compose.tools.yaml run --rm -T --no-deps --entrypoint php tools "$@" </dev/null; }
# V2-class wire checks (contracts check + export --check): compat alone missed service.json provides.events drift.
cout=$(phpt tools/bin/contracts check 2>&1; phpt tools/bin/contracts export --check 2>&1)
if echo "$cout" | grep -q '"errors":0' && ! echo "$cout" | grep -qE '^contracts: |"errors":[1-9]'; then echo "CI contracts/check: OK"; else echo "CI contracts/check: FAIL"; echo "$cout" | grep -E '^contracts: |errors' | head -3; rc=1; fi
lint=0
php_files=$(for f in $(echo "$changed" | grep '\.php$'); do [ -f "$f" ] && echo "$f"; done)
if [ -n "$php_files" ]; then
  lout=$(phpt -r 'foreach (array_slice($argv, 1) as $f) { exec("php -l ".escapeshellarg($f)." 2>&1", $o, $r); if ($r) { echo "FAIL $f: ".implode(" ", $o)."\n"; $b = 1; } $o = []; } exit($b ?? 0);' $php_files 2>&1) || { echo "CI php/lint: FAIL"; echo "$lout" | grep FAIL | head -3; lint=1; }
fi
[ $lint = 0 ] && echo "CI php/lint: OK" || rc=1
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
  res=$(helper/tools/par-suites.sh precommit "${specs[@]}" 2>&1 | grep '^RESULT')
  echo "$res" | cut -c1-200
  echo "$res" | grep -Ev ' rc=(0|3) ' | grep -q . && rc=1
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
      echo "CI smoke/$k: OK (class-load $(echo $classes | wc -w))"
    else echo "CI smoke/$k: FAIL"; echo "$out" | head -3; rc=1; fi
  done < <(echo "$res" | awk '/ rc=3 /{print $2, $3}' | sort -u)
fi
exit $rc
