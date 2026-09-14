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
# Выбор копии — по ПРОВЕРЯЕМОМУ признаку, а не по допущению (находка H2 аудита дизайна
# 2026-08-07, заход 3; D196). Прежняя редакция брала лексикографически последнюю
# плагин-копию и на этом останавливалась; допущение «плагин-копия свежее исходника»
# оказалось ложным (плагин 0.9.0 — 27 июля, исходник — 2 августа), и гейты уходили на
# ruleset, не несущий целого семейства проверок (`--conflicts` падал с
# `error: the following arguments are required: path`). Теперь:
#
#   1. $SWISSKNIFEMAN_HOME/packages/task/scripts/plan-lint.py — явное указание окружения,
#      побеждает БЕЗУСЛОВНО (это и есть проверяемый сигнал намерения оператора);
#   2. установленный и включённый native Task из Codex inventory;
#   3. иначе среди всех существующих кандидатов — плагин-копий
#      ~/.claude/plugins/cache/swissknifeman/task/*/scripts/plan-lint.py и исходника по
#      конвенции топологии ~/projects/packages/swissknifeman/packages/task/… — выбирается
#      та, чей ДВИЖОК `<корень пакета>/lib/task/plan_lint.py` имеет наибольший mtime.
#      Сравнивается именно движок, а не лаунчер: `scripts/plan-lint.py` — тонкий shim,
#      его mtime про свежесть ruleset'а не говорит (обе копии — 1414 Б).
#      Ничья по mtime → приоритет исходнику (он обновляется правкой, кэш — установкой).
#
# Аргументы пробрасываются как есть (--json, --conflicts, --baseline, --gate).
# Диагностика выбора: `PLAN_LINT_VERBOSE=1 bash scripts/plan-lint.sh …` печатает на stderr
# выбранного кандидата (для fallback — mtime движка).
# Коды возврата: код линтера; 2 — линтер не найден (диагностика на stderr).

set -euo pipefail

# Движок кандидата: <…>/packages/task/scripts/plan-lint.py -> <…>/packages/task/lib/task/plan_lint.py
engine_of() {
  printf '%s\n' "${1%/scripts/plan-lint.py}/lib/task/plan_lint.py"
}

# mtime движка в секундах эпохи; 0 — движка нет (копия битая, кандидатом не считаем).
engine_mtime() {
  local engine
  engine="$(engine_of "$1")"
  [[ -f "$engine" ]] || { printf '0\n'; return; }
  stat -c %Y "$engine" 2>/dev/null || stat -f %m "$engine" 2>/dev/null || printf '0\n'
}

candidates=()

# 1. Явное указание окружения — безусловный победитель.
if [[ -n "${SWISSKNIFEMAN_HOME:-}" ]]; then
  explicit="$SWISSKNIFEMAN_HOME/packages/task/scripts/plan-lint.py"
  candidates+=("$explicit")
  if [[ -f "$explicit" ]]; then
    [[ -n "${PLAN_LINT_VERBOSE:-}" ]] && \
      echo "plan-lint: выбран \$SWISSKNIFEMAN_HOME → $explicit" >&2
    exec python3 "$explicit" "$@"
  fi
fi

# 2. Native Codex: версия из installed inventory, без выбора старой копии по mtime.
if command -v codex >/dev/null 2>&1; then
  native_copy="$(codex plugin list --json 2>/dev/null | python3 -c '
import json, pathlib, sys
try:
    inventory = json.load(sys.stdin)
except (ValueError, OSError):
    sys.exit(0)
plugins = [p for p in inventory.get("installed", []) if p.get("pluginId") == "task@swissknifeman" and p.get("enabled") and p.get("installed")]
if len(plugins) == 1:
    version = plugins[0].get("version", "")
    if version and all(c.isdigit() or c == "." for c in version):
        print(pathlib.Path.home() / ".codex/plugins/cache/swissknifeman/task" / version / "scripts/plan-lint.py")
' || true)"
  if [[ -n "$native_copy" && -f "$native_copy" && -f "$(engine_of "$native_copy")" ]]; then
    [[ -n "${PLAN_LINT_VERBOSE:-}" ]] && echo "plan-lint: native Codex inventory → $native_copy" >&2
    exec python3 "$native_copy" "$@"
  fi
fi

# 3. Совместимый fallback — сравнение по mtime движка.
#    Исходник идёт ПЕРВЫМ в списке: при равном mtime `>` не сработает и победит он.
pool=("$HOME/projects/packages/swissknifeman/packages/task/scripts/plan-lint.py")
while IFS= read -r plugin_copy; do
  pool+=("$plugin_copy")
done < <(ls -1d "$HOME"/.claude/plugins/cache/swissknifeman/task/*/scripts/plan-lint.py 2>/dev/null || true)

best=""
best_mtime=0
for candidate in "${pool[@]}"; do
  candidates+=("$candidate")
  [[ -f "$candidate" ]] || continue
  mtime="$(engine_mtime "$candidate")"
  [[ "$mtime" -gt 0 ]] || continue
  if [[ -z "$best" || "$mtime" -gt "$best_mtime" ]]; then
    best="$candidate"
    best_mtime="$mtime"
  fi
done

if [[ -n "$best" ]]; then
  if [[ -n "${PLAN_LINT_VERBOSE:-}" ]]; then
    echo "plan-lint: выбран по mtime движка ($best_mtime) → $best" >&2
    for candidate in "${pool[@]}"; do
      [[ -f "$candidate" ]] || continue
      echo "  кандидат: $(engine_mtime "$candidate")  $candidate" >&2
    done
  fi
  exec python3 "$best" "$@"
fi

{
  echo "plan-lint: линтер план-протокола не найден (или найденные копии без движка lib/task/plan_lint.py)."
  echo "Проверены пути:"
  printf '  %s\n' "${candidates[@]}"
  echo
  echo "Почини одним из способов:"
  echo "  export SWISSKNIFEMAN_HOME=<корень swissknifeman>"
  echo "  либо установи плагин swissknifeman/task в Claude Code"
} >&2
exit 2
