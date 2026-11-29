# S15: Граф владения таблицами, 4-уровневый Progressive Disclosure (`ctx`), узкий `impact` и `.claude/` Drift Gate

> **Применяется к задачам:** `T07`, `T24`, `T32`, `T39` (и барьеры `T08`, `T25`, `T33`, `T41`)
> **Реальные исходники (`6503d7ba6`):**
> - `tools/bin/lib/workspace.php:635-713` (`contextArtifacts`, строка `702` копирует только `$record['owns_tables']` из `modules.json`)
> - `architecture/manifests/data-ownership.json` (`1043` объекта, `1609` устаревших путей `Modules/...`, `jrn_marks` имеет `"owner_module": "Journal"`, `"owner_service": "school"`)
> - `architecture/manifests/modules.json` (`Journal` имеет `owns_prefixes: ["jrn_"]`, `owns_tables: ["lsn_assignments", "jrn_reporting_source_observations"]`, `not_owned: [...]`)
> - `tools/bin/context-pack:1-119`
> - `tools/bin/capabilities:1-324`
> - `tools/bin/impact:1-344` и `tools/bin/lib/impact-shadow.php:1-408`
> - `tools/bin/docs-check:1-289`
> - `.ai/guidelines/agent-entrypoint.md:1-28`
> - `plan/core-ench/inventory/agent-drift.json` (`54` drift-вхождения в `.claude/`)

---

## 1. Исправление владения таблицами и нормализация `data-ownership.json` (`T07`)

### 1.1. Корень дефекта `jrn_marks`
В `6503d7ba6` `tools/bin/lib/workspace.php:702` формирует `owns_tables` карточки модуля `architecture/generated/modules/<Module>.json` исключительно из ручного поля `$record['owns_tables']` в `architecture/manifests/modules.json`, полностью игнорируя авторитетный реестр `architecture/manifests/data-ownership.json` (`objects[]`, где `kind === "table"`).
В результате у `Journal` в `owned-tables.json` попадают только 2 таблицы (`lsn_assignments`, `jrn_reporting_source_observations`), а `jrn_marks` (и десятки других `jrn_*` таблиц, у которых в `data-ownership.json` явно указано `"owner_module": "Journal"`) отсутствуют!

### 1.2. Строгий алгоритм разрешения владельца таблицы (4 уровня приоритета)

В `tools/bin/lib/workspace.php` вводится единая детерминированная функция `resolveModuleOwnedTables(array $records, array $ownershipDoc): array`:

1. **Приоритет 1 (Авторитет): явный `owner_module` в `architecture/manifests/data-ownership.json`**
   - Для каждого объекта `$obj` из `$ownershipDoc['objects']`, где `($obj['kind'] ?? null) === 'table'`:
     - если `($obj['owner_service'] ?? null) === 'runtime'` или `($obj['technical_carrier'] ?? false) === true` → технический носитель, не приписывается бизнес-модулю;
     - если задан строковый `owner_module` → таблица `$obj['name']` принадлежит `$obj['owner_module']`.
     - Проверка согласованности: `$obj['owner_module']` обязан существовать в `$records`, а `$obj['owner_service']` обязан совпадать с `$record['service']`; если таблица указана в `$record['not_owned']` того же модуля — **hard error** (`RuntimeException`).
2. **Приоритет 2: явный `owns_tables` в `architecture/manifests/modules.json`**
   - Если таблица указана в `$record['owns_tables']` модуля `$M`:
     - если она уже приписана к другому модулю на Приоритете 1 (в `data-ownership.json`) → **hard error** (конфликт владения, молчаливое перетирание запрещено!);
     - если она заявлена в `owns_tables` двух разных модулей → **hard error**;
     - иначе таблица добавляется в итоговый список модуля `$M` с источником `"modules_manifest"`.
3. **Приоритет 3: `owns_prefixes` — ТОЛЬКО детектор расхождений (никогда не перетирает и не назначает молча!)**
   - Для каждой таблицы из `data-ownership.json`, чей `name` начинается с префикса из `$record['owns_prefixes']`:
     - если таблица принадлежит другому модулю на Приоритете 1/2 И НЕ перечислена в `$record['not_owned']` → регистрируется warning/discrepancy (`prefix_owner_mismatch`), но владелец с Приоритета 1/2 **НЕ изменяется**;
     - если у таблицы в `data-ownership.json` вообще `owner_module === null` (и она не `runtime`/`technical_carrier`), но совпадает с `owns_prefixes` → **hard error** (`unowned_table_matching_prefix: require explicit owner_module in data-ownership.json`).
4. **Приоритет 4: неоднозначность = жёсткая ошибка (`fail-closed`)**
   - Любая не-runtime таблица в `data-ownership.json` с `kind === 'table'` и отсутствующим/неизвестным `owner_module`, либо с двумя претендентами на владение → `throw new RuntimeException(...)`, что роняет `tools/bin/workspace check` и `workspace manifest --write`.

```php
// tools/bin/lib/workspace.php
/**
 * @param  list<array<string, mixed>>  $records
 * @param  array<string, mixed>  $ownershipDoc
 * @return array<string, list<string>> module => sorted unique owned table names
 */
function resolveModuleOwnedTables(array $records, array $ownershipDoc): array
{
    $byModule = [];
    $moduleService = [];
    $notOwned = [];
    foreach ($records as $record) {
        $name = (string) $record['name'];
        $byModule[$name] = [];
        $moduleService[$name] = (string) $record['service'];
        $notOwned[$name] = array_flip(array_map('strval', $record['not_owned'] ?? []));
    }

    $assigned = []; // table => ['module' => string, 'source' => string]

    // Priority 1: explicit owner_module in data-ownership.json
    foreach ($ownershipDoc['objects'] ?? [] as $obj) {
        if (($obj['kind'] ?? null) !== 'table') {
            continue;
        }
        $table = (string) ($obj['name'] ?? '');
        if ($table === '') {
            throw new \RuntimeException('ownership: table object without name');
        }
        if (($obj['owner_service'] ?? null) === 'runtime' || ($obj['technical_carrier'] ?? false) === true) {
            continue;
        }
        $ownerModule = $obj['owner_module'] ?? null;
        if (! is_string($ownerModule) || $ownerModule === '' || ! isset($byModule[$ownerModule])) {
            throw new \RuntimeException("ownership: table {$table} has missing or unknown owner_module " . json_encode($ownerModule));
        }
        if (($obj['owner_service'] ?? null) !== $moduleService[$ownerModule]) {
            throw new \RuntimeException("ownership: table {$table} owner_service mismatch for module {$ownerModule}");
        }
        if (isset($notOwned[$ownerModule][$table])) {
            throw new \RuntimeException("ownership: table {$table} is both owner_module={$ownerModule} and in not_owned");
        }
        if (isset($assigned[$table]) && $assigned[$table]['module'] !== $ownerModule) {
            throw new \RuntimeException("ownership: ambiguous table {$table} claimed by {$assigned[$table]['module']} and {$ownerModule}");
        }
        $assigned[$table] = ['module' => $ownerModule, 'source' => 'data-ownership'];
    }

    // Priority 2: explicit owns_tables in modules.json
    foreach ($records as $record) {
        $module = (string) $record['name'];
        foreach ($record['owns_tables'] ?? [] as $table) {
            $table = (string) $table;
            if (isset($assigned[$table])) {
                if ($assigned[$table]['module'] !== $module) {
                    throw new \RuntimeException("ownership: modules.json owns_tables conflict on {$table}: {$module} vs {$assigned[$table]['module']}");
                }
                continue;
            }
            $assigned[$table] = ['module' => $module, 'source' => 'modules.json'];
        }
    }

    // Priority 3: owns_prefixes — discrepancy detector only (never overrides Priority 1/2)
    foreach ($records as $record) {
        $module = (string) $record['name'];
        foreach ($record['owns_prefixes'] ?? [] as $prefix) {
            foreach ($assigned as $table => $info) {
                if (str_starts_with($table, (string) $prefix) && $info['module'] !== $module && ! isset($notOwned[$module][$table])) {
                    throw new \RuntimeException(
                        "ownership: prefix discrepancy on {$table} (prefix '{$prefix}' of {$module}, owned by {$info['module']}); declare in {$module}.not_owned"
                    );
                }
            }
        }
    }

    foreach ($assigned as $table => $info) {
        $byModule[$info['module']][] = $table;
    }
    foreach ($byModule as $module => &$tables) {
        $tables = contextStrings($tables);
    }
    unset($tables);

    return $byModule;
}
```

В `contextArtifacts()` строка `702` заменяется на:
```php
'owns_tables' => $resolvedTables[$name] ?? [],
```

### 1.3. Нормализация всех 1 609 устаревших путей `Modules/...` в `architecture/manifests/data-ownership.json`

В `data-ownership.json` (`6503d7ba6`) содержится ровно **1 609** вхождений префикса `Modules/<Module>/...` в полях `source.path`, `creation_sources[*].path`, `altering_migrations[*].path`, `models[*].path`, `migrations[*].path` и др.

**Правила нормализации (строго без выдумывания хешей!):**
1. Построить карту `<Module> => modules/<service>/<Module>` из реального дерева `modules/*/*/composer.json`.
2. Рекурсивно обойти JSON-структуру `architecture/manifests/data-ownership.json` и заменить каждое строковое значение пути `Modules/<Module>/<rest>` на `modules/<service>/<Module>/<rest>`.
3. Для каждого нормализованного пути проверить существование файла в рабочем дереве:
   - если файл существует на диске и рядом есть поле `sha256` — пересчитать `hash_file('sha256', $absPath)` **из реального файла на диске** (если путь переехал без изменения байтов, sha256 совпадёт; если файл правился — запишется актуальный реальный sha256);
   - если исторический файл был удалён/переименован и отсутствует на диске — **НИКОГДА не выдумывать фиктивный `sha256`**! Сохранить исходный `sha256` (или `null`, если отсутствовал) и добавить пометку `"path_status": "historical_missing"` для явной прозрачности.
4. Итоговый инвариант: `grep -c 'Modules/' architecture/manifests/data-ownership.json` === `0`.

### 1.4. Постоянная регрессионная фикстура `tools/tests/ownership-context-coverage.php`
Тест обязан проверять:
1. `jrn_marks` присутствует в `resolveModuleOwnedTables(...)['Journal']` (постоянная регрессия на инцидент с `Journal`).
2. 0 вхождений `Modules/` в `architecture/manifests/data-ownership.json`.
3. Все 21 модулей имеют детерминированный `owns_tables`, покрывающий 100% non-runtime таблиц `data-ownership.json`.
4. Негативные тесты алгоритма приоритетов:
   - конфликт `owner_module` (Приоритет 1) vs `owns_tables` другого модуля (Приоритет 2) → исключение;
   - таблица, совпадающая с `owns_prefixes` модуля A, но принадлежащая модулю B и отсутствующая в `A.not_owned` → исключение;
   - не-runtime таблица с `owner_module: null` → исключение.

---

## 2. Четырёхуровневый Progressive Disclosure (`T24`: `tools/bin/ctx` + `context-pack --compact` + `capabilities`)

### 2.1. Четыре уровня контекста (L0–L3)

| Уровень | Инструмент / Артефакт | Целевой бюджет | Когда используется |
|---|---|---|---|
| **L0** | `AGENTS.md` (генерируется из `.ai/guidelines/agent-entrypoint.md`) | `≤ 2 048 байт` | Всегда в системном промпте |
| **L1** | `php tools/bin/ctx locate <term\|table\|op\|symbol> [--json]` | `1–2.5 КБ` | Первичный поиск владельца, таблицы, операции или символа |
| **L2** | `php tools/bin/ctx slice <op\|scenario\|Module> [--json]` и `php tools/bin/context-pack <Module> --compact` | `5–12 КБ` | Подготовка рабочего среза перед чтением/правкой кода |
| **L3** | Точечное чтение конкретных файлов и диапазонов строк из `slice.files[]` | По задаче | Непосредственная реализация и верификация |

**Общая библиотека `tools/bin/lib/context-view.php`:**
И `tools/bin/ctx`, и `tools/bin/context-pack --compact` разделяют единую библиотеку `tools/bin/lib/context-view.php`.
**Жёсткое требование к runtime:** **0 бута Laravel, 0 вызовов PHPStan, 0 подключений к PostgreSQL**. Читаются только JSON-файлы (`architecture/generated/ast-facts/*.json`, `architecture/generated/modules/*.json`, `architecture/generated/dependencies.json`, `architecture/manifests/{data-ownership,capabilities,modules}.json`, `contracts/*/http/v1/operations.json`, `apps/*/service.json`). Время ответа: `< 150 ms`.

### 2.2. L1: `php tools/bin/ctx locate <query> [--json]`

Ищет точные и префиксные совпадения одновременно по:
- таблицам (`data-ownership.json` → `jrn_marks`);
- Wire-операциям (`contracts/*/http/v1/operations.json` → `ai.runs.decide`);
- событиям (`apps/*/service.json` `provides.events` / `consumes.events`);
- PHP-символам и классам (`ast-facts/*.json` → `RunsHandlers`, `Mark`, `AssistedProcessController`);
- модулям и сервисам (`modules.json`, `service.json`).

**Пример текстового вывода (`php tools/bin/ctx locate jrn_marks`):**
```text
LOCATE jrn_marks (1 exact hit, 0.02s)
  table     school.jrn_marks
  owner     service=school module=Journal schema=school
  model     Journal\Domain\Models\Mark (modules/school/Journal/src/Domain/Models/Mark.php:45)
  migration modules/school/Journal/database/migrations/2026_09_13_040104_create_jrn_marks_table.php
  next      php tools/bin/ctx slice Journal
            tools/bin/suite school Journal application --filter=Mark
```

**Пример JSON-вывода (`php tools/bin/ctx locate ai.runs.decide --json`):**
```json
{
  "schema_version": "edufy.ctx-locate.v1",
  "query": "ai.runs.decide",
  "freshness": {
    "status": "fresh",
    "stale_services": []
  },
  "hits": [
    {
      "kind": "wire_operation",
      "id": "ai.runs.decide",
      "owner_service": "ai",
      "owner_module": "AiCore",
      "operation_kind": "command",
      "handler": "AiCore\\Presentation\\Internal\\RunsHandlers::decide",
      "file": "modules/ai/AiCore/src/AiCoreServiceProvider.php",
      "line": 467,
      "consumers": [
        "school:Journal"
      ],
      "next_command": "php tools/bin/ctx slice ai.runs.decide"
    }
  ]
}
```

### 2.3. L2: `php tools/bin/ctx slice <op|scenario|Module> [--json]` и 5 уровней доказательств (Evidence Tiers)

Каждый порт, capability и ребро в `ctx slice` обязаны иметь **явный `evidence_tier`** — один из 5 строгих уровней (никогда не смешивать «объявлено в каталоге» с «проверено в живом окружении»!):

| `evidence_tier` | Точный смысл | Откуда выводится |
|---|---|---|
| `declared_in_catalog` | Операция/порт объявлены в `contracts/*/operations.json` или `capabilities.json`, но AST-привязка не подтверждена | `contracts/*/http/v1/operations.json`, `capabilities.json` |
| `bound_unavailable` | В `ast-facts/<service>.json` порт привязан к `*\Unavailable\*` (либо `unavailable_only`) | `ContainerPortBindingCollector` |
| `bound_live` | В `ast-facts/<service>.json` есть реальная `live`-привязка (`live_only` или `conditional_live_or_unavailable` с env) | `ContainerPortBindingCollector`, `WireHandlerBindingCollector` |
| `tested_with_double` | Покрыто scoped/acceptance-тестом в `binding_mode: double` или `mixed` | `tools/tests/release-acceptance.json` / квитанции |
| `verified_in_live_env` | Подтверждено live-контуром (`dev-contour` / `binding_mode: live`) | квитанции live-контура |

**Пример JSON-вывода `php tools/bin/ctx slice ai.runs.decide --json` (целевой размер 5–12 КБ):**

```json
{
  "schema_version": "edufy.ctx-slice.v1",
  "target": "ai.runs.decide",
  "target_kind": "wire_operation",
  "service": "ai",
  "module": "AiCore",
  "contract": {
    "id": "ai.runs.decide",
    "kind": "command",
    "catalog": "contracts/ai/http/v1/operations.json",
    "request_schema": "contracts/ai/http/v1/schemas/runs-decide.request.json",
    "response_schemas": {
      "200": "contracts/ai/http/v1/schemas/runs-decide.response.json"
    }
  },
  "entrypoints": {
    "wire_binding": {
      "file": "modules/ai/AiCore/src/AiCoreServiceProvider.php",
      "line": 467,
      "handler": "AiCore\\Presentation\\Internal\\RunsHandlers::decide",
      "authorizer": "AiCore\\Presentation\\Internal\\RunsHandlers::authorizeDecide",
      "revalidator": "AiCore\\Presentation\\Internal\\RunsHandlers::revalidateDecide",
      "evidence_tier": "bound_live"
    }
  },
  "commit_boundaries": [
    {
      "location": "modules/ai/AiCore/src/AiCoreServiceProvider.php:468",
      "wrapper": "DB::transaction",
      "wraps": "AiCore\\Presentation\\Internal\\RunsHandlers::decide"
    }
  ],
  "ports": [
    {
      "port": "AiCore\\Application\\Ports\\Identity\\ConsentService",
      "binding_kind": "conditional_live_or_unavailable",
      "live_concretes": [
        "AiCore\\Infrastructure\\Clients\\Identity\\HttpConsentService"
      ],
      "unavailable_concretes": [
        "AiCore\\Infrastructure\\Unavailable\\IdentityConsentService"
      ],
      "evidence_tier": "bound_live"
    },
    {
      "port": "AiCore\\Application\\Ports\\Commerce\\CreditLedgerQuery",
      "binding_kind": "unavailable_only",
      "live_concretes": [],
      "unavailable_concretes": [
        "AiCore\\Infrastructure\\Unavailable\\CommerceCreditLedgerQuery"
      ],
      "evidence_tier": "bound_unavailable"
    }
  ],
  "tables": {
    "explicit": [
      {
        "table": "ai_tasks",
        "owner_service": "ai",
        "owner_module": "AiCore",
        "source": "eloquent_model",
        "symbol": "AiCore\\Domain\\Models\\AiTask"
      }
    ],
    "manifest_slice": [
      "ai_crisis_events",
      "ai_lesson_summaries",
      "ai_primary_collections",
      "ai_recommendations",
      "ai_task_payloads",
      "ai_tasks",
      "ai_wire_commands"
    ]
  },
  "capabilities": [
    {
      "id": "ai.application.run.ConfirmAgentRun.execute",
      "available": true,
      "owner": "ai",
      "via": "AiCore\\Application\\Run\\ConfirmAgentRun::execute",
      "evidence_tier": "bound_live"
    }
  ],
  "coverage": {
    "status": "complete",
    "freshness": "fresh",
    "gaps": []
  },
  "tests": {
    "scoped_command": "tools/bin/suite ai AiCore application --filter=Runs",
    "consumer_commands": [
      "tools/bin/suite school Journal application --filter=Homework"
    ]
  },
  "files_to_read_l3": [
    "modules/ai/AiCore/src/AiCoreServiceProvider.php:451-475",
    "modules/ai/AiCore/src/Presentation/Internal/RunsHandlers.php",
    "modules/ai/AiCore/src/Application/Run/ConfirmAgentRun.php"
  ]
}
```

### 2.4. `context-pack <Module> --compact` и перевод `tools/bin/capabilities` на `ast-facts`

1. **`tools/bin/context-pack <Module> [--compact]`:**
   - Без `--compact`: полностью сохраняет обратную совместимость (пишет все 9 файлов в `.context/<task|Module>/`), но `owned-tables.json` теперь включает все таблицы из `T07`.
   - С `--compact`: вызывает `context-view.php` и записывает единый компактный `slice.json` (`≤ 12 КБ`) + `summary.md` (`≤ 4 КБ`) вместо 68–140 КБ полных файлов.
2. **Перевод `tools/bin/capabilities` на `ast-facts` (fail-closed для `--enable`):**
   - `tools/bin/capabilities path <service> <target>` читает `architecture/generated/ast-facts/<service>.json` через `tools/bin/lib/ast-facts.php` вместо regex-парсера `modules/<service>/*/src` (`L82-268`).
   - Перед выполнением `capabilities path --enable` обязательно проверяются **три условия**:
     1. `ast-facts/<service>.json` существует и валиден по схеме `edufy.ast-facts.v1`;
     2. `astFactsFreshness($root, $service)['status'] === 'fresh'` (совпадают `sources_sha256`, `config_sha256`, `vendor_sha256`);
     3. `coverage.status === 'complete'` и `coverage.gaps === []` на достижимом подграфе операции.
   - Если факты отсутствуют, устарели (`stale`) или неполны (`partial`):
     - в режиме read-only (`path` без `--enable`) выводится явное предупреждение `WARNING: ast-facts stale/incomplete`, но отчёт показывается;
     - в режиме мутации (`--enable`) команда **fail-closed с exit `1`** и сообщением: `"capabilities: refusing --enable because ast-facts/<service>.json is stale or incomplete; run tools/bin/isolation <service> --emit-ast-facts"`!

---

## 3. Узкий per-operation Impact-анализ (`T32`: `tools/bin/impact`)

### 3.1. Проблема в `6503d7ba6`
В `tools/bin/impact:284-293` любое изменение любого файла в `contracts/<owner>/**` безусловно включает `wholeService[$owner] = true` и `wholeService[$consumer] = true` для **каждого** потребителя сервиса `<owner>`. Например, правка описания одной операции в `contracts/school/http/v1/operations.json` запускает полные тестовые прогоны всех модулей всех сервисов-потребителей `school`.

### 3.2. Алгоритм сужения per-operation в `tools/bin/impact` и `tools/bin/lib/impact-shadow.php`

При изменении файла `contracts/<owner>/http/v1/operations.json` (или схем, на которые ссылается ровно подмножество операций в `operations.json`):

1. **Определить множество изменённых `operation_id`:**
   - В diff-режиме (`<base> <head>`): прочитать `before` (`git show <base>:contracts/<owner>/http/v1/operations.json`) и `after` (`git show <head>:...` или worktree при `--files`).
   - Сравнить по ключу `id` массив `operations[]` (канонический JSON каждого объекта операции).
   - Если изменились top-level поля каталога (не внутри `operations[]`), либо JSON невалиден, либо файл новый/удалённый → **безопасный fallback** на `wholeService` для `<owner>` и всех его потребителей!
   - Если изменился файл схемы `contracts/<owner>/http/v1/schemas/<file>.json`: найти все операции в `operations.json`, ссылающиеся на эту схему (прямо или через `$ref`). Если на схему ссылаются операции, используемые как shared fragment (`_shared` или без точной привязки), → **безопасный fallback** на `wholeService`!
2. **Найти затронутые модули `<owner>` и потребителей через `ast-facts` + `operations.json`:**
   - Проверить свежесть и полноту `architecture/generated/ast-facts/<owner>.json` и `ast-facts/<consumer>.json`:
     - если `ast-facts` отсутствует, `stale` или `coverage.status !== 'complete'` → **безопасный fallback** на `wholeService` (с явной причиной `"contract-fallback-incomplete-graph:<owner>"`).
   - Для каждого изменённого `$opId`:
     - **Модуль-владелец:** найти привязку `$opId` в `ast-facts/<owner>.json` (`wire_handlers[]`) → извлечь модуль из пути `file` (`modules/<owner>/<Module>/...`) → добавить только `$owner:$Module` (если привязка не найдена → fallback на `wholeService[$owner]`).
     - **Модули-потребители:** объединить:
       a) `operation.ports[*]` из `contracts/<owner>/http/v1/operations.json` (`consumer_service` + `consumer_module`);
       b) любые ссылки на `$opId` в `ast-facts/<consumer>.json` (вызовы `WireClient` / `call_edges` / `container_bindings`).
       Добавить только конкретные пары `$consumerService:$consumerModule`.
3. **Неизменные правила безопасности (Global Fallback никогда не сужается!):**
   - `contracts/_shared/**`, `packages/**`, `tools/**`, `docker/**`, `.github/**`, `architecture/**` (кроме узкого `--ledger-base`), корневые файлы → по-прежнему `full = true` (все 14 сервисов).
   - `apps/<service>/**` → по-прежнему `wholeService[$service] = true`.
   - `documentationImage` по-прежнему включает `identity` при изменении `operations.json` (`tools/bin/impact:251`).
4. **Новые поля в JSON-выводе `tools/bin/impact`:**
   - `narrowed_operations`: список `{ "operation_id": "...", "owner": "ai:AiCore", "consumers": ["school:Journal"], "graph_status": "complete" }`.
   - `fallbacks`: список причин, по которым сужение было отменено (например `["ast-facts stale for school"]`).

---

## 4. Очистка `.claude/` drift и негативный gate в `tools/bin/docs-check` (`T39`)

### 4.1. Инвентаризация 54 вхождений (`plan/core-ench/inventory/agent-drift.json`)

Все 54 вхождения распределены по 11 файлам в `.claude/`:
- `.claude/agents/edufy-reviewer.md:114` (`php8.4 artisan test`)
- `.claude/agents/edufy-slice-builder.md:47,61` (`app/Actions/<Domain>/`, `php8.4 artisan test`)
- `.claude/agents/edufy-test-verifier.md:24` (`php8.4 artisan test`)
- `.claude/agents/edufy-test-writer.md:5,38,39,50,70` (`php8.4`, `php8.4 artisan test`)
- `.claude/commands/test-gen.md:15` (`php8.4 artisan test`)
- `.claude/guidelines/subagents-and-workflows.md:78,84,163,176` (`/usr/bin/php8.4`, `/usr/bin/php8.4 artisan test`)
- `.claude/rules/edufy-reviewer-overrides.md:20` (отрицательная формулировка запрета legacy-команд — переносится в узкий allowlist или переписывается без прямого шаблона)
- `.claude/rules/tests.md:17` (`php8.4 artisan test`)
- `.claude/workflows/edufy-dev-loop.js:26,56,92,114,180,212,239` (`/home/vostrikov/projects/edufy`, `php8.4 artisan test`)
- `.claude/workflows/edufy-mvp-build.js:29,48,68,80,83,84,182,183,204,211,222,272` (`app/Actions/<Domain>`, `php8.4`, `routes/api.php`, `bootstrap/app.php`)
- `.claude/settings.local.json:89,177` (gitignored/локальный файл — если присутствует на диске, очищается; `docs-check` сканирует только tracked-файлы из `git ls-files`!).

### 4.2. Канонические замены при очистке
- `php8.4 artisan test` / `/usr/bin/php8.4 artisan test` → `tools/bin/suite <service> <Module> <unit|application|integration> [--filter=<regex>]` (или `php tools/bin/test`).
- `php8.4 vendor/bin/phpunit` → `tools/bin/suite <service> <Module> <suite>` (в контейнере `tools` используется PHP 8.5).
- `app/Actions/<Domain>/` → `modules/<service>/<Module>/src/Application/`.
- `/home/vostrikov/projects/edufy` в `.claude/workflows/edufy-dev-loop.js:26` → `process.env.EDUFY_ROOT || process.cwd()`.
- Обновить `.ai/guidelines/agent-entrypoint.md` (удерживая результирующий `AGENTS.md ≤ 2 048 байт`!), добавив L1/L2 команды: `php tools/bin/ctx locate <term>` и `php tools/bin/ctx slice <op|Module>` (в `T39` редактируются только `.ai/guidelines/*` и `scripts/build-agent-docs.sh`; пересборка `GEN`-файлов `AGENTS.md` / `CLAUDE.md` выполняется на барьере `T41` и фиксируется в `canonical_metadata_deltas`).

### 4.3. Негативный Drift Gate в `tools/bin/docs-check`

В `tools/bin/docs-check` добавляется функция `agentDriftErrors(string $root): array`, проверяющая все tracked-файлы по glob-списку:
`['.claude/**', '.ai/guidelines/**', 'AGENTS.md', 'CLAUDE.md', 'docs/ai/**']`

**Запрещённые паттерны:**
```php
const AGENT_DRIFT_PATTERNS = [
    'php8_4' => '/\bphp8\.4\b/i',
    'root_artisan_test' => '/\b(?:php\s+)?artisan\s+test\b/i',
    'legacy_app_actions' => '/\bapp\/Actions\//',
    'hardcoded_host_path' => '#/(?:home|Users)/[A-Za-z0-9_.-]+/#',
    'legacy_modules_path' => '/(?<![a-z])Modules\/[A-Z][A-Za-z0-9]*\//',
];
```

**Узкий allowlist (только для явных запретов и исторических заметок):**
Строка допускается, **ТОЛЬКО** если:
1. файл явно указан в `AGENT_DRIFT_ALLOWLIST` (например `.claude/rules/edufy-reviewer-overrides.md`), **И**
2. на этой же строке присутствует маркер запрета (`Никогда`, `NEVER`, `запрещено`, `forbidden`, `removed`, `legacy-forbidden`) — при этом `hardcoded_host_path` **НИКОГДА не допускается** даже в allowlist!

Кроме того, `docs-check` проверяет **L0-бюджет размера**: `strlen(file_get_contents($root.'/AGENTS.md')) <= 2048` (если `AGENTS.md` существует).

## 5. Чеклист ловушек ревьюера
- [ ] `jrn_marks` присутствует в `resolveModuleOwnedTables()['Journal']`, в `architecture/generated/modules/Journal.json` (после барьера `T08`) и в `php tools/bin/ctx locate jrn_marks`.
- [ ] В `architecture/manifests/data-ownership.json` ровно `0` вхождений `Modules/`, и ни один `sha256` не сфабрикован для отсутствующих файлов.
- [ ] `owns_prefixes` никогда молча не переназначает владельца таблицы — только детектирует расхождение.
- [ ] `tools/bin/ctx` и `tools/bin/context-pack --compact` работают без бута Laravel и без запуска PHPStan (`< 150 ms`).
- [ ] `tools/bin/capabilities path ... --enable` отказывает (`exit 1`), если `ast-facts/<service>.json` устарел или имеет `coverage.status !== 'complete'`.
- [ ] `tools/bin/impact` сужает `contracts/<owner>/http/v1/operations.json` до затронутых операций/модулей, но безопасно расширяет выборку до `wholeService`/`full` на shared-схемах, `packages/`, `tools/` и при неполном/устаревшем `ast-facts`.
- [ ] `tools/bin/docs-check` проваливается (exit 1) на любом новом вхождении `php8.4`, `artisan test`, `app/Actions/`, `/home/<user>/` в `.claude/` или `.ai/guidelines/` (подтверждено негативным тестом в `tools/tests/docs-check.sh`).
- [ ] В `T39` не редактируются `GEN`-файлы `AGENTS.md` и `CLAUDE.md` напрямую (они пересобираются на барьере `T41` командой `bash scripts/build-agent-docs.sh`).
