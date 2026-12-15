#!/usr/bin/env bash
# Edufy Master Plan — Multi-Repo Stage 1 Executor Launcher (`run-card.sh`)
# Features:
#   - Auto-resolves card metadata, target repository, branch, and default executor via supervisor.py card-info.
#   - Per-repository flock -n (allows parallel work across DIFFERENT repos, blocks colliding writers in the SAME repo).
#   - Isolated git worktree on branch masterplan/<TASK_ID> (supports --reuse-worktree for Round 2+ fixes).
#   - OOM cgroup cage (systemd-run --user --scope -p MemoryHigh=7G -p MemoryMax=9G nice -n 15 ionice -c 3).
#   - 2-Strike Hydrogen Circuit Breaker ($STATE_DIR/hydrogen-strikes.json -> auto-fallback to neon-medium).
#   - Python-rendered prompt (zero shell interpolation / zero backtick bugs) + CODEX_CYBER_FILTER detection.
#
# Usage:
#   run-card.sh --card P0.1 [--executor astra-high|astra-medium|neon-high|neon-medium|hydrogen-xhigh] \
#     [--round 1] [--reuse-worktree] [--base HEAD] [--extra-note "..."] [--dry-run]
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=/dev/null
source "$SCRIPT_DIR/env-common.sh"

PLAN_DIR="$EDUFY_MASTER_PLAN_DIR"
STATE_DIR="$EDUFY_SUPERVISOR_STATE_DIR"

CARD=""
EXECUTOR_OVERRIDE=""
ROUND="1"
REUSE_WT=0
BASE_REF="HEAD"
EXTRA_NOTE=""
DRY_RUN=0

usage() {
  sed -n '2,13p' "$0" >&2
  exit 2
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --card) CARD="$2"; shift 2 ;;
    --executor) EXECUTOR_OVERRIDE="$2"; shift 2 ;;
    --round) ROUND="$2"; shift 2 ;;
    --reuse-worktree) REUSE_WT=1; shift ;;
    --base) BASE_REF="$2"; shift 2 ;;
    --extra-note) EXTRA_NOTE="$2"; shift 2 ;;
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
for k in ("task_id", "card_path", "repo_key", "repo_path", "repo_slug", "branch", "phase", "lane", "executor", "reviewer"):
    print(f"META_{k.upper()}={shlex.quote(str(d[k]))}")
PY
)"

EXECUTOR="${EXECUTOR_OVERRIDE:-$META_EXECUTOR}"
STRIKE_FILE="$STATE_DIR/hydrogen-strikes.json"

# 2-Strike Hydrogen Circuit Breaker: auto-fallback to neon-medium if card>=2 or global>=4 strikes
if [[ "$EXECUTOR" == hydrogen-* ]]; then
  FALLBACK_NEEDED=$(python3 - "$STRIKE_FILE" "$CARD" <<'PY'
import json, pathlib, sys
p = pathlib.Path(sys.argv[1])
card = sys.argv[2]
if not p.exists():
    print("0")
    sys.exit(0)
data = json.loads(p.read_text(encoding="utf-8"))
card_strikes = int(data.get("cards", {}).get(card, 0))
total_strikes = int(data.get("total", 0))
print("1" if (card_strikes >= 2 or total_strikes >= 4) else "0")
PY
  )
  if [[ "$FALLBACK_NEEDED" == "1" ]]; then
    echo "HYDROGEN_2STRIKE_FALLBACK: switching $CARD from $EXECUTOR -> neon-medium" >&2
    EXECUTOR="neon-medium"
  fi
fi

case "$EXECUTOR" in
  astra-low|astra-medium|astra-high|astra-xhigh|neon-low|neon-medium|neon-high|neon-xhigh|hydrogen-low|hydrogen-medium|hydrogen-high|hydrogen-xhigh) ;;
  *) echo "Invalid executor: '$EXECUTOR'" >&2; exit 2 ;;
esac

BASE_SHA=$(git -C "$META_REPO_PATH" rev-parse --short "$BASE_REF")
WT="$STATE_DIR/worktrees/$CARD"
BRANCH="masterplan/$CARD"
TARGET_DIR="$STATE_DIR/cargo-target-$META_REPO_SLUG"
LOCK_FILE="$STATE_DIR/.repo-${META_REPO_SLUG}.lock"

SUFFIX=""
[[ "$ROUND" != "1" ]] && SUFFIX="-r${ROUND}"
PROMPT_FILE="$STATE_DIR/logs/${CARD}-stage1${SUFFIX}-prompt.txt"
REPORT_FILE="$STATE_DIR/logs/${CARD}-stage1${SUFFIX}.md"
STDOUT_FILE="$STATE_DIR/logs/${CARD}-stage1${SUFFIX}-stdout.txt"
PREV_S2=""
if [[ "$ROUND" != "1" ]]; then
  PREV_ROUND=$((ROUND - 1))
  CAND_S2="$STATE_DIR/logs/${CARD}-stage2-r${PREV_ROUND}.md"
  [[ -r "$CAND_S2" ]] && PREV_S2="$CAND_S2"
fi

if (( DRY_RUN == 1 )); then
  cat <<SUMMARY
[DRY-RUN] run-card.sh
  CARD        : $CARD (phase=$META_PHASE, lane=$META_LANE, round=$ROUND)
  REPO        : $META_REPO_KEY -> $META_REPO_PATH (branch=$META_BRANCH, base=$BASE_SHA)
  WORKTREE    : $WT (branch=$BRANCH, reuse=$REUSE_WT, lock=$LOCK_FILE)
  EXECUTOR    : $EXECUTOR (default=$META_EXECUTOR, planned_reviewer=$META_REVIEWER)
  CARD_FILE   : $META_CARD_PATH
  CARGO_DIR   : $TARGET_DIR
  PROMPT      : $PROMPT_FILE
  REPORT      : $REPORT_FILE
  STDOUT      : $STDOUT_FILE
  PREV_STAGE2 : ${PREV_S2:-none}
SUMMARY
  exit 0
fi

# Acquire per-repo non-blocking exclusive lock
exec 9>"$LOCK_FILE"
if ! flock -n 9; then
  echo "REPO_BUSY: repository '$META_REPO_KEY' ($LOCK_FILE) is held by another active worker" >&2
  exit 3
fi

# Disk guard & cache hygiene on this repo's cargo target before starting
DISK_GUARD_SKIP_LOCK_CHECK=1 "$SCRIPT_DIR/disk-guard.sh" --prune-repo "$META_REPO_SLUG"
export CARGO_TARGET_DIR="$TARGET_DIR"

# Prepare isolated git worktree
if (( REUSE_WT == 1 )) && [[ -d "$WT" && -f "$WT/.git" ]]; then
  echo "Reusing existing worktree $WT for Round $ROUND"
else
  git -C "$META_REPO_PATH" worktree remove --force "$WT" 2>/dev/null || true
  git -C "$META_REPO_PATH" branch -D "$BRANCH" 2>/dev/null || true
  git -C "$META_REPO_PATH" worktree add -b "$BRANCH" "$WT" "$BASE_SHA"
fi

# Auto-bootstrap gitignored vendor/ and .private/* caches for edufy worktrees
if [[ "$META_REPO_KEY" == "edufy" ]]; then
  [[ -d "$META_REPO_PATH/vendor" && ! -e "$WT/vendor" ]] && ln -s "$META_REPO_PATH/vendor" "$WT/vendor"
  for app_v in "$META_REPO_PATH"/apps/*/vendor; do
    [[ -d "$app_v" ]] || continue
    rel="${app_v#"$META_REPO_PATH/"}"
    [[ ! -e "$WT/$rel" ]] && ln -s "$app_v" "$WT/$rel"
  done
  if [[ -d "$META_REPO_PATH/.private" ]]; then
    mkdir -p "$WT/.private"
    for priv_p in "$META_REPO_PATH"/.private/*; do
      [[ -e "$priv_p" ]] || continue
      base_p="$(basename "$priv_p")"
      [[ ! -e "$WT/.private/$base_p" ]] && ln -s "$priv_p" "$WT/.private/$base_p"
    done
  fi
fi

# Render Stage 1 prompt via Python (zero shell interpolation)
python3 - "$PROMPT_FILE" \
  "$CARD" "$META_PHASE" "$META_LANE" "$ROUND" "$EXECUTOR" \
  "$META_REPO_KEY" "$WT" "$BRANCH" "$BASE_SHA" "$META_CARD_PATH" \
  "$PLAN_DIR" "$REPORT_FILE" "$PREV_S2" "$EXTRA_NOTE" <<'PY'
import sys
(
    prompt_file, card, phase, lane, rnd, executor,
    repo_key, wt, branch, base_sha, card_path,
    plan_dir, report_file, prev_s2, extra_note
) = sys.argv[1:16]

phase_num = int(phase)
gate_policy = (
    "HEAVY QUALIFICATION PHASE (Phase 05): Execute the full qualification commands in §5 of the card "
    "and save all Edufy live suite logs under storage/hybrid/."
    if phase_num >= 5
    else "FAST-GATE CODING PHASE (Phases 00-04): Run ONLY the fast static/unit gates (< 30s, plus any single "
         "explicitly listed <= 2 min phase exit smoke) in §5 of the card. Do NOT start Docker PG19, LiveKit, "
         "or full 213-vector/gate --full runs (those are deferred to Phase 05)."
)
prev_block = (
    f"\nROUND {rnd} FIX-LOOP INPUT (READ THIS FIRST!):\n"
    f"- Start immediately by reading the previous Stage 2 Independent Review report at `{prev_s2}`.\n"
    "- Fix EVERY BLOCKER and MAJOR defect surgically without regressing passing checks (only re-read sections of `{card_path}` referenced by a BLOCKER/MAJOR).\n"
    "- If the Stage 2 report explicitly identifies a minimal surgical fix in a file outside §2 "
    "(e.g. `lib.rs` module export, paired `.down.sql`, router/service wiring, or updating an existing test expectation), "
    "you are authorized to apply that exact surgical edit and document it in your report (still strictly obeying §2 Forbidden).\n"
    "- MANDATORY: Include a 1-to-1 Defect-Resolution Table (`Defect ID | Fixed (file:line) | Verification Test/Gate`) in `{report_file}` covering 100% of BLOCKERs and MAJORs from `{prev_s2}` before committing.\n"
    if prev_s2
    else ""
)
extra_block = f"\nADDITIONAL SUPERVISOR NOTE:\n{extra_note}\n" if extra_note.strip() else ""

prompt = f"""You are the Stage 1 Executor ({executor}) for Edufy Master Plan Card {card} (Phase {phase}, Lane {lane}, Round {rnd}).
{prev_block}
WORKING BOUNDARY (STRICT):
- Target repository: `{repo_key}` (base `{base_sha}`, branch `{branch}`).
- YOUR ONLY WORKING DIRECTORY FOR EDITS: `{wt}`
- NEVER edit files outside `{wt}` EXCEPT writing your final execution report to `{report_file}`, and NEVER edit `plans/MASTER-PLAN/PROGRESS.md` or `plans/ACTIVE.md` (the Supervisor updates those on Stage 3 merge).
- Plan card (authoritative specification): `{card_path}`
- Master Plan specs & frozen examples root (read-only): `{plan_dir}`

EXECUTION PROTOCOL:
1. Read `{card_path}` completely first, then read ONLY the minimal files listed in §1 of the card (do NOT dump unrelated repos or entire specs outside §1).
2. Strictly obey §2 Locked Write Set (`Create`, `Modify`, `Forbidden`) and §3 Step-by-Step Mechanical Instructions.
3. Follow every contract in `examples/schemas/*`, `examples/golden-vectors/*`, `examples/migrations/*`, `examples/rust/*`, and `examples/php/*` referenced by the card verbatim (exact column names, error codes, RFC 8785 JCS tags, SQLite pragmas, PG19 RLS clauses).
4. {gate_policy}
5. Run commands directly in the foreground (never background polling loops). Use `grep -rn` instead of `rg` (rg is not installed on this host).
6. For `edufy` cards touching `.private/*`, run offline sync with `EDUFY_PRIVATE_LOCAL_ROOT=/home/vostrikov/projects/packages EDUFY_PRIVATE_OFFLINE=1 php tools/bin/fetch-private`.
7. Perform a strict pre-commit self-review of `git diff` against EVERY item in §6 Independent Reviewer Checklist of `{card_path}`.
8. Execute EVERY command in §5 Executable Acceptance Gate Commands of `{card_path}` inside `{wt}` and verify exit code 0! In addition, if you created or modified PHP files and `phpstan` / `composer analyse` exists in the repo, run it and fix all errors before committing; if `tools/bin/check-clean-core.sh` exists, run it too.
9. Commit all clean changes on branch `{branch}` inside `{wt}` (do NOT push!).
10. Write a structured execution report (changed files, gate commands & outputs, self-review checklist) to `{report_file}`.
11. Return ONLY <= 8 summary lines to stdout:
    STATUS, CARD, CANDIDATE_SHA, GATE_EXIT, REPORT_PATH, NEXT.
{extra_block}"""

with open(prompt_file, "w", encoding="utf-8") as fh:
    fh.write(prompt)
PY

# Choose cgroup wrapper gracefully
RUN_PREFIX=(nice -n 15 ionice -c 3)
if command -v systemd-run >/dev/null 2>&1 && systemd-run --user --scope true >/dev/null 2>&1; then
  RUN_PREFIX=(systemd-run --user --scope -p MemoryHigh=7G -p MemoryMax=9G nice -n 15 ionice -c 3)
fi

echo "▶ [$CARD] START · repo=$META_REPO_KEY · round=$ROUND · exec=$EXECUTOR · base=$BASE_SHA"
set +e
if [[ "$EXECUTOR" == astra-* ]]; then
  EFFORT="${EXECUTOR#astra-}"
  "${RUN_PREFIX[@]}" codex exec --skip-git-repo-check --ephemeral \
    -C "$WT" --dangerously-bypass-approvals-and-sandbox \
    -m gpt-6.3-astra -c "model_reasoning_effort=\"${EFFORT}\"" \
    - < "$PROMPT_FILE" > "$STDOUT_FILE" 2>&1
  RC=$?
else
  MODEL="gemini-4-${EXECUTOR}"
  PROMPT_TEXT=$(cat "$PROMPT_FILE")
  (
    cd "$WT"
    "${RUN_PREFIX[@]}" agy --model "$MODEL" --mode accept-edits \
      --dangerously-skip-permissions --disable-slash-commands \
      --add-dir "$PLAN_DIR" --add-dir "$STATE_DIR/logs" -p "$PROMPT_TEXT"
  ) > "$STDOUT_FILE" 2>&1
  RC=$?
fi
set -e

# Track Hydrogen strikes on failure
if [[ "$EXECUTOR" == hydrogen-* && "$RC" -ne 0 ]]; then
  python3 - "$STRIKE_FILE" "$CARD" <<'PY'
import json, os, pathlib, sys
p, card = pathlib.Path(sys.argv[1]), sys.argv[2]
data = json.loads(p.read_text(encoding="utf-8")) if p.exists() else {"total": 0, "cards": {}}
data["total"] = int(data.get("total", 0)) + 1
data.setdefault("cards", {})[card] = int(data.get("cards", {}).get(card, 0)) + 1
tmp = p.with_suffix(".tmp")
tmp.write_text(json.dumps(data, indent=2) + "\n", encoding="utf-8")
os.replace(tmp, p)
print(f"HYDROGEN_STRIKE: card={card} card_strikes={data['cards'][card]} total_strikes={data['total']}", file=sys.stderr)
PY
fi

CAND_SHA=$(git -C "$WT" rev-parse --short HEAD 2>/dev/null || echo "none")
if grep -Fq "flagged for possible cybersecurity risk" "$STDOUT_FILE" 2>/dev/null; then
  echo "■ [$CARD] STAGE1_EXIT=$RC · sha=$CAND_SHA · REASON=CODEX_CYBER_FILTER · ACTION=RETRY_WITH_NEON_HIGH · report=$REPORT_FILE · stdout=$STDOUT_FILE"
else
  echo "■ [$CARD] STAGE1_EXIT=$RC · sha=$CAND_SHA · exec=$EXECUTOR · report=$REPORT_FILE · stdout=$STDOUT_FILE"
fi
exit "$RC"
