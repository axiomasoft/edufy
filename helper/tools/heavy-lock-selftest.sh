#!/usr/bin/env bash
# Real flock/process fixtures, independent of Docker and the caller's repository.
set -euo pipefail
lib=$(cd "$(dirname "$0")/../../tools/bin/lib" && pwd)/heavy-run.sh
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
git init -q "$fixture/repo"
git -C "$fixture/repo" -c user.name=Fixture -c user.email=fixture@example.invalid commit -qm fixture --allow-empty
git -C "$fixture/repo" worktree add -q --detach "$fixture/linked" HEAD
out="$fixture/intervals"
acquire() {
  (
    unset EDUFY_HEAVY_LOCK
    export EDUFY_HEAVY_LOCK_OWNER=stale
    exec 200>&-
    cd "$1"
    source "$lib"
    heavy_lock 2>/dev/null
    echo "$2 start $(date +%s%N) $EDUFY_HEAVY_LOCK" >> "$out"
    sleep .3
    echo "$2 end $(date +%s%N)" >> "$out"
  ) &
}
acquire "$fixture/repo" a; pid_a=$!
acquire "$fixture/linked" b; pid_b=$!
wait "$pid_a"; wait "$pid_b"
s1=$(awk '/^a start/{print $3}' "$out"); e1=$(awk '/^a end/{print $3}' "$out")
s2=$(awk '/^b start/{print $3}' "$out"); e2=$(awk '/^b end/{print $3}' "$out")
[ "$e1" -le "$s2" ] || [ "$e2" -le "$s1" ] || { cat "$out"; echo 'FAIL overlapping locks'; exit 1; }
test "$(awk '/ start /{print $4}' "$out" | sort -u | wc -l)" = 1
export lib
timeout 3 bash -c 'source "$lib"; export EDUFY_HEAVY_LOCK="$1"; heavy_lock; bash -c '\''source "$lib"; heavy_lock'\''' bash "$fixture/inherited"
if (unset EDUFY_HEAVY_LOCK_OWNER; export EDUFY_HEAVY_LOCK=/dev/null/lock; source "$lib"; heavy_lock) 2>/dev/null; then echo 'FAIL invalid lock path accepted'; exit 1; fi
mkdir "$fixture/bin"
printf '#!/usr/bin/env bash\nexit 42\n' > "$fixture/bin/flock"
chmod +x "$fixture/bin/flock"
if (unset EDUFY_HEAVY_LOCK_OWNER; exec 200>&-; export PATH="$fixture/bin:$PATH" EDUFY_HEAVY_LOCK="$fixture/error"; source "$lib"; heavy_lock) 2>/dev/null; then echo 'FAIL flock error accepted'; exit 1; fi
echo 'heavy-lock selftest: OK (shared worktrees, serialization, stale owner, inheritance, path/flock failures)'
