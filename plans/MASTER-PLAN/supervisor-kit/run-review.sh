#!/usr/bin/env bash
# Edufy Master Plan — Multi-Repo Stage 2 Independent Cross-Family Read-Only Review (`run-review.sh`)
# Features:
#   - Enforces strict cross-family review (Astra/Codex <-> Neon; Hydrogen -> Codex).
#   - Stages diff.patch, stat.txt, card.md, stage1-report.md, prev-stage2.md into review-inputs/<CARD>.
#   - Runs Codex inside hardened bwrap :ro (codex-stage2.sh) or Gemini Neon in --mode plan.
#   - Records Hydrogen strike when Stage 2 reports BLOCKERS > 0 on a Hydrogen-executed card.
#   - Prints crisp <= 8-line verdict summary + CODEX_CYBER_FILTER detection.
#
# Usage:
#   run-review.sh --card P0.1 [--round 1] [--reviewer neon-high|neon-medium|codex-medium|codex-high|codex-xhigh] \
#     [--executor-used <exec>] [--base <ref>] [--tag <suffix>] [--allow-same-family-override] [--dry-run]
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=/dev/null
source "$SCRIPT_DIR/env-common.sh"

PLAN_DIR="$EDUFY_MASTER_PLAN_DIR"
STATE_DIR="$EDUFY_SUPERVISOR_STATE_DIR"

CARD=""
ROUND="1"
REVIEWER_OVERRIDE=""
EXECUTOR_USED=""
BASE_REF=""
TAG=""
ALLOW_SAME_FAMILY=0
DRY_RUN=0

usage() {
  sed -n '2,12p' "$0" >&2
  exit 2
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --card) CARD="$2"; shift 2 ;;
    --round) ROUND="$2"; shift 2 ;;
    --reviewer) REVIEWER_OVERRIDE="$2"; shift 2 ;;
    --executor-used) EXECUTOR_USED="$2"; shift 2 ;;
    --base) BASE_REF="$2"; shift 2 ;;
    --tag) TAG="$2"; shift 2 ;;
    --allow-same-family-override) ALLOW_SAME_FAMILY=1; shift ;;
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
for k in ("task_id", "card_path", "repo_key", "repo_path", "branch", "phase", "lane", "executor", "reviewer"):
    print(f"META_{k.upper()}={shlex.quote(str(d[k]))}")
PY
)"

EXEC_EFFECTIVE="${EXECUTOR_USED:-$META_EXECUTOR}"
REVIEWER="${REVIEWER_OVERRIDE:-$META_REVIEWER}"
# For dual-signoff P5.6 ("codex-xhigh+neon-high"), default first pass to codex-xhigh unless overridden
if [[ "$REVIEWER" == *"+"* ]]; then
  REVIEWER="${REVIEWER%%+*}"
fi

case "$REVIEWER" in
  neon-low|neon-medium|neon-high|neon-xhigh|codex-low|codex-medium|codex-high|codex-xhigh) ;;
  *) echo "Invalid --reviewer '$REVIEWER'" >&2; exit 2 ;;
esac

family_of() {
  case "$1" in
    astra-*|codex-*) echo "openai" ;;
    neon-*|hydrogen-*) echo "google" ;;
    *) echo "unknown" ;;
  esac
}

EXEC_FAM=$(family_of "$EXEC_EFFECTIVE")
REV_FAM=$(family_of "$REVIEWER")
if [[ "$EXEC_FAM" == "$REV_FAM" && "$ALLOW_SAME_FAMILY" != "1" ]]; then
  echo "CROSS_FAMILY_VIOLATION: executor '$EXEC_EFFECTIVE' ($EXEC_FAM) cannot be reviewed by '$REVIEWER' ($REV_FAM). Pass --allow-same-family-override ONLY for P5.6 dual-signoff 2nd pass or verified CODEX_CYBER_FILTER." >&2
  exit 2
fi

WT="$STATE_DIR/worktrees/$CARD"
[[ -d "$WT" ]] || { echo "Worktree not found: $WT (run run-card.sh first)" >&2; exit 1; }

if [[ -z "$BASE_REF" ]]; then
  BASE_SHA=$(git -C "$WT" merge-base "$META_BRANCH" HEAD 2>/dev/null || git -C "$WT" rev-parse HEAD~1)
else
  BASE_SHA=$(git -C "$WT" rev-parse "$BASE_REF")
fi
CANDIDATE_SHA=$(git -C "$WT" rev-parse --short HEAD)

TAG_SUFFIX=""
[[ -n "$TAG" ]] && TAG_SUFFIX="-${TAG}"
INPUT_SUB="${CARD}-r${ROUND}${TAG_SUFFIX}"
INPUTS_DIR="$STATE_DIR/review-inputs/$INPUT_SUB"

STAGE1_REPORT="$STATE_DIR/logs/${CARD}-stage1.md"
PREV_S2_REPORT=""
if [[ "$ROUND" != "1" ]]; then
  if [[ -r "$STATE_DIR/logs/${CARD}-stage1-r${ROUND}.md" ]]; then
    STAGE1_REPORT="$STATE_DIR/logs/${CARD}-stage1-r${ROUND}.md"
  fi
  PREV_ROUND=$((ROUND - 1))
  if [[ -r "$STATE_DIR/logs/${CARD}-stage2-r${PREV_ROUND}.md" ]]; then
    PREV_S2_REPORT="$STATE_DIR/logs/${CARD}-stage2-r${PREV_ROUND}.md"
  fi
fi

REPORT_FILE="$STATE_DIR/logs/${CARD}-stage2-r${ROUND}${TAG_SUFFIX}.md"
STDOUT_FILE="$STATE_DIR/logs/${CARD}-stage2-r${ROUND}${TAG_SUFFIX}-stdout.txt"

if (( DRY_RUN == 1 )); then
  cat <<SUMMARY
[DRY-RUN] run-review.sh
  CARD          : $CARD (round=$ROUND, repo=$META_REPO_KEY)
  EXEC -> REV   : $EXEC_EFFECTIVE ($EXEC_FAM) -> $REVIEWER ($REV_FAM)
  WORKTREE      : $WT (${BASE_SHA:0:8} -> $CANDIDATE_SHA)
  INPUTS_DIR    : $INPUTS_DIR
  STAGE1_REPORT : $STAGE1_REPORT
  REPORT_FILE   : $REPORT_FILE
SUMMARY
  exit 0
fi

mkdir -p "$INPUTS_DIR"
git -C "$WT" diff "${BASE_SHA}..HEAD" > "$INPUTS_DIR/diff.patch"
git -C "$WT" diff --stat "${BASE_SHA}..HEAD" > "$INPUTS_DIR/stat.txt"
cp -f "$META_CARD_PATH" "$INPUTS_DIR/card.md"
STAGE1_STAGED=""
if [[ -r "$STAGE1_REPORT" ]]; then
  cp -f "$STAGE1_REPORT" "$INPUTS_DIR/stage1-report.md"
  STAGE1_STAGED="$INPUTS_DIR/stage1-report.md"
fi
PREV_S2_STAGED=""
if [[ -n "$PREV_S2_REPORT" && -r "$PREV_S2_REPORT" ]]; then
  cp -f "$PREV_S2_REPORT" "$INPUTS_DIR/prev-stage2.md"
  PREV_S2_STAGED="$INPUTS_DIR/prev-stage2.md"
fi

python3 - "$INPUTS_DIR/prompt.md" \
  "$CARD" "$META_PHASE" "$META_REPO_KEY" "$ROUND" "$REVIEWER" \
  "$WT" "$INPUTS_DIR" "$STAGE1_STAGED" "$PREV_S2_STAGED" \
  "$REPORT_FILE" "$CANDIDATE_SHA" "${BASE_SHA:0:8}" <<'PY'
import sys
(
    out_path, card, phase, repo_key, rnd, reviewer,
    wt, inputs_dir, stage1_staged, prev_s2_staged,
    report_file, cand_sha, base_sha
) = sys.argv[1:14]

is_codex = reviewer.startswith("codex-")
wt_hint = "/tmp/worktree" if is_codex else wt
diff_hint = "/tmp/review-inputs/diff.patch" if is_codex else f"{inputs_dir}/diff.patch"
stat_hint = "/tmp/review-inputs/stat.txt" if is_codex else f"{inputs_dir}/stat.txt"
card_hint = "/tmp/review-inputs/card.md" if is_codex else f"{inputs_dir}/card.md"
stage1_hint = (
    ("/tmp/review-inputs/stage1-report.md" if is_codex else stage1_staged)
    if stage1_staged
    else "(Stage 1 report missing)"
)
prev_line = ""
r2_scope_rule = ""
if prev_s2_staged:
    p_hint = "/tmp/review-inputs/prev-stage2.md" if is_codex else prev_s2_staged
    prev_line = f"\n- Previous Stage 2 review: `{p_hint}`"
    r2_scope_rule = (
        "\n4. ROUND 2+ ANTI-GOALPOST-MOVING RULE: Your primary job is to (a) verify EVERY BLOCKER and MAJOR from "
        f"`{p_hint}` is fixed, and (b) audit the new fix changes for regressions or newly introduced bugs. "
        "Do NOT raise new non-critical MAJORS on code that was already present and unflagged in the previous round "
        "unless it is a genuine crash, security vulnerability, or hard contract BLOCKER (put new non-blocking observations in NOTES)."
    )

write_instr = (
    "Output the full structured Markdown review report directly to stdout, ending with exact lines:\n"
    "VERDICT: APPROVED | CHANGES REQUESTED\nCANDIDATE_SHA: <sha>\nBLOCKERS: <int>\nMAJORS: <int>\nNOTES: <int>\nNEXT: <action>"
    if is_codex
    else f"Write the full structured Markdown review report to `{report_file}` (or stdout if read-only) ending with exact lines:\n"
         "VERDICT: APPROVED | CHANGES REQUESTED\nCANDIDATE_SHA: <sha>\nBLOCKERS: <int>\nMAJORS: <int>\nNOTES: <int>\nNEXT: <action>"
)

prompt = f"""You are the Stage 2 Independent Cross-Family Read-Only Reviewer ({reviewer}) for Edufy Master Plan Card {card} (Phase {phase}, Repo `{repo_key}`, Round {rnd}).

STRICT READ-ONLY BOUNDARY:
- NEVER modify any file inside `{wt_hint}`.
- Base commit: `{base_sha}` -> Candidate commit: `{cand_sha}`.

EVIDENCE INPUTS:
- Worktree (read-only): `{wt_hint}`
- Card specification (§1–§6): `{card_hint}`
- Diff patch: `{diff_hint}`
- Diff stat: `{stat_hint}`
- Stage 1 report: `{stage1_hint}`{prev_line}

REVIEW CHECKLIST:
1. Verify EVERY item in §2 (Create/Modify/Forbidden), §4 (Mandatory Verification Tests), §5 (Gate Commands), and §6 (Independent Reviewer Checklist) of `{card_hint}` directly against the actual diff and files in `{wt_hint}` (never trust Stage 1 claims blindly).
2. Verify zero unauthorized scope creep outside §2 (in Round 2+, surgical edits to files outside §2 that were explicitly requested by a previous Stage 2 review or required to keep existing callers/tests/wiring green and documented in the Stage 1 report are AUTHORIZED as long as §2 Forbidden is respected — do NOT classify them as BLOCKER or MAJOR), zero `Synthetic*` leaks into production code, zero weakened JCS/RLS/CAS/SQLite durability checks, and zero skipped tests.
3. Classify genuine ship-blocking defects as BLOCKER or MAJOR with exact `file:line`, concrete failure scenario, and minimal surgical fix. Separate non-blocking observations into NOTES.{r2_scope_rule}

OUTPUT:
{write_instr}
"""

with open(out_path, "w", encoding="utf-8") as fh:
    fh.write(prompt)
PY

if [[ "$REVIEWER" == codex-* ]]; then
  EFFORT="${REVIEWER#codex-}"
  set +e
  nice -n 10 "$SCRIPT_DIR/codex-stage2.sh" --effort "$EFFORT" "$WT" "$INPUTS_DIR" > "$REPORT_FILE" 2>"$STDOUT_FILE"
  RC=$?
  set -e
else
  MODEL="gemini-4-${REVIEWER}"
  PROMPT_TEXT=$(cat "$INPUTS_DIR/prompt.md")
  set +e
  nice -n 10 agy --model "$MODEL" --mode plan --dangerously-skip-permissions \
    --disable-slash-commands --add-dir "$WT" --add-dir "$INPUTS_DIR" --add-dir "$PLAN_DIR" \
    -p "$PROMPT_TEXT" > "$STDOUT_FILE" 2>&1
  RC=$?
  set -e
  if [[ ! -s "$REPORT_FILE" && -s "$STDOUT_FILE" ]]; then
    cp "$STDOUT_FILE" "$REPORT_FILE"
  fi
fi

# Print crisp <= 8-line summary and record Hydrogen strike on BLOCKER verdict
STRIKE_FILE="$STATE_DIR/hydrogen-strikes.json"
python3 - "$CARD" "$ROUND" "$REVIEWER" "$CANDIDATE_SHA" "$REPORT_FILE" "$STDOUT_FILE" "$RC" "$EXEC_EFFECTIVE" "$STRIKE_FILE" <<'PY'
import json, os, re, sys
from pathlib import Path

card, rnd, rev, sha, rep, out, rc, exec_used, strike_path = sys.argv[1:10]
txt = Path(rep).read_text(errors="replace") if Path(rep).exists() else ""
out_txt = Path(out).read_text(errors="replace") if Path(out).exists() else ""
cyber = "flagged for possible cybersecurity risk" in (txt + "\n" + out_txt)
m_v = re.findall(r"(?im)^(?:\*\*)?(?:VERDICT|STATUS)(?:\*\*)?[:\s*]+(APPROVED|CHANGES REQUESTED|REJECTED)", txt)
verdict = m_v[-1].upper() if m_v else ("CODEX_CYBER_FILTER" if cyber else "UNKNOWN")
m_b = re.findall(r"(?im)^(?:\*\*)?BLOCKERS?(?:\*\*)?[:\s*]+(\d+)", txt)
m_m = re.findall(r"(?im)^(?:\*\*)?MAJORS?(?:\*\*)?[:\s*]+(\d+)", txt)
m_n = re.findall(r"(?im)^(?:\*\*)?NOTES?(?:\*\*)?[:\s*]+(\d+)", txt)
blockers = int(m_b[-1]) if m_b else -1

if exec_used.startswith("hydrogen-") and verdict in ("CHANGES REQUESTED", "REJECTED") and blockers > 0:
    p = Path(strike_path)
    data = json.loads(p.read_text(encoding="utf-8")) if p.exists() else {"total": 0, "cards": {}}
    data["total"] = int(data.get("total", 0)) + 1
    data.setdefault("cards", {})[card] = int(data.get("cards", {}).get(card, 0)) + 1
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps(data, indent=2) + "\n", encoding="utf-8")
    os.replace(tmp, p)
    print(f"HYDROGEN_STRIKE_ON_REVIEW: card={card} card_strikes={data['cards'][card]} total_strikes={data['total']}")

print(f"CARD: {card} (R{rnd}) · REVIEWER: {rev} · EXIT: {rc}")
print(f"CANDIDATE_SHA: {sha}")
print(f"VERDICT: {verdict}")
print(f"DEFECTS: {m_b[-1] if m_b else '?'}B / {m_m[-1] if m_m else '?'}M / {m_n[-1] if m_n else '?'}N")
if cyber:
    print("REASON: CODEX_CYBER_FILTER (retry review with --reviewer neon-high --allow-same-family-override)")
print(f"REPORT_PATH: {rep}")
PY
exit "$RC"
