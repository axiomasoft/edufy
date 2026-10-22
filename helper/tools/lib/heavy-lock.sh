# Host-wide heavy-run lock (sourced). Heavy runs (pgsql, compose projects, suites, gate) never overlap.
# CI_LIGHT=1: caller promises no shared resources (precommit static steps in its own compose project) -> no lock.
EDUFY_HEAVY_LOCK=${EDUFY_HEAVY_LOCK:-/workspace/.edufy-heavy.lock}
heavy_lock() {
  [ -n "${EDUFY_HEAVY_LOCK_OWNER:-}" ] && return 0   # already held by this process tree
  exec 9>"$EDUFY_HEAVY_LOCK"
  flock -n 9 || { echo "heavy-lock: busy ($EDUFY_HEAVY_LOCK), waiting" >&2; flock 9; }
  export EDUFY_HEAVY_LOCK_OWNER=$$
}
