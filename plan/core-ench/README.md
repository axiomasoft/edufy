# Edufy Core Hardening & Modernization Plan (`plan/core-ench/`)

> **Снимок базы:** `6503d7ba675645364dd5475f927e4c42a0a94125` (2026-11-29)
> **Соавторы архитектуры:** Antigravity + `gpt-6-astra` (`xhigh`), полная сверка обоих аудитов из `tmp/` по живому исходному коду
> **Целевые исполнители и оркестрация:** оркестратор **Gemini 4 Hydrogen Low** (или **Neon**); исполнители **`gpt-6.2-sol`** (31 задача) и **`gpt-6.2-astra`** (15 сложных задач); независимые ревьюеры **`gpt-6.2-astra`** / **`gemini-4-neon`** (`executor != reviewer`, Double Review на `T46`) — см. [`EXECUTION-ROSTER-AND-HYDROGEN-PROMPT.md`](EXECUTION-ROSTER-AND-HYDROGEN-PROMPT.md)
> **Стек:** PHP `~8.5.0`, Laravel `v13.35.0`, PostgreSQL `16` (+ `pgvector`), Redis `7`, Docker Compose, PHPStan `2.3.1` / Larastan `3.13.0`, Deptrac `3.0.0`, ShipMonk `1.8.4`, Opis JSON Schema `2.6.0`

## 1. Как устроена папка `plan/core-ench/`

```text
plan/core-ench/
  README.md                               # Эта точка входа для исполнителя и ревьюера
  EXECUTION-ROSTER-AND-HYDROGEN-PROMPT.md # Ростер 46 задач (sol/astra/neon), протокол worktree-параллелизма и /goal-промпт для Hydrogen
  decisions.md                            # Закрытые архитектурные решения (ADR) — исполнитель не спорит и не перепридумывает
  audit-map.md              # Сверка всех пунктов обоих аудитов tmp/ с реальным кодом (Confirmed / Hidden / False / Deferred)
  execution.json            # Единый машиночитаемый DAG всех 46 задач (волны 0..13, зависимости, specs, проверки)
  write-scopes.json         # Строгая матрица write_scope каждой задачи (0 пересечений файлов внутри одной волны)
  acceptance-matrix.md      # Сводная матрица приёмки, инъекций сбоев и замеров производительности (T44 + T46)
  inventory/                # Живые срезы репозитория 6503d7ba6
    baseline.json           # Версии стека, 14 сервисов, 21 модуль, ложные находки аудитов, trigger-gated отложенное
    hash-stores.json        # Все 14 миграций с wire/input/actor/request hash-хранилищами
    sql-functions.json      # Все 148 объявлений SQL-функций (вкл. SECURITY DEFINER и search_path)
    generated-files.json    # 122 точных GEN-пути для интеграционных барьеров, включая 14 файлов AST facts
    agent-drift.json        # Все 54 подтверждённых вхождения legacy-дрейфа в .claude/
  specs/                    # Библиотека переиспользуемых спецификаций с готовыми примерами кода/SQL/YAML/JSON
    S00-execution-contract.md
    S01-wire-command-lifecycle.md
    S02-versioned-jcs.md
    S03-deadlines-and-tracing.md
    S04-durable-local-effects.md
    S05-showcase-activation.md
    S06-delivery-and-intent-leases.md
    S07-postgres-security-and-budgets.md
    S08-tenant-rls-pilot.md
    S09-ai-consent-and-partitions.md
    S10-production-lifecycle.md
    S11-student-and-session-security.md
    S12-file-storage-and-recovery.md
    S13-module-boundaries-and-static-gates.md
    S14-ast-facts.md
    S15-agent-context.md
    S16-dev-evidence-and-supply-chain.md
    S17-chassis-scope-seams.md
    S18-qualification.md
  tasks/                    # 46 изолированных файлов задач (по одному на каждую задачу)
    T01-freeze-plan-contract.md
    ...
    T46-final-recovery-and-release-qualification.md
  evidence/                 # Квитанции выполнения задач (каждая задача пишет СТРОГО свой plan/core-ench/evidence/TXX.json)
```

## 2. Железные правила для Codex GPT 6.2 (Исполнителя)

1. **Читай строго по маршруту:** `plan/core-ench/specs/S00-execution-contract.md` → свой файл `plan/core-ench/tasks/TXX-*.md` → перечисленные в нём разделы `plan/core-ench/specs/S*.md` → файлы из `read_scope` задачи.
2. **Не нарушай `write_scope`:** ты имеешь право изменять/создавать/удалять **ТОЛЬКО** файлы из `write_scope` задачи (`plan/core-ench/write-scopes.json`) и свою квитанцию `plan/core-ench/evidence/TXX.json`.
3. **Не трогай `GEN`-файлы в source-волнах:** файлы из `plan/core-ench/inventory/generated-files.json` (`architecture/manifests/{modules,profiles}.json`, `architecture/generated/**`, `CONTEXT.md`, `apps/*/bootstrap/catalog/*.json`, `compose.prod*.yaml`, `AGENTS.md`, `CLAUDE.md`, `openapi.generated.json`, `asyncapi.generated.json`) обновляются **ТОЛЬКО** в интеграционных барьерах (`T08`, `T17`, `T25`, `T33`, `T41`, `T45`).
4. **Не переоткрывай закрытые решения:** все архитектурные развилки закрыты в `plan/core-ench/decisions.md`. Если ты нашёл противоречие с живым кодом — остановись, запиши `status: "blocked"` в `plan/core-ench/evidence/TXX.json` и укажи точный файл/строку.
5. **Никаких «и связанных файлов» и `artisan test` из корня:** все тесты запускаются через `tools/bin/suite`, `php tools/bin/test`, `php tools/tests/...` или `bash tools/tests/...`. Живые логи пиши в `storage/hybrid/modernization/TXX/` (вне пакетных деревьев).
6. **Обязательная квитанция доказательств:** задача считается выполненной ТОЛЬКО после создания валидного `plan/core-ench/evidence/TXX.json` со всеми выполненными командами, exit-кодами и пройденным чеклистом ловушек ревьюера.

При `uses_gen_set: true` разрешённые GEN-пути берутся из `inventory/generated-files.json`. Действующий инвентарь содержит 122 пути, из них 14 — файлы `architecture/generated/ast-facts/<service>.json`. В карточках `T08`, `T25`, `T33` и `T45` встречается устаревшее число 108.

## 3. Железные правила для Единого Ревьюера

1. Проверь `git diff --name-only` против `plan/core-ench/write-scopes.json` (`php tools/bin/plan-check --verify-diff TXX`). Любая запись вне `write_scope` — немедленный отказ.
2. Пройди по разделу **«Ловушки ревьюера»** внутри `plan/core-ench/tasks/TXX-*.md` пункт за пунктом.
3. Проверь, что все заявленные в `plan/core-ench/evidence/TXX.json` тесты и команды реально запускались и не содержат `skipped`/`not-run`, выдаваемых за `pass`.
4. При обнаружении мелких замечаний в пределах `write_scope` — исправь их в том же проходе, перезапусти scoped-проверки и обнови `plan/core-ench/evidence/TXX.json`.

## 4. Карта волн и DAG (46 задач, 14 волн)

```text
Wave 0  (Contract):     T01
                          ↓
Wave 1  (Foundations):  T02 | T03 | T04 | T05 | T06 | T07
                          ↓
Wave 2  (Barrier):      T08
                          ↓
Wave 3  (Recovery/AST): T09 | T10 | T11 | T12 | T13 | T14 | T15 | T16
                          ↓
Wave 4  (Barrier):      T17
                          ↓
Wave 5  (Protocols):    T18 | T19 | T20 | T21 | T22 | T23 | T24
                          ↓
Wave 6  (Barrier):      T25
                          ↓
Wave 7  (RLS/Dev/CI):   T26 | T27 | T28 | T29 | T30 | T31 | T32
                          ↓
Wave 8  (Barrier):      T33
                          ↓
Wave 9  (Prod/Supply):  T34 | T35 | T36 | T37 | T38 | T39 | T40
                          ↓
Wave 10 (Barrier):      T41
                          ↓
Wave 11 (Chassis/Perf): T42 | T43 | T44
                          ↓
Wave 12 (Barrier):      T45
                          ↓
Wave 13 (Qualify):      T46
```

**Гарантия изоляции:** внутри каждой параллельной волны (Waves 1, 3, 5, 7, 9, 11) множества `write_scope` всех задач **попарно не пересекаются** — их можно безопасно исполнять параллельно или в любом порядке внутри волны.
