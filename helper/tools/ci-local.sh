#!/usr/bin/env bash
# Candidate snapshot checks. CI_ONLY is an ERE over job/step names.
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
source helper/tools/lib/snapshot.sh
invalid() { echo "ci-local: $*" >&2; exit 2; }
[ "$#" -le 2 ] || invalid 'usage: ci-local.sh [static|isolation|suites|all] [compat-base]'
what=${1:-all}
case "$what" in static|isolation|suites|all) ;; *) invalid "unknown scope $what" ;; esac
[[ '' =~ ${CI_ONLY:-.} ]]; regex_rc=$?
[ "$regex_rc" != 2 ] || invalid 'invalid CI_ONLY regular expression'
[[ ${EDUFY_PAR_LANES:-3} =~ ^[1-9][0-9]*$ ]] || invalid 'EDUFY_PAR_LANES must be positive'
[[ ${EDUFY_STEP_TIMEOUT:-1800} =~ ^[1-9][0-9]*$ ]] || invalid 'EDUFY_STEP_TIMEOUT must be positive seconds'
base=${2:-$(git merge-base HEAD origin/main 2>/dev/null || git rev-parse HEAD)}
git rev-parse --verify "$base^{commit}" >/dev/null 2>&1 || invalid 'invalid compat base'
mapfile -t services < <(for f in apps/*/service.json; do [ -f "$f" ] && basename "$(dirname "$f")"; done)
catalog=()
if [ "$what" = static ] || [ "$what" = all ]; then
  catalog+=(impact/select workspace/check workspace/manifest workspace/schema-context workspace/copies workspace/selection workspace/negatives workspace/install-rerun workspace/locks
    contracts/check contracts/export contracts/exporter contracts/compat contracts/capabilities contracts/negatives contracts/wire-unit contracts/doubles
    quality/deptrac quality/static-arch quality/pint ci-negatives/breakages contours/pgsql-preflight contours/ledger contours/runner contours/independence
    contours/pkg-kernel contours/pkg-runtime contours/pkg-testing contours/pkg-pgsql db-clean-install/apps db-clean-install/install db-clean-install/outbox)
fi
for s in "${services[@]}"; do
  if [ "$what" = isolation ] || [ "$what" = all ]; then catalog+=("isolation/$s"); fi
  if [ "$what" = suites ] || [ "$what" = all ]; then catalog+=("suites/$s"); fi
done
declare -A selected=() reported=()
for name in "${catalog[@]}"; do [[ "$name" =~ ${CI_ONLY:-.} ]] && selected[$name]=1; done
[ "${#selected[@]}" -gt 0 ] || invalid 'CI_ONLY selected no checks'
if [ "${CI_LIGHT:-0}" = 1 ]; then
  for name in "${!selected[@]}"; do
    case "$name" in impact/select|workspace/check|workspace/manifest|contracts/check|contracts/export|contracts/exporter|contracts/compat|contracts/capabilities|contracts/negatives|contracts/wire-unit|contracts/doubles|quality/deptrac|quality/static-arch|quality/pint) ;;
      *) invalid "CI_LIGHT does not allow $name" ;;
    esac
  done
else
  source helper/tools/lib/heavy-lock.sh
  heavy_lock || exit 1
fi
export COMPOSE_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID="${EDUFY_TOOLS_UID:-$(id -u)}" EDUFY_TOOLS_GID="${EDUFY_TOOLS_GID:-$(id -g)}"
if [ -z "${EDUFY_SNAPSHOT_PATH:-}" ]; then
  export CI_LOCAL_RUN="c$(date +%H%M%S)${BASHPID}_$(printf '%04x' "$RANDOM")"
  export CI_LOCAL_DIR=${CI_LOCAL_DIR:-storage/helper-logs/ci-local/$what-$CI_LOCAL_RUN}
  snapshot_log_valid "$CI_LOCAL_DIR" || invalid 'unsafe CI_LOCAL_DIR'
  SNAPSHOT_PATHS=()
  for name in "${!selected[@]}"; do
    case "$name" in quality/*|contracts/wire-unit|contours/*|ci-negatives/*|isolation/*|suites/*|db-clean-install/*|workspace/locks|workspace/install-rerun) SNAPSHOT_PATHS+=(tools/vendor) ;; esac
    case "$name" in contracts/wire-unit) SNAPSHOT_PATHS+=(packages/wire/vendor) ;; contours/pkg-*) for p in kernel runtime testing; do SNAPSHOT_PATHS+=("packages/$p/vendor"); done ;; esac
    case "$name" in ci-negatives/*) SNAPSHOT_PATHS+=(apps/school/vendor) ;; isolation/*|suites/*) SNAPSHOT_PATHS+=("apps/${name#*/}/vendor") ;; db-clean-install/*|contours/runner|contours/independence) for s in "${services[@]}"; do SNAPSHOT_PATHS+=("apps/$s/vendor"); done ;; esac
  done
  snapshot_dispatch "ci-$what" "$CI_LOCAL_DIR" "$what" "$base"
  exit $?
fi
[ "$PWD" = "$EDUFY_SNAPSHOT_PATH" ] && snapshot_owned "$EDUFY_SNAPSHOT_MAIN" "$PWD" || invalid 'invalid snapshot context'
R=$CI_LOCAL_RUN
export EDUFY_LOCAL_PROJECT="edufy-local-${R//_/-}"
L=$CI_LOCAL_DIR
snapshot_log_valid "$L" || invalid 'unsafe CI_LOCAL_DIR'
mkdir -p -- "$L" || exit 1
DC=(docker compose -f docker/compose.tools.yaml -p "$EDUFY_LOCAL_PROJECT")
active_step=0; pids=()
cleanup() {
  local rc=$? cleanup_rc=0 pid
  trap - EXIT
  for pid in "$active_step" "${pids[@]}"; do [ "$pid" = 0 ] || kill -TERM -- "-$pid" 2>/dev/null || true; done
  for pid in "$active_step" "${pids[@]}"; do [ "$pid" = 0 ] || wait "$pid" 2>/dev/null || true; done
  "${DC[@]}" --profile db down -v --remove-orphans >> "$L/cleanup.log" 2>&1 || cleanup_rc=1
  [ "$rc" != 0 ] || rc=$cleanup_rc
  exit "$rc"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
SRC="ci-local candidate=$EDUFY_SNAPSHOT_REV run=$R at=$(date -u +%FT%TZ)"
echo "$SRC" > "$L/summary.txt"
printf '%s\n' "${!selected[@]}" | sort > "$L/selected.txt"
T() { docker compose -f docker/compose.tools.yaml -p "$EDUFY_LOCAL_PROJECT" run --rm --no-deps -T "$@"; }
export -f T
if ! T --entrypoint sh tools -c "touch '$L/.container-write' && rm '$L/.container-write'" </dev/null > "$L/preflight.log" 2>&1; then
  echo 'CI harness/run-dir: FAIL' | tee -a "$L/summary.txt"; exit 1
fi
failed=0
record() {
  local key=$1 rc=$2 line
  reported[$key]=1
  if [ "$rc" = 0 ]; then line="CI $key: OK"; else failed=1; line="CI $key: FAIL (rc=$rc, $L/${key//\//--}.log)"; fi
  echo "$line" | tee -a "$L/summary.txt"
}
step() {
  local key="$1/$2" rc=0; shift 2
  [ -n "${selected[$key]:-}" ] || return 0
  echo "$SRC" > "$L/${key//\//--}.log"
  timeout --signal=TERM --kill-after=10 "${EDUFY_STEP_TIMEOUT:-1800}" bash -c '"$@"' bash "$@" </dev/null >> "$L/${key//\//--}.log" 2>&1 &
  active_step=$!
  wait "$active_step" || rc=$?
  active_step=0
  record "$key" "$rc"
}
source helper/tools/lib/vendor.sh
prepare_app() { DC=(docker compose -f docker/compose.tools.yaml -p "$EDUFY_LOCAL_PROJECT"); sync_app "$1"; }
isolation_run() { prepare_app "$1" && T --entrypoint php tools tools/bin/isolation "$1" "--out=$CI_LOCAL_DIR/iso" && php tools/tests/isolation-gate.php "$CI_LOCAL_DIR/iso/$1.json"; }
negative_run() { prepare_app school && T --entrypoint bash tools tools/tests/ci-negatives.sh; }
compat_run() {
  mkdir -p storage/hybrid/ci/contracts-base || return 1
  git archive "$1" contracts | tar -x -C storage/hybrid/ci/contracts-base --strip-components=1 || return 1
  T --entrypoint php tools tools/bin/contracts compat --base-dir=storage/hybrid/ci/contracts-base
}
pgsql_run() { docker compose -f docker/compose.tools.yaml -p "$EDUFY_LOCAL_PROJECT" --profile db up -d --wait pgsql; }
db_test() { pgsql_run && T -e EDUFY_DB_HOST=pgsql -e EDUFY_DB_PORT=5432 -e EDUFY_DB_ADMIN_USER=edufy_baseline -e EDUFY_DB_ADMIN_PASSWORD=disposable-baseline-only "$@"; }
db_apps() {
  local manifest s rc
  for manifest in apps/*/service.json; do
    rc=0
    php -r '$m=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);exit(isset($m["db"]["schema"])?0:3);' "$manifest" || rc=$?
    case "$rc" in 0) s=$(basename "$(dirname "$manifest")"); prepare_app "$s" || return 1 ;; 3) ;; *) return 1 ;; esac
  done
}
export -f sync_app prepare_app isolation_run negative_run compat_run pgsql_run db_test db_apps
if [ "$what" = static ] || [ "$what" = all ]; then
  step impact select php tools/bin/impact "$base" HEAD "--out=$L/impact.json"
  step workspace check php tools/bin/workspace check
  step workspace manifest php tools/bin/workspace manifest --check
  step workspace schema-context bash -c 'php tools/tests/workspace-schema.php && php tools/tests/workspace-context.php && php tools/tests/new-service-check-readonly.php && php tools/tests/target-architecture-retired-ids.php'
  step workspace copies bash -c 'bash tools/tests/workspace-copy.sh && bash tools/tests/suite-cleanup.sh && bash tools/tests/gate-vendor-freshness.sh'
  step workspace selection bash -c 'bash tools/tests/gate-check-selection.sh && bash tools/tests/impact-native-ledger.sh'
  step workspace negatives bash tools/tests/workspace-negatives.sh
  step workspace install-rerun bash tools/tests/install-rerun.sh
  step workspace locks env COMPOSER_CMD="$(printf '%q ' "${DC[@]}") run --rm --no-deps -T --entrypoint composer tools" bash -c 'bash tools/tests/lock-branch-independence.sh government && bash tools/tests/lock-branch-independence.sh admin'
  step contracts check T --entrypoint php tools tools/bin/contracts check
  step contracts export T --entrypoint php tools tools/bin/contracts export --check
  step contracts exporter T -e TEST_RUN_ID=ce_$R --entrypoint php tools tools/tests/contracts-export.php
  step contracts compat compat_run "$base"
  step contracts capabilities T --entrypoint php tools tools/tests/unavailable-capabilities.php
  step contracts negatives T --entrypoint bash tools tools/tests/contracts-negatives.sh
  step contracts wire-unit T -e TEST_RUN_ID=cw_$R --entrypoint bash tools -c 'cd packages/wire && (test -d vendor || composer install --no-interaction --no-progress) && vendor/bin/phpunit'
  step contracts doubles T -e TEST_RUN_ID=cd_$R --entrypoint php tools tools/bin/contracts doubles
  step quality deptrac T --entrypoint bash tools -c 'cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress'
  step quality static-arch T --entrypoint php tools tools/tests/static-arch/run.php
  step quality pint T --entrypoint bash tools -c 'tools/vendor/bin/pint --test && tools/vendor/bin/pint --test $(for f in tools/bin/*; do [ -f "$f" ] && head -1 "$f" | grep -Eq "^(#!.*php|<\?php)" && echo "$f"; done)'
  step ci-negatives breakages negative_run
  for name in "${!selected[@]}"; do
    case "$name" in contours/pgsql-preflight|contours/ledger|contours/runner|contours/independence|contours/pkg-pgsql)
      pgsql_run > "$L/pgsql-start.log" 2>&1 || { echo 'CI harness/pgsql: FAIL' | tee -a "$L/summary.txt"; failed=1; }; break ;;
    esac
  done
  step contours pgsql-preflight T --entrypoint php test -r '$ip=gethostbyname("pgsql");echo "pgsql=$ip\n";exit(($ip==="pgsql"||str_starts_with($ip,"198.18.")||!@fsockopen($ip,5432,$e,$m,5))?1:0);'
  step contours ledger T -e TEST_RUN_ID=cl_$R test ledger
  step contours runner bash -c 'T --entrypoint composer tools -d packages/testing install --prefer-dist --no-interaction --no-progress && T -e TEST_RUN_ID=cr_"$CI_LOCAL_RUN" --entrypoint bash test tools/tests/test-runner.sh'
  step contours independence T -e TEST_RUN_ID=ci_$R --entrypoint bash test tools/tests/module-independence.sh
  for p in kernel runtime testing; do step contours "pkg-$p" T -e TEST_RUN_ID=cp_${p}_$R --entrypoint bash tools -c "cd packages/$p && (test -d vendor || composer install --no-interaction --no-progress) && vendor/bin/phpunit"; done
  step contours pkg-pgsql bash -c 'T -e TEST_RUN_ID=cpr_"$CI_LOCAL_RUN" test package runtime --suite pgsql && T -e TEST_RUN_ID=cpt_"$CI_LOCAL_RUN" test package testing --suite pgsql'
  if [ -n "${selected[db-clean-install/install]:-}${selected[db-clean-install/outbox]:-}" ] && [ -z "${selected[db-clean-install/apps]:-}" ]; then
    timeout "${EDUFY_STEP_TIMEOUT:-1800}" bash -c db_apps > "$L/db-apps-prepare.log" 2>&1 || { echo 'CI harness/db-apps: FAIL' | tee -a "$L/summary.txt"; failed=1; }
  fi
  step db-clean-install apps db_apps
  step db-clean-install install db_test -e TEST_RUN_ID=cb_$R -e DB_TEST_OUT="$L/db-clean-install" -e APP_ENV=production -e APP_DEBUG=false -e APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= -e CACHE_STORE=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync -e LOG_CHANNEL=stderr --entrypoint bash tools tools/tests/db-clean-install.sh
  step db-clean-install outbox db_test -e TEST_RUN_ID=ct_$R --entrypoint bash tools tools/tests/outbox-transport.sh
fi
for s in "${services[@]}"; do step isolation "$s" isolation_run "$s"; done
if [ "$what" = suites ] || [ "$what" = all ]; then
  pids=(); keys=(); lanes=${EDUFY_PAR_LANES:-3}
  collect() {
    local i rc
    for i in "${!pids[@]}"; do rc=0; wait "${pids[$i]}" || rc=$?; record "${keys[$i]}" "$rc"; done
    pids=(); keys=()
  }
  for s in "${services[@]}"; do
    [ -n "${selected[suites/$s]:-}" ] || continue
    timeout --signal=TERM --kill-after=10 "${EDUFY_STEP_TIMEOUT:-1800}" tools/bin/suite "$s" > "$L/suites--$s.log" 2>&1 &
    pids+=("$!"); keys+=("suites/$s")
    [ "${#pids[@]}" -lt "$lanes" ] || collect
  done
  collect
fi
for name in "${!selected[@]}"; do [ -n "${reported[$name]:-}" ] || { echo "CI $name: FAIL (no result)" | tee -a "$L/summary.txt"; failed=1; }; done
echo "ci-local: $(grep -c ': OK' "$L/summary.txt") OK, $(grep -c ': FAIL' "$L/summary.txt") FAIL"
echo CI_LOCAL_DONE
exit "$failed"
