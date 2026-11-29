---
id: T02
slug: postgres-definer-hardening
wave: 1
kind: source
depends_on: [T01]
specs: [S00, S07]
audits: [DB, NEW]
evidence: plan/core-ench/evidence/T02.json
log_dir: storage/hybrid/modernization/T02
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T02: Закалить SECURITY DEFINER (K1 в TX, `pg_temp`, `pg_proc` gate в `db verify`)

## 1. Цель и наблюдаемый дефект

В базовом снимке `6503d7ba675645364dd5475f927e4c42a0a94125` выявлены три системных дефекта безопасности `SECURITY DEFINER`-функций PostgreSQL 16 (зафиксированы в `plan/core-ench/inventory/sql-functions.json` и `S07` §§1–3):

1. **Неатомарная установка K1 (`tools/bin/db:857-906`):** в отличие от `installBinding()` (K2, `tools/bin/db:919,1110`), который завёрнут в `$db->beginTransaction() ... $db->commit()`, функция `installCanonicalReference()` выполняет `CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(uuid)` (`L866`), `ALTER FUNCTION ... OWNER TO identity_k1` (`L894`), `REVOKE ALL ... FROM PUBLIC` (`L895`) и `GRANT EXECUTE` в autocommit-режиме. Падение процесса между `L866` и `L895` оставляет `SECURITY DEFINER`-функцию с `PUBLIC EXECUTE`.
2. **Небезопасный `search_path` без явного `pg_temp` в конце (19 `SECURITY DEFINER` + 2 invoker-триггера `AiCore` + 15 функций `integration.*`):**
   - В PostgreSQL 16 при отсутствии явного `pg_temp` в `SET search_path` схема `pg_temp` подставляется **перед** `pg_catalog` (CVE-2018-1058).
   - В `tools/bin/db`: `integration.reconcilerecipients` (`L737`), `identity.assert_canonical_reference_v1` (`L871`), `files.commit_binding_v1` (`L928`) используют `SET search_path = pg_catalog` без `pg_temp`; 15 функций `integration.*` используют `SET search_path = integration, pg_temp` без ведущего `pg_catalog`.
   - В миграциях 5 модулей: 16 `SECURITY DEFINER`-функций (`Government` ×2, `SchoolOrg` ×4, `Contingent` ×6, `Journal` ×4) и 2 триггер-функции `AiCore` созданы с `SET search_path = pg_catalog` без `pg_temp`.
3. **Отсутствие fail-closed `pg_proc` gate в `tools/bin/db catalog` / `verify` (`tools/bin/db:1359-1360, 1468-1491`):** `catalog()` не выгружает `p.prosecdef` и `p.proconfig`, а `verify()` не проверяет `SECURITY DEFINER`-функции по `pg_proc` (кроме трёх ручных проверок в `matrix()`, которые к тому же ошибочно требуют отсутствия `pg_temp`: `tools/bin/db:1699, 1719, 1759`, `tools/tests/k1-canonical-reference.php:104`, `tools/tests/k2-binding.php:125`, `tools/tests/recipient-reconciliation.php:304`).

## 2. Предусловия и обязательное чтение

Предусловия: `depends_on: [T01]` (`plan/core-ench/evidence/T01.json` имеет `status: "done"`).

Обязательно прочитать перед началом правок:
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–3, §5 (контракт `write_scope`, `GEN`-барьер, квитанция `evidence`).
2. `plan/core-ench/specs/S07-postgres-security-and-budgets.md`:
   - `§1` (`L17-60`) — транзакционная установка K1;
   - `§2` (`L63-131`) — полный реестр функций из `sql-functions.json`, 5 upgrade-миграций и ловушка схемы в `AiCore`;
   - `§3` (`L134-188`) — расширение `catalog()`, правило `V7` в `verify()`, синхронные обновления ассертов и `tools/tests/db-function-security.php`;
   - `§5` (`L296-305`) — чеклист ловушек ревьюера (пункты, относящиеся к `T02`).
3. `plan/core-ench/decisions.md` — решение `D08`.
4. `read_scope` задачи (из `plan/core-ench/write-scopes.json`):
   - `plan/core-ench/inventory/sql-functions.json`
   - `tools/bin/lib/sql-capabilities.php`

## 3. Строгий `write_scope` и границы

Точные пути из `plan/core-ench/write-scopes.json` (`uses_gen_set: false`):

- **`modify`:**
  - `tools/bin/db`
  - `tools/tests/k1-canonical-reference.php`
  - `tools/tests/k2-binding.php`
  - `tools/tests/recipient-reconciliation.php`
- **`create`:**
  - `tools/tests/db-function-security.php`
  - `modules/ai/AiCore/database/migrations/2026_11_30_000100_harden_ai_function_search_paths.php`
  - `modules/government/Government/database/migrations/2026_11_30_000100_harden_government_function_search_paths.php`
  - `modules/school/SchoolOrg/database/migrations/2026_11_30_000101_harden_school_org_function_search_paths.php`
  - `modules/school/Contingent/database/migrations/2026_11_30_000102_harden_contingent_function_search_paths.php`
  - `modules/school/Journal/database/migrations/2026_11_30_000103_harden_journal_function_search_paths.php`
- **`evidence`:**
  - `plan/core-ench/evidence/T02.json`
- **`read_scope`:**
  - `plan/core-ench/inventory/sql-functions.json`
  - `tools/bin/lib/sql-capabilities.php`

### Не трогать / Out-of-Scope
- **Запрещено редактировать исторические миграции** октября–ноября 2026 года — все изменения `search_path` вносятся строго через 5 новых upgrade-миграций с **уникальными basename** (критично для `apps/school`: Laravel `Migrator` индексирует миграции по basename, поэтому одинаковые имена в `SchoolOrg`, `Contingent`, `Journal` затирали бы друг друга!).
- **Запрещено** в `T02` трогать `architecture/manifests/resource-budgets.json` и добавлять role-level timeouts (`ALTER ROLE ... SET statement_timeout`) — это задача `T09` (Wave 3).
- **Запрещено** в `T02` менять логику `integration.releasedelivery` / `retrydelivery` / `MAX_ATTEMPTS = 12` (это `T18`) и добавлять `integration.consumer_diagnostics_v1()` (это `T26`).
- **Запрещено** запускать `php tools/bin/workspace manifest --write` или изменять любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json` (это барьер `T08`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Обернуть `installCanonicalReference(\PDO $db)` в единую транзакцию (`tools/bin/db:857-906`)
1. Найти `function installCanonicalReference(\PDO $db)` (`tools/bin/db:857-906`).
2. Обернуть весь блок DDL/DCL (от `GRANT USAGE ON SCHEMA identity TO identity_k1` до цикла `REVOKE ... FROM identity_k1`) в `$db->beginTransaction(); try { ... $db->commit(); } catch (\Throwable $error) { if ($db->inTransaction()) { $db->rollBack(); } throw $error; }` строго по образцу `S07` §1 (`L27-59`) и `installBinding()`.
3. В теле `CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid)` (`L871`) заменить `SET search_path = pg_catalog` на `SET search_path = pg_catalog, pg_temp`.

### Шаг 2. Закалить `search_path` остальных функций в `tools/bin/db`
1. `integration.reconcilerecipients(text, text, integer, text[], boolean)` (`tools/bin/db:737`): заменить `SET search_path = pg_catalog` → `SET search_path = pg_catalog, pg_temp`.
2. `files.commit_binding_v1(uuid, integer)` (`tools/bin/db:928`): заменить `SET search_path = pg_catalog` → `SET search_path = pg_catalog, pg_temp`.
3. Все 15 транспортных функций схемы `integration` в `installIntegration()` (`regconsumer`, `appendevt` ×3, `claimdelivery`, `lockdelivery`, `ackdelivery` ×2, `releasedelivery`, `retrydelivery` ×2, `quarantine`, `replaydelivery`, `reclaimdelivery`, `retirerecipient`): заменить `SET search_path = integration, pg_temp` → `SET search_path = pg_catalog, integration, pg_temp`.
4. Убедиться, что в `tools/bin/db` не осталось ни одного объявления `SECURITY DEFINER` без `pg_temp` последним в `search_path`.

### Шаг 3. Создать 5 upgrade-миграций с уникальными basename
Создать ровно 5 файлов по таблице из `S07` §2.1B (`L86-130`), строго соблюдая уникальные имена файлов (внутри `apps/school` Laravel `Migrator` индексирует миграции по basename!):

1. **`modules/ai/AiCore/database/migrations/2026_11_30_000100_harden_ai_function_search_paths.php`:**
   - В начале `up()` и `down()` вызвать `OwnerAdmission::require('ai.migrations.execute');` (проверить импорт класса `OwnerAdmission` по существующим миграциям `modules/ai/AiCore/database/migrations/`).
   - Функции (неквалифицированные имена, т.к. историческая миграция `2026_10_16_150000_bind_native_run_operations.php:24` создавала их через текущий `search_path`, что критично для модульных тестов, где схема может быть `public` или `ai`):
     - `guard_ai_task_operation_identity()`
     - `guard_ai_session_closure()`
   - В `up()`: `ALTER FUNCTION {$signature} SET search_path = pg_catalog, pg_temp` (проверить, если функция может отсутствовать в SQLite-тестах, но миграции Edufy работают на PostgreSQL; если в `AiCore` миграции охраняются проверкой драйвера `pgsql`, сохранить консистентность с соседними миграциями `AiCore`).
   - В `down()`: `ALTER FUNCTION {$signature} SET search_path = pg_catalog`.

2. **`modules/government/Government/database/migrations/2026_11_30_000100_harden_government_function_search_paths.php`:**
   - Функции (точные сигнатуры из `plan/core-ench/inventory/sql-functions.json`):
     - `government.gov_jurisdiction_authority_begin()`
     - `government.gov_jurisdiction_authority_capture()`
   - Применить `ALTER FUNCTION ... SET search_path = pg_catalog, pg_temp` в `up()` и `SET search_path = pg_catalog` в `down()`. (Проверить, как соседние миграции `Government` квалифицируют схему — с `government.` или без — чтобы в модульных тестах не было ошибки `schema "government" does not exist` при запуске в схеме `public`; при необходимости использовать `current_schema()` через `pg_proc` или квалификатор, совпадающий с исходной миграцией создания триггера!)

3. **`modules/school/SchoolOrg/database/migrations/2026_11_30_000101_harden_school_org_function_search_paths.php`:**
   - Функции (4 `SECURITY DEFINER`):
     - `org_school_capture_begin()`
     - `org_school_capture_row()`
     - `org_structure_capture_begin()`
     - `org_structure_capture_row()`
   - Использовать ту же квалификацию схемы, с которой эти функции созданы в исходных миграциях `SchoolOrg` (проверить точные строки из `plan/core-ench/inventory/sql-functions.json`), чтобы `ALTER FUNCTION` работал и под `school_migrator`, и в изолированных тестах.

4. **`modules/school/Contingent/database/migrations/2026_11_30_000102_harden_contingent_function_search_paths.php`:**
   - Функции (6 `SECURITY DEFINER`):
     - `idt_enrollment_capture_begin()`
     - `idt_enrollment_capture_row()`
     - `idt_staff_capture_begin()`
     - `idt_staff_capture_row()`
     - `idt_document_capture_begin()`
     - `idt_document_capture_row()`

5. **`modules/school/Journal/database/migrations/2026_11_30_000103_harden_journal_function_search_paths.php`:**
   - Функции (4 `SECURITY DEFINER`):
     - `jrn_reporting_capture_begin()`
     - `jrn_reporting_capture_row()`
     - `jrn_gia_capture_begin()`
     - `jrn_gia_capture_row()`

### Шаг 4. Добавить `pg_proc` Gate (`V7`) в `tools/bin/db catalog()` и `verify()`
1. В `catalog(\PDO $db)` (`tools/bin/db:1359-1360`) расширить SQL для `$out['functions']` строго по `S07` §3.1:
   - добавить `p.prosecdef AS security_definer` и `COALESCE(array_to_json(p.proconfig)::text, '[]') AS config`.
2. В `verify(array $catalog)` (`tools/bin/db:1468-1491`) добавить правило **`V7`** строго по `S07` §3.2:
   - Нормализовать boolean `security_definer` (`true`, `'t'`, `'1'`, `1`).
   - Для каждой функции с `security_definer === true`:
     - Распарсить `$config = json_decode((string) ($f['config'] ?? '[]'), true)`.
     - Найти элемент, начинающийся с `search_path=`. Если отсутствует → нарушение `V7`.
     - Разобрать список схем после `search_path=` через `,`, обрезать пробелы и двойные кавычки.
     - Проверить:
       1. Последний элемент строго `'pg_temp'`.
       2. Ни один элемент не равен `'public'` и не равен `'$user'`.
       3. Все элементы до `'pg_temp'`:
          - для `$f['schema'] === 'integration'`: подмножество `['pg_catalog', 'integration']`, причём `'pg_catalog'` на позиции `0` (допустимы `['pg_catalog', 'pg_temp']` и `['pg_catalog', 'integration', 'pg_temp']`);
          - для всех остальных схем: строго `['pg_catalog']` (т.е. итоговый массив ровно `['pg_catalog', 'pg_temp']`).
     - При любом нарушении вызвать `$add('V7', "{$f['schema']}.{$f['name']}({$f['args']})", $reason)`.

### Шаг 5. Синхронно обновить все 6 существующих проверок `search_path`
Обновить ровно 6 мест (использовать `array_to_json(p.proconfig)::text` + `json_decode(..., true) === ['search_path=pg_catalog, pg_temp']`, чтобы не попасть в ловушку кавычек PostgreSQL `text[]::text`!):
1. `tools/bin/db:1699` (`reconciliation` в `matrix()`): `['search_path=pg_catalog']` → `['search_path=pg_catalog, pg_temp']`.
2. `tools/bin/db:1716, 1719` (`k1` в `matrix()`): заменить `p.proconfig` в SELECT на `array_to_json(p.proconfig)::text AS config` и проверять `json_decode((string) ($k1Proc[0]['config'] ?? 'null'), true) === ['search_path=pg_catalog, pg_temp']`.
3. `tools/bin/db:1754, 1759` (`k2` в `matrix()`): заменить `p.proconfig` в SELECT на `array_to_json(p.proconfig)::text AS config` и проверять `json_decode((string) ($k2Proc[0]['config'] ?? 'null'), true) === ['search_path=pg_catalog, pg_temp'] && $truth($k2Definer)`.
4. `tools/tests/k1-canonical-reference.php:102, 104`: заменить `SELECT proconfig::text` на `SELECT array_to_json(p.proconfig)::text` и проверять `json_decode($config, true) === ['search_path=pg_catalog, pg_temp']`.
5. `tools/tests/k2-binding.php:119, 125`: заменить `SELECT proconfig::text` на `SELECT array_to_json(p.proconfig)::text` и проверять `json_decode($config, true) === ['search_path=pg_catalog, pg_temp']`.
6. `tools/tests/recipient-reconciliation.php:304`: обновить `json_decode($config['config'], true) === ['search_path=pg_catalog']` → `['search_path=pg_catalog, pg_temp']`.

### Шаг 6. Создать `tools/tests/db-function-security.php`
Написать live-PostgreSQL тест `tools/tests/db-function-security.php` (по паттерну disposable DB / `tools/bin/db` из соседних `tools/tests/`):
1. Проверить статически в исходнике `tools/bin/db`, что `installCanonicalReference()` открывает транзакцию (`beginTransaction()`), завершает `commit()` и откатывает в `catch` (`rollBack()`).
2. Поднять/использовать изолированную БД с полным `tools/bin/db provision`, `install-integration`, `install-k1`, `install-k2` и применёнными миграциями сервисов (`ai`, `government`, `school`), затем:
   - Проверить прямым запросом к `pg_proc`, что **0** `SECURITY DEFINER`-функций (вне расширений) имеют отсутствующий `search_path`, не заканчиваются на `pg_temp`, либо содержат `public`/`$user`.
   - Запустить `tools/bin/db catalog` + `tools/bin/db verify` → `exit 0`.
   - **Негативный контроль 1:** создать временную функцию `CREATE FUNCTION integration._t02_unsafe_no_pg_temp() RETURNS void LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog AS $$ SELECT 1; $$;` → запустить `catalog` + `verify` → убедиться в `exit 1` и наличии правила `V7` в выводе.
   - **Негативный контроль 2:** создать временную функцию `CREATE FUNCTION integration._t02_unsafe_no_path() RETURNS void LANGUAGE sql SECURITY DEFINER AS $$ SELECT 1; $$;` → запустить `catalog` + `verify` → убедиться в `exit 1` и наличии `V7`.
   - В блоке `finally` удалить обе пробные функции (`DROP FUNCTION IF EXISTS ...`), прогнать `catalog` + `verify` повторно → `exit 0`.

### Шаг 7. Записать `canonical_metadata_deltas` и `plan/core-ench/evidence/T02.json`
Так как `T02` создала 5 новых файлов миграций, в `plan/core-ench/evidence/T02.json` указать:
```json
"canonical_metadata_deltas": [
  {
    "target_barrier": "T08",
    "kind": "workspace_manifests_and_catalogs",
    "reason": "Added 5 uniquely named upgrade migrations (harden_{ai,government,school_org,contingent,journal}_function_search_paths) in AiCore, Government, SchoolOrg, Contingent, Journal",
    "commands": [
      "php tools/bin/workspace manifest --write",
      "php tools/bin/workspace check"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Намеренно обновляются (3 тестовых файла + `tools/bin/db matrix()`):**
  - `tools/tests/k1-canonical-reference.php:102,104` — переход со старого ассерта «нет `pg_temp`» на точное сравнение `['search_path=pg_catalog, pg_temp']` через `array_to_json(p.proconfig)`.
  - `tools/tests/k2-binding.php:119,125` — аналогичный переход на `['search_path=pg_catalog, pg_temp']` через `array_to_json(p.proconfig)`.
  - `tools/tests/recipient-reconciliation.php:304` — обновление ожидаемого `proconfig` с `['search_path=pg_catalog']` на `['search_path=pg_catalog, pg_temp']`.
  - `tools/bin/db:1699,1719,1759` — обновление проверок `matrix()` на `['search_path=pg_catalog, pg_temp']`.
- **Сохраняются без изменений:** вся ACL-матрица K1/K2/reconciliation (`NOLOGIN`, отзыв `PUBLIC EXECUTE`, отсутствие DML у runtime-ролей, `FOR UPDATE` вместо `KEY SHARE`, `lock_timeout = 1000ms`), поведение триггеров в `AiCore`, `Government`, `SchoolOrg`, `Contingent`, `Journal`.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T02

php tools/tests/db-function-security.php \
  2>&1 | tee storage/hybrid/modernization/T02/db-function-security.log

bash tools/tests/k1-canonical-reference.sh \
  2>&1 | tee storage/hybrid/modernization/T02/k1-canonical-reference.log

bash tools/tests/k2-binding.sh \
  2>&1 | tee storage/hybrid/modernization/T02/k2-binding.log

bash tools/tests/recipient-reconciliation.sh \
  2>&1 | tee storage/hybrid/modernization/T02/recipient-reconciliation.log

php tools/bin/plan-check --verify-evidence T02 \
  2>&1 | tee storage/hybrid/modernization/T02/verify-evidence.log

php tools/bin/plan-check --verify-diff T02 \
  2>&1 | tee storage/hybrid/modernization/T02/verify-diff.log
```

Ожидаемые результаты:
- Все команды завершаются с `exit_code = 0`.
- `db-function-security.php` подтверждает `0` незакалённых `SECURITY DEFINER`-функций в `pg_proc`, срабатывание `V7` на обеих негативных функциях и транзакционность `installCanonicalReference()`.
- `k1-canonical-reference.sh`, `k2-binding.sh`, `recipient-reconciliation.sh` полностью зелёные.

## 7. Совместимость и безопасный откат

- Изменение `SET search_path = pg_catalog, pg_temp` полностью обратно совместимо со всеми существующими SQL-вызовами и телами функций (все объекты уже квалифицированы, а для `integration.*` добавлен ведущий `pg_catalog` перед `integration, pg_temp`).
- Все 5 upgrade-миграций имеют обратимый метод `down()`, возвращающий `SET search_path = pg_catalog`.
- Откат в случае инцидента: откатить 5 миграций `2026_11_30_000100_harden_function_search_paths`, вернуть прежнюю версию `tools/bin/db` и перезапустить `install-integration`, `install-k1`, `install-k2`.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `plan/core-ench/evidence/T02.json` (`reviewer_traps_verified`):

- [ ] `installCanonicalReference()` (K1) в `tools/bin/db` обёрнут в единую SQL-транзакцию (`beginTransaction` → `commit` с `rollBack` в `catch`).
- [ ] Все 19 `SECURITY DEFINER`-функций из `plan/core-ench/inventory/sql-functions.json` (K1, K2, `reconcilerecipients` + 16 миграционных) имеют `SET search_path = pg_catalog, pg_temp`; 15 `integration.*`-функций имеют `SET search_path = pg_catalog, integration, pg_temp`; 2 функции `AiCore` также закалены.
- [ ] Исторические миграции `2026_10_*` / `2026_11_*` не изменялись — созданы строго 5 новых upgrade-миграций с уникальными basename (`2026_11_30_000100_harden_ai_...`, `2026_11_30_000100_harden_government_...`, `2026_11_30_000101_harden_school_org_...`, `2026_11_30_000102_harden_contingent_...`, `2026_11_30_000103_harden_journal_...`, включая `OwnerAdmission::require('ai.migrations.execute')` в `AiCore`).
- [ ] Все 6 старых ассертов `search_path` (`tools/bin/db:1699,1719,1759`, `k1-canonical-reference.php:104`, `k2-binding.php:125`, `recipient-reconciliation.php:304`) обновлены и используют `array_to_json(p.proconfig)` вместо хрупкого парсинга `proconfig::text`.
- [ ] `tools/bin/db verify` проверяет 100% `pg_proc` записей с `prosecdef = true` правилом `V7`, и негативный контроль в `tools/tests/db-function-security.php` доказывает реальное падение `verify` (`exit 1`) на небезопасной функции.
- [ ] Ни один `GEN`-файл не затронут; `canonical_metadata_deltas` записан для барьера `T08`; `plan-check --verify-diff T02` прошёл с `exit 0`.
