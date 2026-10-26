#!/usr/bin/env bash
# One sequential lane per service, disposable snapshot and owned process groups.
# Usage: par-suites.sh <prefix> svc:Module:suite[:filter] ... | --stop <prefix>
# Exit 3 preserves the runner's no-tests outcome; callers must apply an explicit policy.
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1
source helper/tools/lib/snapshot.sh
invalid() { echo "par-suites: $*" >&2; exit 2; }
stop=0
if [ "${1:-}" = --stop ]; then stop=1; shift; [ "$#" = 1 ] || invalid '--stop requires one prefix'; fi
[ "$#" -gt 0 ] && snapshot_name_valid "$1" || invalid 'invalid prefix'
prefix=$1; shift
[ "${#prefix}" -le 64 ] || invalid 'prefix is longer than 64 characters'
registry="$PWD/storage/helper-logs/par-$prefix.active"
[ ! -L "$registry" ] || invalid 'run ownership record is a symlink'
if [ "$stop" = 1 ]; then
  [ -f "$registry" ] || exit 0
  read -r pid start command_hash < "$registry"
  [[ "$pid" =~ ^[0-9]+$ && "$start" =~ ^[0-9]+$ && "$command_hash" =~ ^[a-f0-9]{64}$ ]] || invalid 'invalid run ownership record'
  current=$(awk '{print $22}' "/proc/$pid/stat" 2>/dev/null) || current=
  if [ "$current" != "$start" ]; then echo 'par-suites: stale run record; no process signalled' >&2; exit 1; fi
  [ "$(sha256sum "/proc/$pid/cmdline" | cut -d' ' -f1)" = "$command_hash" ] || invalid 'run command identity changed'
  [ "$(ps -o pgid= "$pid" | tr -d ' ')" = "$pid" ] || invalid 'run no longer owns its process group'
  kill -TERM -- "-$pid" || exit 1
  echo "par-suites: stop requested for $prefix (pid=$pid)"
  exit 0
fi
[ "$#" -gt 0 ] || invalid 'at least one suite is required'
[[ ${EDUFY_PAR_LANES:-1} =~ ^[1-9][0-9]*$ ]] || invalid 'EDUFY_PAR_LANES must be positive'
[[ ${EDUFY_STEP_TIMEOUT:-1800} =~ ^[1-9][0-9]*$ ]] || invalid 'EDUFY_STEP_TIMEOUT must be positive seconds'
specs=("$@")
declare -A services=() database_services=() seen=()
for spec in "${specs[@]}"; do
  IFS=: read -r s m su f <<< "$spec"
  [[ "$s" =~ ^[a-z][a-z0-9_-]*$ && "$m" =~ ^[A-Z][A-Za-z0-9_]*$ ]] || invalid "invalid tuple $spec"
  [ -f "apps/$s/service.json" ] && [ -d "modules/$s/$m" ] || invalid "unknown module $s/$m"
  case "$su" in unit|application|integration) ;; *) invalid "unknown suite $su" ;; esac
  [[ "$spec" != *$'\n'* ]] || invalid 'newline in suite specification'
  [ -z "${seen[$s:$m:$su]:-}" ] || invalid "duplicate tuple $s:$m:$su"
  seen[$s:$m:$su]=1; services[$s]=1
  [ "$su" = unit ] || database_services[$s]=1
done
export COMPOSE_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID="${EDUFY_TOOLS_UID:-$(id -u)}" EDUFY_TOOLS_GID="${EDUFY_TOOLS_GID:-$(id -g)}"
source helper/tools/lib/heavy-lock.sh
if [ -z "${EDUFY_SNAPSHOT_PATH:-}" ]; then
  if [ "$(ps -o pgid= $$ | tr -d ' ')" != "$$" ]; then exec setsid -w bash "$0" "$prefix" "${specs[@]}"; fi
  mkdir -p storage/helper-logs || exit 1
  (set -o noclobber; printf '%s %s %s\n' "$$" "$(awk '{print $22}' /proc/$$/stat)" "$(sha256sum /proc/$$/cmdline | cut -d' ' -f1)" > "$registry") || { echo "par-suites: $prefix already has a run record; use --stop" >&2; exit 1; }
  outer_cleanup() {
    local rc=$?
    trap - EXIT
    if [ -f "$registry" ] && [ "$(awk '{print $1}' "$registry")" = "$$" ]; then rm -- "$registry" || rc=1; fi
    exit "$rc"
  }
  trap outer_cleanup EXIT
  trap 'exit 129' HUP
  trap 'exit 130' INT
  trap 'exit 143' TERM
  # Keep registry cleanup in the snapshot wrapper's EXIT path too.
  export EDUFY_PAR_REGISTRY="$registry" EDUFY_PAR_OWNER=$$
  heavy_lock || { rm -- "$registry"; exit 1; }
  export EDUFY_PAR_RUN="p$(date +%H%M%S)${BASHPID}_$(printf '%04x' "$RANDOM")"
  export EDUFY_PAR_LOG="storage/helper-logs/$prefix-$EDUFY_PAR_RUN"
  SNAPSHOT_PATHS=(tools/vendor)
  # Materialize existing ignored dependency inputs, using the same conservative
  # owner union as suite. The suite still syncs and checks every copied vendor.
  declare -A snapshot_apps=()
  for s in "${!services[@]}"; do snapshot_apps[$s]=1; done
  for s in "${!database_services[@]}"; do
    owners=$(php tools/tests/owner-fixture-apps.php "$s") || { echo "par-suites: fixture owner resolution failed for $s" >&2; exit 1; }
    read -r -a owner_apps <<< "$owners"
    for owner in "${owner_apps[@]}"; do
      [[ "$owner" =~ ^[a-z][a-z0-9_-]*$ ]] && [ -f "apps/$owner/service.json" ] \
        || { echo "par-suites: invalid fixture owner $owner" >&2; exit 1; }
      snapshot_apps[$owner]=1
    done
  done
  for s in "${!snapshot_apps[@]}"; do [ ! -d "apps/$s/vendor" ] || SNAPSHOT_PATHS+=("apps/$s/vendor"); done
  # In-place execution intentionally removed: every run has the same candidate semantics.
  snapshot_dispatch "par-$prefix" "$EDUFY_PAR_LOG" "$prefix" "${specs[@]}"
  exit $?
fi
[ "$PWD" = "$EDUFY_SNAPSHOT_PATH" ] && snapshot_owned "$EDUFY_SNAPSHOT_MAIN" "$PWD" || invalid 'invalid snapshot context'
heavy_lock || exit 1
L=$EDUFY_PAR_LOG
snapshot_log_valid "$L" || invalid 'invalid log path'
mkdir -p "$L/results" || exit 1
run_lane() {
  local service=$1 spec s m su f rc fail=0 task=0
  trap '[ "$task" = 0 ] || kill -TERM -- "-$task" 2>/dev/null; [ "$task" = 0 ] || wait "$task" 2>/dev/null; exit 143' TERM HUP INT
  shift
  for spec in "$@"; do
    IFS=: read -r s m su f <<< "$spec"
    [ "$s" = "$service" ] || continue
    args=("$s" "$m" "$su"); [ -z "$f" ] || args+=("--filter=$f")
    rc=0
    timeout --signal=TERM --kill-after=10 "${EDUFY_STEP_TIMEOUT:-1800}" tools/bin/suite "${args[@]}" > "$L/$s-$m-$su.log" 2>&1 &
    task=$!
    wait "$task" || rc=$?
    task=0
    printf 'RESULT %s %s %s rc=%s\n' "$s" "$m" "$su" "$rc" >> "$L/results/$service"
    case "$rc" in 0) ;; 3) [ "$fail" != 0 ] || fail=3 ;; *) fail=1 ;; esac
  done
  return "$fail"
}
export -f run_lane
export L
pids=(); failed=0; no_tests=0
cleanup() {
  local rc=$? pid
  trap - EXIT
  for pid in "${pids[@]}"; do kill -TERM -- "-$pid" 2>/dev/null || true; done
  for pid in "${pids[@]}"; do wait "$pid" 2>/dev/null || true; done
  exit "$rc"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
collect() {
  local pid rc
  for pid in "${pids[@]}"; do
    rc=0; wait "$pid" || rc=$?
    case "$rc" in 0) ;; 3) no_tests=1 ;; *) failed=1 ;; esac
  done
  pids=()
}
for s in "${!services[@]}"; do
  setsid -w bash -c 'run_lane "$@"' bash "$s" "${specs[@]}" &
  pids+=("$!")
  [ "${#pids[@]}" -lt "${EDUFY_PAR_LANES:-1}" ] || collect
done
collect
for spec in "${specs[@]}"; do
  IFS=: read -r s m su f <<< "$spec"
  result=$(grep -E "^RESULT $s $m $su rc=[0-9]+$" "$L/results/$s" 2>/dev/null) || result=
  if [ "$(printf '%s\n' "$result" | grep -c '^RESULT')" != 1 ]; then echo "RESULT $s $m $su rc=1 missing-or-duplicate-result"; failed=1; else echo "$result"; fi
done
echo PAR_DONE
[ "$failed" = 0 ] || exit 1
[ "$no_tests" = 0 ] || exit 3
exit 0
