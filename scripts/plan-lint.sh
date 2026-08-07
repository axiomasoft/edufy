#!/usr/bin/env bash
# Резолвер линтера план-протокола для этого репозитория.
#
# Зачем: `plan-lint.py` живёт в swissknifeman, а не здесь, поэтому в `Validation` items
# нельзя записать ни абсолютный путь (portability-гейт самого линтера отвергает execution
# input, начинающийся с `/` или `~` — PORTABILITY_EXTERNAL_INPUT), ни `$SKM/...`
# (переменная нигде не определена — команда не разворачивается). Обе формы уже были
# дефектами плана 2026.08.06-EDUFY-BUILD (находка F8 аудита дизайна 2026-08-07).
# Этот скрипт — единственная репо-локальная точка резолюции: items вызывают
# `bash scripts/plan-lint.sh <путь-плана>`, путь остаётся относительным и разрешимым.
#
# Порядок поиска (первое найденное побеждает):
#   1. $SWISSKNIFEMAN_HOME/packages/task/scripts/plan-lint.py — явное указание окружения
#   2. свежая плагин-копия ~/.claude/plugins/cache/swissknifeman/task/*/scripts/plan-lint.py
#   3. исходник по конвенции топологии ~/projects/packages/swissknifeman/packages/task/…
#
# Аргументы пробрасываются как есть (--json, --conflicts, --baseline, --gate).
# Коды возврата: код линтера; 2 — линтер не найден (диагностика на stderr).

set -euo pipefail

candidates=()

if [[ -n "${SWISSKNIFEMAN_HOME:-}" ]]; then
  candidates+=("$SWISSKNIFEMAN_HOME/packages/task/scripts/plan-lint.py")
fi

# Плагин-копии версионированы — берём лексикографически последнюю.
while IFS= read -r plugin_copy; do
  candidates+=("$plugin_copy")
done < <(ls -1d "$HOME"/.claude/plugins/cache/swissknifeman/task/*/scripts/plan-lint.py 2>/dev/null | sort -r || true)

candidates+=("$HOME/projects/packages/swissknifeman/packages/task/scripts/plan-lint.py")

for candidate in "${candidates[@]}"; do
  if [[ -f "$candidate" ]]; then
    exec python3 "$candidate" "$@"
  fi
done

{
  echo "plan-lint: линтер план-протокола не найден."
  echo "Проверены пути:"
  printf '  %s\n' "${candidates[@]}"
  echo
  echo "Почини одним из способов:"
  echo "  export SWISSKNIFEMAN_HOME=<корень swissknifeman>"
  echo "  либо установи плагин swissknifeman/task в Claude Code"
} >&2
exit 2
