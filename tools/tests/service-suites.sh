#!/bin/bash
# Impact-selected blocking job body: every test contour of ONE service through tools/bin/test —
#   service boot + component + container sweep (tools/tests/container-sweep.php), and unit/application/integration of
#   each module in apps/<s>/service.json.
# Runs in the `test` compose service (profile db) next to a disposable PostgreSQL 19; TEST_RUN_ID = base id.
#   TEST_RUN_ID=<id> docker compose -f docker/compose.tools.yaml -p edufy-ci-<s> --profile db run --rm --no-deps -T \
#     --entrypoint bash test tools/tests/service-suites.sh <service>
# Verdict per suite from the runner exit + its --out status: 0/passed; 0/skeleton (declared skeleton module, empty
# discovery with --allow-empty) and 3/no-tests (every file deferred in the test-migration ledger or absent) are
# reported separately and never counted as passed; anything else (incl. a status/exit mismatch) = failure. Exit 1 when any suite failed. Summary JSON: ${SUITES_OUT:-storage/hybrid/ci}/service-suites-<s>.json (ignored).
set -u
svc=${1:?service required}
base=${TEST_RUN_ID:?TEST_RUN_ID required}; base=${base:0:24}
[ -f "apps/$svc/service.json" ] || { echo "service-suites: unknown service $svc"; exit 64; }
read -r -a modules <<<"$(php -r '$j=json_decode(file_get_contents("apps/'"$svc"'/service.json"),true); echo implode(" ", $j["modules"]);')"
read -r -a skeletons <<<"$(php -r '$j=json_decode(file_get_contents("apps/'"$svc"'/service.json"),true); echo implode(" ", $j["skeleton_modules"] ?? []);')"
out=${SUITES_OUT:-storage/hybrid/ci}; mkdir -p "$out"; rows=(); passed=0; notests=0; skeleton=0; failed=0; n=0
run() { # label, args...
  local label=$1; shift; n=$((n+1))
  local id="${base}_${n}"
  TEST_RUN_ID=$id php tools/bin/test "$@" --out="$out/suite-$id.json" > "$out/suite-$id.log" 2>&1; local rc=$?
  local verdict
  local status; status=$(php -r '$j=json_decode((string)@file_get_contents($argv[1]),true); echo $j["status"] ?? "";' "$out/suite-$id.json")
  case "$rc:$status" in
    0:passed) verdict=passed; passed=$((passed+1));;
    0:skeleton) verdict=skeleton; skeleton=$((skeleton+1));;
    3:no-tests) verdict=no-tests; notests=$((notests+1));;
    *) verdict=failed; failed=$((failed+1));;
  esac
  printf '%-8s %-45s exit=%s %s\n' "$verdict" "$label" "$rc" "$(tail -1 "$out/suite-$id.log")"
  [ "$verdict" = failed ] && sed 's/^/    /' "$out/suite-$id.log" | tail -40
  rows+=("{\"suite\":\"$label\",\"exit\":$rc,\"verdict\":\"$verdict\"}")
}
sweep() { # review F2d: every instantiable class of the service resolves from its container (OK or CapabilityUnavailable)
  local label="service $svc container"; n=$((n+1))
  local id="${base}_${n}"
  php tools/tests/container-sweep.php "$svc" --out="$out/container-sweep-$svc.json" > "$out/suite-$id.log" 2>&1; local rc=$?
  local verdict=failed; if [ "$rc" = 0 ]; then verdict=passed; passed=$((passed+1)); else failed=$((failed+1)); fi
  printf '%-8s %-45s exit=%s %s\n' "$verdict" "$label" "$rc" "$(head -1 "$out/suite-$id.log")"
  [ "$verdict" = failed ] && sed 's/^/    /' "$out/suite-$id.log" | tail -40
  rows+=("{\"suite\":\"$label\",\"exit\":$rc,\"verdict\":\"$verdict\"}")
}
run "service $svc boot" service "$svc" --suite boot
run "service $svc component" service "$svc" --suite component
sweep
for m in "${modules[@]}"; do
  extra=(); for s in "${skeletons[@]}"; do [ "$s" = "$m" ] && extra=(--allow-empty); done
  # A strict owner-only database check must use a different run from real companion-owner fixtures.
  isolated=$(php -r '$p=$argv[1]; $j=is_file($p)?json_decode(file_get_contents($p),true,512,JSON_THROW_ON_ERROR):[]; echo implode("|",array_map(static fn($c)=>preg_quote($c,"~"),$j["isolated_tests"]??[]));' "modules/$svc/$m/tests/owner-boundaries.json")
  # Single-module services with no tests/Integration/ files produce identical application and integration contours.
  dedup_app=0
  if [ "${#modules[@]}" -eq 1 ] && [ -z "$(find "modules/$svc/$m/tests/Integration" -name '*Test.php' 2>/dev/null | head -n 1)" ]; then
    dedup_app=1
  fi
  for suite in unit application integration; do
    if [ "$suite" = application ] && [ "$dedup_app" = 1 ]; then
      printf '%-8s %-45s %s\n' "deduped" "module $m application" "(identical to integration for single-module service)"
      continue
    fi
    if [ "$suite" != unit ] && [ -n "$isolated" ]; then
      run "module $m $suite owner-only" module "$m" --suite "$suite" "${extra[@]}" --filter="$isolated"
      run "module $m $suite owner-boundary" module "$m" --suite "$suite" "${extra[@]}" --filter="^(?!.*($isolated))"
    else
      if [ "$suite" = unit ]; then
        EDUFY_TEST_PARALLEL="${EDUFY_TEST_PARALLEL:-auto}" run "module $m $suite" module "$m" --suite "$suite" "${extra[@]}"
      else
        run "module $m $suite" module "$m" --suite "$suite" "${extra[@]}"
      fi
    fi
  done
done
printf '{"service":"%s","suites":%d,"passed":%d,"no_tests":%d,"skeleton":%d,"failed":%d,"rows":[%s]}\n' "$svc" "$n" "$passed" "$notests" "$skeleton" "$failed" "$(IFS=,; echo "${rows[*]}")" > "$out/service-suites-$svc.json"
echo "service-suites $svc: $n suites, passed $passed, no-tests $notests, skeleton $skeleton (neither counted as passed), failed $failed"
[ "$failed" = 0 ]
