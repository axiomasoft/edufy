---
id: T07
slug: ownership-context-correction
wave: 1
kind: source
depends_on: [T01]
specs: [S00, S15]
audits: [CTX]
evidence: plan/core-ench/evidence/T07.json
log_dir: storage/hybrid/modernization/T07
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T07: Исправить `owned-tables` (`jrn_marks` и все 21 модулей) и нормализовать 1 609 путей `Modules/` в `data-ownership.json`

## 1. Цель и наблюдаемый дефект

В базовом снимке `6503d7ba675645364dd5475f927e4c42a0a94125` граф владения данными и генератор контекста модулей содержат два подтверждённых дефекта (`S15` §1):

1. **Игнорирование `data-ownership.json` при расчёте `owns_tables` модулей (`tools/bin/lib/workspace.php:702`):**
   - В функции `contextArtifacts()` строка `702` записывает `'owns_tables' => contextStrings($record['owns_tables'])`, копируя только ручной список из `architecture/manifests/modules.json` и полностью игнорируя авторитетный реестр `architecture/manifests/data-ownership.json` (`1043` объекта).
   - В результате в `architecture/generated/modules/Journal.json` и `.context/Journal/owned-tables.json` попадают только 2 таблицы (`lsn_assignments`, `jrn_reporting_source_observations`), тогда как `jrn_marks` и десятки других `jrn_*`-таблиц с явным `"owner_module": "Journal"` в `data-ownership.json` отсутствуют!
2. **1 609 устаревших legacy-путей `Modules/<Module>/...` в `architecture/manifests/data-ownership.json`:**
   - В полях `source.path`, `creation_sources[*].path`, `altering_migrations[*].path`, `models[*].path`, `migrations[*].path` и др. хранятся устаревшие пути формата `Modules/Journal/...` вместо актуальной структуры `modules/<service>/<Module>/...` (ADR-006/007/008).

## 2. Предусловия и обязательное чтение

Предусловия: `depends_on: [T01]` (`plan/core-ench/evidence/T01.json` имеет `status: "done"`).

Обязательно прочитать перед началом правок:
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–3, §5.
2. `plan/core-ench/specs/S15-agent-context.md`:
   - `§1` (`L17-160`) — корень дефекта `jrn_marks`, 4-уровневый алгоритм `resolveModuleOwnedTables()`, правила нормализации 1 609 путей `Modules/...` без выдумывания `sha256`, требования к регрессионному тесту `tools/tests/ownership-context-coverage.php`;
   - `§5` (`L440-448`) — пункты чеклиста, относящиеся к `T07`.
3. `plan/core-ench/decisions.md` — решение `D10` (абзац про `data-ownership.json` и приоритет `owner_module > owns_tables > owns_prefixes`).
4. `read_scope` задачи (из `plan/core-ench/write-scopes.json`):
   - `architecture/manifests/modules.json`
   - `tools/bin/context-pack`

## 3. Строгий `write_scope` и границы

Точные пути из `plan/core-ench/write-scopes.json` (`uses_gen_set: false`):

- **`modify`:**
  - `tools/bin/lib/workspace.php`
  - `architecture/manifests/data-ownership.json`
  - `tools/tests/workspace-context.php`
- **`create`:**
  - `tools/tests/ownership-context-coverage.php`
- **`evidence`:**
  - `plan/core-ench/evidence/T07.json`
- **`read_scope`:**
  - `architecture/manifests/modules.json`
  - `tools/bin/context-pack`

### Не трогать / Out-of-Scope
- **Запрещено запускать `php tools/bin/workspace manifest --write`** в `T07`! Все `GEN`-файлы из `plan/core-ench/inventory/generated-files.json` (включая `architecture/generated/modules/Journal.json`, карточки остальных 20 модулей, каталоги `apps/<service>/bootstrap/catalog/data-ownership.json`, `architecture/manifests/modules.json` и паспорта `CONTEXT.md`) перегенерируются **строго на барьере `T08`** — в `T07` нужно записать для них запись в `canonical_metadata_deltas`.
- `tools/bin/ctx`, `tools/bin/context-pack --compact`, `tools/bin/lib/context-view.php`, `tools/bin/capabilities` — это задача `T24` (Wave 5).
- `tools/bin/impact` — это задача `T32` (Wave 7).
- `tools/bin/docs-check` и `.claude/` — это задача `T39` (Wave 9).

## 4. Пошаговая инструкция реализации

### Шаг 1. Нормализовать все 1 609 путей `Modules/...` в `architecture/manifests/data-ownership.json`
Выполнить детерминированную нормализацию JSON-файла `architecture/manifests/data-ownership.json` строго по правилам `S15` §1.3 (`L139-150`):
1. Построить точную карту 21 модуля `<Module> => modules/<service>/<Module>` из реального дерева `modules/*/*/composer.json` (проверить все 21 модулей из `architecture/manifests/modules.json`).
2. Рекурсивно обойти все узлы `architecture/manifests/data-ownership.json`:
   - Каждое строковое значение, начинающееся с `Modules/<Module>/` (или содержащее путь вида `Modules/<Module>/<rest>`), заменить на `modules/<service>/<Module>/<rest>`.
   - Если встретился `Modules/<LegacyName>/...`, отсутствующий среди 21 текущего модуля, проанализировать реальное расположение файла в `modules/` или в `git log` — **не оставлять ни одного** `Modules/` в файле!
3. Для каждого объекта, у которого есть нормализованное поле `path`:
   - Если файл `<root>/<path>` существует на диске и у этого объекта есть поле `sha256` — пересчитать `hash_file('sha256', $absPath)` из реального файла на диске.
   - Если исторический файл отсутствует на диске — **НИКОГДА не выдумывать фиктивный `sha256`**! Сохранить исходное значение `sha256` (или `null`, если не было) и добавить явный маркер `"path_status": "historical_missing"`.
4. Проверить инвариант:
   - `grep -c 'Modules/' architecture/manifests/data-ownership.json` === `0`;
   - JSON валиден, отформатирован стабильно (`JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE` + завершающий `\n`), все `1043` объекта сохранены без потери метаданных.

### Шаг 2. Реализовать `resolveModuleOwnedTables()` и обновить `contextArtifacts()` в `tools/bin/lib/workspace.php`
1. Добавить в namespace `EdufyTools` (`tools/bin/lib/workspace.php`) функцию `resolveModuleOwnedTables(array $records, array $ownershipDoc): array` строго по эталону `S15` §1.2 (`L45-132`):
   - **Приоритет 1 (`data-ownership.json` `owner_module`):**
     - Для каждого `$obj` из `$ownershipDoc['objects']` с `($obj['kind'] ?? null) === 'table'`:
       - пропустить технические носители (`($obj['owner_service'] ?? null) === 'runtime'` или `($obj['technical_carrier'] ?? false) === true` или `($obj['owner_service'] ?? null) === 'integration'`, если в реальном `data-ownership.json` есть таблицы схемы `integration` — обязательно проверить все реальные значения `owner_service` и `owner_module` в `data-ownership.json` перед запуском!).
       - проверить, что `$ownerModule` непустая строка и присутствует в `$byModule`;
       - проверить, что `$obj['owner_service'] === $moduleService[$ownerModule]`;
       - проверить, что таблица НЕ входит в `$notOwned[$ownerModule]`;
       - проверить отсутствие дублирующего конфликтующего владельца;
       - записать `$assigned[$table] = ['module' => $ownerModule, 'source' => 'data-ownership']`.
   - **Приоритет 2 (`modules.json` `owns_tables`):**
     - Для каждого модуля и таблицы в `$record['owns_tables']`:
       - если уже назначена другому модулю на Приоритете 1 или 2 → `throw new \RuntimeException(...)` (конфликт владения, молчаливое перетирание запрещено!);
       - иначе назначить текущему модулю.
   - **Приоритет 3 (`owns_prefixes` — строго детектор расхождений):**
     - Для каждой таблицы из `$assigned`: если имя таблицы начинается с префикса модуля `$module`, но `$info['module'] !== $module` И таблица не перечислена в `$notOwned[$module]` → `throw new \RuntimeException(...)`.
     - `owns_prefixes` **никогда** не назначает и не переназначает владельца молча!
   - **Приоритет 4 (неоднозначность = fail-closed `RuntimeException`):**
     - Любая не-runtime / не-integration таблица с `owner_module === null` или неизвестным `owner_module` бросает `RuntimeException`.
   - Вернуть отсортированный уникальный список таблиц по каждому из 21 модулей (`contextStrings($tables)`).
2. Проверить реальные данные `architecture/manifests/data-ownership.json` и `architecture/manifests/modules.json` на прогон `resolveModuleOwnedTables()` прямо в ходе реализации:
   - Если у какого-то модуля в `data-ownership.json` обнаружится таблица с `owner_service === 'integration'` или `owner_service === 'platform'`/`technical_carrier`, убедиться, что фильтр технических таблиц точен (не пропускает ни одной бизнес-таблицы 21 модулей и не падает ложно на `integration.*` / `carrier_*` таблицах, у которых `technical_carrier === true` или `owner_service === 'runtime'`).
   - Если в `data-ownership.json` у какой-то реальной таблицы отсутствует `owner_module` при наличии однозначного владельца, зафиксировать в отчёте и устранить в `data-ownership.json` строго по фактическому владельцу миграции/модели.
3. В `contextArtifacts(string $root, array $services, array $modules, array $records)` (`tools/bin/lib/workspace.php:635-713`):
   - Загрузить `$ownershipPath = $root.'/architecture/manifests/data-ownership.json'`:
     - если файл существует, прочитать через `readJson($ownershipPath)` и вычислить `$resolvedTables = resolveModuleOwnedTables($records, $ownershipDoc)`;
     - если файл отсутствует (в синтетической минимальной фикстуре без ownership) — передать `['objects' => []]` в `resolveModuleOwnedTables($records, ['objects' => []])`.
   - На строке `L702` заменить:
     ```php
     'owns_tables' => $resolvedTables[$name] ?? [],
     ```
     вместо `'owns_tables' => contextStrings($record['owns_tables'])`.

### Шаг 3. Создать постоянный регрессионный тест `tools/tests/ownership-context-coverage.php`
Написать автономный PHP-тест `tools/tests/ownership-context-coverage.php` строго по `S15` §1.4 (`L151-160`):
1. Загрузить реальные `architecture/manifests/modules.json` и `architecture/manifests/data-ownership.json`, вызвать `EdufyTools\resolveModuleOwnedTables(...)`.
2. **Регрессия `jrn_marks`:** проверить `in_array('jrn_marks', $resolved['Journal'] ?? [], true) === true` и что у `Journal` > 2 таблиц (включены все `jrn_*` таблицы из `data-ownership.json`, плюс `lsn_assignments`).
3. **Инвариант `0` путей `Modules/`:** проверить, что `file_get_contents(root().'/architecture/manifests/data-ownership.json')` не содержит ни одного вхождения `Modules/` (0 совпадений по regex `/(?<![a-z])Modules\/[A-Z]/`), и ни один `sha256` не сфабрикован для файлов с `path_status === 'historical_missing'`, а для существующих файлов с `sha256` он совпадает с реальным `hash_file('sha256', ...)`.
4. **Покрытие всех 21 модулей и 100% non-runtime таблиц:**
   - ровно 21 ключей в `$resolved`, каждый совпадает с `modules.json`;
   - каждая non-runtime / non-technical таблица из `data-ownership.json` присутствует ровно у своего `owner_module` в `$resolved` (0 потерянных, 0 дублирующихся между модулями).
5. **Негативные тесты алгоритма приоритетов (на синтетических массивах в памяти):**
   - **N1:** конфликт `owner_module` (Приоритет 1 = `Journal`) vs `owns_tables` другого модуля (Приоритет 2 = `SchoolOrg`) → `RuntimeException`.
   - **N2:** таблица `jrn_foreign` с `owner_module = 'SchoolOrg'`, совпадающая с `owns_prefixes = ['jrn_']` модуля `Journal`, и отсутствующая в `Journal.not_owned` → `RuntimeException`; после добавления в `Journal.not_owned` → проходит и принадлежит `SchoolOrg` (префикс не перетирает Приоритет 1!).
   - **N3:** не-runtime таблица с `owner_module: null` → `RuntimeException`.
   - **N4:** таблица с `owner_module = 'Journal'`, одновременно указанная в `Journal.not_owned` → `RuntimeException`.
   - **N5:** таблица с `owner_module = 'Journal'`, но неверным `owner_service = 'identity'` → `RuntimeException`.

### Шаг 4. Обновить `tools/tests/workspace-context.php`
В `tools/tests/workspace-context.php:115-125`:
1. В синтетический `data-ownership.json` (`L115`) добавить объект таблицы `jrn_marks` (`kind: 'table'`, `name: 'jrn_marks'`, `owner_service: 'school'`, `owner_module: 'Journal'`).
2. Проверить, что `$artifacts['modules']['Journal']['owns_tables']` содержит и `jrn_marks` (из `data-ownership.json`), и `lsn_assignments` (из `modules.json`), и что сгенерированный `context-pack Journal` записывает `jrn_marks` в `owned-tables.json`.

### Шаг 5. Записать `canonical_metadata_deltas` в `plan/core-ench/evidence/T07.json`
```json
"canonical_metadata_deltas": [
  {
    "target_barrier": "T08",
    "kind": "workspace_manifests_and_catalogs",
    "reason": "Updated resolveModuleOwnedTables in tools/bin/lib/workspace.php and normalized 1609 Modules/ paths in architecture/manifests/data-ownership.json; requires regenerating architecture/generated/modules/*.json, apps/*/bootstrap/catalog/data-ownership.json and CONTEXT.md",
    "commands": [
      "php tools/bin/workspace manifest --write",
      "php tools/bin/workspace check"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Намеренно обновляется:** `tools/tests/workspace-context.php` — добавляется проверка включения `jrn_marks` из `data-ownership.json` в карточку модуля `Journal` и в `owned-tables.json` при прогоне `context-pack`.
- **Сохраняются без изменений:** все существующие проверки `workspace-context.php` (локальные/удалённые рёбра графа, генерация паспорта `CONTEXT.md`, изоляция комментариев/строк в `contextHandlers`).

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T07

php tools/tests/ownership-context-coverage.php \
  2>&1 | tee storage/hybrid/modernization/T07/ownership-context-coverage.log

php tools/tests/workspace-context.php \
  2>&1 | tee storage/hybrid/modernization/T07/workspace-context.log

php tools/bin/plan-check --verify-evidence T07 \
  2>&1 | tee storage/hybrid/modernization/T07/verify-evidence.log

php tools/bin/plan-check --verify-diff T07 \
  2>&1 | tee storage/hybrid/modernization/T07/verify-diff.log
```

Ожидаемые результаты:
- `tools/tests/ownership-context-coverage.php` проходит с `exit 0` (`jrn_marks` в `Journal`, `0` путей `Modules/`, 100% покрытие 21 модулей и 5 негативных проверок `N1..N5`).
- `tools/tests/workspace-context.php` проходит с `exit 0`.
- `plan-check --verify-evidence T07` и `--verify-diff T07` проходят с `exit 0`.

## 7. Совместимость и безопасный откат

- До запуска барьера `T08` сгенерированные `architecture/generated/modules/*.json` и `apps/*/bootstrap/catalog/data-ownership.json` остаются в прежнем состоянии, затем атомарно перегенерируются в `T08`.
- Формат `data-ownership.json` полностью обратно совместим (нормализованы только значения `path`, актуализированы реальные `sha256` и проставлен опциональный `path_status: "historical_missing"` для удалённых исторических файлов).
- Откат: `git checkout -- tools/bin/lib/workspace.php architecture/manifests/data-ownership.json tools/tests/workspace-context.php` и удаление `tools/tests/ownership-context-coverage.php`.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `plan/core-ench/evidence/T07.json` (`reviewer_traps_verified`):

- [ ] `jrn_marks` присутствует в `resolveModuleOwnedTables(...)['Journal']` и подтверждается в `tools/tests/ownership-context-coverage.php` и `tools/tests/workspace-context.php`.
- [ ] В `architecture/manifests/data-ownership.json` ровно `0` вхождений `Modules/`, и ни один `sha256` не сфабрикован для отсутствующих файлов (проставлен `path_status: "historical_missing"`, для существующих — реальный `hash_file('sha256', ...)`).
- [ ] `owns_prefixes` никогда молча не назначает и не переназначает владельца таблицы — только детектирует расхождения (подтверждено негативным тестом `N2`).
- [ ] Все 4 негативных конфликта (`N1`, `N2`, `N3`, `N4`, `N5`) приводят к `RuntimeException` (fail-closed).
- [ ] `php tools/bin/workspace manifest --write` НЕ запускался в `T07`, ни один `GEN`-файл не затронут; `canonical_metadata_deltas` записан для барьера `T08`; `plan-check --verify-diff T07` прошёл с `exit 0`.
