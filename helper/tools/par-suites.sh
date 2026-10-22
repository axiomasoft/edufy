#!/usr/bin/env bash
# Parallel suites: one lane per service (modules of one service share apps/<svc>/vendor -> sequential inside a lane),
# lanes run concurrently (each suite has its own compose project and pgsql). Usage:
#   helper/tools/par-suites.sh <log-prefix> svc:Module:suite[:filter] ...   (EDUFY_PAR_LANES, default 2)
#   EDUFY_PAR_INPLACE=1 runs in the working tree (old behaviour; only when nothing will be edited).
set -u
cd "$(dirname "$0")/../.."
prefix=$1; shift
# Runs execute from an immutable git snapshot (HEAD + uncommitted tracked changes, temporary index) in a
# throw-away worktree, so editing the tree during a detached run cannot contaminate it (observed: packages edited
# while p56 ran). Vendors are hard-linked (rsync in vendor-sync replaces files, never writes through the link);
# logs stay in the main tree. Untracked files are NOT in the snapshot: commit or `git add -N` them first.
if [ -z "${EDUFY_PAR_INPLACE:-}" ] && [ -z "${EDUFY_PAR_SNAPSHOT:-}" ]; then
  # Snapshot commit from a temporary index (HEAD + every tracked/intent-to-add change). Not `git stash create`: it
  # fails on intent-to-add files and silently fell back to HEAD on the first run (p59).
  main=$PWD; idx=$(mktemp); cp .git/index "$idx" 2>/dev/null || cp "$(git rev-parse --git-dir)/index" "$idx"
  GIT_INDEX_FILE=$idx git add -u . && tree=$(GIT_INDEX_FILE=$idx git write-tree) \
    && rev=$(git commit-tree "$tree" -p HEAD -m "par-suites snapshot $prefix") || { echo "par-suites: snapshot failed" >&2; rm -f "$idx"; exit 1; }
  rm -f "$idx"
  untracked=$(git ls-files --others --exclude-standard -- packages modules apps contracts tools architecture | head -5)
  [ -n "$untracked" ] && echo "par-suites: WARNING untracked files not in snapshot: $untracked" >&2
  snap=/workspace/.par-snap/$prefix; git worktree remove --force "$snap" 2>/dev/null; rm -rf "$snap"
  git worktree add -q --detach "$snap" "$rev" || exit 1
  cp -a .private "$snap/" 2>/dev/null
  for x in "$@"; do s=${x%%:*}; [ -d "apps/$s/vendor" ] && [ ! -d "$snap/apps/$s/vendor" ] && cp -al "apps/$s/vendor" "$snap/apps/$s/vendor"; done
  [ -d tools/vendor ] && cp -al tools/vendor "$snap/tools/vendor"
  mkdir -p storage/helper-logs; rm -rf "$snap/storage/helper-logs"; mkdir -p "$snap/storage"; ln -s "$main/storage/helper-logs" "$snap/storage/helper-logs"
  echo "par-suites: snapshot $rev in $snap"
  (cd "$snap" && EDUFY_PAR_SNAPSHOT=1 bash "$snap/helper/tools/par-suites.sh" "$prefix" "$@"); rc=$?
  git worktree remove --force "$snap"; exit $rc
fi
export COMPOSER_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID=$(id -u) EDUFY_TOOLS_GID=$(id -g)
mkdir -p storage/helper-logs
declare -A lane
for x in "$@"; do s=${x%%:*}; lane[$s]+="$x "; done
run_lane() {
  for x in $1; do
    IFS=: read -r s m su f <<<"$x"; log="storage/helper-logs/$prefix-$m-$su.log"
    tools/bin/suite "$s" "$m" "$su" ${f:+--filter=$f} >"$log" 2>&1; rc=$?
    echo "RESULT $s $m $su rc=$rc $(grep -E '^test module' "$log" | tail -1)"
  done
}
export -f run_lane; export prefix
printf '%s\n' "${lane[@]}" | xargs -P "${EDUFY_PAR_LANES:-2}" -I{} bash -c 'run_lane "{}"'
echo PAR_DONE
