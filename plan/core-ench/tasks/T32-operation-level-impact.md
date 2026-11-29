---
id: T32
slug: operation-level-impact
wave: 7
kind: source
depends_on: [T25]
specs: [S00, S15]
audits: [CTX, DEV]
evidence: plan/core-ench/evidence/T32.json
log_dir: storage/hybrid/modernization/T32
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T32: Узкий per-operation impact-анализ на базе `ast-facts` с безопасным расширением при неполном графе

## 1. Цель и наблюдаемый дефект

### Наблюдаемый дефект (снимок `6503d7ba675645364dd5475f927e4c42a0a94125`)
1. В `tools/bin/impact:284-293` любое изменение любого файла внутри `contracts/<owner>/...` безусловно выставляет `$wholeService[$owner] = true` и `$wholeService[$c] = true` для **каждого** сервиса-потребителя `<owner>` из `dependencies.json`. В результате точечная правка одной операции в `contracts/school/http/v1/operations.json` (или одной приватной схемы этой операции) запускает полные тестовые прогоны всех модулей `school` и всех модулей всех сервисов, зависящих от `school`.
2. В `tools/bin/lib/impact-shadow.php` теневое сравнение не использует граф `architecture/generated/ast-facts/<service>.json` (созданный в `T14` и актуализированный в `T17`/`T25`) для сопоставления конкретных `operation_id` с модулями-владельцами (`wire_handlers[]`) и модулями-потребителями (`ports[]` + вызовы `WireClient` в `ast-facts`).
3. При этом сужение обязано быть строго **fail-safe**: любое изменение shared-фрагментов (`contracts/_shared/**`), top-level полей `operations.json`, добавление/удаление всего файла каталога, либо устаревший (`stale`) / неполный (`coverage.status !== 'complete'`) `ast-facts` обязаны **безопасно расширяться** обратно до `wholeService` / `full` с явной записью причины в `fallbacks[]`.

### Цель задачи
1. Реализовать в `tools/bin/impact` и `tools/bin/lib/impact-shadow.php` алгоритм сужения per-operation для изменений в `contracts/<owner>/http/v1/operations.json` и операционно-привязанных схемах `contracts/<owner>/http/v1/schemas/<file>.json` с опорой на `tools/bin/lib/ast-facts.php` и `architecture/generated/ast-facts/<service>.json`.
2. Добавить в JSON-вывод `tools/bin/impact` новые диагностические поля `narrowed_operations` и `fallbacks`, полностью сохранив обратную совместимость существующих полей (`services`, `image_services`, `modules`, `full`, `reasons`, `php_files`, `--github-output`, `documentationImage`).
3. Покрыть все позитивные и fail-safe сценарии новым тестом `tools/tests/impact-operation-selection.php` и обновить `tools/tests/impact-shadow.php` и `tools/tests/impact-native-ledger.sh`.

---

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T25` (Wave 6) завершён (`plan/core-ench/evidence/T25.json` имеет `status === "done"`), включая `tools/bin/lib/ast-facts.php` (`T14`), сгенерированные `architecture/generated/ast-facts/*.json` (`T17`, `T25`) и `tools/bin/ctx` (`T24`).

### Обязательное чтение перед правками
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–5.
2. `plan/core-ench/specs/S15-agent-context.md` — §3 (`3.1` проблема в `6503d7ba6`, `3.2` алгоритм сужения per-operation, правила глобального fallback, новые поля `narrowed_operations` и `fallbacks`), §5 (чеклист ловушек ревьюера).
3. `plan/core-ench/decisions.md` — `D10`.
4. Файл `read_scope`:
   - `tools/bin/lib/ast-facts.php`
5. Изменяемые файлы:
   - `tools/bin/impact` (`L1-344`, особенно `L240-344`)
   - `tools/bin/lib/impact-shadow.php` (`L1-408`)
   - `tools/tests/impact-shadow.php`
   - `tools/tests/impact-native-ledger.sh`

---

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`, строго из `plan/core-ench/write-scopes.json`)
- `tools/bin/impact`
- `tools/bin/lib/impact-shadow.php`
- `tools/tests/impact-shadow.php`
- `tools/tests/impact-native-ledger.sh`

### Разрешено создавать (`create`, строго из `plan/core-ench/write-scopes.json`)
- `tools/tests/impact-operation-selection.php`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T32.json`

### Только для чтения (`read_scope`, строго из `plan/core-ench/write-scopes.json`)
- `tools/bin/lib/ast-facts.php`

### Не трогать / Out-of-Scope
- `tools/bin/lib/ast-facts.php` (только чтение).
- `tools/bin/ctx`, `tools/bin/context-pack`, `tools/bin/capabilities` (завершены в `T24`).
- `tools/bin/gate` (принадлежит параллельной задаче `T30` в Wave 7).
- `contracts/README.md` и любые файлы внутри `contracts/`.
- Любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`.

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Реализовать определение изменённых `operation_id` (diff-режим и `--files`)
В `tools/bin/impact` (с вспомогательными функциями, разделяемыми с `tools/bin/lib/impact-shadow.php`):
1. Разделить обработку путей внутри `contracts/<owner>/...` (`L284-293`):
   - Кандидаты на сужение:
     - `contracts/<owner>/http/v1/operations.json`;
     - `contracts/<owner>/http/v1/schemas/<schema>.json` (при условии, что это не `contracts/_shared/...`, который уже перехватывается `GLOBAL_PREFIXES`).
   - Любые другие файлы в `contracts/<owner>/...` (например, `events/...`, `openapi.generated.json` без узкого сопоставления, новые/удалённые контракты) → немедленный fallback на `wholeService[$owner]` и всех `$consumers[$owner]` с записью в `$fallbacks[]`.
2. Для `contracts/<owner>/http/v1/operations.json`:
   - В diff-режиме (`<base> <head>`): прочитать `before` через `git show <base>:contracts/<owner>/http/v1/operations.json` и `after` через `git show <head>:...` (или из worktree при сравнении с рабочим деревом / отсутствии `<head>`).
   - Если `--files` передан без `<base>` (невозможно вычислить diff до/после) → **безопасный fallback** на `wholeService` с причиной `"contract-fallback-no-base-diff:{$owner}"`!
   - Декодировать оба JSON; если любой отсутствует (файл добавлен/удалён) или невалиден → fallback `"contract-fallback-unparseable-or-added:{$owner}"`.
   - Проверить top-level поля обоих документов (все ключи, кроме `operations`): если изменилось любое top-level поле → fallback `"contract-fallback-toplevel-changed:{$owner}"`.
   - Индексировать `operations[]` по `id` и сравнить каноническое представление каждого объекта операции (добавленные, удалённые или изменённые `operation_id`). Если множество пусто (например, только форматирование) — не расширять лишнее, но оставить `$owner` как минимум проверяемым (или отметить 0 изменённых операций).
3. Для `contracts/<owner>/http/v1/schemas/<file>.json`:
   - Найти все операции в `contracts/<owner>/http/v1/operations.json`, которые прямо (через `request_schema`, `response_schemas`, `schema`) или транзитивно через `$ref` ссылаются на `<file>.json`.
   - Если схема не привязана ни к одной конкретной операции, либо используется как общий фрагмент с неподтверждённым `$ref` (например, ссылается на `_shared` или не может быть однозначно разрешена) → **безопасный fallback** на `wholeService` с причиной `"contract-fallback-shared-or-unmapped-schema:{$p}"`.

### Шаг 2. Реализовать разрешение владельца и потребителей по `ast-facts` + `operations.json`
Подключить `require_once __DIR__.'/lib/ast-facts.php';` и реализовать функцию разрешения для каждого `$opId` владельца `<owner>`:
1. **Проверка свежести и полноты `ast-facts`:**
   - Загрузить `architecture/generated/ast-facts/<owner>.json` и проверить:
     - файл существует и `schema_version === 'edufy.ast-facts.v1'`;
     - `astFactsFreshness($root, $owner)['status'] === 'fresh'` (при `--base/--head` или в live worktree проверять актуальность хешей `sources_sha256`, `config_sha256`, `vendor_sha256`; при тестировании с `--allow-stale` не допускать тихий обход — по умолчанию fail-safe fallback!);
     - `($facts['coverage']['status'] ?? null) === 'complete'` и `($facts['coverage']['gaps'] ?? []) === []`.
   - Если хотя бы одно условие нарушено → **безопасный fallback** на `wholeService[$owner]` и всех его потребителей (`wholeService[$c] = true`) с записью в `$fallbacks[] = "contract-fallback-incomplete-graph:{$owner}:{$reason}"`.
2. **Определение модуля-владельца:**
   - Найти `$opId` в `$ownerFacts['wire_handlers']`.
   - Извлечь имя модуля из `file` по шаблону `#^modules/([^/]+)/([^/]+)/#` (где `$m[1] === $owner`).
   - Если привязка не найдена или модуль не опознан → fallback на `wholeService[$owner]` с записью в `$fallbacks[] = "contract-fallback-unmapped-handler:{$opId}"`.
   - Иначе добавить только `$modules[$owner][$ownerModule] = true` и `$add($owner, "contract-operation-owner:{$opId}:{$ownerModule}")`.
3. **Определение модулей-потребителей:**
   - Объединить два источника:
     a) `operation['ports']` из `contracts/<owner>/http/v1/operations.json` (пары `consumer_service` + `consumer_module`);
     b) для каждого потенциального сервиса-потребителя `$consumer` из `$consumers[$owner]`:
        - проверить свежесть и полноту `architecture/generated/ast-facts/<consumer>.json` — если `ast-facts` потребителя отсутствует, `stale` или `partial` → **fallback** на `wholeService[$consumer]` с причиной `"contract-fallback-incomplete-graph:{$consumer}"` (только для этого потребителя, либо если `consumer` не имеет модулей — BFF `admin`/`student` выбирается целиком, как обычно);
        - найти все ссылки на `$opId` в `call_edges`, `wire_calls` / `container_bindings` внутри `ast-facts/<consumer>.json` и извлечь соответствующие модули `$consumer:$consumerModule`.
   - Добавить в `$selected[$consumer]` и `$modules[$consumer][$consumerModule] = true` **только** найденные затронутые модули-потребители (и для BFF без модулей — сам сервис `$consumer` при наличии ссылки на `$opId`).
   - Записать объект в `$narrowedOperations[]`:
     ```php
     [
         'operation_id' => $opId,
         'owner' => "{$owner}:{$ownerModule}",
         'consumers' => $sortedConsumerPairs, // например ["school:Journal"]
         'graph_status' => 'complete',
     ]
     ```

### Шаг 3. Сохранить неизменные глобальные правила безопасности и расширить JSON-вывод
1. **Неизменные правила (`S15` §3.2 п.3):**
   - `GLOBAL_ROOT_FILES` и `GLOBAL_PREFIXES` (`contracts/_shared/`, `packages/`, `tools/`, `docker/`, `.github/`, `architecture/`) по-прежнему дают `full = true`.
   - `apps/<service>/...` по-прежнему даёт `wholeService[$service] = true`.
   - `documentationImage` по-прежнему включает `identity` в `image_services` при изменении `operations.json` (`tools/bin/impact:251,305-308`).
   - Логика `--ledger-base` для `architecture/ledger/test-migration.json` (`L254-261`) сохраняется без изменений.
2. **Новые поля в `$summary` (`tools/bin/impact:317-325`):**
   - `'narrowed_operations' => $narrowedOperations` (отсортировано по `operation_id`);
   - `'fallbacks' => array_values(array_unique($fallbacks))`.
   - Все существующие ключи (`base`, `head`, `changed`, `full`, `full_reason`, `services`, `image_services`, `modules`, `reasons`, `global_paths`, `unknown_paths`, `docs_only_paths`, `php_files`) и формат `--github-output` сохраняются без изменений.
3. Обновить `tools/bin/lib/impact-shadow.php`, чтобы shadow-анализатор также учитывал `ast-facts` и сопоставлял узкий per-operation выбор без ложных расхождений.

### Шаг 4. Создать `tools/tests/impact-operation-selection.php` и обновить существующие тесты
Создать `tools/tests/impact-operation-selection.php` (с изолированными временными git-репозиториями/фикстурами, удаляемыми в `finally`), проверяющий:
1. **Позитивный тест сужения (правка одной операции в `operations.json`):**
   - В тестовом коммите изменяется только операция `ai.runs.decide` в `contracts/ai/http/v1/operations.json`.
   - `tools/bin/impact <base> <head>` выбирает **только** `ai:AiCore` и затронутый модуль-потребитель (`school:Journal`), а НЕ все 5 модулей `school` (`SchoolOrg`, `Contingent`, `Timetable`, `Clubs` НЕ выбраны!) и НЕ незатронутые сервисы;
   - `narrowed_operations` содержит `operation_id = "ai.runs.decide"`, `owner = "ai:AiCore"`, `consumers = ["school:Journal"]`, `graph_status = "complete"`; `fallbacks === []`;
   - `image_services` по-прежнему включает `identity` (правило `documentationImage`).
2. **Позитивный тест сужения по операционно-привязанной схеме (`contracts/<owner>/http/v1/schemas/<op>.request.json`):** выбираются только операции, ссылающиеся на эту схему.
3. **Негативный / fail-safe тест #1 (устаревший `ast-facts`):** изменить `sources_sha256` в `ast-facts/<owner>.json` → `impact` безопасно расширяется на `wholeService[$owner]` и всех потребителей, `fallbacks` непуст (`contract-fallback-incomplete-graph:...`).
4. **Негативный / fail-safe тест #2 (неполный граф `coverage.status = 'partial'`):** `impact` безопасно расширяется на `wholeService`, `fallbacks` непуст.
5. **Негативный / fail-safe тест #3 (изменение top-level поля `operations.json` или shared-схемы `contracts/_shared/error.schema.json`):**
   - top-level изменение → `wholeService`;
   - `contracts/_shared/...` → `full === true` (все 14 сервисов).
6. **Негативный / fail-safe тест #4 (`--files` без `<base>`):** безопасный fallback на `wholeService`, `fallbacks` непуст.
7. Обновить `tools/tests/impact-shadow.php` и `tools/tests/impact-native-ledger.sh` (проверить, что оба зелёные и учитывают новые ключи `narrowed_operations` / `fallbacks`).

### Шаг 5. Записать `plan/core-ench/evidence/T32.json`
Собрать квитанцию по схеме `S00` §2.

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

### Сохраняется без изменений поведения
- Глобальные правила `full = true` для `packages/`, `tools/`, `docker/`, `.github/`, `contracts/_shared/`, корневых файлов.
- Выбор `wholeService` для `apps/<service>/...` и `documentationImage` (`identity`).
- Режим `--ledger-base` (`tools/tests/impact-native-ledger.sh`).

### Намеренно обновляется
- `tools/tests/impact-shadow.php`: синхронизация с новыми полями `narrowed_operations`/`fallbacks` и `ast-facts`.
- `tools/tests/impact-native-ledger.sh`: проверка сохранения поведения при новых полях вывода `impact`.

---

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T32

# 1. Новый тест per-operation сужения и всех fail-safe fallbacks
php tools/tests/impact-operation-selection.php \
  2>&1 | tee storage/hybrid/modernization/T32/impact-operation-selection.log

# 2. Существующий тест shadow-анализа
php tools/tests/impact-shadow.php \
  2>&1 | tee storage/hybrid/modernization/T32/impact-shadow.log

# 3. Существующий тест native ledger impact
bash tools/tests/impact-native-ledger.sh \
  2>&1 | tee storage/hybrid/modernization/T32/impact-native-ledger.log

# 4. Проверка write_scope и квитанции доказательств
php tools/bin/plan-check --verify-diff T32 \
  2>&1 | tee storage/hybrid/modernization/T32/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T32 \
  2>&1 | tee storage/hybrid/modernization/T32/plan-check-evidence.log
```

### Ожидаемые результаты
- Все 5 команд завершаются с exit code `0`, `skipped = 0`.
- `impact-operation-selection.php` доказывает как узкий выбор модулей при свежем/полном `ast-facts`, так и гарантированное расширение до `wholeService`/`full` при `stale`, `partial`, top-level diff, `--files` без base и `contracts/_shared`.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Все прежние ключи JSON и строки `--github-output` в `tools/bin/impact` сохранены; `narrowed_operations` и `fallbacks` — чисто аддитивные поля.
  - Любая неопределённость графа деградирует безопасно к прежнему `wholeService`/`full` поведению (никогда к пропуску нужных тестов!).
- **Безопасный откат:**
  - Изменения ограничены `tools/bin/impact`, `tools/bin/lib/impact-shadow.php` и тестами в `tools/tests/`; откат коммита полностью обратим.

---

## 8. Ловушки ревьюера

Чеклист обязательной проверки для `plan/core-ench/evidence/T32.json` (`reviewer_traps_verified`):

- [ ] Правка одной операции в `contracts/<owner>/http/v1/operations.json` при свежем и полном `ast-facts` сужает `modules` до затронутых пар `owner:Module` и `consumer:Module`, не включая незатронутые модули соседа.
- [ ] При отсутствующем, `stale` или `partial` (`coverage.status !== 'complete'`) `ast-facts` `tools/bin/impact` безопасно расширяется на `wholeService` и записывает точную причину в `fallbacks[]`.
- [ ] Изменения `contracts/_shared/...`, `packages/`, `tools/`, `docker/`, `.github/` по-прежнему дают `full = true`; изменения top-level `operations.json` и `--files` без base безопасно откатываются к `wholeService`.
- [ ] `documentationImage` по-прежнему включает `identity` в `image_services` при изменении `operations.json`.
- [ ] `tools/tests/impact-shadow.php` и `tools/tests/impact-native-ledger.sh` зелёные без ослабления проверок.
- [ ] `git diff --name-only` строго внутри `write_scope` `T32` (не затронуты `tools/bin/lib/ast-facts.php` и `GEN`-файлы).
