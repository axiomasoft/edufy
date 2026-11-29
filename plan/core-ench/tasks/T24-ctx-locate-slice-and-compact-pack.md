---
id: T24
slug: ctx-locate-slice-and-compact-pack
wave: 5
kind: source
depends_on: [T17]
specs: [S00, S15]
audits: [CTX]
evidence: plan/core-ench/evidence/T24.json
log_dir: storage/hybrid/modernization/T24
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T24: Плоский 4-уровневый CLI `tools/bin/ctx` (`locate`/`slice`), `context-pack --compact` и перевод `capabilities` на `ast-facts`

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` инструменты контекста и анализа графа вызовов для агентов имеют три системных ограничения:

1. **Отсутствие быстрого 4-уровневого прогрессивного контекста (L1 `locate`, L2 `slice`):**
   - `tools/bin/context-pack` (`L1-119`) всегда генерирует 9 полных файлов (68–140 КБ), не поддерживает `--compact` и не умеет быстро находить владельца таблицы (`jrn_marks`), Wire-операции (`ai.runs.decide`), события или PHP-символа без полного сканирования репозитория.
2. **Regex-парсер в `tools/bin/capabilities` вместо точного AST-графа:**
   - `tools/bin/capabilities:81-268` строит статический граф вызовов регулярными выражениями по исходникам `modules/<service>/<Module>/src`, что даёт ложные пропуски на наследовании, container-bindings и композиции портов, и не проверяет свежесть/полноту `architecture/generated/ast-facts/<service>.json` перед мутацией `--enable`.
3. **Смешивание уровней доказательств (Evidence Tiers):**
   - Текущие карточки модулей и отчёты не различают, является ли порт/операция просто объявленной в каталоге (`declared_in_catalog`), привязанной к Unavailable-заглушке (`bound_unavailable`), привязанной к live-адаптеру (`bound_live`), проверенной с дублем (`tested_with_double`) или подтверждённой в живом контуре (`verified_in_live_env`).

**Цель задачи:** создать общую read-only библиотеку `tools/bin/lib/context-view.php` (0 бута Laravel, 0 вызовов PHPStan, 0 подключений к PostgreSQL, `< 150 ms`) и плоский CLI `tools/bin/ctx` (`locate` L1, `slice` L2 с 5 строгими `evidence_tier`), добавить флаг `--compact` в `tools/bin/context-pack`, перевести `tools/bin/capabilities` на `architecture/generated/ast-facts/<service>.json` с fail-closed проверкой свежести/полноты для `--enable`, и закрепить всё тестами `tools/tests/ctx.php`, `tools/tests/workspace-context.php`, `tools/tests/static-arch/CapabilityPathTest.php`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Задача `T07` (Wave 1) и барьер `T08` завершены: `architecture/manifests/data-ownership.json` нормализован (`0` путей `Modules/`), `resolveModuleOwnedTables()` включён, `jrn_marks` присутствует в `architecture/generated/modules/Journal.json`.
- Задача `T14` (Wave 3) и барьер `T17` завершены: `tools/bin/lib/ast-facts.php` и первичные `architecture/generated/ast-facts/<service>.json` (`edufy.ast-facts.v1`) сгенерированы и валидны.

### Обязательное чтение
1. `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §3, §5.
2. `plan/core-ench/specs/S15-agent-context.md` — §2 (`§2.1` 4 уровня L0–L3 и `context-view.php`, `§2.2` L1 `ctx locate`, `§2.3` L2 `ctx slice` и 5 уровней `evidence_tier`, `§2.4` `context-pack --compact` и перевод `tools/bin/capabilities` на `ast-facts`), §5 (чеклист ловушек ревьюера).
3. `plan/core-ench/specs/S14-ast-facts.md` — структура `edufy.ast-facts.v1` и API `tools/bin/lib/ast-facts.php` (включая `astFactsFreshness()`, `coverage.status`, `wire_handlers`, `container_bindings`, `eloquent_tables`, `call_edges`, `capability_uses`).
4. `plan/core-ench/decisions.md` — решение `D10` (PHPStan AST Facts и прогрессивный контекст L0–L3).
5. Обязательный файл `read_scope`:
   - `tools/bin/lib/ast-facts.php`

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`)
- `tools/bin/context-pack`
- `tools/bin/capabilities`
- `tools/bin/workspace`
- `tools/bin/lib/workspace.php`
- `tools/tests/workspace-context.php`
- `tools/tests/static-arch/CapabilityPathTest.php`

### Разрешено создавать (`create`)
- `tools/bin/ctx`
- `tools/bin/lib/context-view.php`
- `tools/tests/ctx.php`

### Файл квитанции доказательств (`evidence`)
- `plan/core-ench/evidence/T24.json`

### Только для чтения (`read_scope`)
- `tools/bin/lib/ast-facts.php`

### Не трогать / Out-of-Scope
- **НЕ изменять** `tools/bin/lib/ast-facts.php` и `tools/phpstan/` (завершено в `T14`, `ast-facts.php` находится в `read_scope`).
- **НЕ изменять** `tools/bin/impact` и `tools/bin/lib/impact-shadow.php` (относятся к `T32`, Wave 7).
- **НЕ изменять** `.ai/guidelines/agent-entrypoint.md`, `.claude/`, `tools/bin/docs-check` (относятся к `T39`, Wave 9).
- **НЕ изменять** ни один файл из `plan/core-ench/inventory/generated-files.json` и не запускать `workspace manifest --write` в source-волне.

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать общую библиотеку `tools/bin/lib/context-view.php`
Реализовать чистый автономный PHP-модуль (подключающий `tools/bin/lib/workspace.php` и `tools/bin/lib/ast-facts.php`, строго **без** бута Laravel, **без** запуска PHPStan, **без** подключения к PostgreSQL):
1. **Загрузка JSON-источников:**
   - `architecture/generated/ast-facts/<service>.json` (через `tools/bin/lib/ast-facts.php`, включая расчёт `freshness`);
   - `architecture/generated/modules/<Module>.json`;
   - `architecture/generated/dependencies.json`;
   - `architecture/manifests/data-ownership.json`, `architecture/manifests/capabilities.json`, `architecture/manifests/modules.json`;
   - `contracts/<owner>/http/v1/operations.json`, `apps/<service>/service.json`, `tools/tests/release-acceptance.json` (для определения `tested_with_double` / `verified_in_live_env`).
2. **Функция `ctxLocate(string $root, string $query): array` (L1, схема `edufy.ctx-locate.v1`):**
   - Ищет точные (приоритет выше) и префиксные совпадения одновременно по 5 категориям:
     1) таблицы (`data-ownership.json` → `kind: 'table'`, с владельцем `service`/`module`/`schema`, моделью из `ast-facts` `eloquent_tables`, миграцией, `next_command: 'php tools/bin/ctx slice <Module>'`);
     2) Wire-операции (`contracts/*/http/v1/operations.json` + `ast-facts` `wire_handlers` → `kind: 'wire_operation'`, с `handler`, `file`, `line`, `consumers`, `next_command: 'php tools/bin/ctx slice <op>'`);
     3) события (`apps/*/service.json` `provides.events` / `consumes.events` → `kind: 'event'`);
     4) PHP-символы/классы (`ast-facts` `wire_handlers`, `container_bindings`, `eloquent_tables`, `call_edges`, `capability_uses` → `kind: 'symbol'`);
     5) модули и сервисы (`modules.json`, `service.json` → `kind: 'module'` / `'service'`).
   - Включает блок `freshness: { status: 'fresh'|'stale'|'missing', stale_services: [...] }`.
   - Ограничивает текстовый вывод до компактного бюджета L1 (`1–2.5 КБ`, top-N релевантных хитов с явным `next` шагом).
3. **Функция `ctxSlice(string $root, string $target): array` (L2, схема `edufy.ctx-slice.v1`):**
   - Поддерживает три вида целей: `wire_operation` (например `ai.runs.decide`), `module` (например `Journal`, `AiCore`), и `scenario` (например id из `release-acceptance.json` или `service:Module`).
   - Для каждого порта, handler-привязки и capability вычисляет **ровно один из 5 строгих `evidence_tier`** (`S15` §2.3):
     - `declared_in_catalog`
     - `bound_unavailable`
     - `bound_live`
     - `tested_with_double`
     - `verified_in_live_env`
   - Включает поля строго по `S15` §2.3: `schema_version`, `target`, `target_kind`, `service`, `module`, `contract` (для операции), `entrypoints`, `commit_boundaries`, `ports`, `tables` (`explicit` + `manifest_slice`), `capabilities`, `coverage` (`status`, `freshness`, `gaps`), `tests` (`scoped_command`, `consumer_commands`), `files_to_read_l3`.
   - Контролирует размер L2-среза (целевой бюджет `5–12 КБ` за счёт компактных ссылок `path:start-end` вместо дампов исходного кода).
4. **Функции форматирования:**
   - `formatCtxLocateText(array $doc): string`
   - `formatCtxSliceText(array $doc): string`
   - `renderCompactSummaryMarkdown(array $slice): string` (бюджет `≤ 4 КБ`, для `context-pack --compact`).

### Шаг 2. Создать плоский CLI `tools/bin/ctx` (chmod `+x`)
Поддерживаемые команды (плоский интерфейс без глубокой иерархии подкоманд):
- `php tools/bin/ctx locate <query> [--json]`
- `php tools/bin/ctx slice <target> [--json]`
- `php tools/bin/ctx --help`

Поведение:
- При отсутствии совпадений в `locate`: exit `1` (в `--json` режиме печатает валидный JSON с `"hits": []`).
- При неизвестной цели в `slice`: exit `1` с понятным сообщением в STDERR.
- Время ответа на прогретой файловой системе `< 150 ms` (ни одного запуска `artisan`, Composer или PHPStan).

### Шаг 3. Добавить `--compact` в `tools/bin/context-pack`
В `tools/bin/context-pack`:
1. Разрешить опцию `compact` в `array_diff(array_keys($options), ['task', 'out', 'compact'])` (`L25`) — булев флаг без значения (сохранив валидацию строковых `--task` и `--out`).
2. **Без `--compact`:** поведение полностью сохраняется (пишет все 9 файлов в `.context/<task|Module>/`, включая исправленный `owned-tables.json` из `T07`).
3. **С `--compact`:** вызывает `ctxSlice($root, $module)` из `tools/bin/lib/context-view.php` и записывает в целевой каталог **только два компактных файла**:
   - `slice.json` (`≤ 12 КБ` для типового модуля, валидный `edufy.ctx-slice.v1`);
   - `summary.md` (`≤ 4 КБ`, читаемая сводка: владелец, entrypoints, порты с `evidence_tier`, owned tables, команды `tools/bin/suite`, `files_to_read_l3`).
4. Обновить справку `--help` в `tools/bin/context-pack` и при необходимости ссылки в `tools/bin/workspace` / `tools/bin/lib/workspace.php` (например проверка свежести `ast-facts` или вспомогательные хелперы без ломки существующих команд `workspace`).

### Шаг 4. Перевести `tools/bin/capabilities` на `ast-facts` (fail-closed для `--enable`)
В `tools/bin/capabilities`:
1. Подключить `tools/bin/lib/ast-facts.php`.
2. Перевести `capabilities path <service> <Class::method|operation-id> [--enable --reason=<text>] [--json]` на чтение `architecture/generated/ast-facts/<service>.json`:
   - Начальная точка:
     - если `<target>` — `operation-id` (содержит `.`): резолвить стартовый `Class::method` из `ast-facts['wire_handlers']` (handler / authorizer / revalidator / preparer);
     - если `<target>` — `Class::method`: резолвить FQCN в графе `ast-facts['call_edges']` / `capability_uses`.
   - Обход графа (BFS/DFS по `ast-facts['call_edges']`, с раскрытием интерфейсов через `ast-facts['container_bindings']`, сбором `ast-facts['capability_uses']` и `ast-facts['eloquent_tables']` / `DB::table` доступов, и проверкой владения таблиц по `architecture/manifests/data-ownership.json` — отказ при касании чужой таблицы сохраняется!).
   - Сохранить поддержку `enable-from-log` (она делегирует в `path ... --enable`).
3. **Обязательный fail-closed gate для `--enable` (`S15` §2.4):**
   Перед выполнением мутации `--enable` проверить 3 условия:
   1) `architecture/generated/ast-facts/<service>.json` существует и валиден (`schema_version === 'edufy.ast-facts.v1'`);
   2) `astFactsFreshness($root, $service)['status'] === 'fresh'`;
   3) `coverage.status === 'complete'` и `coverage.gaps === []` (по сервису / достижимому подграфу).
   - Если хотя бы одно условие нарушено:
     - при `--enable`: немедленный отказ с **exit `1`** и сообщением в STDERR:
       `capabilities: refusing --enable because ast-facts/<service>.json is stale or incomplete; run tools/bin/isolation <service> --emit-ast-facts` (ни один файл `capabilities.json` не изменяется!).
     - в read-only режиме (`path` без `--enable`): вывести явное предупреждение `WARNING: ast-facts stale/incomplete` (в JSON-выводе также включить блок `freshness` / `coverage`), показать доступный отчёт.

### Шаг 5. Обновить `workspace-context.php`, `CapabilityPathTest.php` и создать `tools/tests/ctx.php`
1. Создать `tools/tests/ctx.php`:
   - Проверка `php tools/bin/ctx locate jrn_marks --json`: точный хит `table`, `owner_service === 'school'`, `owner_module === 'Journal'`, время выполнения `< 150 ms`.
   - Проверка `php tools/bin/ctx locate ai.runs.decide --json`: хит `wire_operation`, `owner_service === 'ai'`, `owner_module === 'AiCore'`, указан `handler` из `ast-facts`.
   - Проверка `php tools/bin/ctx slice ai.runs.decide --json`: схема `edufy.ctx-slice.v1`, все порты и capabilities имеют валидный `evidence_tier` из 5 допустимых значений (`bound_unavailable` для `Unavailable`-адаптеров, `bound_live` для live-адаптеров), размер JSON в разумном бюджете L2, время `< 150 ms`.
   - Проверка `php tools/bin/ctx slice Journal --json`: `jrn_marks` присутствует в `tables`, указаны `tests.scoped_command` и `files_to_read_l3`.
   - Проверка `php tools/bin/context-pack Journal --compact --out=<tmp>`: созданы только `slice.json` (≤ 12 КБ) и `summary.md` (≤ 4 КБ).
   - Проверка fail-closed `tools/bin/capabilities path ... --enable`: на временной копии/подмене `ast-facts` со `stale` хешем или `coverage.status = 'partial'` команда завершается с `exit 1` и не меняет `capabilities.json`.
2. Обновить `tools/tests/workspace-context.php`:
   - Добавить проверку `context-pack <Module> --compact` рядом с существующей проверкой полного `context-pack`.
3. Обновить `tools/tests/static-arch/CapabilityPathTest.php`:
   - Убедиться, что существующие проверки `capabilities path` проходят поверх `ast-facts`, и добавить проверку fail-closed отказа при `stale`/`partial` фактах.

### Шаг 6. Зафиксировать `canonical_metadata_deltas` для барьера `T25`
В `plan/core-ench/evidence/T24.json` записать:
```json
[
  {
    "target_barrier": "T25",
    "kind": "ctx_smoke_verification",
    "reason": "Added tools/bin/ctx, context-pack --compact, and ast-facts-backed tools/bin/capabilities",
    "commands": [
      "php tools/bin/ctx locate jrn_marks",
      "php tools/bin/ctx slice ai.runs.decide --json",
      "php tools/tests/ctx.php"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без изменений:**
  - Все проверки `tools/tests/ownership-context-coverage.php` из `T07` и `tools/tests/ast-facts.php` из `T14`.
  - Полная обратная совместимость `tools/bin/context-pack <Module>` (без `--compact`) по всем 9 генерируемым файлам.
- **Намеренно обновляются:**
  - `tools/tests/workspace-context.php` — расширяется проверкой `--compact`.
  - `tools/tests/static-arch/CapabilityPathTest.php` — переводится на верификацию `ast-facts`-backed `tools/bin/capabilities` и fail-closed отказа `--enable` на `stale`/`partial` фактах.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T24

# 1. Полный тест tools/bin/ctx, context-pack --compact и fail-closed capabilities
php tools/tests/ctx.php \
  2>&1 | tee storage/hybrid/modernization/T24/ctx.log

# 2. Тест контекста workspace
php tools/tests/workspace-context.php \
  2>&1 | tee storage/hybrid/modernization/T24/workspace-context.log

# 3. Тест CapabilityPathTest
php apps/school/vendor/bin/phpunit tools/tests/static-arch/CapabilityPathTest.php \
  2>&1 | tee storage/hybrid/modernization/T24/capability-path-test.log

# 4. Живые smoke-команды L1 и L2 с замером времени
time php tools/bin/ctx locate jrn_marks \
  2>&1 | tee storage/hybrid/modernization/T24/ctx-locate-jrn-marks.log
time php tools/bin/ctx slice ai.runs.decide --json \
  2>&1 | tee storage/hybrid/modernization/T24/ctx-slice-ai-runs-decide.log

# 5. Валидация write_scope и квитанции
php tools/bin/plan-check --verify-diff T24 \
  2>&1 | tee storage/hybrid/modernization/T24/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T24 \
  2>&1 | tee storage/hybrid/modernization/T24/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit_code === 0`.
- `ctx locate jrn_marks` и `ctx slice ai.runs.decide --json` выполняются `< 150 ms` без бута Laravel/PHPStan/PG.
- `context-pack Journal --compact` укладывается в бюджет (`slice.json <= 12 КБ`, `summary.md <= 4 КБ`).

## 7. Совместимость и безопасный откат

- **Совместимость:**
  - `tools/bin/ctx` — чисто аддитивный read-only инструмент; `tools/bin/context-pack` без `--compact` не меняет формат вывода.
  - `tools/bin/capabilities path` без `--enable` продолжает работать даже при `stale` фактах (с явным `WARNING`), а защитный отказ срабатывает только на мутирующем `--enable`.
- **Безопасный откат:**
  - Безопасный `git revert` коммита `T24` возвращает regex-парсер в `tools/bin/capabilities` и удаляет `tools/bin/ctx` без влияния на production runtime или БД.

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T24.json` заполнить `reviewer_traps_verified`:

1. **Ноль бута Laravel / PHPStan / PostgreSQL:** `tools/bin/ctx`, `tools/bin/lib/context-view.php` и `context-pack --compact` читают только JSON-файлы, время ответа `< 150 ms`.
2. **Точность `jrn_marks` в L1/L2:** `php tools/bin/ctx locate jrn_marks` однозначно возвращает `service=school`, `module=Journal`, модель `Journal\Domain\Models\Mark` и миграцию.
3. **Пять строгих `evidence_tier`:** каждый порт и capability в `ctx slice` имеет явный `evidence_tier` из `{declared_in_catalog, bound_unavailable, bound_live, tested_with_double, verified_in_live_env}` — `Unavailable`-адаптеры никогда не маркируются как `bound_live`.
4. **Бюджет размеров `--compact`:** `context-pack <Module> --compact` создаёт только `slice.json` (≤ 12 КБ) и `summary.md` (≤ 4 КБ), не ломая обычный режим без `--compact`.
5. **Fail-closed `capabilities path --enable`:** при `stale` или `partial` (`coverage.status !== 'complete'`) `ast-facts/<service>.json` команда `capabilities path ... --enable` выходит с кодом `1` и не модифицирует `capabilities.json` (доказано негативным тестом в `tools/tests/ctx.php`).
6. **`GEN`-изоляция соблюдена:** ни один файл из `plan/core-ench/inventory/generated-files.json` не изменён в `T24` (`plan-check --verify-diff T24` === `0`).
