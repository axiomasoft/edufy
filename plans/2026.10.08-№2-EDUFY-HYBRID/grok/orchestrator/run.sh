#!/usr/bin/env bash
# Оркестратор программы EDUFY-HYBRID: одна итерация = одна свежая сессия Grok CLI.
# Подробности — README.md рядом с этим файлом.
#
# Использование:
#   bash "plans/2026.10.08-№2-EDUFY-HYBRID/grok/orchestrator/run.sh" [флаги]
# Флаги:
#   --once            выполнить одну итерацию и выйти
#   --only <ID>       выполнить только итерацию <ID> (например, P0 или A2.4)
#   --max <N>         выполнить не более N итераций
#   --dry-run         показать, что будет запущено (команду и промпт), ничего не запуская
#   --status          показать таблицу статусов итераций и выйти
#   --force           (с --only) игнорировать проверки «уже выполнена/review не принят»
#   --ignore-decisions  не останавливаться на непустом decisions_needed
#   --no-retry        не делать повторную попытку при неудаче
#   -h, --help        справка
#
# Переменные окружения:
#   GROK_CMD      команда запуска Grok CLI (выполняется через `bash -c`). Доступны:
#                 $GROK_PROMPT (текст промпта), $GROK_PROMPT_FILE (файл с промптом),
#                 $GROK_ITERATION (ID), $GROK_REPO_ROOT (корень репозитория).
#                 ПО УМОЛЧАНИЮ — ПРЕДПОЛОЖЕНИЕ: grok -p "$GROK_PROMPT"
#                 Проверьте `grok --help` и при необходимости переопределите.
#   GROK_TIMEOUT  лимит одной сессии в секундах (0 = без лимита; нужен `timeout`).
#   GIT_REMOTE    имя remote (по умолчанию origin).
#   ORCH_LOG_DIR  каталог логов (по умолчанию storage/hybrid-orchestrator/logs — игнорируется Git).
set -Eeuo pipefail

EXPECTED_BRANCH="feat/edufy-hybrid-2026-10-08"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(git -C "$SCRIPT_DIR" rev-parse --show-toplevel)"
PLAN_DIR="$(cd "$SCRIPT_DIR/../.." && pwd)"
PLAN_REL="${PLAN_DIR#"$REPO_ROOT"/}"
HELPER=(python3 "$SCRIPT_DIR/next_iteration.py" --plan-dir "$PLAN_DIR" --plan-rel "$PLAN_REL")

# ПРЕДПОЛОЖЕНИЕ, а не проверенный факт: CLI принимает промпт флагом -p и работает
# неинтерактивно до завершения. Сверьте с `grok --help` и переопределите GROK_CMD,
# например: export GROK_CMD='grok --prompt "$GROK_PROMPT" --yes'
# shellcheck disable=SC2016  # переменные раскрываются позже, внутри bash -c
DEFAULT_GROK_CMD='grok -p "$GROK_PROMPT"'
GROK_CMD="${GROK_CMD:-$DEFAULT_GROK_CMD}"
GROK_TIMEOUT="${GROK_TIMEOUT:-0}"
GIT_REMOTE="${GIT_REMOTE:-origin}"
LOG_DIR="${ORCH_LOG_DIR:-$REPO_ROOT/storage/hybrid-orchestrator/logs}"

ONCE=0; ONLY=""; MAX=0; DRY_RUN=0; SHOW_STATUS=0; FORCE=0; IGNORE_DECISIONS=0; RETRY=1

usage() { sed -n '2,30p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; }

while [[ $# -gt 0 ]]; do
  case "$1" in
    --once) ONCE=1 ;;
    --only) ONLY="${2:?--only требует ID}"; shift ;;
    --max) MAX="${2:?--max требует число}"; shift ;;
    --dry-run) DRY_RUN=1 ;;
    --status) SHOW_STATUS=1 ;;
    --force) FORCE=1 ;;
    --ignore-decisions) IGNORE_DECISIONS=1 ;;
    --no-retry) RETRY=0 ;;
    -h|--help) usage; exit 0 ;;
    *) echo "Неизвестный аргумент: $1" >&2; usage >&2; exit 2 ;;
  esac
  shift
done
[[ "$MAX" =~ ^[0-9]+$ ]] || { echo "--max: нужно целое число" >&2; exit 2; }
[[ -n "$ONLY" || $ONCE -eq 1 ]] && MAX=1

ts() { date -u +%Y-%m-%dT%H:%M:%SZ; }
log() { local msg; msg="[$(ts)] $*"; echo "$msg"; [[ -d "$LOG_DIR" ]] && echo "$msg" >> "$LOG_DIR/orchestrator.log"; return 0; }
fail() { log "СТОП: $*"; exit 1; }
json_get() { python3 -c 'import json,sys; d=json.loads(sys.argv[1]); v=d
for k in sys.argv[2].split("."): v=(v or {}).get(k) if isinstance(v,dict) else None
print("" if v is None else (json.dumps(v,ensure_ascii=False) if isinstance(v,(dict,list)) else v))' "$1" "$2"; }

cd "$REPO_ROOT"
command -v python3 >/dev/null || { echo "Нужен python3" >&2; exit 2; }

if [[ $SHOW_STATUS -eq 1 ]]; then "${HELPER[@]}" table; exit 0; fi

mkdir -p "$LOG_DIR"
if git check-ignore -q "$LOG_DIR/orchestrator.log" 2>/dev/null || [[ "$LOG_DIR" != "$REPO_ROOT"/* ]]; then :; else
  fail "каталог логов $LOG_DIR не игнорируется Git — задайте ORCH_LOG_DIR вне репозитория или в игнорируемом пути"
fi

# Один оркестратор на checkout.
LOCK_FILE="$LOG_DIR/.lock"
if command -v flock >/dev/null; then
  exec 9>"$LOCK_FILE"
  flock -n 9 || fail "оркестратор уже запущен (lock $LOCK_FILE)"
fi

current_branch() { git rev-parse --abbrev-ref HEAD; }
tree_clean() { [[ -z "$(git status --porcelain --untracked-files=normal)" ]]; }

sync_repo() {
  local br; br="$(current_branch)"
  [[ "$br" == "$EXPECTED_BRANCH" ]] || fail "текущая ветка '$br', нужна '$EXPECTED_BRANCH' (git switch $EXPECTED_BRANCH)"
  if ! tree_clean; then
    git status --short | head -n 30
    fail "рабочее дерево не чистое — закоммитьте/уберите изменения (оркестратор их не трогает)"
  fi
  git fetch --quiet "$GIT_REMOTE" "$EXPECTED_BRANCH" || fail "git fetch $GIT_REMOTE $EXPECTED_BRANCH не удался"
  git pull --ff-only --quiet "$GIT_REMOTE" "$EXPECTED_BRANCH" || fail "git pull --ff-only не удался (ветки разошлись?) — разберитесь вручную, без force"
}

remote_matches() {
  git fetch --quiet "$GIT_REMOTE" "$EXPECTED_BRANCH" || return 1
  [[ "$(git rev-parse HEAD)" == "$(git rev-parse "$GIT_REMOTE/$EXPECTED_BRANCH")" ]]
}

run_grok() { # $1=id $2=prompt_file $3=log_file
  local id="$1" pfile="$2" lfile="$3" rc
  export GROK_PROMPT GROK_PROMPT_FILE="$pfile" GROK_ITERATION="$id" GROK_REPO_ROOT="$REPO_ROOT"
  GROK_PROMPT="$(cat "$pfile")"
  local -a runner=(bash -c "$GROK_CMD")
  if [[ "$GROK_TIMEOUT" != "0" ]] && command -v timeout >/dev/null; then
    runner=(timeout --foreground "$GROK_TIMEOUT" "${runner[@]}")
  fi
  # Вызывается в контексте `&&/||`, поэтому errexit здесь не срабатывает.
  "${runner[@]}" </dev/null 2>&1 | tee "$lfile"
  rc=${PIPESTATUS[0]}
  return "$rc"
}

verify_iteration() { # $1=id $2=before_state_json $3=base_sha ; печатает причины, код 0 = ок
  local id="$1" before="$2" base="$3" res ok reasons=()
  res="$("${HELPER[@]}" verify "$id" --before-json "$before")"
  ok="$(json_get "$res" ok)"
  if [[ "$ok" != "True" ]]; then
    while IFS= read -r r; do [[ -n "$r" ]] && reasons+=("$r"); done < <(python3 -c 'import json,sys; [print(x) for x in json.loads(sys.argv[1])["reasons"]]' "$res")
  fi
  [[ "$(git rev-parse HEAD)" != "$base" ]] || reasons+=("нет нового commit (HEAD = base $base)")
  tree_clean || reasons+=("рабочее дерево не чистое после сессии")
  [[ "$(current_branch)" == "$EXPECTED_BRANCH" ]] || reasons+=("сессия переключила ветку на $(current_branch)")
  if ! git cat-file -e "HEAD:$PLAN_REL/grok/results/$id.json" 2>/dev/null; then
    reasons+=("results/$id.json не закоммичен")
  fi
  remote_matches || reasons+=("локальный HEAD $(git rev-parse --short HEAD) != $GIT_REMOTE/$EXPECTED_BRANCH (push не выполнен/не сверен)")
  if [[ ${#reasons[@]} -gt 0 ]]; then printf '%s\n' "${reasons[@]}"; return 1; fi
  return 0
}

COUNT=0
while :; do
  if [[ $MAX -gt 0 && $COUNT -ge $MAX ]]; then log "Достигнут лимит итераций ($MAX)."; break; fi

  if [[ $DRY_RUN -eq 1 ]]; then
    [[ "$(current_branch)" == "$EXPECTED_BRANCH" ]] || log "ВНИМАНИЕ (dry-run): ветка $(current_branch), нужна $EXPECTED_BRANCH"
    tree_clean || log "ВНИМАНИЕ (dry-run): рабочее дерево не чистое"
  else
    sync_repo
  fi

  next_args=(next)
  [[ -n "$ONLY" ]] && next_args+=(--only "$ONLY")
  [[ $FORCE -eq 1 ]] && next_args+=(--force)
  [[ $IGNORE_DECISIONS -eq 1 ]] && next_args+=(--ignore-decisions)
  decision="$("${HELPER[@]}" "${next_args[@]}")" && hrc=0 || hrc=$?
  [[ $hrc -eq 0 ]] || fail "helper: $decision"
  action="$(json_get "$decision" action)"
  case "$action" in
    finished) log "Готово: $(json_get "$decision" reason)"; exit 0 ;;
    stop)
      kind="$(json_get "$decision" kind)"; id="$(json_get "$decision" id)"
      log "СТОП [$kind] $id: $(json_get "$decision" reason)"
      [[ "$kind" == "review_pending" ]] && log "Передайте результат Codex (grok/review.md). После 'accepted' в status.json запустите оркестратор снова."
      [[ $DRY_RUN -eq 1 ]] && exit 0
      exit 3 ;;
    run) ;;
    *) fail "неожиданный ответ helper: $decision" ;;
  esac

  id="$(json_get "$decision" id)"; mode="$(json_get "$decision" mode)"
  before="$(json_get "$decision" state)"
  stamp="$(date -u +%Y%m%dT%H%M%SZ)"
  attempt=1; retry_reason=""
  while :; do
    pfile="$LOG_DIR/${stamp}-${id}-attempt${attempt}.prompt.md"
    lfile="$LOG_DIR/${stamp}-${id}-attempt${attempt}.log"
    prompt_args=(prompt "$id" --mode "$mode")
    [[ -n "$retry_reason" ]] && prompt_args+=(--retry-reason "$retry_reason")
    "${HELPER[@]}" "${prompt_args[@]}" > "$pfile"

    if [[ $DRY_RUN -eq 1 ]]; then
      log "DRY-RUN: следующая итерация $id (mode=$mode, doc=$(json_get "$decision" doc), review-точка=$(json_get "$decision" gate))"
      echo "---- GROK_CMD (выполняется через bash -c) ----"; echo "$GROK_CMD"
      echo "---- PROMPT ($pfile) ----"; cat "$pfile"; echo "---- END ----"
      exit 0
    fi

    base="$(git rev-parse HEAD)"
    log "ЗАПУСК $id попытка $attempt (mode=$mode, base=${base:0:12}) лог: $lfile"
    run_grok "$id" "$pfile" "$lfile" && grc=0 || grc=$?
    log "Grok завершился с кодом $grc"
    problems="$(verify_iteration "$id" "$before" "$base")" && vrc=0 || vrc=$?
    if [[ $vrc -eq 0 ]]; then
      after="$("${HELPER[@]}" status "$id")"
      log "OK $id: статус $(json_get "$after" status), HEAD $(git rev-parse --short HEAD) = $GIT_REMOTE/$EXPECTED_BRANCH"
      [[ $grc -ne 0 ]] && log "ВНИМАНИЕ: код Grok $grc, но проверки результата прошли"
      break
    fi
    log "Проверка $id не прошла:"; while IFS= read -r p; do log "  - $p"; done <<< "$problems"
    if [[ $RETRY -eq 1 && $attempt -lt 2 ]]; then
      attempt=2
      retry_reason="$(tr '\n' ';' <<< "$problems")"
      # Повтор продолжает с текущего состояния (без reset); перед ним — только ff-синхронизация при чистом дереве.
      if tree_clean; then git pull --ff-only --quiet "$GIT_REMOTE" "$EXPECTED_BRANCH" || true; fi
      [[ "$("${HELPER[@]}" status "$id" | python3 -c 'import json,sys; print(json.load(sys.stdin)["status"])')" == "in_progress" ]] && mode="resume"
      log "Повторная попытка $id…"
      continue
    fi
    fail "итерация $id не завершена корректно после $attempt попыток. Логи: $LOG_DIR. Разберитесь и запустите снова (или --only $id)."
  done

  COUNT=$((COUNT + 1))
  after_status="$("${HELPER[@]}" status "$id" | python3 -c 'import json,sys; print(json.load(sys.stdin)["status"])')"
  if [[ "$after_status" == "blocked" ]]; then fail "$id завершилась со статусом blocked — см. grok/iteration.md и results/$id.json"; fi
done
