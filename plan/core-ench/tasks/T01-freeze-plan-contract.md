---
id: T01
slug: freeze-plan-contract
wave: 0
kind: contract
depends_on: []
specs: [S00]
audits: [TX, WIRE, OUT, DB, OPS, BOUND, CTX, FILES, DEV, CRM, NEW]
evidence: plan/core-ench/evidence/T01.json
log_dir: storage/hybrid/modernization/T01
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T01: Зафиксировать контракт плана, валидатор DAG/write-scope и инвентари

## 1. Цель и наблюдаемый дефект

В базовом снимке `6503d7ba675645364dd5475f927e4c42a0a94125` (2026-11-29) пакет модернизации `plan/core-ench/` содержит декларативные манифесты (`plan/core-ench/execution.json`, `plan/core-ench/write-scopes.json`, `plan/core-ench/decisions.md`, `plan/core-ench/audit-map.md`, `plan/core-ench/acceptance-matrix.md`, `plan/core-ench/README.md`), инвентари (`plan/core-ench/inventory/baseline.json`, `plan/core-ench/inventory/generated-files.json`, `plan/core-ench/inventory/hash-stores.json`, `plan/core-ench/inventory/sql-functions.json`, `plan/core-ench/inventory/agent-drift.json`), 19 спецификаций `plan/core-ench/specs/S00..S18` и 46 файлов задач `plan/core-ench/tasks/T01..T46`, но **отсутствует исполняемый fail-closed валидатор контракта плана**:

- нет CLI `tools/bin/plan-check`, который машинно проверяет ацикличность DAG, строгое упорядочивание волн (`dep.wave < task.wave`), дизъюнктность `write_scope` внутри каждой параллельной волны, изоляцию 122 `GEN`-файлов из `plan/core-ench/inventory/generated-files.json` от всех `source`-задач, соответствие YAML front matter и отсутствие запрещённых расплывчатых формулировок;
- нет автоматического режима `--verify-diff <TXX>` для ревьюера (сверка `git status --porcelain` / `git diff --name-only` с `plan/core-ench/write-scopes.json`) и `--verify-evidence <TXX>` для валидации схемы `plan/core-ench/evidence/TXX.json`;
- нет автоматического self-test `tools/tests/plan-check.php` с негативными фикстурами (коллизия `write_scope` в волне, цикл DAG, утечка `GEN`-файла в `source`-задачу, path traversal `..`, невалидная квитанция с `exit_code != 0` или `skipped` при `status: "done"`).

Цель `T01` — заморозить контракт `plan/core-ench/` и ввести fail-closed валидатор `tools/bin/plan-check` + набор тестов `tools/tests/plan-check.php`, чтобы ни одна последующая задача `T02..T46` не могла стартовать или закрыться без машинной проверки `write_scope` и квитанции доказательств.

## 2. Предусловия и обязательное чтение

Предусловия: `depends_on: []` (волна `0`, стартовая задача).

Обязательно прочитать перед началом правок:
1. `plan/core-ench/specs/S00-execution-contract.md`:
   - `§1` — стандартный YAML front matter файла задачи (`L6-22`);
   - `§2` — формат и правила валидности квитанции `plan/core-ench/evidence/TXX.json` (`L24-78`);
   - `§3` — спецификация CLI `tools/bin/plan-check`, 5 обязательных инвариантов и эталонная функция `normalizePlanPath()` / `assertDiffWithinScope()` (`L79-141`);
   - `§4` — правила барьерных задач (`L143-149`);
   - `§5` — антипаттерны ревьюера (`L151-156`).
2. `read_scope` задачи (из `plan/core-ench/write-scopes.json`):
   - `plan/core-ench/inventory/baseline.json`
   - `plan/core-ench/inventory/generated-files.json`
3. Существующие контракты плана (для сверки консистентности):
   - `plan/core-ench/README.md`
   - `plan/core-ench/decisions.md`
   - `plan/core-ench/audit-map.md`
   - `plan/core-ench/execution.json`
   - `plan/core-ench/write-scopes.json`
   - `plan/core-ench/acceptance-matrix.md`

## 3. Строгий `write_scope` и границы

Точные пути из `plan/core-ench/write-scopes.json` (`uses_gen_set: false`):

- **`modify`:**
  - `plan/core-ench/README.md`
  - `plan/core-ench/decisions.md`
  - `plan/core-ench/audit-map.md`
  - `plan/core-ench/execution.json`
  - `plan/core-ench/write-scopes.json`
  - `plan/core-ench/acceptance-matrix.md`
- **`create`:**
  - `tools/bin/plan-check`
  - `tools/tests/plan-check.php`
- **`evidence`:**
  - `plan/core-ench/evidence/T01.json`
- **`read_scope`:**
  - `plan/core-ench/inventory/baseline.json`
  - `plan/core-ench/inventory/generated-files.json`

### Не трогать / Out-of-Scope
- Ни один из 122 `GEN`-файлов из `plan/core-ench/inventory/generated-files.json` (включая `AGENTS.md`, `CLAUDE.md`, `architecture/manifests/modules.json`, `compose.prod.yaml`, 14 `architecture/generated/ast-facts/<service>.json`).
- Ни один файл в `apps/`, `modules/`, `packages/`, `contracts/`, `docker/`.
- Ни один из инвентарей в `plan/core-ench/inventory/` (`baseline.json`, `generated-files.json`, `hash-stores.json`, `sql-functions.json`, `agent-drift.json`) — они в режиме read-only.
- Ни один файл в `plan/core-ench/specs/` и `plan/core-ench/tasks/` (если обнаружено противоречие в `plan/core-ench/tasks/` или `plan/core-ench/specs/` — зафиксировать и не редактировать чужие файлы вне `write_scope`, при блокировке отразить в `plan/core-ench/evidence/T01.json`).
- Существующие скрипты в `tools/bin/` (кроме создаваемого `tools/bin/plan-check`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Провести ревизию целостности 6 управляющих документов `plan/core-ench/`
Проверить синхронность `plan/core-ench/execution.json`, `plan/core-ench/write-scopes.json`, `plan/core-ench/README.md`, `plan/core-ench/decisions.md`, `plan/core-ench/audit-map.md`, `plan/core-ench/acceptance-matrix.md` относительно `plan/core-ench/inventory/baseline.json` и `plan/core-ench/inventory/generated-files.json`:
1. В `plan/core-ench/execution.json`: `total_tasks === 46`, `total_waves === 14`, все `tasks[*].id` (`T01..T46`) уникальны, каждый `tasks[*].file` существует, каждый `tasks[*].evidence_file === "plan/core-ench/evidence/<ID>.json"`.
2. В `plan/core-ench/write-scopes.json`: ключи `scopes` в точности совпадают с `T01..T46`, `gen_inventory === "plan/core-ench/inventory/generated-files.json"`, `uses_gen_set === true` выставлено строго у 6 барьерных задач (`T08`, `T17`, `T25`, `T33`, `T41`, `T45`).
3. Если обнаружены мелкие несоответствия ссылок/метаданных внутри перечисленных 6 файлов `modify` — исправить их точечно, не меняя архитектурных решений `D01..D11` и не ослабляя `write_scope`. Если расхождений нет — не вносить косметических правок ради самого диффа.

### Шаг 2. Создать автономный PHP CLI `tools/bin/plan-check` (executable `chmod +x`)
Скрипт обязан начинаться с `#!/usr/bin/env php`, `declare(strict_types=1);`, работать **без бута Laravel, без Composer autoloader и без подключения к PostgreSQL/Redis**.

Поддерживаемые режимы запуска и коды возврата (`0` = pass, `1` = fail-closed violation, `64` = неверные аргументы CLI):
1. `php tools/bin/plan-check --all [--root=<path>]`:
   - Загружает `<root>/plan/core-ench/execution.json`, `<root>/plan/core-ench/write-scopes.json`, `<root>/plan/core-ench/inventory/generated-files.json`.
   - **Инвариант 1 (DAG и волны):**
     - `total_tasks === count(tasks)`, `total_waves === count(waves)`, каждая задача упомянута ровно в одной волне `waves[w].tasks` с совпадающим `wave`.
     - Каждый элемент `depends_on` существует в `tasks` и имеет строго меньший номер волны: `dep.wave < task.wave`.
     - Проверка отсутствия циклов (DFS/Kahn topological check).
     - Для каждой задачи существует файл `plan/core-ench/tasks/<ID>-<slug>.md` и совпадает с `task.file`.
   - **Инвариант 2 (YAML Front Matter задач):**
     - Каждый файл `plan/core-ench/tasks/TXX-*.md` начинается с `---\n...\n---\n`.
     - Распарсить обязательные поля: `id`, `slug`, `wave`, `kind`, `depends_on`, `specs`, `audits`, `evidence`, `log_dir`.
     - Сверить их 1-к-1 с `plan/core-ench/execution.json` (`id`, `slug`, `wave`, `kind`, `depends_on`, `specs`, `audits`, `evidence === evidence_file`, `log_dir === "storage/hybrid/modernization/<ID>"`).
   - **Инвариант 3 (Нормализация путей и дизъюнктность `write_scope` внутри волны):**
     - Реализовать `normalizePlanPath(string $path): string` строго по `S00` §3: заменять `\` на `/`, удалять пустые сегменты и `.`, при встрече `..` или ведущего `/` или `*`/`?`/`[` бросать `RuntimeException` (path traversal / wildcard запрещены!).
     - Для каждой волны `W` собрать нормализованные множества `modify ∪ create ∪ {evidence}` каждой задачи волны `W` и убедиться, что для любой пары различных задач `(A, B)` в волне `W` пересечение пусто (`array_intersect === []`).
   - **Инвариант 4 (Защита `GEN`-барьера):**
     - Загрузить и нормализовать все 122 пути из `plan/core-ench/inventory/generated-files.json` (включая 14 канонических `architecture/generated/ast-facts/<service>.json`).
     - Для каждой задачи с `kind === 'source'` или `uses_gen_set === false` проверить, что `(modify ∪ create)` не пересекается с `GEN`-множеством.
     - Дополнительно проверить, что `uses_gen_set === true` допустим **только** при `kind === 'barrier'`.
   - **Инвариант 5 (Ссылки на спецификации):**
     - Каждый ID из `task.specs` (формат `S00..S18`) сопоставляется с ровно одним существующим файлом `plan/core-ench/specs/<SID>-*.md`.
   - **Инвариант 6 (Запрещённые расплывчатые формулировки строго внутри секции `## 3.`):**
     - Для каждого файла задачи `plan/core-ench/tasks/T01..T46`:
       - Вырезать секцию `## 3.` (от заголовка `## 3.` до `## 4.`) и проверять запрещённые маркеры **строго внутри `## 3.`**, чтобы пояснительные тексты в других секциях (включая §4 самой `T01`) не давали ложного самосрабатывания!
       - Единый список запрещённых маркеров из `S00` §3 инвариант 5: `"и связанные файлы"`, `"обновить тесты при необходимости"`, `"etc."`, плюс любые wildcard-символы (`*`, `?`, `[`) в путях файлов деклараций `modify` / `create` / `evidence` / `read_scope`.
     - Проверить наличие всех 8 обязательных заголовков `## 1.` .. `## 8.` в каждом файле задачи.

2. `php tools/bin/plan-check --verify-diff <TASK_ID> [--root=<path>] [--base=<sha>] [--baseline-untracked=<file>] [--files=<csv>]`:
   - **Обязательное правило чистого baseline (`S00` §3):** перед запуском `T01` папка `plan/core-ench/` должна быть зафиксирована baseline-коммитом (либо каждая задача выполняется в изолированном `git worktree` от её `base_commit`). Для работы в грязном дереве с предсуществующими untracked-файлами (например, `tmp/`, `GEMINI_DEEP_RESEARCH_BRIEF.md`) передаётся `--baseline-untracked=<file>` — снимок исходных untracked-путей до старта задачи, чтобы валидатор проверял **только дельту текущей задачи**.
   - Определяет список изменённых/созданных/удалённых файлов задачи:
     - если передан `--files=<csv>` (удобно для unit-тестов и CI), разбирает CSV;
     - иначе запускает в `<root>` команды `git diff --name-only <base|HEAD>`, `git diff --cached --name-only` и `git ls-files --others --exclude-standard`, исключая runtime-логи внутри `storage/hybrid/modernization/<TASK_ID>/` и пути из `--baseline-untracked=<file>`.
   - Вызывает `assertDiffWithinScope($taskId, $changedFiles, $writeScopes, $genFiles)` строго по `S00` §3:
     - Разрешённое множество: `modify ∪ create ∪ {evidence}` (+ `GEN`, если `uses_gen_set === true`).
     - Любой файл вне разрешённого множества → печать точного списка нарушений в `STDERR` и `exit 1`.

3. `php tools/bin/plan-check --verify-evidence <TASK_ID> [--root=<path>]`:
   - Читает `<root>/plan/core-ench/evidence/<TASK_ID>.json` и валидирует схему `edufy.plan-evidence.v1` (`S00` §2):
     - `schema_version === "edufy.plan-evidence.v1"`;
     - `task_id === $taskId`, `slug` и `wave` совпадают с `plan/core-ench/execution.json`;
     - `status` ∈ `["done", "blocked"]`;
     - `base_commit` — 40-символьный hex SHA; `completed_at` — валидный ISO-8601 UTC timestamp;
     - `modified_files` и `created_files` — массивы нормализованных путей, каждый путь входит в разрешённый `write_scope` задачи (включая `GEN` только при `uses_gen_set === true`), при этом сам `plan/core-ench/evidence/<TASK_ID>.json` не обязан дублироваться в `created_files`, но если указан — допускается;
     - `canonical_metadata_deltas` — массив объектов `{target_barrier, kind, reason, commands}` (может быть пустым `[]`); каждый `target_barrier` обязан существовать в `plan/core-ench/execution.json` и иметь `kind === "barrier"` и `barrier.wave > task.wave`;
     - `checks` — непустой массив (для `status === "done"`), каждый элемент имеет `command`, `exit_code` (int), `binding_mode`, `log_path`, `summary`;
       - при `status === "done"`: у **каждого** элемента `exit_code === 0`, `log_path` начинается с `storage/hybrid/modernization/<TASK_ID>/` (никогда не внутри `packages/`, `modules/`, `apps/`), и в `summary` / `binding_mode` нет маркеров `skipped` / `not-run` / `incomplete`;
     - `reviewer_traps_verified` — непустой массив объектов `{trap: string, verified: bool, note: string}`; при `status === "done"` все `verified === true`;
     - `deviations` — массив строк/объектов (может быть `[]`).

### Шаг 3. Создать тестовый набор `tools/tests/plan-check.php`
Написать автономный PHP-тест `tools/tests/plan-check.php` (без Laravel/БД), который:
1. Запускает `php tools/bin/plan-check --all` на реальном корне репозитория и проверяет `exit 0`.
2. Создаёт изолированную временную директорию фикстур в `sys_get_temp_dir()` (с обязательной очисткой в `finally`) и проверяет **негативные сценарии** (каждый обязан вернуть `exit 1`):
   - **N1 (Коллизия `write_scope` в волне):** две задачи в волне 1 делят один путь (включая вариант `./foo/bar.php` vs `foo//bar.php`) → `exit 1`.
   - **N2 (Нарушение порядка волн / цикл DAG):** `depends_on` на задачу из той же или более поздней волны → `exit 1`.
   - **N3 (Утечка `GEN`-файла в `source`-задачу):** добавление `architecture/manifests/modules.json` или `AGENTS.md` в `modify` `source`-задачи → `exit 1`.
   - **N4 (Path traversal и wildcard):** путь `../etc/passwd` или `modules/school/*` в `write_scope` → `exit 1`.
   - **N5 (Запрещённая расплывчатая формулировка строго в `## 3.`):** добавление внутрь секции `## 3.` временного файла задачи маркера `"и связанные файлы"` или `"etc."` → `exit 1`; при этом упоминание правила вне секции `## 3.` (например, в `## 4.`) → **позитивный проход (`exit 0`)**, исключающий самосрабатывание `T01`.
   - **N6 (`--verify-diff` нарушение):** передача `--files=packages/wire/src/ErrorCode.php,apps/school/composer.json` для `T03` → `exit 1`; передача только разрешённых файлов → `exit 0`.
   - **N7 (`--verify-evidence` невалидная квитанция):** `status: "done"` с `exit_code: 1`, либо `summary: "skipped"`, либо `log_path: "packages/wire/test.log"`, либо `verified: false` в `reviewer_traps_verified`, либо путь вне `write_scope` → `exit 1`; валидная квитанция → `exit 0`.

### Шаг 4. Сформировать `plan/core-ench/evidence/T01.json`
После успешного прогона команд верификации создать `plan/core-ench/evidence/T01.json` по схеме `edufy.plan-evidence.v1` (`S00` §2), затем прогнать:
- `php tools/bin/plan-check --verify-evidence T01`
- `php tools/bin/plan-check --verify-diff T01`

`canonical_metadata_deltas` для `T01`: пустой массив `[]` (контрактная задача волны 0 не меняет код приложений/миграции/контракты сервисов и не требует регенерации `GEN`-файлов).

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняется без изменений:** все существующие скрипты в `tools/tests/` (ни один существующий тест не затрагивается).
- **Намеренно добавляется:** `tools/tests/plan-check.php` — новый регрессионный тест контракта плана.

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T01` и выполнить:

```bash
mkdir -p storage/hybrid/modernization/T01

php tools/bin/plan-check --all \
  2>&1 | tee storage/hybrid/modernization/T01/plan-check-all.log

php tools/tests/plan-check.php \
  2>&1 | tee storage/hybrid/modernization/T01/plan-check-tests.log

php tools/bin/plan-check --verify-evidence T01 \
  2>&1 | tee storage/hybrid/modernization/T01/verify-evidence.log

php tools/bin/plan-check --verify-diff T01 \
  2>&1 | tee storage/hybrid/modernization/T01/verify-diff.log
```

Ожидаемые результаты:
- Все 4 команды завершаются с `exit_code = 0`.
- `plan-check --all` подтверждает `46` задач, `14` волн, `0` коллизий `write_scope`, `0` утечек `GEN`, `100%` валидных ссылок `S00..S18` и front matter.
- `tools/tests/plan-check.php` проходит все позитивные и 7 негативных (`N1..N7`) проверок.
- Логи записаны строго в `storage/hybrid/modernization/T01/`.

## 7. Совместимость и безопасный откат

- `tools/bin/plan-check` и `tools/tests/plan-check.php` не влияют на runtime сервисов, БД, Docker-образы и существующие CI-гейты.
- Откат тривиален: `rm -f tools/bin/plan-check tools/tests/plan-check.php plan/core-ench/evidence/T01.json` и `git checkout -- plan/core-ench/README.md plan/core-ench/decisions.md plan/core-ench/audit-map.md plan/core-ench/execution.json plan/core-ench/write-scopes.json plan/core-ench/acceptance-matrix.md`.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `plan/core-ench/evidence/T01.json` (`reviewer_traps_verified`):

- [ ] `tools/bin/plan-check` работает автономно на чистом PHP CLI без бута Laravel и без БД (`chmod +x` установлен).
- [ ] Проверка коллизий `write_scope` выполняет нормализацию путей (`./`, `//`, `\`) и отклоняет `..` и wildcard `*`.
- [ ] Проверка `GEN`-изоляции загружает все 122 путей из `plan/core-ench/inventory/generated-files.json` и падает на любой попытке `source`-задачи включить `GEN`-файл.
- [ ] `--verify-evidence` отклоняет `status: "done"` при любом `exit_code !== 0`, при `skipped`/`not-run` в отчёте проверок, при `verified: false` в `reviewer_traps_verified` и при `log_path` вне `storage/hybrid/modernization/<ID>/`.
- [ ] Негативные тесты `N1..N7` в `tools/tests/plan-check.php` реально исполняют `tools/bin/plan-check` на временных фикстурах и очищают временные директории в `finally`.
- [ ] `php tools/bin/plan-check --verify-diff T01` подтверждает отсутствие правок вне `write_scope` `T01`.
