#!/usr/bin/env bash
# Edufy Master Plan — Multi-Repo Stage 3 Atomic Merge, Lock Promotion & Cleanup (`merge-card.sh`)
# Features:
#   - Verifies latest Stage 2 report has VERDICT: APPROVED (for P5.6 verifies BOTH dual-signoff reports!).
#   - Cherry-picks commits from masterplan/<CARD> onto the target repo's locked branch (never git push!).
#   - Atomically updates PROGRESS.md and upstreams.lock.json (promoted_commit) via supervisor.py mark-done.
#   - Removes worktree, temp branch, review-inputs, and runs disk-guard.sh --prune-repo.
#
# Usage:
#   merge-card.sh --card P0.1 [--exec <e>] [--rev <r>] [--notes "0B/0M/2N"] [--verification-only] [--dry-run]
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=/dev/null
source "$SCRIPT_DIR/env-common.sh"

PLAN_DIR="$EDUFY_MASTER_PLAN_DIR"
STATE_DIR="$EDUFY_SUPERVISOR_STATE_DIR"

CARD=""
EXEC_USED=""
REV_USED=""
NOTES=""
VERIFICATION_ONLY=0
DRY_RUN=0

usage() {
  sed -n '2,10p' "$0" >&2
  exit 2
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --card) CARD="$2"; shift 2 ;;
    --exec) EXEC_USED="$2"; shift 2 ;;
    --rev) REV_USED="$2"; shift 2 ;;
    --notes) NOTES="$2"; shift 2 ;;
    --verification-only) VERIFICATION_ONLY=1; shift ;;
    --dry-run) DRY_RUN=1; shift ;;
    -h|--help) usage ;;
    *) echo "Unknown arg: $1" >&2; usage ;;
  esac
done

[[ -n "$CARD" ]] || usage

CARD_JSON=$(python3 "$PLAN_DIR/supervisor.py" card-info "$CARD")
eval "$(python3 - "$CARD_JSON" <<'PY'
import json, shlex, sys
d = json.loads(sys.argv[1])
for k in ("task_id", "repo_key", "repo_path", "repo_slug", "branch", "executor", "reviewer"):
    print(f"META_{k.upper()}={shlex.quote(str(d[k]))}")
PY
)"

EXEC_FINAL="${EXEC_USED:-$META_EXECUTOR}"
REV_FINAL="${REV_USED:-$META_REVIEWER}"

# 1. Verify Stage 2 approval (dual signoff required for P5.6!)
check_approved() {
  local f="$1"
  grep -Eq '^(\*\*)?(VERDICT|STATUS)(\*\*)?:[[:space:]]*\*?\*?APPROVED\b' "$f"
}

LATEST_S2=$(ls -1t "$STATE_DIR/logs/${CARD}-stage2-r"*.md 2>/dev/null | head -n 1 || true)
if [[ -z "$LATEST_S2" ]]; then
  echo "MERGE_ABORT: no Stage 2 report found for $CARD in $STATE_DIR/logs/" >&2
  exit 1
fi
if ! check_approved "$LATEST_S2"; then
  echo "MERGE_ABORT: $LATEST_S2 does not contain VERDICT: APPROVED" >&2
  exit 1
fi

if [[ "$CARD" == "P5.6" ]]; then
  APPROVED_COUNT=0
  for f in "$STATE_DIR/logs/${CARD}-stage2-r"*.md; do
    [[ -r "$f" ]] || continue
    if check_approved "$f"; then
      APPROVED_COUNT=$((APPROVED_COUNT + 1))
    fi
  done
  if (( APPROVED_COUNT < 2 )); then
    echo "MERGE_ABORT: P5.6 requires dual independent signoff (>=2 APPROVED Stage 2 reports: codex-xhigh + neon-high; found $APPROVED_COUNT)" >&2
    exit 1
  fi
fi

BRANCH="masterplan/$CARD"
WT="$STATE_DIR/worktrees/$CARD"
LOCK_FILE="$STATE_DIR/.repo-${META_REPO_SLUG}.lock"

if (( DRY_RUN == 1 )); then
  CAND="verification-only"
  if (( VERIFICATION_ONLY == 0 )); then
    CAND=$(git -C "$META_REPO_PATH" rev-parse --short "$BRANCH" 2>/dev/null || echo "MISSING_BRANCH")
  fi
  cat <<SUMMARY
[DRY-RUN] merge-card.sh
  CARD       : $CARD ($META_REPO_KEY @ $META_REPO_PATH, target_branch=$META_BRANCH)
  STAGE2     : $LATEST_S2 (APPROVED)
  CANDIDATE  : $BRANCH -> $CAND
  EXEC / REV : $EXEC_FINAL / $REV_FINAL
  CLEANUP    : $WT, $BRANCH, $STATE_DIR/review-inputs/${CARD}*
SUMMARY
  exit 0
fi

# Acquire per-repo lock during merge
exec 9>"$LOCK_FILE"
if ! flock -n 9; then
  echo "REPO_BUSY: cannot merge $CARD while another worker holds $LOCK_FILE" >&2
  exit 3
fi

# 2. Cherry-pick commits onto target repo's locked branch
MERGED_SHA=$(git -C "$META_REPO_PATH" rev-parse HEAD)
if (( VERIFICATION_ONLY == 0 )); then
  CUR_BRANCH=$(git -C "$META_REPO_PATH" rev-parse --abbrev-ref HEAD)
  if [[ "$CUR_BRANCH" != "$META_BRANCH" ]]; then
    echo "MERGE_ABORT: $META_REPO_KEY is on '$CUR_BRANCH', expected '$META_BRANCH'" >&2
    exit 1
  fi
  # Ensure no tracked uncommitted changes in target repo (ignore untracked files under plans/)
  if ! git -C "$META_REPO_PATH" diff --quiet || ! git -C "$META_REPO_PATH" diff --cached --quiet; then
    echo "MERGE_ABORT: tracked uncommitted changes in $META_REPO_PATH; commit or stash before merge-card.sh" >&2
    exit 1
  fi
  COMMITS=$(git -C "$META_REPO_PATH" rev-list --reverse "${META_BRANCH}..${BRANCH}")
  if [[ -z "$COMMITS" ]]; then
    echo "MERGE_ABORT: no commits on $BRANCH ahead of $META_BRANCH" >&2
    exit 1
  fi
  for c in $COMMITS; do
    if ! git -C "$META_REPO_PATH" cherry-pick "$c"; then
      git -C "$META_REPO_PATH" cherry-pick --abort 2>/dev/null || true
      echo "MERGE_ABORT: cherry-pick conflict for $BRANCH commit $c; aborted cleanly" >&2
      exit 1
    fi
  done
  MERGED_SHA=$(git -C "$META_REPO_PATH" rev-parse HEAD)
fi

# 3. Atomically update PROGRESS.md and upstreams.lock.json
MARK_ARGS=(mark-done "$CARD" --sha "$MERGED_SHA" --verdict "APPROVED" --exec "$EXEC_FINAL" --rev "$REV_FINAL")
[[ -n "$NOTES" ]] && MARK_ARGS+=(--notes "$NOTES")
(( VERIFICATION_ONLY == 1 )) && MARK_ARGS+=(--no-lock-update)
python3 "$PLAN_DIR/supervisor.py" "${MARK_ARGS[@]}"

# 4. Cleanup worktree, temporary branch, and staged review inputs
git -C "$META_REPO_PATH" worktree remove --force "$WT" 2>/dev/null || rm -rf "$WT" 2>/dev/null || true
git -C "$META_REPO_PATH" branch -D "$BRANCH" 2>/dev/null || true
rm -rf "$STATE_DIR/review-inputs/${CARD}" "$STATE_DIR/review-inputs/${CARD}-r"* 2>/dev/null || true

# 5. Prune cargo cache for this repo safely
DISK_GUARD_SKIP_LOCK_CHECK=1 "$SCRIPT_DIR/disk-guard.sh" --prune-repo "$META_REPO_SLUG"

echo "✓ [$CARD] MERGED · repo=$META_REPO_KEY · sha=${MERGED_SHA:0:12} · rev=$REV_FINAL"
