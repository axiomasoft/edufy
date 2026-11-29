# S00: Контракт исполнения задач, DAG, `write_scope` и квитанция доказательств

> **Применяется ко всем задачам:** `T01..T46`
> **Цель:** исключить любые сомнения исполнителя (Codex GPT 6.2) и свести работу единого ревьюера к проверке фактов.

## 1. Стандартный Front Matter файла задачи (`plan/core-ench/tasks/TXX-*.md`)

Каждый файл задачи начинается с YAML front matter строго следующей структуры:

```yaml
---
id: T03
slug: wire-contention-and-replay-phases
wave: 1
kind: source # contract | source | barrier | qualification
depends_on: [T01]
specs: [S00, S01]
audits: [WIRE, NEW]
evidence: plan/core-ench/evidence/T03.json
log_dir: storage/hybrid/modernization/T03
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---
```

> **Правило ростера:** поля `executor` и `reviewer` в карточке `TXX-*.md` обязаны совпадать с `plan/core-ench/execution.json` и `plan/core-ench/EXECUTION-ROSTER-AND-HYDROGEN-PROMPT.md` (строгий инвариант `executor != reviewer`). При возобновлении после обрыва сессии оркестратор читает `storage/hybrid/modernization/PROGRESS.md`, `plan/core-ench/evidence/T*.json` и `git worktree list`, чтобы продолжить строго с первой незавершённой задачи текущей волны без повторного прогона уже принятых (`DONE` + `APPROVED`) задач.

## 2. Формат квитанции доказательств (`plan/core-ench/evidence/TXX.json`)

Каждая задача обязана создать/обновить **только свой** файл `plan/core-ench/evidence/TXX.json`:

```json
{
  "schema_version": "edufy.plan-evidence.v1",
  "task_id": "T03",
  "slug": "wire-contention-and-replay-phases",
  "wave": 1,
  "status": "done",
  "base_commit": "6503d7ba675645364dd5475f927e4c42a0a94125",
  "completed_at": "2026-12-01T10:15:00Z",
  "modified_files": [
    "packages/wire/src/ErrorCode.php"
  ],
  "created_files": [
    "tools/tests/wire-command-contention.php"
  ],
  "canonical_metadata_deltas": [
    {
      "target_barrier": "T08",
      "kind": "contracts_export",
      "reason": "contracts/_shared/errors.json updated with command_in_progress",
      "commands": [
        "php tools/bin/contracts check"
      ]
    }
  ],
  "checks": [
    {
      "command": "php tools/tests/wire-command-contention.php",
      "exit_code": 0,
      "binding_mode": "live_pg",
      "log_path": "storage/hybrid/modernization/T03/wire-command-contention.log",
      "summary": "14 assertions passed; 409 command_in_progress < 25ms under lock barrier"
    }
  ],
  "reviewer_traps_verified": [
    {
      "trap": "Reader-first rollout of command_in_progress",
      "verified": true,
      "note": "ErrorCode::CommandInProgress parsed before server fast-fail toggle enabled"
    }
  ],
  "deviations": []
}
```

### Обязательные правила валидности `plan/core-ench/evidence/TXX.json`
1. `status` ∈ `["done", "blocked"]`. Статус `"done"` допустим **только** если все `checks[*].exit_code === 0`, и ни одна обязательная проверка не имеет пометки `skipped` или `not-run`.
2. `modified_files` ∪ `created_files` обязаны быть подмножеством `write_scope` задачи из `plan/core-ench/write-scopes.json`.
3. `canonical_metadata_deltas`: если задача в source-волне изменила миграции, `composer.json`, контракты, обработчики или метаданные, она **НЕ трогает** `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`, а записывает точный дельта-объект в `canonical_metadata_deltas` для следующей барьерной задачи (`T08`, `T17`, `T25`, `T33`, `T41`, `T45`).
4. Все живые логи запусков складываются в `storage/hybrid/modernization/TXX/` (никогда внутри `packages/`, `modules/` или `apps/`).

## 3. Спецификация валидатора `tools/bin/plan-check` (создаётся в `T01`)

`tools/bin/plan-check` — лёгкий автономный PHP CLI (без бута Laravel и без БД), поддерживающий:

```bash
php tools/bin/plan-check --all                                            # Полная проверка DAG, scopes, GEN-изоляции, ссылок и front matter
php tools/bin/plan-check --verify-diff T03 [--base=<sha>] [--files=<csv>] # Сверка изменённых файлов задачи с write_scope T03
php tools/bin/plan-check --verify-evidence T03                            # Валидация схемы и инвариантов plan/core-ench/evidence/T03.json
```

### Обязательное правило базовой линии (Baseline / Worktree) для `--verify-diff`
- **Перед запуском `T01` (и далее перед каждой волной):** зафиксировать `plan/core-ench/` отдельным baseline-коммитом (либо выполнять каждую задачу в чистом `git worktree` от её `base_commit`).
- Если задача выполняется в рабочем дереве с заранее существовавшими untracked-файлами (например, `tmp/`, `GEMINI_DEEP_RESEARCH_BRIEF.md`), `--verify-diff <TASK_ID>` принимает `--base=<sha>` (сравнивая `git diff --name-only <base>` + новые untracked относительно снимка `--baseline-untracked=<file>`) либо явный `--files=<csv>` (используется в CI и unit-тестах), а runtime-логи `storage/hybrid/modernization/<TASK_ID>/**` всегда исключаются из нарушений.

### Инварианты, которые `plan-check --all` обязан проверять (fail-closed, exit 1)
1. **DAG и волны:** каждая задача из `plan/core-ench/execution.json` имеет `plan/core-ench/tasks/<ID>-<slug>.md`, `depends_on` ссылается только на существующие ID из **строго более ранней** волны (`dep.wave < task.wave`), граф ацикличен.
2. **Непересечение `write_scope` внутри волны:** для каждой волны `W` все нормализованные пути (`modify ∪ create ∪ {evidence}`) всех задач волны `W` попарно дизъюнктны (проверяется после `realpath`-подобной нормализации `./`, `//`, `..`).
3. **Защита `GEN`-барьера:** ни одна `source`-задача не содержит в `write_scope` ни одного пути из `plan/core-ench/inventory/generated-files.json` (122 пути, включая 14 канонических `architecture/generated/ast-facts/<service>.json`).
4. **Ссылки на спецификации:** каждый элемент `specs[]` задачи соответствует реально существующему файлу `plan/core-ench/specs/SXX-*.md`.
5. **Отсутствие запрещённых расплывчатых формулировок в декларациях scope (`## 3.`):** строго внутри секции `## 3.` каждого файла `plan/core-ench/tasks/TXX-*.md` (в декларациях `modify`, `create`, `evidence`, `read_scope`) запрещены точные маркеры `"и связанные файлы"`, `"обновить тесты при необходимости"`, `"etc."` и wildcard-символы (`*`, `?`, `[`) в путях файлов. Проверка ограничена секцией `## 3.`, чтобы описания самих правил в других секциях (например, в `T01` §4) не вызывали ложного самосрабатывания.

### Пример проверки коллизий и `git diff` в `tools/bin/plan-check`

```php
<?php

declare(strict_types=1);

function normalizePlanPath(string $path): string
{
    $path = str_replace('\\', '/', trim($path));
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            throw new RuntimeException("Path traversal forbidden in plan write_scope: {$path}");
        }
        $parts[] = $part;
    }

    return implode('/', $parts);
}

/** @param list<string> $changedFiles */
function assertDiffWithinScope(string $taskId, array $changedFiles, array $writeScopes, array $genFiles): void
{
    $scope = $writeScopes['scopes'][$taskId] ?? throw new RuntimeException("Unknown task {$taskId}");
    $allowed = array_merge($scope['modify'], $scope['create'], [$scope['evidence']]);
    if ($scope['uses_gen_set'] === true) {
        $allowed = array_merge($allowed, $genFiles);
    }
    $allowedSet = array_flip(array_map('normalizePlanPath', $allowed));

    $violations = [];
    foreach ($changedFiles as $file) {
        $norm = normalizePlanPath($file);
        if (! isset($allowedSet[$norm])) {
            $violations[] = $norm;
        }
    }
    if ($violations !== []) {
        throw new RuntimeException("Write-scope violation for {$taskId}:\n - " . implode("\n - ", $violations));
    }
}
```

## 4. Правила барьерных задач (`T08`, `T17`, `T25`, `T33`, `T41`, `T45`)

Барьерная задача имеет право:
1. Прочитать все `plan/core-ench/evidence/TXX.json` предшествующей волны и убедиться, что у каждой задачи `status === "done"`.
2. Выполнить все накопленные генераторы (`tools/bin/workspace manifest --write`, `tools/bin/compose-prod --write [--files]`, `scripts/build-agent-docs.sh`, обновление `apps/*/composer.lock`, если менялись `composer.json`).
3. Прогнать `php tools/bin/workspace check`, `php tools/bin/contracts check` и affected scoped suites.
4. **Запрещено** в барьерной задаче «тихо чинить» баги бизнес-кода за пределами `GEN` — при обнаружении дефекта барьер фиксирует `status: "blocked"` с указанием задачи-владельца.

## 5. Антипаттерны, за которые ревьюер отклоняет задачу

- Изменение файла вне `write_scope` (включая «попутный рефакторинг» или запуск `workspace manifest --write` в source-волне).
- Запуск `php artisan test` из корня репозитория (корневого `artisan` не существует; использовать `tools/bin/suite` или `php tools/bin/test`).
- Запись `skipped` / `incomplete` теста как зелёного в `plan/core-ench/evidence/TXX.json`.
- Сброс или откат несвязанных правок в рабочем дереве.
