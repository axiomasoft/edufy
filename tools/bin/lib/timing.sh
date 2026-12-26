# shellcheck shell=bash
# Minimal spans around external commands; never record arguments/environment.
timing_start() { php "$ROOT/tools/bin/lib/timing.php" start "$1" "${EDUFY_TIMING_PARENT:-}"; }
timing_end() { php "$ROOT/tools/bin/lib/timing.php" end "$@"; }
timed() {
  local name=$1 span rc=0 timing_rc=0 old_parent=${EDUFY_TIMING_PARENT:-}; shift
  span=$(timing_start "$name") || timing_rc=$?
  export EDUFY_TIMING_PARENT=${span:-$old_parent}
  "$@" || rc=$?
  export EDUFY_TIMING_PARENT=$old_parent
  timing_end "$span" "$rc" || timing_rc=$?
  [ "$rc" != 0 ] || rc=$timing_rc
  return "$rc"
}
