# S08: Примитив `TenantSqlTransaction` и Пилот PostgreSQL 16 RLS (`school.org_calendar_days`)

> **Применяется к задачам:** `T20` (`TenantSqlTransaction` + `TenantSqlPolicyRegistry`), `T27` (пилот RLS на `school.org_calendar_days`)
> **Закрытое решение:** `D08` (`plan/core-ench/decisions.md`)
> **Реальные исходники (`6503d7ba6`):**
> - `packages/runtime/src/Database/Tenancy/TenantSqlGuard.php:26-172`
> - `packages/runtime/src/Database/ConnectionHygiene.php:19-54`
> - `packages/runtime/src/RuntimeServiceProvider.php:121-248`
> - `modules/school/SchoolOrg/src/Infrastructure/ScheduleSourceReader.php:21-107`
> - `modules/school/SchoolOrg/src/Infrastructure/ClassTermContextEloquentReader.php:25-94`
> - `modules/school/SchoolOrg/src/Domain/Models/CalendarDay.php:26-43`
> - `modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php:150-215`
> - `modules/school/SchoolOrg/database/migrations/2026_09_13_020080_create_org_calendar_days_table.php:14-46`
> - `packages/testing/src/OwnerRuntimeFixture.php:13-126`
> - `tools/tests/db-connection-hygiene.php:1-55`

---

## 1. Архитектурная граница: почему `SET LOCAL` в короткой TX, а НЕ в `TenantContext::runFor()`

1. `TenantContext::runFor()` в Edufy часто оборачивает **весь HTTP-обработчик или job**, внутри которого выполняются сетевые вызовы `WireClient::call()` и `DB::transaction()`.
2. `WireClient` **намеренно запрещает** вызовы при `DB::transactionLevel() > 0` (`wire.in_transaction`). Если открывать SQL-транзакцию внутри `TenantContext::runFor()`, сломается весь межсервисный Wire-обмен!
3. Установка сессионного `set_config(..., false)` небезопасна при повторном использовании соединения (long-running worker / будущий PgBouncer transaction pooling) и создаёт риск утечки между запросами.
4. Поэтому вводится явный примитив **`TenantSqlTransaction`**, который задаёт `set_config('edufy.tenant_type', ..., true)` и `set_config('edufy.tenant_id', ..., true)` (`is_local = true` — эквивалент `SET LOCAL`) **строго внутри короткой локальной SQL-транзакции** без сетевого IO!

---

## 2. Примитив `TenantSqlTransaction` и `TenantSqlPolicyRegistry` (`T20`)

### 2.1. `packages/runtime/src/Database/Tenancy/TenantSqlPolicyRegistry.php`

Реестр таблиц сервиса, для которых включён PostgreSQL RLS (позволяет диагностике/тестам и будущей миграции модулей знать, какие таблицы находятся под database-level RLS):

```php
<?php

declare(strict_types=1);

namespace Edufy\Runtime\Database\Tenancy;

final class TenantSqlPolicyRegistry
{
    /** @var array<string, array{tenant_type: string, column: string}> */
    private array $tables = [];

    public function register(string $table, string $tenantType = 'school', string $column = 'school_id'): void
    {
        $this->tables[strtolower($table)] = [
            'tenant_type' => $tenantType,
            'column' => $column,
        ];
    }

    public function has(string $table): bool
    {
        return isset($this->tables[strtolower($table)]);
    }

    /** @return array<string, array{tenant_type: string, column: string}> */
    public function all(): array
    {
        return $this->tables;
    }
}
```

### 2.2. `packages/runtime/src/Database/Tenancy/TenantSqlTransaction.php`

Инварианты реализации:
1. Читает текущий `TenantKey` из `TenantContext` (либо принимает явный `?TenantKey $expected = null`, проверяя `$this->tenant->assertKey($expected)`).
2. Поддерживает опциональный `?string $isolationSql = null` (например, `'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY'` для `ClassTermContextEloquentReader.php:38`!).
   - **Критично для PostgreSQL 16:** `SET TRANSACTION ISOLATION LEVEL ...` **обязан** выполняться **ДО** первого запроса (`SELECT set_config(...)`), иначе PG 16 бросает SQLSTATE `25001` (`SET TRANSACTION ISOLATION LEVEL must be called before any query`)!
3. **Вложенные вызовы того же тенанта разрешены:** если на соединении уже активен `TenantSqlTransaction` с **тем же** `(type, id)`, вложенный вызов открывает savepoint (стандартный `$connection->transaction()`) и переподтверждает `set_config(..., true)` (на случай если перед ним был `ROLLBACK TO SAVEPOINT`).
4. **Переключение тенанта внутри активной SQL-транзакции ЗАПРЕЩЕНО:** если на соединении уже открыт `TenantSqlTransaction` для `(school, A)`, а вложенный вызов пытается войти для `(school, B)` или `(platform, null)` → немедленно бросается `LogicException('Cross-tenant SQL transaction switch is forbidden.')` (без вызова `set_config`!).
5. **Безопасность при rollback и reconnect:**
   - Для каждого `Connection` хранится стек `[tenantKey, pdoObjectId]`.
   - При выходе (commit или throw/rollback) `finally` аккуратно снимает фрейм со стека.
   - Если `spl_object_id($connection->getPdo())` изменился внутри вложенного фрейма (переподключение соединения!) → бросается `LogicException('Database connection reconnected inside an active TenantSqlTransaction.')` (fail-closed!).
   - На не-`pgsql` драйвере (например, SQLite unit-фикстуры) выполняет `$connection->transaction($callback)` без PG `set_config`, но **сохраняет** проверку запрета cross-tenant switch!

```php
<?php

declare(strict_types=1);

namespace Edufy\Runtime\Database\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use SplObjectStorage;

final class TenantSqlTransaction
{
    public const string GUC_TENANT_TYPE = 'edufy.tenant_type';

    public const string GUC_TENANT_ID = 'edufy.tenant_id';

    /** @var SplObjectStorage<Connection, array{key: string, pdoId: ?int, depth: int}> */
    private SplObjectStorage $active;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly DatabaseManager $db,
    ) {
        $this->active = new SplObjectStorage;
    }

    /**
     * Выполняет короткую локальную SQL-транзакцию с SET LOCAL (is_local = true) для текущего тенанта.
     * НИКОГДА не оборачивать сетевые вызовы (WireClient) или весь TenantContext::runFor().
     *
     * @template T
     * @param  callable(Connection): T  $callback
     * @return T
     */
    public function run(
        callable $callback,
        ?TenantKey $expected = null,
        ?string $connectionName = null,
        ?string $isolationSql = null,
    ): mixed {
        if ($expected !== null) {
            $this->tenant->assertKey($expected);
        }

        $key = $this->tenant->key();
        $signature = $key->type.':'.($key->id ?? '');
        $connection = $this->db->connection($connectionName);

        if ($this->active->contains($connection)) {
            $state = $this->active[$connection];
            if ($state['key'] !== $signature) {
                throw new LogicException(sprintf(
                    'Cross-tenant SQL transaction switch is forbidden (%s -> %s).',
                    $state['key'],
                    $signature,
                ));
            }
            if ($isolationSql !== null) {
                throw new LogicException('Transaction isolation level cannot be changed inside a nested TenantSqlTransaction.');
            }
            $currentPdoId = $this->pdoId($connection);
            if ($state['pdoId'] !== null && $currentPdoId !== $state['pdoId']) {
                throw new LogicException('Database connection reconnected inside an active TenantSqlTransaction.');
            }

            $this->active[$connection] = [
                'key' => $state['key'],
                'pdoId' => $state['pdoId'],
                'depth' => $state['depth'] + 1,
            ];

            try {
                return $connection->transaction(function (Connection $conn) use ($callback, $key): mixed {
                    $this->applyLocalSettings($conn, $key);

                    return $callback($conn);
                });
            } finally {
                $this->decrement($connection);
            }
        }

        return $connection->transaction(function (Connection $conn) use ($callback, $key, $signature, $isolationSql): mixed {
            if ($isolationSql !== null && $conn->getDriverName() === 'pgsql') {
                // MUST execute before any query (including SELECT set_config) in PostgreSQL 16!
                $conn->statement($isolationSql);
            }

            $this->applyLocalSettings($conn, $key);

            $this->active[$conn] = [
                'key' => $signature,
                'pdoId' => $this->pdoId($conn),
                'depth' => 1,
            ];

            try {
                return $callback($conn);
            } finally {
                $this->decrement($conn);
            }
        });
    }

    private function applyLocalSettings(Connection $connection, TenantKey $key): void
    {
        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $connection->selectOne(
            "SELECT pg_catalog.set_config(?, ?, true), pg_catalog.set_config(?, ?, true)",
            [
                self::GUC_TENANT_TYPE,
                $key->type,
                self::GUC_TENANT_ID,
                $key->storedId() ?? '',
            ],
            false,
        );
    }

    private function pdoId(Connection $connection): ?int
    {
        $raw = $connection->getRawPdo();

        return $raw instanceof \PDO ? spl_object_id($raw) : null;
    }

    private function decrement(Connection $connection): void
    {
        if (! $this->active->contains($connection)) {
            return;
        }
        $state = $this->active[$connection];
        if ($state['depth'] <= 1) {
            $this->active->detach($connection);
        } else {
            $this->active[$connection] = [
                'key' => $state['key'],
                'pdoId' => $state['pdoId'],
                'depth' => $state['depth'] - 1,
            ];
        }
    }
}
```

### 2.3. Регистрация в `RuntimeServiceProvider` и совместимость с `ConnectionHygiene`
- В `RuntimeServiceProvider::register()`:
  - `$this->app->singleton(TenantSqlPolicyRegistry::class);`
  - `$this->app->scoped(TenantSqlTransaction::class);` (scoped, т.к. зависит от scoped `TenantContext`!).
- В `ConnectionHygiene::reset()`:
  - Уже защищает от сброса открытой транзакции (`$connection->transactionLevel() > 0` → `return false`).
  - После завершения транзакции `set_config(..., true)` очищается PostgreSQL автоматически на `COMMIT`/`ROLLBACK`, а `RESET ALL` в `ConnectionHygiene::reset()` дополнительно гарантирует сброс любых случайно установленных session-level `edufy.tenant_*`.
- В `tools/tests/db-connection-hygiene.php`: добавить проверку, что `TenantSqlTransaction` устанавливает `edufy.tenant_type` / `edufy.tenant_id` только внутри TX и после `COMMIT`/`ROLLBACK` оба GUC пусты (`''` или `null`).

---

## 3. Пилот PostgreSQL 16 RLS на `school.org_calendar_days` (`T27`)

### 3.1. Миграция: `2026_11_30_000800_enable_calendar_day_rls.php`

Путь: `modules/school/SchoolOrg/database/migrations/2026_11_30_000800_enable_calendar_day_rls.php`

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\CalendarDay;

return new class extends Migration
{
    public function up(): void
    {
        $table = (new CalendarDay)->getTable(); // org_calendar_days

        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");

        DB::statement(<<<SQL
            DROP POLICY IF EXISTS org_calendar_days_school_isolation ON {$table}
        SQL);

        DB::statement(<<<SQL
            CREATE POLICY org_calendar_days_school_isolation
                ON {$table}
                AS PERMISSIVE
                FOR ALL
                TO PUBLIC
                USING (
                    school_id = (
                        SELECT CASE
                            WHEN pg_catalog.current_setting('edufy.tenant_type', true) = 'school'
                                THEN NULLIF(pg_catalog.current_setting('edufy.tenant_id', true), '')::uuid
                            ELSE NULL
                        END
                    )
                )
                WITH CHECK (
                    school_id = (
                        SELECT CASE
                            WHEN pg_catalog.current_setting('edufy.tenant_type', true) = 'school'
                                THEN NULLIF(pg_catalog.current_setting('edufy.tenant_id', true), '')::uuid
                            ELSE NULL
                        END
                    )
                )
        SQL);
    }

    public function down(): void
    {
        $table = (new CalendarDay)->getTable();

        DB::statement("DROP POLICY IF EXISTS org_calendar_days_school_isolation ON {$table}");
        DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
    }
};
```

### 3.2. Почему скалярный подзапрос `(SELECT CASE ... END)` обязателен на PG 16

1. **Производительность (InitPlan + Index Scan):** в PostgreSQL 16 обёртка `(SELECT ...)` вокруг `current_setting(...)` заставляет планировщик вычислить выражение **один раз на запрос** как `InitPlan 1` и подставить константный UUID в `Index Cond: (school_id = $0)` по индексу `org_calendar_days_school_id_index` / `org_calendar_days_scope_uniq`. Без `(SELECT ...)` выражение пересчитывается на каждую строку и может свалиться в Seq Scan!
2. **Fail-closed при любых аномалиях:**
   - GUC не задан (`current_setting(..., true)` → `NULL` или `''`) → `CASE` возвращает `NULL` → `school_id = NULL` → `UNKNOWN` (ложно) → `0` строк на `SELECT`, `42501` на `INSERT`/`UPDATE`.
   - `edufy.tenant_type = 'platform'` → `ELSE NULL` → `0` строк на `SELECT`, `42501` на `INSERT`/`UPDATE`.
   - `edufy.tenant_type = 'school'`, `edufy.tenant_id = ''` → `nullif('', '')` → `NULL` (не падает с ошибкой каста `""` в `uuid`!).
3. **`FORCE ROW LEVEL SECURITY`:** политика применяется даже к владельцу таблицы `school_owner` (но **не** к `SUPERUSER` или `BYPASSRLS`, поэтому все проверки обязаны идти под реальным `school_runtime` и `school_migrator`!).

### 3.3. Интеграция `TenantSqlTransaction` в `SchoolOrg`

1. **`modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php`:**
   - В `boot()`: зарегистрировать `$this->app->make(TenantSqlPolicyRegistry::class)->register('org_calendar_days', 'school', 'school_id');`.
2. **`modules/school/SchoolOrg/src/Infrastructure/ScheduleSourceReader.php` (`L70-76`):**
   - Внедрить `?TenantSqlTransaction $sqlTx = null` в конструктор (с fallback `app(TenantSqlTransaction::class)` при отсутствии в старых unit-конструкторах).
   - Обернуть `calendar(string $date)` в `$this->sqlTx->run(fn () => ...)`:
     ```php
     public function calendar(string $date): array
     {
         return $this->sqlTx()->run(
             fn (): array => array_values(
                 CalendarDay::query()->where('date', $date)->get()->map(
                     fn (CalendarDay $day): ScheduleCalendarDay => new ScheduleCalendarDay(
                         type: $day->day_type,
                         weekday: $day->moved_from_weekday === null ? null : (int) $day->moved_from_weekday,
                         grade: $day->grade === null ? null : (int) $day->grade,
                         classId: $day->class_id,
                     )
                 )->all()
             ),
         );
     }
     ```
3. **`modules/school/SchoolOrg/src/Infrastructure/ClassTermContextEloquentReader.php` (`L29-68`):**
   - Заменить `$db->transaction(...)` + `$db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY')` на:
     ```php
     $context = $this->sqlTx()->run(
         callback: function (Connection $conn) use ($selection): ClassTermContext {
             $observation = $conn->selectOne('SELECT statement_timestamp() AS observed_at', [], false);
             // ... чтение School, SchoolClass, AcademicYear, AcademicTerm, CalendarDay ...
         },
         expected: new TenantKey('school', $selection->schoolId),
         isolationSql: 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY',
     );
     ```
   - **Обратите внимание:** `isolationSql` передаётся в `TenantSqlTransaction::run()`, который выполнит `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY` **до** `SELECT set_config(...)` — ошибки `25001` не будет!
   - **Проверка всех остальных точек записи/чтения `CalendarDay` в `SchoolOrg`:** при тестировании `CalendarDay` через Eloquent под реальным `school_runtime` (в `CalendarDayRlsTest.php` и существующих тестах `SchoolOrg`), убедитесь, что `CalendarDay` читается/пишется в рамках `TenantSqlTransaction` там, где работает `school_runtime` (под `edufy_baseline` superuser существующие тесты в модуле продолжат работать, но для новых RLS-тестов обязателен `OwnerRuntimeFixture::connect()`!).

---

## 4. Протокол верификации под реальным `school_runtime` LOGIN

> **СТРОГИЙ ЗАПРЕТ:** Никакой тест, запущенный под `edufy_baseline` (или любой ролью с `rolsuper = true` / `rolbypassrls = true`), **НЕ ЯВЛЯЕТСЯ** доказательством работы RLS! В PostgreSQL `SUPERUSER` и `BYPASSRLS` обходят даже `FORCE ROW LEVEL SECURITY`.

### 4.1. Обязательные проверки в `tools/tests/school-rls-policy.php` (чистый PDO) и `CalendarDayRlsTest.php` (`OwnerRuntimeFixture::connect()`)

1. **Проверка атрибутов роли (обязательный assertion в самом начале теста!):**
   ```sql
   SELECT
       session_user::text AS session_user,
       current_user::text AS current_user,
       r.rolsuper,
       r.rolbypassrls
   FROM pg_roles r
   WHERE r.rolname = current_user;
   ```
   Ожидание: `session_user === 'school_runtime'`, `rolsuper === false`, `rolbypassrls === false`.
2. **Проверка каталога `pg_class` и `pg_policies`:**
   - `relrowsecurity = true` AND `relforcerowsecurity = true` для `school.org_calendar_days`.
   - Политика `org_calendar_days_school_isolation` существует (`cmd = 'ALL'`, `permissive = 'PERMISSIVE'`).
3. **Seed двух школ (School A и School B)** через admin/setup с 2+ строками `org_calendar_days` в каждой школе.
4. **Прямые негативные тесты PDO под `school_runtime` (в обход Eloquent и `TenantSqlGuard`!):**
   - **Без `set_config`:**
     - `SELECT count(*) FROM school.org_calendar_days` === `0`.
     - `INSERT INTO school.org_calendar_days (...) VALUES (..., school_a, ...)` → **SQLSTATE `42501`** (`new row violates row-level security policy`).
   - **С `edufy.tenant_type = 'platform'`, `edufy.tenant_id = ''`:**
     - `SELECT count(*) FROM school.org_calendar_days` === `0`.
   - **С `edufy.tenant_type = 'school'`, `edufy.tenant_id = <school_a>` (внутри `BEGIN ...` с `is_local = true`):**
     - `SELECT id, school_id FROM school.org_calendar_days` → видит **только** строки `school_a`, **0** строк `school_b`.
     - `SELECT count(*) FROM school.org_calendar_days WHERE school_id = <school_b>` === `0`.
     - `INSERT` со `school_id = <school_b>` → **SQLSTATE `42501`**.
     - `UPDATE school.org_calendar_days SET school_id = <school_b> WHERE id = <row_a_id>` → **SQLSTATE `42501`**.
     - `DELETE FROM school.org_calendar_days WHERE id = <row_b_id>` → `rowCount() === 0` (строка School B цела!).
   - **После `COMMIT` (проверка `SET LOCAL` + `ConnectionHygiene`):**
     - Вне транзакции `SELECT count(*) FROM school.org_calendar_days` === `0` (GUC сброшен автоматически!).
5. **Тест `FORCE ROW LEVEL SECURITY` под table owner (`school_migrator` с активным `SET ROLE school_owner`):**
   - Проверить `current_user === 'school_owner'`, `rolsuper === false`, `rolbypassrls === false`.
   - Без `set_config`: `SELECT count(*) FROM school.org_calendar_days` === **`0`** (доказывает действие `FORCE` даже на владельца таблицы!).
6. **Receipt `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` на PostgreSQL 16 (под `school_runtime`):**
   - Засидить достаточный объём или `SET enable_seqscan = off` для проверки индекса + проверить реальный план без хинтов на `WHERE date = '2026-10-15'`.
   - Убедиться, что в плане присутствует **`InitPlan`** (вычисление `(SELECT CASE ... END)` один раз до сканирования) и индексное условие по `school_id` (`org_calendar_days_school_id_index` или `org_calendar_days_scope_uniq`).
   - Сохранить JSON-квитанцию плана в evidence `plan/core-ench/evidence/T27.json`!
7. **Тесты `TenantSqlTransaction` (`packages/runtime/tests-pgsql/TenantSqlTransactionTest.php`):**
   - Вложенный same-tenant работает и сохраняет `set_config`.
   - Вложенный cross-tenant (`school A -> school B` и `school A -> platform`) бросает `LogicException` и не меняет GUC.
   - Исключение внутри вложенного savepoint откатывает savepoint, при этом внешний `TenantSqlTransaction` сохраняет свой тенант.
   - `isolationSql = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY'` выполняется без SQLSTATE `25001`.
   - После `COMMIT` и после `ROLLBACK` GUC `edufy.tenant_type` и `edufy.tenant_id` пусты.
8. **Регистрация в `modules/school/SchoolOrg/tests/owner-boundaries.json`:**
   - Добавить `{"class": "CalendarDayRlsTest", "owners": ["school"]}` в `owner-boundaries.json`, чтобы `tools/bin/test` прокидывал реальный `EDUFY_TEST_OWNER_RUNTIME=school_runtime` и `EDUFY_TEST_OWNER_PASSWORD` для `OwnerRuntimeFixture::connect()`!

---

## 5. Чеклист ловушек ревьюера

- [ ] `TenantSqlTransaction` никогда не вызывается вокруг `TenantContext::runFor()` и никогда не держит SQL-транзакцию во время HTTP/`WireClient`.
- [ ] `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY` в `ClassTermContextEloquentReader` выполняется **СТРОГО ДО** `SELECT set_config(...)` (иначе PG 16 бросает `25001`).
- [ ] Вложенный cross-tenant вызов в `TenantSqlTransaction` падает с `LogicException`, а не перезаписывает `edufy.tenant_id`.
- [ ] Политика RLS на `org_calendar_days` использует обе клаузы `USING` и `WITH CHECK`, обёрнутые в InitPlan `(SELECT CASE ... END)`, и включены оба флага `ENABLE` + `FORCE ROW LEVEL SECURITY`.
- [ ] Все доказательства RLS выполнены под реальным `school_runtime` (`rolsuper=false, rolbypassrls=false`) и `school_owner` (`FORCE`), а не под `edufy_baseline`!
- [ ] `CalendarDayRlsTest` добавлен в `modules/school/SchoolOrg/tests/owner-boundaries.json`.
- [ ] `EXPLAIN (ANALYZE, BUFFERS)` подтверждает наличие `InitPlan` и отсутствие per-row вызова `current_setting`.
