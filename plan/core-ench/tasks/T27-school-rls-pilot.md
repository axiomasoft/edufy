---
id: T27
slug: school-rls-pilot
wave: 7
kind: source
depends_on: [T25]
specs: [S00, S08]
audits: [DB]
evidence: plan/core-ench/evidence/T27.json
log_dir: storage/hybrid/modernization/T27
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T27: Пилот PostgreSQL 16 RLS (`ENABLE + FORCE` + InitPlan) на `school.org_calendar_days` с runtime-role и `EXPLAIN`-доказательством

## 1. Цель и наблюдаемый дефект

### Наблюдаемый дефект (снимок `6503d7ba675645364dd5475f927e4c42a0a94125`)
1. Вся изоляция тенантов в схеме `school` опирается исключительно на прикладной уровень (`TenantSqlGuard` + Eloquent global scope `BelongsToSchool`). На уровне PostgreSQL 16 таблица `school.org_calendar_days` (`modules/school/SchoolOrg/database/migrations/2026_09_13_020080_create_org_calendar_days_table.php:14-46`) не имеет ни `ENABLE ROW LEVEL SECURITY`, ни `FORCE ROW LEVEL SECURITY`: любой прямой SQL-запрос под `school_runtime` без `WHERE school_id = ...` видит и может изменять строки чужих школ.
2. Читатели `SchoolOrg`, обращающиеся к `CalendarDay`, выполняют запросы без `TenantSqlTransaction` (`SET LOCAL` GUC `edufy.tenant_type` / `edufy.tenant_id`):
   - `modules/school/SchoolOrg/src/Infrastructure/ScheduleSourceReader.php:70-76` (`calendar(string $date)`) читает `CalendarDay::query()->where('date', $date)->get()` вне `TenantSqlTransaction`.
   - `modules/school/SchoolOrg/src/Infrastructure/ClassTermContextEloquentReader.php:29-68` открывает `$db->transaction(...)` вручную (`L37`) и вызывает `$db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY')` (`L38`) без установки `edufy.tenant_type` / `edufy.tenant_id`. При включённом RLS чтение `CalendarDay` (`L51-53`) под `school_runtime` вернёт `0` строк, а если поставить `SELECT set_config(...)` **до** `SET TRANSACTION ISOLATION LEVEL`, PostgreSQL 16 упадёт с SQLSTATE `25001`.
3. В `modules/school/SchoolOrg/tests/owner-boundaries.json:1-36` отсутствует тест-доказательство RLS под реальным `school_runtime` LOGIN (`OwnerRuntimeFixture::connect()`), а тесты, выполняемые под суперпользователем `edufy_baseline`, обходят даже `FORCE ROW LEVEL SECURITY`.

### Цель задачи
1. Включить `ENABLE ROW LEVEL SECURITY` и `FORCE ROW LEVEL SECURITY` + политику `org_calendar_days_school_isolation` (`USING` + `WITH CHECK` с InitPlan `(SELECT CASE ... END)`) на `school.org_calendar_days` через новую миграцию `2026_11_30_000800_enable_calendar_day_rls.php`.
2. Зарегистрировать `org_calendar_days` в `TenantSqlPolicyRegistry` в `SchoolOrgServiceProvider` и перевести `ScheduleSourceReader::calendar()` и `ClassTermContextEloquentReader::read()` на примитив `TenantSqlTransaction` (с передачей `isolationSql: 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY'`).
3. Доказать работу RLS под **реальным** `school_runtime` (`rolsuper = false`, `rolbypassrls = false`) и под владельцем таблицы `school_owner` (`FORCE`) в `tools/tests/school-rls-policy.php` (чистый PDO + `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)`) и `CalendarDayRlsTest.php` (`OwnerRuntimeFixture::connect()`, зарегистрированный в `owner-boundaries.json`).

---

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T25` (Wave 6) завершён (`plan/core-ench/evidence/T25.json` имеет `status === "done"`), включая примитив `TenantSqlTransaction` и `TenantSqlPolicyRegistry` из `T20`.

### Обязательное чтение перед правками
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–5.
2. `plan/core-ench/specs/S08-tenant-rls-pilot.md` — §1 (почему `SET LOCAL` в короткой TX, а не в `TenantContext::runFor()`), §3 (миграция `2026_11_30_000800_enable_calendar_day_rls.php`, InitPlan, интеграция `SchoolOrg`), §4 (протокол верификации под `school_runtime` и `school_owner`, `EXPLAIN`), §5 (чеклист ловушек ревьюера).
3. `plan/core-ench/decisions.md` — `D08`.
4. Файлы `read_scope`:
   - `packages/testing/src/OwnerRuntimeFixture.php`
   - `packages/runtime/src/Database/Tenancy/TenantSqlTransaction.php`
5. Изменяемые файлы `SchoolOrg`:
   - `modules/school/SchoolOrg/src/Infrastructure/ScheduleSourceReader.php` (`L1-107`)
   - `modules/school/SchoolOrg/src/Infrastructure/ClassTermContextEloquentReader.php` (`L1-94`)
   - `modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php` (`L150-215`)
   - `modules/school/SchoolOrg/tests/owner-boundaries.json` (`L1-36`)

---

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`, строго из `plan/core-ench/write-scopes.json`)
- `modules/school/SchoolOrg/src/Infrastructure/ScheduleSourceReader.php`
- `modules/school/SchoolOrg/src/Infrastructure/ClassTermContextEloquentReader.php`
- `modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php`
- `modules/school/SchoolOrg/tests/owner-boundaries.json`

### Разрешено создавать (`create`, строго из `plan/core-ench/write-scopes.json`)
- `modules/school/SchoolOrg/database/migrations/2026_11_30_000800_enable_calendar_day_rls.php`
- `modules/school/SchoolOrg/tests/Feature/Tenancy/CalendarDayRlsTest.php`
- `tools/tests/school-rls-policy.php`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T27.json`

### Только для чтения (`read_scope`, строго из `plan/core-ench/write-scopes.json`)
- `packages/testing/src/OwnerRuntimeFixture.php`
- `packages/runtime/src/Database/Tenancy/TenantSqlTransaction.php`

### Не трогать / Out-of-Scope
- `packages/runtime/src/Database/Tenancy/TenantSqlTransaction.php` и `TenantSqlPolicyRegistry.php` (уже реализованы в `T20`; если обнаружен дефект — остановиться и записать `status: "blocked"` в `plan/core-ench/evidence/T27.json`).
- `modules/school/SchoolOrg/database/migrations/2026_09_13_020080_create_org_calendar_days_table.php` (не редактировать исторические миграции — только новая upgrade-миграция).
- `TenantContext::runFor()` в `packages/kernel` (запрещено открывать SQL-транзакцию внутри `TenantContext::runFor()`).
- Любые другие таблицы схемы `school` (пилот ограничен строго `school.org_calendar_days`).
- Любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json` (регенерация выполняется на барьере `T33`; миграция фиксируется в `canonical_metadata_deltas`).

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать миграцию `modules/school/SchoolOrg/database/migrations/2026_11_30_000800_enable_calendar_day_rls.php`
Создать миграцию точно по `S08` §3.1:
- Определить `$table = (new CalendarDay)->getTable();` (`org_calendar_days`).
- В `up()`:
  1. `ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY`
  2. `ALTER TABLE {$table} FORCE ROW LEVEL SECURITY`
  3. `DROP POLICY IF EXISTS org_calendar_days_school_isolation ON {$table}`
  4. `CREATE POLICY org_calendar_days_school_isolation ON {$table} AS PERMISSIVE FOR ALL TO PUBLIC` с **обеими** клаузами `USING (...)` и `WITH CHECK (...)`, использующими InitPlan-подзапрос:
     ```sql
     school_id = (
         SELECT CASE
             WHEN pg_catalog.current_setting('edufy.tenant_type', true) = 'school'
                 THEN NULLIF(pg_catalog.current_setting('edufy.tenant_id', true), '')::uuid
             ELSE NULL
         END
     )
     ```
- В `down()`:
  1. `DROP POLICY IF EXISTS org_calendar_days_school_isolation ON {$table}`
  2. `ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY`
  3. `ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY`

### Шаг 2. Зарегистрировать таблицу в `TenantSqlPolicyRegistry` (`SchoolOrgServiceProvider.php`)
В `modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php`:
- Импортировать `Edufy\Runtime\Database\Tenancy\TenantSqlPolicyRegistry`.
- В методе `boot()` (или в `callAfterResolving` / проверке `$this->app->bound(TenantSqlPolicyRegistry::class)` для безопасности минимальных unit-контейнеров):
  ```php
  if ($this->app->bound(TenantSqlPolicyRegistry::class)) {
      $this->app->make(TenantSqlPolicyRegistry::class)
          ->register('org_calendar_days', 'school', 'school_id');
  }
  ```

### Шаг 3. Перевести `ScheduleSourceReader::calendar()` на `TenantSqlTransaction`
В `modules/school/SchoolOrg/src/Infrastructure/ScheduleSourceReader.php`:
- Импортировать `Edufy\Runtime\Database\Tenancy\TenantSqlTransaction`.
- Изменить конструктор на:
  ```php
  public function __construct(
      private TenantContext $tenant,
      private ?TenantSqlTransaction $sqlTx = null,
  ) {}
  ```
- Добавить приватный helper `private function sqlTx(): TenantSqlTransaction` возвращающий `$this->sqlTx ?? app(TenantSqlTransaction::class)`.
- Обернуть тело `calendar(string $date)` (`L70-76`) в `$this->sqlTx()->run(fn (): array => ...)` точно по `S08` §3.3 (без сетевого IO внутри колбэка).

### Шаг 4. Перевести `ClassTermContextEloquentReader::read()` на `TenantSqlTransaction`
В `modules/school/SchoolOrg/src/Infrastructure/ClassTermContextEloquentReader.php`:
- Импортировать `Edufy\Runtime\Database\Tenancy\TenantSqlTransaction` и `Illuminate\Database\Connection`.
- Изменить конструктор на:
  ```php
  public function __construct(
      private TenantContext $tenant,
      private ClassTermContextMapping $mapping,
      private ?TenantSqlTransaction $sqlTx = null,
  ) {}
  ```
- Добавить приватный helper `private function sqlTx(): TenantSqlTransaction` возвращающий `$this->sqlTx ?? app(TenantSqlTransaction::class)`.
- Сохранить предусловия `L31-36` (`$this->tenant->assertKey(...)`, проверка `$db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql'`).
- Заменить ручной `$db->transaction(...)` + `$db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY')` (`L37-62`) на:
  ```php
  $context = $this->sqlTx()->run(
      callback: function (Connection $conn) use ($selection): ClassTermContext {
          $observation = $conn->selectOne('SELECT statement_timestamp() AS observed_at', [], false);
          // сохранить ровно текущие запросы School, SchoolClass, AcademicYear, AcademicTerm, CalendarDay и mapping->map(...)
      },
      expected: new TenantKey('school', $selection->schoolId),
      isolationSql: 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY',
  );
  ```
- **Проверить порядок в `TenantSqlTransaction::run()` (`S08` §2.2):** `isolationSql` исполняется до `SELECT pg_catalog.set_config(...)`, что предотвращает SQLSTATE `25001` в PostgreSQL 16.

### Шаг 5. Обновить `modules/school/SchoolOrg/tests/owner-boundaries.json`
Добавить в массив `"tests"` объект:
```json
{
  "class": "CalendarDayRlsTest",
  "owners": [
    "school"
  ]
}
```
Это гарантирует, что `tools/bin/test` прокинет реальные credentials `school_runtime` для `OwnerRuntimeFixture::connect()`.

### Шаг 6. Создать интеграционный тест `modules/school/SchoolOrg/tests/Feature/Tenancy/CalendarDayRlsTest.php`
Тест обязан использовать `OwnerRuntimeFixture::connect()` (прочитать `packages/testing/src/OwnerRuntimeFixture.php` для точного API подключения!) и проверить:
1. **Guard роли:** `SELECT session_user::text, current_user::text, r.rolsuper, r.rolbypassrls FROM pg_roles r WHERE r.rolname = current_user` → `session_user === 'school_runtime'`, `rolsuper === false`, `rolbypassrls === false` (если роль суперпользователь — `fail()`, **никогда не `markTestSkipped()`**!).
2. **Seed двух школ (School A и School B)** через admin/setup с 2+ записями `org_calendar_days` в каждой.
3. **Изоляция чтения через `ScheduleSourceReader::calendar()` и `ClassTermContextEloquentReader::read()` под `school_runtime`:**
   - В контексте School A (`TenantContext::runFor(TenantKey::school($schoolA), ...)`) `ScheduleSourceReader::calendar()` возвращает только дни School A, 0 дней School B.
   - `ClassTermContextEloquentReader::read()` для School A успешно выполняется в `REPEATABLE READ READ ONLY` без ошибки `25001` и включает только `CalendarDay` School A.
   - В контексте School B возвращаются только дни School B.
4. **Прямой DB-запрос под `school_runtime` вне `TenantSqlTransaction` (в обход Eloquent):**
   - `SELECT count(*) FROM org_calendar_days` === `0`.
   - Вставка с чужим `school_id` внутри `TenantSqlTransaction` для School A → `QueryException` со SQLSTATE `42501`.
   - После выхода из `TenantSqlTransaction` GUC сброшен (`SELECT count(*) FROM org_calendar_days` === `0`).
5. **Проверка регистрации в `TenantSqlPolicyRegistry`:** `$this->app->make(TenantSqlPolicyRegistry::class)->has('org_calendar_days') === true`.

### Шаг 7. Создать чистый PDO-скрипт `tools/tests/school-rls-policy.php`
Создать автономный PHP-скрипт (исполняется в live PostgreSQL 16, без Eloquent и без `TenantSqlGuard`), реализующий весь протокол из `S08` §4.1:
1. Подготовка/проверка БД (provisioning + миграции `school`, включая `2026_11_30_000800_enable_calendar_day_rls.php`).
2. Проверка атрибутов роли `school_runtime`: `session_user === 'school_runtime'`, `rolsuper === false`, `rolbypassrls === false`.
3. Проверка каталогов `pg_class` и `pg_policies`:
   - `relrowsecurity === true` AND `relforcerowsecurity === true` для `school.org_calendar_days`;
   - политика `org_calendar_days_school_isolation` существует (`cmd === 'ALL'`, `permissive === 'PERMISSIVE'`, непустые `qual` и `with_check`).
4. Seed School A и School B (достаточно строк для наглядного плана + минимум 2 строки на школу).
5. Прямые негативные тесты PDO под `school_runtime`:
   - без `set_config`: `SELECT count(*) === 0`, `INSERT` → SQLSTATE `42501`;
   - с `edufy.tenant_type = 'platform'`, `edufy.tenant_id = ''`: `SELECT count(*) === 0`;
   - с `edufy.tenant_type = 'school'`, `edufy.tenant_id = ''`: `SELECT count(*) === 0` (без ошибки каста пустой строки в `uuid`!);
   - внутри `BEGIN` с `set_config(..., true)` для School A:
     - `SELECT` видит только School A (`0` строк School B);
     - `SELECT count(*) WHERE school_id = <school_b>` === `0`;
     - `INSERT` со `school_id = <school_b>` → SQLSTATE `42501`;
     - `UPDATE ... SET school_id = <school_b> WHERE id = <row_a>` → SQLSTATE `42501`;
     - `DELETE FROM school.org_calendar_days WHERE id = <row_b>` → `rowCount() === 0` (строка School B сохранилась);
   - после `COMMIT`: `SELECT count(*) === 0` (GUC сброшен автоматически!).
6. Тест `FORCE ROW LEVEL SECURITY` под владельцем таблицы (`school_migrator` + `SET ROLE school_owner`):
   - утвердить `current_user === 'school_owner'`, `rolsuper === false`, `rolbypassrls === false`;
   - без `set_config`: `SELECT count(*) FROM school.org_calendar_days` === `0`.
7. **Receipt `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` под `school_runtime`:**
   - Выполнить `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) SELECT id, date, day_type FROM school.org_calendar_days WHERE date = '2026-10-15'` внутри транзакции с `set_config('edufy.tenant_type', 'school', true)` и `set_config('edufy.tenant_id', <school_a>, true)` (проверить с `SET LOCAL enable_seqscan = off` для подтверждения использования индекса по `school_id` и реальный план на засиженных строках).
   - Проверить в распарсенном JSON плана:
     - присутствует узел `InitPlan` (`Parent Relationship === 'InitPlan'` или `Subplan Name` начинается с `InitPlan`);
     - индексное условие (`Index Cond`) использует параметр InitPlan по `school_id` (индекс `org_calendar_days_school_id_index` или `org_calendar_days_scope_uniq`);
     - отсутствует per-row `current_setting` в `Filter` сканирования таблицы.
   - Сохранить полный JSON-план в `storage/hybrid/modernization/T27/rls-explain.json` (и зафиксировать сводку + путь в `plan/core-ench/evidence/T27.json`).
8. Гарантированная очистка тестовых данных в `finally`.

### Шаг 8. Записать `plan/core-ench/evidence/T27.json`
Зафиксировать в `canonical_metadata_deltas` добавление миграции `2026_11_30_000800_enable_calendar_day_rls.php` для барьера `T33` (`php tools/bin/workspace manifest --write`, `php tools/bin/workspace check`), а также приложить ссылку на `storage/hybrid/modernization/T27/rls-explain.json` и резюме `InitPlan` / `Index Cond`.

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

### Сохраняется без изменений поведения
- Существующие unit/application/integration тесты `SchoolOrg` (включая тесты `ScheduleSourceReader` и `ClassTermContextEloquentReader`, благодаря опциональному `?TenantSqlTransaction $sqlTx = null` в конструкторах и fallback на `app(TenantSqlTransaction::class)`).
- Все существующие записи в `modules/school/SchoolOrg/tests/owner-boundaries.json`.
- Совместимость с `WireClient` (`TenantSqlTransaction` охватывает только короткую локальную SQL-транзакцию, никогда не сетевые вызовы).

### Намеренно обновляется
- `modules/school/SchoolOrg/tests/owner-boundaries.json`: добавляется `CalendarDayRlsTest` для подключения под реальным `school_runtime`.

---

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T27

# 1. Прямая PDO-верификация RLS под school_runtime + FORCE под school_owner + EXPLAIN (ANALYZE, BUFFERS)
php tools/tests/school-rls-policy.php \
  2>&1 | tee storage/hybrid/modernization/T27/school-rls-policy.log

# 2. Интеграционный тест SchoolOrg под реальным school_runtime через OwnerRuntimeFixture
tools/bin/suite school SchoolOrg integration --filter=CalendarDayRlsTest \
  2>&1 | tee storage/hybrid/modernization/T27/calendar-day-rls-test.log

# 3. Регрессия существующих интеграционных тестов SchoolOrg (ClassTermContext + ScheduleSource)
tools/bin/suite school SchoolOrg integration --filter='ClassTermContext|ScheduleSource|Calendar' \
  2>&1 | tee storage/hybrid/modernization/T27/school-org-regression.log

# 4. Проверка write_scope и квитанции доказательств
php tools/bin/plan-check --verify-diff T27 \
  2>&1 | tee storage/hybrid/modernization/T27/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T27 \
  2>&1 | tee storage/hybrid/modernization/T27/plan-check-evidence.log
```

### Ожидаемые результаты
- Все команды завершаются с exit code `0`, `skipped = 0`.
- В `storage/hybrid/modernization/T27/rls-explain.json` присутствует `InitPlan` и индексное условие по `school_id`.
- `CalendarDayRlsTest` и `school-rls-policy.php` подтверждают `rolsuper = false` и `rolbypassrls = false`.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Существующие конструкторы `ScheduleSourceReader` и `ClassTermContextEloquentReader` принимают `$sqlTx` как опциональный последний параметр с дефолтом `null`.
  - В окружениях SQLite (unit-тесты) `TenantSqlTransaction` безопасно пропускает PG `set_config`, сохраняя защиту от cross-tenant switch.
- **Безопасный откат:**
  - Миграция `2026_11_30_000800_enable_calendar_day_rls.php` имеет чистый `down()` (`DROP POLICY`, `NO FORCE ROW LEVEL SECURITY`, `DISABLE ROW LEVEL SECURITY`) без потери данных и без блокирующих перестроек таблицы.
  - Обёртка `TenantSqlTransaction` в `ScheduleSourceReader` и `ClassTermContextEloquentReader` полностью безопасна даже при выключенном RLS.

---

## 8. Ловушки ревьюера

Чеклист обязательной проверки для `plan/core-ench/evidence/T27.json` (`reviewer_traps_verified`):

- [ ] `TenantSqlTransaction` НЕ вызывается вокруг `TenantContext::runFor()` и НЕ держит SQL-транзакцию во время сетевых вызовов `WireClient`.
- [ ] `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY` в `ClassTermContextEloquentReader` передаётся через параметр `isolationSql` в `TenantSqlTransaction::run()` и выполняется **строго ДО** `SELECT pg_catalog.set_config(...)` (нет SQLSTATE `25001`).
- [ ] Миграция `2026_11_30_000800_enable_calendar_day_rls.php` включает оба флага (`ENABLE` + `FORCE ROW LEVEL SECURITY`) и определяет **обе** клаузы `USING` и `WITH CHECK` со скалярным InitPlan `(SELECT CASE ... END)` и `NULLIF(..., '')::uuid`.
- [ ] Все доказательства RLS (`school-rls-policy.php` и `CalendarDayRlsTest.php`) выполнены под реальным `school_runtime` (`rolsuper = false`, `rolbypassrls = false`) и `school_owner` (`FORCE`), а НЕ под суперпользователем `edufy_baseline`.
- [ ] Проверен прямой PDO negative в обход Eloquent (`SELECT = 0` без GUC и с `platform`, `INSERT/UPDATE` чужой школы → `42501`, `DELETE` чужой школы → `0` строк, сброс GUC после `COMMIT`).
- [ ] `CalendarDayRlsTest` зарегистрирован в `modules/school/SchoolOrg/tests/owner-boundaries.json`.
- [ ] Сохранён и проверен `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` в `storage/hybrid/modernization/T27/rls-explain.json` с `InitPlan` и индексным сканированием по `school_id`.
- [ ] `git diff --name-only` строго внутри `write_scope` `T27` (не затронуты `GEN`-файлы и `packages/runtime`).
