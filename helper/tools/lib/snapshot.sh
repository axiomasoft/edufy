# Candidate = HEAD plus tracked, staged, unstaged and nonignored new files.
# A temporary index leaves the user's real index unchanged. Vendors use independent inodes.
snapshot_name_valid() { [[ "$1" =~ ^[a-zA-Z0-9][a-zA-Z0-9_-]{0,127}$ ]]; }
snapshot_log_valid() { [[ "$1" =~ ^storage/helper-logs/[a-zA-Z0-9_/-]+$ ]] && [[ "/$1/" != */../* ]] && [[ "/$1/" != */./* ]]; }
snapshot_create() {
  local label=$1 main common parent idx tree rev
  snapshot_name_valid "$label" || { echo 'snapshot: invalid name' >&2; return 1; }
  main=$(git rev-parse --show-toplevel) || return 1
  common=$(git rev-parse --path-format=absolute --git-common-dir) || return 1
  parent=${EDUFY_SNAPSHOT_ROOT:-$common/edufy-snapshots}
  mkdir -p -- "$parent" || return 1
  parent=$(cd "$parent" && pwd -P) || return 1
  case "$parent/" in "$main/"*)
    case "$parent/" in "$common/"*) ;; *) echo 'snapshot: root must be outside the working tree' >&2; return 1 ;; esac ;;
  esac
  EDUFY_CREATED_RUN=$(mktemp -d "$parent/$label.XXXXXXXX") || return 1
  EDUFY_CREATED_SNAPSHOT="$EDUFY_CREATED_RUN/worktree"
  printf '%s\n%s\n' "$main" "$EDUFY_CREATED_SNAPSHOT" > "$EDUFY_CREATED_RUN/owner" || return 1
  idx="$EDUFY_CREATED_RUN/index"
  if ! GIT_INDEX_FILE=$idx git -C "$main" read-tree HEAD \
    || ! GIT_INDEX_FILE=$idx git -C "$main" add -A -- . \
    || ! tree=$(GIT_INDEX_FILE=$idx git -C "$main" write-tree) \
    || ! rev=$(git -C "$main" -c user.name=EdufySnapshot -c user.email=snapshot@localhost commit-tree "$tree" -p HEAD -m "$label candidate snapshot"); then
    echo 'snapshot: failed to capture candidate' >&2
    rm -f -- "$idx" "$EDUFY_CREATED_RUN/owner"
    rmdir -- "$EDUFY_CREATED_RUN" 2>/dev/null || true
    return 1
  fi
  rm -f -- "$idx"
  git -C "$main" worktree add -q --detach "$EDUFY_CREATED_SNAPSHOT" "$rev" || return 1
  EDUFY_CREATED_REV=$rev
}
# Copy an installed tree without sharing mutable source targets. Relative links
# inside the copied tree and dangling links retain their normal package semantics.
# Existing external targets get their own copy; ancestor links are rewritten into
# the snapshot so an external directory's self-link cannot recurse forever.
snapshot_copy_vendor_tree() {
  local source=$1 dest=$2 links link raw resolved mapped root copy_root rc=0 i
  shift 2
  source=$(realpath -e -- "$source") || return 1
  cp -a --reflink=auto -- "$source" "$dest" || return $?
  [ -d "$source" ] || return 0
  local -a mappings=("$source" "$dest" "$@")
  links=$(mktemp "$(dirname -- "$dest")/.snapshot-links.XXXXXXXX") || return 1
  if ! find "$source" -type l -print0 > "$links"; then
    rm -- "$links"
    return 1
  fi
  while IFS= read -r -d '' link; do
    # Testbench and other packages retain inactive links to old runtime fixtures.
    [ -e "$link" ] || continue
    raw=$(readlink -- "$link") && resolved=$(realpath -e -- "$link") || { rc=1; break; }
    if [[ "$raw" != /* && "$resolved" == "$source/"* ]]; then continue; fi
    mapped=
    for ((i=0; i<${#mappings[@]}; i+=2)); do
      root=${mappings[$i]}; copy_root=${mappings[$((i+1))]}
      if [ "$resolved" = "$root" ]; then mapped=$copy_root; break; fi
      case "$resolved" in "$root/"*) mapped="$copy_root/${resolved#"$root/"}"; break ;; esac
    done
    local copy_link="$dest/${link#"$source/"}"
    rm -- "$copy_link" || { rc=1; break; }
    if [ -n "$mapped" ] && { [ -d "$resolved" ] || [ "$i" -gt 0 ]; }; then
      mapped=$(realpath -m --relative-to="$(dirname -- "$copy_link")" -- "$mapped") \
        && ln -s -- "$mapped" "$copy_link" || { rc=1; break; }
    else
      snapshot_copy_vendor_tree "$resolved" "$copy_link" "${mappings[@]}" || { rc=$?; break; }
    fi
  done < "$links"
  rm -- "$links" || return 1
  return "$rc"
}

snapshot_copy_path() {
  local main=$1 snap=$2 rel=$3
  [ -e "$main/$rel" ] || return 0
  [ ! -e "$snap/$rel" ] || return 0
  mkdir -p -- "$(dirname -- "$snap/$rel")" || return 1
  if [ "$rel" = .private ]; then
    # Pinned checkouts include machine metadata links (e.g. .agents/skills).
    # Preserve checkout entries, including dangling links, without following them
    # into machine-specific locations. Regular package source uses independent inodes.
    cp -a --reflink=auto -- "$main/$rel" "$snap/$rel"
  else
    snapshot_copy_vendor_tree "$main/$rel" "$snap/$rel"
  fi
}
snapshot_owned() {
  local main=$1 snap=$2 owner
  owner="$(dirname -- "$snap")/owner"
  [ -f "$owner" ] && [ ! -L "$owner" ] && [ "$(sed -n '1p' "$owner")" = "$main" ] \
    && [ "$(sed -n '2p' "$owner")" = "$snap" ] && [ "$(basename -- "$snap")" = worktree ]
}

# Runs the same entrypoint from the captured tree. SNAPSHOT_PATHS contains only
# dependencies selected by the caller. Logs remain real directories inside /app.
snapshot_dispatch() {
  local label=$1 rel=$2 main=$PWD child=0 cleanup_rc=0 snap run rev path entry rc=0
  shift 2
  snapshot_log_valid "$rel" || { echo 'snapshot: invalid log path' >&2; return 2; }
  [ "$(realpath -m -- "$main/$rel")" = "$main/$rel" ] || { echo 'snapshot: log path crosses a symlink' >&2; return 2; }
  [ ! -e "$main/$rel" ] && [ ! -L "$main/$rel" ] || { echo "snapshot: log path already exists: $rel" >&2; return 2; }
  if ! snapshot_create "$label"; then
    if [ -n "${EDUFY_CREATED_SNAPSHOT:-}" ] && snapshot_owned "$main" "$EDUFY_CREATED_SNAPSHOT"; then
      source "$main/helper/tools/lib/snap-cleanup.sh"
      snap_remove "$main" "$EDUFY_CREATED_SNAPSHOT" "failed-$label" || true
    fi
    return 1
  fi
  snap=$EDUFY_CREATED_SNAPSHOT; run=$EDUFY_CREATED_RUN; rev=$EDUFY_CREATED_REV
  snapshot_finish() {
    local rc=$? cleanup_rc=0
    trap - EXIT HUP INT TERM
    if [ "$child" != 0 ] && kill -0 "$child" 2>/dev/null; then
      kill -TERM -- "-$child" 2>/dev/null || true
      wait "$child" 2>/dev/null || true
    fi
    if [ -L "$main/$rel" ] && [ "$(readlink "$main/$rel")" = "$snap/$rel" ]; then
      rm -- "$main/$rel" && mv -- "$snap/$rel" "$main/$rel" || cleanup_rc=1
    fi
    source "$main/helper/tools/lib/snap-cleanup.sh"
    snap_remove "$main" "$snap" "${label}-${run##*.}" || cleanup_rc=1
    if [ -n "${EDUFY_PAR_REGISTRY:-}" ] && [ -f "$EDUFY_PAR_REGISTRY" ] \
      && [ "$(awk '{print $1}' "$EDUFY_PAR_REGISTRY")" = "${EDUFY_PAR_OWNER:-}" ]; then
      rm -- "$EDUFY_PAR_REGISTRY" || cleanup_rc=1
    fi
    [ "$rc" != 0 ] || rc=$cleanup_rc
    exit "$rc"
  }
  trap snapshot_finish EXIT
  trap 'exit 129' HUP
  trap 'exit 130' INT
  trap 'exit 143' TERM
  snapshot_copy_path "$main" "$snap" .private || exit 1
  for path in "${SNAPSHOT_PATHS[@]}"; do snapshot_copy_path "$main" "$snap" "$path" || exit 1; done
  mkdir -p -- "$snap/$rel" "$(dirname -- "$main/$rel")" || exit 1
  ln -s -- "$snap/$rel" "$main/$rel" || exit 1
  echo "snapshot: candidate=$rev main=$main worktree=$snap logs=$rel"
  export EDUFY_SNAPSHOT_MAIN="$main" EDUFY_SNAPSHOT_PATH="$snap" EDUFY_SNAPSHOT_REV="$rev"
  entry=$(realpath --relative-to="$main" "$0") || exit 1
  (cd "$snap" && exec setsid -w bash "$snap/$entry" "$@") &
  child=$!
  wait "$child" || rc=$?
  exit "$rc"
}
