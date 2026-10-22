# Snapshot worktree removal (sourced). Never loses logs: everything under <snap>/storage that looks like
# a run log (storage/<run>/, storage/helper-logs/**, storage/hybrid/**/*.log|json) is copied to
# storage/helper-logs/<run>/ in the main tree before `git worktree remove`.
snap_remove() { # main snap run
  local main=$1 snap=$2 run=$3 dest
  [ -d "$snap" ] || return 0
  dest="$main/storage/helper-logs/$run"; mkdir -p "$dest"
  if [ -d "$snap/storage" ]; then
    (cd "$snap/storage" && find . -type f \( -path "./$run/*" -o -path './helper-logs/*' -o \( -path './hybrid/*' \( -name '*.log' -o -name '*.json' \) \) \) -print0 \
      | xargs -0 -r cp -p --parents -t "$dest") || { echo "snap_remove: copy of $snap logs failed; worktree kept" >&2; return 1; }
  fi
  git -C "$main" worktree remove --force "$snap" && echo "snap_remove: $snap removed, logs in $dest"
}
