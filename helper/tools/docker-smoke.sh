#!/usr/bin/env bash
# One disposable tools container: PHP version and host/container writable sentinel.
# Does not execute repository checks, Composer installs, suites or databases.
set -euo pipefail
cd "$(dirname "$0")/../.."
source helper/tools/lib/snapshot.sh
source helper/tools/lib/snap-cleanup.sh
smoke_main=$PWD
smoke_run="local-smoke-$(date +%H%M%S)-$$"
smoke_project="edufy-$smoke_run"
smoke_logs="$smoke_main/storage/helper-logs/$smoke_run"
mkdir -p "$smoke_logs"
export COMPOSE_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID="${EDUFY_TOOLS_UID:-$(id -u)}" EDUFY_TOOLS_GID="${EDUFY_TOOLS_GID:-$(id -g)}"
snapshot_create "$smoke_run"
smoke_snap=$EDUFY_CREATED_SNAPSHOT
smoke_cleanup() {
  local rc=$? cleanup_rc=0
  trap - EXIT
  docker compose -f "$smoke_snap/docker/compose.tools.yaml" -p "$smoke_project" down -v --remove-orphans >> "$smoke_logs/cleanup.log" 2>&1 || cleanup_rc=1
  snap_remove "$smoke_main" "$smoke_snap" "$smoke_run" >> "$smoke_logs/cleanup.log" 2>&1 || cleanup_rc=1
  [ "$rc" != 0 ] || rc=$cleanup_rc
  exit "$rc"
}
trap smoke_cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
mkdir -p "$smoke_snap/storage/helper-logs/$smoke_run"
printf 'candidate=%s\nuid=%s gid=%s\n' "$EDUFY_CREATED_REV" "$EDUFY_TOOLS_UID" "$EDUFY_TOOLS_GID" | tee "$smoke_logs/identity.txt"
docker compose -f "$smoke_snap/docker/compose.tools.yaml" -p "$smoke_project" run --rm --no-deps -T \
  -e EDUFY_SMOKE_SENTINEL="storage/helper-logs/$smoke_run/writable" --entrypoint sh tools \
  -c 'php --version && printf "container-writable\n" > "$EDUFY_SMOKE_SENTINEL"' > "$smoke_logs/container.log" 2>&1
cat "$smoke_logs/container.log"
test "$(cat "$smoke_snap/storage/helper-logs/$smoke_run/writable")" = container-writable
printf 'smoke: OK php version + host/container writable sentinel\nlogs=%s\n' "$smoke_logs"
