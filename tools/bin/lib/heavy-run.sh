# shellcheck shell=bash
# Shared heavy-run lock for canonical tools and local helpers (Bash, Linux).
# FD200 survives child tools; EDUFY_HEAVY_LOCK_OWNER is diagnostic, never authority.
heavy_lock() {
  local lock=${EDUFY_HEAVY_LOCK:-} common current target rc limit=${EDUFY_HEAVY_LOCK_TIMEOUT:-60}
  [[ "$limit" =~ ^[0-9]+$ ]] || { echo 'heavy-lock: timeout must be nonnegative integer seconds' >&2; return 64; }
  if [ -z "$lock" ]; then
    common=$(git rev-parse --path-format=absolute --git-common-dir) || return 1
    lock="$common/edufy-heavy.lock"
  fi
  mkdir -p -- "$(dirname -- "$lock")" || return 1
  current=$(stat -Lc '%d:%i' "/proc/$BASHPID/fd/200" 2>/dev/null) || current=
  target=$(stat -Lc '%d:%i' "$lock" 2>/dev/null) || target=
  if [ -n "$current" ] && [ "$current" = "$target" ]; then
    if flock -n 200; then
      export EDUFY_HEAVY_LOCK="$lock" EDUFY_HEAVY_LOCK_OWNER=$BASHPID
      return 0
    fi
  fi
  exec 200>>"$lock" || return 1
  rc=0
  flock -n 200 || rc=$?
  if [ "$rc" = 1 ]; then
    echo "heavy-lock: busy ($lock), waiting" >&2
    flock -w "$limit" 200 || { echo "heavy-lock: wait expired after ${limit}s; no run admitted" >&2; return 75; }
  elif [ "$rc" != 0 ]; then
    echo "heavy-lock: acquisition failed ($lock, rc=$rc)" >&2
    return 1
  fi
  export EDUFY_HEAVY_LOCK="$lock" EDUFY_HEAVY_LOCK_OWNER=$BASHPID
}
