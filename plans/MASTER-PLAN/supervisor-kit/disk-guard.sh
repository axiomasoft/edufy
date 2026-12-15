#!/usr/bin/env bash
# Edufy Master Plan — Disk Guard & Lock-Aware Rust Cache Hygiene (`disk-guard.sh`)
# Adapted from AiFina Pass 2 Retro #2:
#   - NEVER mutates a repo's cargo-target while its .repo-<slug>.lock or a live rustc/cargo process holds it.
#   - STRICTLY ZERO age-eviction (`find -mmin`) on debug/deps (prevents thrashed cold rebuilds!).
#   - Hash-group-coherent dedup on debug/deps: keeps newest 2 workspace hashes + 3 third-party hashes
#     with all sibling (.rlib/.rmeta/.so/.d) files intact.
#   - Reaps dead-PID Docker test containers (edufy-*, billium-*, loqum-*, aifina-*).
#
# Usage:
#   disk-guard.sh [--prune-repo <slug>] [--prune-idle-repos] [--reap-only] [--check-only] [--min-gb N] [--soft-gb N]
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=/dev/null
source "$SCRIPT_DIR/env-common.sh"

STATE_DIR="$EDUFY_SUPERVISOR_STATE_DIR"
MIN_GB="${DISK_GUARD_MIN_GB:-18}"
SOFT_GB="${DISK_GUARD_SOFT_GB:-28}"
PRUNE_REPO=""
PRUNE_IDLE=0
REAP_ONLY=0
CHECK_ONLY=0

while [[ $# -gt 0 ]]; do
  case "$1" in
    --prune-repo) PRUNE_REPO="$2"; shift 2 ;;
    --prune-idle-repos) PRUNE_IDLE=1; shift ;;
    --reap-only) REAP_ONLY=1; shift ;;
    --check-only) CHECK_ONLY=1; shift ;;
    --min-gb) MIN_GB="$2"; shift 2 ;;
    --soft-gb) SOFT_GB="$2"; shift 2 ;;
    -h|--help) sed -n '2,12p' "$0"; exit 0 ;;
    *) echo "Unknown arg: $1" >&2; exit 2 ;;
  esac
done

repo_is_active() {
  local slug="$1"
  local lock_file="$STATE_DIR/.repo-${slug}.lock"
  if command -v flock >/dev/null 2>&1 && [[ -f "$lock_file" ]]; then
    if ! flock -n "$lock_file" true 2>/dev/null; then
      return 0
    fi
  fi
  if pgrep -f "cargo-target-${slug}(/| |\$|\")" >/dev/null 2>&1; then
    return 0
  fi
  return 1
}

reap_dead_containers() {
  command -v docker >/dev/null 2>&1 || return 0
  local name pid
  while IFS= read -r name; do
    [[ -z "$name" ]] && continue
    if [[ "$name" =~ -([0-9]+)-[0-9]+$ ]]; then
      pid="${BASH_REMATCH[1]}"
      if ! kill -0 "$pid" 2>/dev/null; then
        docker rm -f -v "$name" >/dev/null 2>&1 || true
      fi
    fi
  done < <(docker ps -a --format '{{.Names}}' 2>/dev/null | grep -E '^(edufy|billium|loqum|agentools|aifina)-' || true)
}

prune_idle_repo_target() {
  local slug="$1"
  local target_dir="$STATE_DIR/cargo-target-${slug}"
  [[ -d "$target_dir" ]] || return 0

  if [[ "${DISK_GUARD_SKIP_LOCK_CHECK:-0}" != "1" ]] && repo_is_active "$slug"; then
    echo "DISK_GUARD_SKIP_PRUNE: repo '${slug}' is active" >&2
    return 0
  fi

  rm -rf "$target_dir/debug/incremental" "$target_dir/release" 2>/dev/null || true

  if [[ -d "$target_dir/debug/deps" ]] && command -v python3 >/dev/null 2>&1; then
    python3 - "$target_dir/debug/deps" "$slug" <<'PY' || true
import collections, os, stat, sys

deps_dir, slug = sys.argv[1], sys.argv[2]
WORKSPACE_PREFIXES = (
    "agentools", "libagentools",
    "billium", "libbillium",
    "aifina", "libaifina",
    "loqum", "libloqum",
)

by_prefix_hash = collections.defaultdict(lambda: collections.defaultdict(list))
removed_bins = 0
freed_bins = 0

for entry in os.scandir(deps_dir):
    if not entry.is_file(follow_symlinks=False):
        continue
    name = entry.name
    try:
        st = entry.stat(follow_symlinks=False)
    except OSError:
        continue
    root, ext = os.path.splitext(name)

    if ext == "" and (st.st_mode & (stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)):
        if st.st_size > 20 * 1024 * 1024:
            try:
                os.unlink(entry.path)
                removed_bins += 1
                freed_bins += st.st_size
            except OSError:
                pass
        continue

    if ext not in (".rlib", ".rmeta", ".so", ".d"):
        continue
    if "-" not in root:
        continue
    prefix, suffix = root.rsplit("-", 1)
    if len(suffix) != 16:
        continue
    by_prefix_hash[prefix][suffix].append((st.st_mtime, entry.path, st.st_size))

removed_deps = 0
freed_deps = 0
for prefix, hash_map in by_prefix_hash.items():
    keep = 2 if prefix.startswith(WORKSPACE_PREFIXES) else 3
    if len(hash_map) <= keep:
        continue
    ranked = sorted(
        hash_map.items(),
        key=lambda kv: max(item[0] for item in kv[1]),
        reverse=True,
    )
    for _, files in ranked[keep:]:
        for _, path, sz in files:
            try:
                os.unlink(path)
                removed_deps += 1
                freed_deps += sz
            except OSError:
                pass

if removed_bins or removed_deps:
    print(
        f"DISK_GUARD_PRUNE({slug}): removed {removed_bins} test bins ({freed_bins // 1048576} MB) "
        f"+ {removed_deps} stale hashed artifacts ({freed_deps // 1048576} MB)"
    )
PY
  fi
}

if (( CHECK_ONLY == 0 )); then
  reap_dead_containers
  if (( REAP_ONLY == 0 )); then
    if [[ -n "$PRUNE_REPO" ]]; then
      prune_idle_repo_target "$PRUNE_REPO"
    fi
    if (( PRUNE_IDLE == 1 )); then
      for d in "$STATE_DIR"/cargo-target-*; do
        [[ -d "$d" ]] || continue
        prune_idle_repo_target "${d##*cargo-target-}"
      done
    fi
  fi
fi

if [[ -f "$STATE_DIR/DISK_STOP" ]]; then
  echo "DISK_GUARD_ABORT: $STATE_DIR/DISK_STOP sentinel is set" >&2
  exit 1
fi

AVAIL_KB=$(df --output=avail "$STATE_DIR" | tail -n 1 | tr -d ' ')
AVAIL_GB=$((AVAIL_KB / 1024 / 1024))

if (( CHECK_ONLY == 0 && REAP_ONLY == 0 && AVAIL_GB < SOFT_GB )); then
  for d in "$STATE_DIR"/cargo-target-*; do
    [[ -d "$d" ]] || continue
    slug="${d##*cargo-target-}"
    [[ "$slug" == "$PRUNE_REPO" ]] && continue
    prune_idle_repo_target "$slug"
  done
  AVAIL_KB=$(df --output=avail "$STATE_DIR" | tail -n 1 | tr -d ' ')
  AVAIL_GB=$((AVAIL_KB / 1024 / 1024))
fi

if (( AVAIL_GB < MIN_GB )); then
  echo "DISK_GUARD_ABORT: only ${AVAIL_GB}GB free (<${MIN_GB}GB threshold)" >&2
  exit 1
fi
echo "DISK_GUARD_OK: ${AVAIL_GB}GB free"
