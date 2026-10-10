#!/usr/bin/env bash
# Волна B целиком: B1.1 … B5.1, каждая итерация — новый процесс Grok.
# Повторный запуск пропускает уже закрытые итерации и продолжает с места остановки.
#
#   bash plans/2026.10.08-№2-EDUFY-HYBRID/grok/orchestrator/run-wave-b.sh
#   bash plans/2026.10.08-№2-EDUFY-HYBRID/grok/orchestrator/run-wave-b.sh --status
#   bash plans/2026.10.08-№2-EDUFY-HYBRID/grok/orchestrator/run-wave-b.sh --dry-run
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(git -C "$SCRIPT_DIR" rev-parse --show-toplevel)"
PLAN_REL="plans/2026.10.08-№2-EDUFY-HYBRID"
RUNNER="$SCRIPT_DIR/run.sh"
HELPER=(python3 "$SCRIPT_DIR/next_iteration.py" --plan-dir "$REPO_ROOT/$PLAN_REL" --plan-rel "$PLAN_REL")
IDS=(B1.1 B1.2 B2.1 B2.2 B3.1 B3.2 B4.1 B4.2 B5.1)

# shellcheck disable=SC2016  # раскрывается внутри run.sh
export GROK_CMD='grok --permission-mode bypassPermissions --output-format plain --prompt-file "$GROK_PROMPT_FILE"'
export GROK_TIMEOUT="${GROK_TIMEOUT:-21600}"

cd "$REPO_ROOT"

if [[ "${1:-}" == "--status" ]]; then
  exec bash "$RUNNER" --status
fi
if [[ "${1:-}" == "--dry-run" ]]; then
  exec bash "$RUNNER" --dry-run --only B1.1 --once
fi
if [[ $# -gt 0 ]]; then
  echo "Неизвестный аргумент: $1" >&2
  echo "Использование: $0 [--status|--dry-run]" >&2
  exit 2
fi

status_of() {
  "${HELPER[@]}" status "$1" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("status",""))'
}
review_of() {
  "${HELPER[@]}" status "$1" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d.get("review",""))'
}

for id in "${IDS[@]}"; do
  st="$(status_of "$id")"
  rv="$(review_of "$id")"
  if [[ "$id" == "B5.1" && "$st" == "ready_for_review" && "$rv" != "needs_changes" ]]; then
    echo "Волна B доведена до review-точки B5.1. Дальше — Codex по grok/review.md."
    exit 0
  fi
  if [[ "$st" == "done" || ( "$id" != "B5.1" && "$st" == "ready_for_review" ) ]]; then
    echo "skip $id ($st)"
    continue
  fi
  echo "==== $id ===="
  bash "$RUNNER" --only "$id" --once
done

echo "Волна B: цикл завершён. Если B5.1 в ready_for_review — передайте Codex (grok/review.md)."
