source "$(dirname "${BASH_SOURCE[0]}")/snapshot.sh"
snapshot_copy_owner_server_logs() {
  local snap=$1 dest=$2 run_root relative consumer
  for run_root in "$snap"/apps/*/storage/framework/testing/runs; do
    [ -d "$run_root" ] || continue
    [ "$(realpath -e -- "$run_root")" = "$run_root" ] || { echo 'snap_remove: owner server log path crosses a symlink' >&2; return 1; }
    relative=${run_root#"$snap/"}
    consumer=${relative#apps/}; consumer=${consumer%%/*}
    [[ "$consumer" =~ ^[a-z][a-z0-9_-]*$ ]] || continue
    # OwnerApplications::serve: only the direct per-run owner-<service>.log.
    # Do not retain environment files, credentials, caches or unrelated app logs.
    (set -o pipefail
      cd "$snap" && find "$relative" -regextype posix-extended -mindepth 2 -maxdepth 2 -type f \
        -regex "$relative/[a-z][a-z0-9_]{0,31}/owner-[a-z][a-z0-9_-]*\\.log" -print0 \
        | xargs -0 -r cp -p --parents -t "$dest") || return 1
  done
}
# Keep all run evidence before removing only the exact owned worktree.
snap_remove() {
  local main=$1 snap=$2 run=$3 dest parent
  snapshot_name_valid "$run" && snapshot_owned "$main" "$snap" || { echo 'snap_remove: invalid ownership/name; kept snapshot' >&2; return 1; }
  if [ ! -d "$snap" ]; then
    parent=$(dirname -- "$snap")
    rm -f -- "$parent/owner" "$parent/index" || return 1
    rmdir -- "$parent"
    return $?
  fi
  dest="$main/storage/helper-logs/$run"
  [ "$(realpath -m -- "$dest")" = "$dest" ] || { echo 'snap_remove: evidence path crosses a symlink' >&2; return 1; }
  [ ! -L "$dest" ] || { echo 'snap_remove: evidence destination is a symlink' >&2; return 1; }
  mkdir -p -- "$dest" || return 1
  if [ -d "$snap/storage" ]; then
    (cd "$snap/storage" && find . -type f \( -path './helper-logs/*' -o \( -path './hybrid/*' \( -name '*.log' -o -name '*.json' -o -name '*.xml' -o -name '*.txt' \) \) \) \
      ! -path '*/composer-cache/*' ! -path '*/composer-home/*' -print0 \
      | xargs -0 -r cp -p --parents -t "$dest") || { echo "snap_remove: evidence copy failed; kept $snap" >&2; return 1; }
  fi
  snapshot_copy_owner_server_logs "$snap" "$dest" || { echo "snap_remove: owner server log copy failed; kept $snap" >&2; return 1; }
  git -C "$main" worktree remove --force "$snap" || return 1
  parent=$(dirname -- "$snap")
  rm -f -- "$parent/owner"
  rmdir -- "$parent" || return 1
  echo "snap_remove: $snap removed, evidence in $dest"
}
