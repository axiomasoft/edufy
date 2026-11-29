---
id: T20
slug: tenant-sql-transaction-boundary
wave: 5
kind: source
depends_on: [T17]
specs: [S00, S08]
audits: [DB]
evidence: plan/core-ench/evidence/T20.json
log_dir: storage/hybrid/modernization/T20
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T20: Примитив `TenantSqlTransaction` (`SET LOCAL` строго в короткой SQL TX) и совместимость с `ConnectionHygiene`

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` изоляция тенантов на уровне SQL реализована только в PHP-слое (`packages/runtime/src/Database/Tenancy/TenantSqlGuard.php:26-172` через проверку AST/SQL-запросов), при этом отсутствует безопасный database-level примитив передачи текущего тенанта в PostgreSQL 16 для политик Row-Level Security (`edufy.tenant_type` / `edufy.tenant_id`):

1. **Нельзя привязывать SQL-транзакцию к `TenantContext::runFor()`:**
   - В Edufy `TenantContext::runFor()` оборачивает целые HTTP-обработчики и джобы, внутри которых вызывается `WireClient::call()`. `WireClient` намеренно запрещает вызовы при `DB::transactionLevel() > 0` (`wire.in_transaction`), поэтому открытие SQL-транзакции в `TenantContext::runFor()` сломает весь межсервисный Wire-обмен.
2. **Сессионный `set_config(..., false)` небезопасен:**
   - При переиспользовании соединения в long-running воркерах (или будущем PgBouncer transaction pooling) сессионные GUC создают риск утечки `edufy.tenant_id` между запросами.
3. **Ловушка `SET TRANSACTION ISOLATION LEVEL` в PostgreSQL 16:**
   - Существующие читатели вроде `ClassTermContextEloquentReader.php:38` используют `SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY`. В PostgreSQL 16 этот оператор обязан выполняться строго **до** первого SQL-запроса (включая `SELECT pg_catalog.set_config(...)`), иначе PG 16 бросает `SQLSTATE 25001`.
4. **Нет реестра RLS-таблиц и проверки совместимости `ConnectionHygiene` (`packages/runtime/src/Database/ConnectionHygiene.php:34-53`) с транзакционными `edufy.tenant_*` GUC:**
   - В `tools/tests/db-connection-hygiene.php:34-52` проверяется только абстрактный `edufy.tenant_probe`, но не реальный жизненный цикл `TenantSqlTransaction` (`COMMIT`, `ROLLBACK`, запрет cross-tenant переключения, отсутствие утечки после завершения TX).

**Цель задачи:** реализовать в `packages/runtime` два новых примитива — `TenantSqlTransaction` и `TenantSqlPolicyRegistry`, зарегистрировать их в `RuntimeServiceProvider`, обеспечить безупречную совместимость с `ConnectionHygiene` и покрыть все граничные случаи в `packages/runtime/tests-pgsql/TenantSqlTransactionTest.php` и `tools/tests/db-connection-hygiene.php` (подготовив фундамент для пилота RLS в `T27`).

## 2. Предусловия и обязательное чтение

### Предусловия
- Задача `T09` (Wave 3) и барьер `T17` завершены со статусом `"done"` (роль-уровневые таймауты PostgreSQL уже применяются в `tools/bin/db` и проверяются в `tools/tests/db-connection-hygiene.php`).

### Обязательное чтение
1. `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §3, §5.
2. `plan/core-ench/specs/S08-tenant-rls-pilot.md` — §1 (архитектурная граница `SET LOCAL`), §2 (`§2.1` `TenantSqlPolicyRegistry`, `§2.2` эталонный `TenantSqlTransaction`, `§2.3` регистрация в `RuntimeServiceProvider` и совместимость с `ConnectionHygiene`), §4.1 п.7 (обязательные тесты `TenantSqlTransactionTest.php`), §5 (чеклист ловушек ревьюера).
3. `plan/core-ench/decisions.md` — решение `D08` (примитив `TenantSqlTransaction` и пилот RLS).
4. Обязательные файлы `read_scope`:
   - `packages/runtime/src/Database/Tenancy/TenantSqlGuard.php`
   - `packages/kernel/src/Tenancy/TenantContextResolver.php`

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`)
- `packages/runtime/src/Database/ConnectionHygiene.php`
- `packages/runtime/src/RuntimeServiceProvider.php`
- `tools/tests/db-connection-hygiene.php`

### Разрешено создавать (`create`)
- `packages/runtime/src/Database/Tenancy/TenantSqlTransaction.php`
- `packages/runtime/src/Database/Tenancy/TenantSqlPolicyRegistry.php`
- `packages/runtime/tests-pgsql/TenantSqlTransactionTest.php`

### Файл квитанции доказательств (`evidence`)
- `plan/core-ench/evidence/T20.json`

### Только для чтения (`read_scope`)
- `packages/runtime/src/Database/Tenancy/TenantSqlGuard.php`
- `packages/kernel/src/Tenancy/TenantContextResolver.php`

### Не трогать / Out-of-Scope
- **НЕ изменять** `modules/school/SchoolOrg/` (включение RLS на `school.org_calendar_days` и интеграция в `ScheduleSourceReader` / `ClassTermContextEloquentReader` выполняются в `T27`).
- **НЕ изменять** `packages/kernel/` (контракт `TenantContext` / `TenantKey` остаётся неизменным; `ScopeDescriptor` относится к `T42`).
- **НЕ изменять** `packages/runtime/src/Database/Tenancy/TenantSqlGuard.php` (он находится в `read_scope` для `T20`, его параметризация относится к `T42`).
- **НЕ изменять** `packages/runtime/src/FileSecrets.php` (параллельная задача `T21` в Wave 5!).
- **НЕ изменять** `packages/runtime/src/Service.php` и не добавлять `cache.serializable_classes` / `alwaysOnOneServer` в `RuntimeServiceProvider.php` (относятся к `T34`).
- **НЕ изменять** ни один файл из `plan/core-ench/inventory/generated-files.json`.

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать `packages/runtime/src/Database/Tenancy/TenantSqlPolicyRegistry.php`
Реализовать `final class TenantSqlPolicyRegistry` строго по `S08` §2.1:
- Методы:
  - `register(string $table, string $tenantType = 'school', string $column = 'school_id'): void` (нормализация имени таблицы через `strtolower(trim($table))`; при пустом имени таблицы, типа или колонки — `InvalidArgumentException`).
  - `has(string $table): bool`
  - `policyFor(string $table): ?array` (опционально возвращает `array{tenant_type: string, column: string}|null`).
  - `all(): array` — возвращает `array<string, array{tenant_type: string, column: string}>`.

### Шаг 2. Создать `packages/runtime/src/Database/Tenancy/TenantSqlTransaction.php`
Реализовать `final class TenantSqlTransaction` строго по `S08` §2.2:
1. Константы:
   - `public const string GUC_TENANT_TYPE = 'edufy.tenant_type';`
   - `public const string GUC_TENANT_ID = 'edufy.tenant_id';`
2. Конструктор:
   - `private readonly TenantContext $tenant`
   - `private readonly DatabaseManager $db`
   - Хранилище активных транзакций по соединениям: `private SplObjectStorage $active` (`Connection => array{key: string, pdoId: ?int, depth: int}`).
3. Метод `run(callable $callback, ?TenantKey $expected = null, ?string $connectionName = null, ?string $isolationSql = null): mixed`:
   - Если `$expected !== null` → вызвать `$this->tenant->assertKey($expected)`.
   - Получить `$key = $this->tenant->key()`, `$signature = $key->type . ':' . ($key->storedId() ?? '')`, `$connection = $this->db->connection($connectionName)`.
   - **Ветка вложенного вызова (`$this->active->contains($connection)`):**
     - Если `$state['key'] !== $signature` → немедленно бросить `LogicException('Cross-tenant SQL transaction switch is forbidden (...)')` без вызова `set_config`!
     - Если `$isolationSql !== null` → бросить `LogicException('Transaction isolation level cannot be changed inside a nested TenantSqlTransaction.')`.
     - Проверить `$currentPdoId = $this->pdoId($connection)`: если `$state['pdoId'] !== null && $currentPdoId !== $state['pdoId']` → бросить `LogicException('Database connection reconnected inside an active TenantSqlTransaction.')` (fail-closed при скрытом reconnect!).
     - Инкрементировать `depth`, выполнить `$connection->transaction(...)` (savepoint) с повторным `$this->applyLocalSettings($conn, $key)` (на случай предыдущего `ROLLBACK TO SAVEPOINT`), в `finally` уменьшить `depth`.
   - **Ветка внешнего вызова (новый TX):**
     - Внутри `$connection->transaction(function (Connection $conn) ...)`:
       1. **СТРОГО ДО первого запроса:** если `$isolationSql !== null && $conn->getDriverName() === 'pgsql'`, выполнить `$conn->statement($isolationSql)`.
       2. Вызвать `$this->applyLocalSettings($conn, $key)`:
          - Для `pgsql`: `$conn->selectOne('SELECT pg_catalog.set_config(?, ?, true), pg_catalog.set_config(?, ?, true)', [self::GUC_TENANT_TYPE, $key->type, self::GUC_TENANT_ID, $key->storedId() ?? ''], false)`.
          - Для не-`pgsql` драйвера (например SQLite): `set_config` не выполняется, но `$this->active[$conn]` всё равно регистрируется, чтобы защита от cross-tenant switch работала и в unit-тестах!
       3. Зарегистрировать `$this->active[$conn] = ['key' => $signature, 'pdoId' => $this->pdoId($conn), 'depth' => 1]`.
       4. В `try { return $callback($conn); } finally { $this->decrement($conn); }` снять фрейм со стека при любом исходе (`COMMIT` или исключение/`ROLLBACK`).
4. Добавить read-only метод `public function isActive(?string $connectionName = null): bool` (полезен для диагностики и проверки в `ConnectionHygiene` / тестах).
5. **Важно по `TenantKey::storedId()`:** сверить фактический метод/свойство в `packages/kernel/src/Tenancy/TenantKey.php` (например `$key->storedId()` vs `$key->id`) — использовать точный существующий метод класса `TenantKey`.

### Шаг 3. Зарегистрировать биндинги в `packages/runtime/src/RuntimeServiceProvider.php`
В `RuntimeServiceProvider::register()`:
1. `$this->app->singleton(TenantSqlPolicyRegistry::class);`
2. `$this->app->scoped(TenantSqlTransaction::class);` — **именно `scoped`**, а не `singleton`, поскольку `TenantSqlTransaction` зависит от scoped `TenantContext` и обязан пересоздаваться при смене request/job scope (в воркерах `Queue::before` / Octane / HTTP)!

### Шаг 4. Проверить и усилить `packages/runtime/src/Database/ConnectionHygiene.php`
1. Проверить `ConnectionHygiene::reset(Connection $connection)` (`L34-53`):
   - Инвариант `$connection->transactionLevel() > 0 → return false` должен остаться нетронутым (никогда не сбрасывать активную транзакцию!).
   - После `RESET ALL; SELECT pg_advisory_unlock_all()` дополнительно убедиться, что любые случайно заданные на уровне сессии пользовательские GUC `edufy.tenant_type` и `edufy.tenant_id` гарантированно сброшены (в PostgreSQL `RESET ALL` сбрасывает custom GUC класса `edufy.*` в пустую строку `''` / дефолт; добавить явный комментарий и при необходимости перепроверку в тесте).
   - Убедиться, что сохранена логика восстановления `search_path`, `timezone` и role-level timeouts из `T09`.

### Шаг 5. Создать `packages/runtime/tests-pgsql/TenantSqlTransactionTest.php`
Реализовать комплексный live PostgreSQL 16 тест (запускаемый под реальной ролью `<schema>_runtime` или в pgsql suite `packages/runtime`):
1. Внутри `TenantSqlTransaction::run()` под `TenantKey('school', $schoolA)`:
   - `current_setting('edufy.tenant_type', true) === 'school'`, `current_setting('edufy.tenant_id', true) === $schoolA`.
   - После `COMMIT` оба GUC пусты (`''` или `null`), `isActive()` === `false`.
2. При исключении внутри `run()`:
   - Транзакция откатывается, `isActive()` === `false`, оба GUC пусты (`''` или `null`), повторный вызов `run()` для другого тенанта `$schoolB` на том же соединении успешен.
3. Вложенный same-tenant вызов (`$schoolA -> $schoolA`):
   - Работает через savepoint, сохраняет `edufy.tenant_type` / `edufy.tenant_id`.
   - Исключение внутри вложенного savepoint (пойманное во внешнем `run()`) откатывает savepoint, при этом внешний `TenantSqlTransaction` продолжает видеть `$schoolA` и успешно коммитится.
4. Вложенный cross-tenant вызов (`$schoolA -> $schoolB` и `$schoolA -> platform`):
   - Бросает `LogicException` с сообщением `Cross-tenant SQL transaction switch is forbidden`.
   - `edufy.tenant_id` во внешней транзакции остаётся равным `$schoolA` (не перезаписан!).
5. `isolationSql: 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY'`:
   - Выполняется **до** `set_config` без `SQLSTATE 25001`.
   - `SHOW transaction_isolation` === `'repeatable read'` и `SHOW transaction_read_only` === `'on'`, при этом `current_setting('edufy.tenant_id', true) === $schoolA`.
   - Попытка передать `isolationSql` во вложенном вызове бросает `LogicException`.
6. Проверка `$expected`: передача несовпадающего `expected: new TenantKey('school', $schoolB)` при активном `$schoolA` бросает исключение до открытия SQL-транзакции.
7. Проверка `TenantSqlPolicyRegistry`: регистрация (`register`), регистронезависимый поиск (`has`), список (`all`).
8. Проверка scoped-жизненного цикла в контейнере: `$app->forgetScopedInstances()` пересоздаёт `TenantSqlTransaction` вместе с `TenantContext`.

### Шаг 6. Расширить `tools/tests/db-connection-hygiene.php`
В `tools/tests/db-connection-hygiene.php` (сохранив все существующие проверки `L30-52` и проверки `T09`):
1. Получить `TenantContext` и `TenantSqlTransaction` из `$app`.
2. Выполнить `TenantContext::runFor(new TenantKey('school', $uuidA), fn () => $sqlTx->run(...))`:
   - Внутри TX проверить `current_setting('edufy.tenant_type', true) === 'school'` и `current_setting('edufy.tenant_id', true) === $uuidA`.
   - Вызвать `JobProcessing` внутри TX → проверить, что `ConnectionHygiene` не сбросил активную `TenantSqlTransaction` (`edufy.tenant_id` остался `$uuidA`).
   - После `COMMIT` проверить, что оба GUC пусты (`null` или `''`).
3. Выполнить `TenantSqlTransaction::run()` с исключением (rollback) → после rollback оба GUC пусты (`null` или `''`).
4. Оставить специально «утекший» session-level `SELECT set_config('edufy.tenant_id', $uuidA, false)` вне транзакции, послать `JobProcessing` → проверить, что `ConnectionHygiene::reset()` очистил `edufy.tenant_id` и `edufy.tenant_type` до пустого значения.

### Шаг 7. Зафиксировать `canonical_metadata_deltas` для барьера `T25`
В `plan/core-ench/evidence/T20.json` записать:
```json
[
  {
    "target_barrier": "T25",
    "kind": "runtime_tenancy_primitive_verification",
    "reason": "Added TenantSqlTransaction and TenantSqlPolicyRegistry in packages/runtime; verified ConnectionHygiene compatibility",
    "commands": [
      "php tools/tests/db-connection-hygiene.php school"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без изменений:**
  - Все существующие тесты `packages/runtime/tests/` (включая `RuntimeTest`, `ReadinessTest`, тесты `TenantSqlGuard`).
  - Все существующие ассерты `tools/tests/db-connection-hygiene.php` (runtime LOGIN, `edufy.tenant_probe`, `lock_timeout`, `search_path`, `pg_advisory_lock`, нетронутая открытая транзакция) и проверки из `T09`.
- **Намеренно обновляются:**
  - `tools/tests/db-connection-hygiene.php` — дополняется проверками `TenantSqlTransaction` (`SET LOCAL` + `COMMIT` + `ROLLBACK` + очистка случайного session-level `edufy.tenant_id`).

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T20

# 1. Тест гигиены соединений под реальным <schema>_runtime LOGIN (запускается с env тестовой БД)
php tools/tests/db-connection-hygiene.php school \
  2>&1 | tee storage/hybrid/modernization/T20/db-connection-hygiene.log

# 2. Live PostgreSQL тесты TenantSqlTransactionTest
php apps/school/vendor/bin/phpunit packages/runtime/tests-pgsql/TenantSqlTransactionTest.php \
  2>&1 | tee storage/hybrid/modernization/T20/tenant-sql-transaction.log

# 3. Существующие unit-тесты packages/runtime (регрессия RuntimeServiceProvider)
php apps/school/vendor/bin/phpunit packages/runtime/tests/RuntimeTest.php \
  2>&1 | tee storage/hybrid/modernization/T20/runtime-unit.log

# 4. Валидация write_scope и квитанции
php tools/bin/plan-check --verify-diff T20 \
  2>&1 | tee storage/hybrid/modernization/T20/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T20 \
  2>&1 | tee storage/hybrid/modernization/T20/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit_code === 0`.
- В `db-connection-hygiene.log`: строка `db-connection-hygiene: OK`, 0 `FAIL`.
- В `tenant-sql-transaction.log`: все тесты `TenantSqlTransactionTest` зелёные (0 skipped, 0 incomplete).

## 7. Совместимость и безопасный откат

- **Совместимость:**
  - `T20` добавляет исключительно opt-in примитив (`TenantSqlTransaction`) и реестр (`TenantSqlPolicyRegistry`), не меняя поведение существующих транзакций и `TenantContext::runFor()`.
  - `WireClient` по-прежнему защищён правилом `wire.in_transaction`, так как `TenantSqlTransaction` оборачивает только короткие локальные SQL-секции.
- **Безопасный откат:**
  - Безопасный `git revert` коммита `T20` без каких-либо DDL-изменений и без влияния на БД или другие сервисы.

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T20.json` заполнить `reviewer_traps_verified`:

1. **Строгий порядок `SET TRANSACTION ISOLATION LEVEL` ДО `set_config`:** в `TenantSqlTransaction::run()` оператор `$isolationSql` выполняется до первого `SELECT pg_catalog.set_config(...)`, проверено тестом `REPEATABLE READ READ ONLY` на live PostgreSQL 16 (отсутствие `SQLSTATE 25001`).
2. **Запрет cross-tenant переключения во вложенной TX:** вложенный вызов для другого `TenantKey` (как `school A -> school B`, так и `school A -> platform`) бросает `LogicException` и не перезаписывает GUC внешней транзакции.
3. **`is_local = true` (только `SET LOCAL`):** `set_config` вызывается исключительно с 3-м аргументом `true`; после `COMMIT` и после `ROLLBACK` оба GUC `edufy.tenant_type` и `edufy.tenant_id` пусты.
4. **Scoped-регистрация в контейнере:** `TenantSqlTransaction` зарегистрирован через `$this->app->scoped(...)` (а не `singleton`), чтобы не удерживать устаревший `TenantContext` между джобами.
5. **Защита от скрытого reconnect внутри активного TX:** сравнение `spl_object_id($connection->getRawPdo())` во вложенном вызове падает fail-closed с `LogicException`.
6. **Отсутствие изменений в `TenantContext::runFor()` и `SchoolOrg`:** `TenantSqlTransaction` не встроен в `TenantContext::runFor()`, файлы `SchoolOrg` не затронуты (`plan-check --verify-diff T20` === `0`).
