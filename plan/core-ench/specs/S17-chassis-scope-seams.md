# S17: Шов `ScopeDescriptor` в Chassis и Ratchet-запрет новых продуктовых литералов в `packages/*`

> **Применяется к задаче:** `T42` (и финальный барьер `T45`)
> **Реальные исходники (`6503d7ba6`):**
> - `packages/kernel/src/Tenancy/TenantKey.php:1-74` (`TYPES = ['school', 'ministry', 'club', 'person', 'platform']`, хардкод `'school'` и `school_id`)
> - `packages/kernel/src/Tenancy/TenantContext.php:1-24` и `TenantContextResolver.php:1-51`
> - `packages/runtime/src/Database/Tenancy/TenantSqlGuard.php:1-172` (хардкод `'school_id'` на `L115, 129, 145, 158` и `hasSchoolColumn` на `L65`)
> - `packages/runtime/src/Database/Tenancy/TenantSchoolColumnMetadataCache.php:1-132` (хардкод `column: 'school_id'` на `L31`)
> - `packages/runtime/src/RuntimeServiceProvider.php:123-126, 206-248`
> - `packages/runtime/tests-pgsql/TenantSqlGuardMetadataTest.php:1-360`
> - `tools/tests/static-arch/run.php:1-154`

## 1. Цель и границы (D11)
Мы подготавливаем внутренние пакеты шасси (`packages/kernel`, `packages/runtime`) к переиспользованию в будущих продуктах (например Flex CRM с колонкой `workspace_id` вместо `school_id`), **НЕ** ломая 21 существующий модуль Edufy и **НЕ** вынося преждевременно пакеты во внешний Packagist/Copier-репозиторий.

**Принцип обратной совместимости:**
- Весь существующий код Edufy продолжает вызывать `TenantKey`, `TenantContext::key()`, `TenantKey::storedId()`, `TenantKey::assertColumn(...)` и `TenantSchoolColumnMetadataCache::hasSchoolColumn(...)` без единой правки в `modules/*`!
- Внутри шасси (`TenantSqlGuard` и `TenantSchoolColumnMetadataCache`) жёстко зашитый `'school_id'` заменяется на контракт `ScopeDescriptor`, по умолчанию привязанный к Edufy-адаптеру `DefaultScopeDescriptor` (который делегирует в `TenantKey` / `'school_id'`).

---

## 2. Контракт `Edufy\Kernel\Tenancy\ScopeDescriptor` (`packages/kernel`)

### 2.1. Интерфейс `packages/kernel/src/Tenancy/ScopeDescriptor.php`

```php
<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

/**
 * Product-neutral tenant/scope descriptor for chassis SQL guards and metadata caches.
 * Edufy binds DefaultScopeDescriptor (school_id / TenantKey); future products (e.g. CRM)
 * may bind a custom ScopeDescriptor (e.g. workspace_id) without patching packages/runtime.
 */
interface ScopeDescriptor
{
    /** Logical scope type (e.g. 'school', 'platform', 'workspace'). */
    public function type(): string;

    /**
     * SQL column name enforcing row isolation (e.g. 'school_id', 'workspace_id'),
     * or null when this descriptor does not isolate by a single column.
     */
    public function columnName(): ?string;

    /**
     * Expected value stored in columnName() for the active context:
     * - non-empty string (e.g. UUID) for a scoped tenant;
     * - null for a platform/global scope;
     * - throws LogicException if the active scope type is forbidden from storing columnName().
     */
    public function storedValue(): ?string;

    /**
     * Whether rows with columnName() IS NULL are permitted alongside the active scoped value
     * for the given table/policy (used for platform-wide fallback rows).
     */
    public function allowsNullableScope(): bool;
}
```

### 2.2. Обратно-совместимый мост в `packages/kernel/src/Tenancy/TenantKey.php`

`TenantKey` реализует `ScopeDescriptor` (не меняя ни одной существующей публичной сигнатуры, константы `TYPES`, сообщений об ошибках или поведения `storedId()` / `assertColumn()`!):

```php
// packages/kernel/src/Tenancy/TenantKey.php
final readonly class TenantKey implements ScopeDescriptor
{
    // ... существующие константы, конструктор, platform(), isPlatform(), storedId(), assertColumn() БЕЗ ИЗМЕНЕНИЙ ...

    public function type(): string
    {
        return $this->type;
    }

    public function columnName(): ?string
    {
        return 'school_id';
    }

    public function storedValue(): ?string
    {
        return $this->storedId();
    }

    public function allowsNullableScope(): bool
    {
        return false;
    }

    /**
     * Generic value assertion for any ScopeDescriptor (used by TenantSqlGuard).
     */
    public static function assertScopeValue(ScopeDescriptor $scope, mixed $columnValue): void
    {
        if ($columnValue !== null && ! is_string($columnValue)) {
            throw new LogicException('Scope column value must be a string or null.');
        }

        $expected = $scope->storedValue();
        if ($expected !== null) {
            if ($columnValue !== $expected) {
                throw new LogicException('Cross-scope data access is forbidden.');
            }

            return;
        }

        if ($columnValue !== null) {
            throw new LogicException('Cross-scope data access is forbidden.');
        }
    }
}
```

> **Важно:** `TenantKey::assertColumn(TenantContext $tenant, mixed $columnId)` сохраняется полностью без изменения текста исключений (`'Доступ к другой школе запрещён.'`, `'school_id должен быть uuid-строкой или null.'`), чтобы ни один существующий тест в 21 модуле не сломался по `expectExceptionMessage`.

---

## 3. Параметризация `packages/runtime` через `ScopeDescriptor`

### 3.1. `packages/runtime/src/Database/Tenancy/DefaultScopeDescriptor.php`

Адаптер по умолчанию для Edufy, получающий активный `ScopeDescriptor` из текущего `TenantContext` (и при необходимости позволяющий переопределить `columnName` / `allowsNullableScope` фабрикой/резолвером в контейнере):

```php
<?php

declare(strict_types=1);

namespace Edufy\Runtime\Database\Tenancy;

use Edufy\Kernel\Tenancy\ScopeDescriptor;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;

/**
 * Default Edufy bridge from TenantContext + TenantSqlCarrierPolicies to ScopeDescriptor.
 * Resolves the active scope per-check because TenantContext is scoped per request/job
 * while TenantSqlGuard is a connection-lifetime singleton.
 */
final readonly class DefaultScopeDescriptor implements ScopeDescriptor
{
    public function __construct(
        private TenantContext $tenant,
        private string $column = 'school_id',
        private bool $nullableScope = false,
    ) {}

    public function type(): string
    {
        return $this->tenant->key()->type();
    }

    public function columnName(): ?string
    {
        return $this->column;
    }

    public function storedValue(): ?string
    {
        return $this->tenant->key()->storedValue();
    }

    public function allowsNullableScope(): bool
    {
        return $this->nullableScope;
    }

    public function withNullableScope(bool $allowed): self
    {
        return new self($this->tenant, $this->column, $allowed);
    }

    public static function forTable(
        TenantContext $tenant,
        TenantSqlCarrierPolicies $policies,
        string $table,
        string $column = 'school_id',
    ): self {
        return new self(
            tenant: $tenant,
            column: $column,
            nullableScope: $policies->allowsNullableSchoolScope($table),
        );
    }
}
```

### 3.2. Параметризация `TenantSchoolColumnMetadataCache.php`

В `packages/runtime/src/Database/Tenancy/TenantSchoolColumnMetadataCache.php`:
1. Ключ кэша расширяется с `connection\0schema\0table` до `connection\0schema\0table\0column` (чтобы одна и та же таблица корректно кэшировалась для разных имён колонок, например `'school_id'` и `'workspace_id'`!).
2. Добавляется обобщённый метод:
   ```php
   public function hasScopeColumn(Connection $connection, string $table, string $column): bool
   ```
   который проверяет формат `$column` (`/^[a-z_][a-z0-9_]*$/`), обращается к `$connection->getSchemaBuilder()->hasColumn(table: $table, column: $column)` и кэширует результат в LRU-кэше `LIMIT = 128`.
3. Существующий метод `hasSchoolColumn(Connection $connection, string $table): bool` сохраняется как однострочный делегат:
   ```php
   public function hasSchoolColumn(Connection $connection, string $table): bool
   {
       return $this->hasScopeColumn(connection: $connection, table: $table, column: 'school_id');
   }
   ```
4. В `forgetTable(string $connectionName, string $table)` проверяется совпадение сегментов `explode("\0", $key)` (`$parts[0] === $connectionName && $parts[2] === $table`), чтобы корректно очищать записи для **любой** колонки этой таблицы!

### 3.3. Параметризация `TenantSqlGuard.php` и `RuntimeServiceProvider.php`

1. **Конструктор `TenantSqlGuard`:** получает опциональный параметр (в конце, чтобы сохранить обратную совместимость со всеми вызовами `new TenantSqlGuard(...)`!):
   ```php
   /** @param  (callable(string): ScopeDescriptor)|null  $scopeResolver */
   public function __construct(
       private readonly TenantSchoolColumnMetadataCache $schoolColumnCache,
       private readonly TenantSqlWriteOwnerRegistry $writeOwners,
       private readonly TenantSqlOwnerExemptionRegistry $ownerExemptions,
       private readonly TenantSqlCarrierPolicies $policies,
       private readonly Container $container,
       private readonly ?\Closure $scopeResolver = null,
   ) {}
   ```
2. **Разрешение активного `ScopeDescriptor` для таблицы в `check()`:**
   - Если передан `$this->scopeResolver` → `$scope = ($this->scopeResolver)($table)`.
   - Иначе если в контейнере явно привязан `ScopeDescriptor::class` → `$scope = $this->container->make(ScopeDescriptor::class)`.
   - Иначе fallback → `DefaultScopeDescriptor::forTable($tenant, $this->policies, $table)`.
   - Из `$scope->columnName()` извлекается `$column`:
     - если `$column === null`, таблица не проверяется по scope-колонке;
     - проверка наличия колонки вызывает `$this->schoolColumnCache->hasScopeColumn(connection: $connection, table: $table, column: $column)`.
3. **Замена всех 4 захардкоженных `'school_id'` в `checkSchoolCarrier()` на `preg_quote($column, '/')`:**
   - `L115`: `$index = array_search($column, $columns, true);`
   - `L128-129`: проверка nullable-scope через `$scope->allowsNullableScope() || $this->policies->allowsNullableSchoolScope($table)` и регулярку с `preg_quote($column, '/')`;
   - `L145`: `$predicate = '/"'.preg_quote($alias, '/').'"\."'.preg_quote($column, '/').'"\s*'.($scopeValue === null ? 'is null' : '=\s*\?').'/i';`
   - `L158`: `preg_match('/"?'.preg_quote($column, '/').'"?\s*=\s*\?/', $update[1], ...)`
   - В `assertScopeBinding()`: если `$column === 'school_id'` и `$scope instanceof DefaultScopeDescriptor` (или `TenantKey`), вызывается `TenantKey::assertColumn($tenant, $value)` (сохраняя 100% старых сообщений об ошибках для Edufy!); для произвольного `ScopeDescriptor` вызывается `TenantKey::assertScopeValue($scope, $value)`.
4. **Регистрация в `RuntimeServiceProvider.php`:**
   - `RuntimeServiceProvider::register()` биндит `TenantSchoolColumnMetadataCache::class` и `TenantSqlGuard::class` как прежде, а также регистрирует `bindIf` для `ScopeDescriptor::class`:
     ```php
     $this->app->bindIf(ScopeDescriptor::class, fn ($app): ScopeDescriptor => new DefaultScopeDescriptor(
         tenant: $app->make(TenantContext::class),
     ));
     ```
     Любой будущий продукт или тест может перебить `ScopeDescriptor::class` в контейнере, не модифицируя `packages/runtime`.

---

## 4. Доказательство на реальном PostgreSQL (`workspace_id` фикстура)

### 4.1. `packages/kernel/tests/ScopeDescriptorTest.php`
Юнит-тест (запускается через `docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_kernel --entrypoint bash tools -c 'cd packages/kernel && vendor/bin/phpunit'` / phpunit):
- `TenantKey` реализует `ScopeDescriptor` (`school` → `columnName()='school_id'`, `storedValue()=$uuid`; `platform` → `storedValue()=null`; `ministry`/`club`/`person` → `LogicException` на `storedValue()`).
- Пользовательский non-school `ScopeDescriptor` (например `WorkspaceScopeDescriptor` с `type()='workspace'`, `columnName()='workspace_id'`, `storedValue()=$wsUuid`, `allowsNullableScope()=false`) проходит `TenantKey::assertScopeValue()` для своего `$wsUuid` и бросает `LogicException` для чужого UUID или `null`.

### 4.2. `packages/runtime/tests-pgsql/ScopeDescriptorSqlGuardTest.php`
Реальный PostgreSQL-тест (запускается через `TEST_RUN_ID=<id> tools/bin/test package runtime --suite pgsql`, паттерн копируется из `TenantSqlGuardMetadataTest.php:47-80` с fail-closed проверкой `edufy-test-run:<id>`):
1. Создаёт реальную таблицу в PostgreSQL **БЕЗ колонки `school_id`**, но с колонкой `workspace_id uuid not null`:
   ```sql
   CREATE TABLE rtpg_crm_deals (
       id uuid PRIMARY KEY,
       workspace_id uuid NOT NULL,
       title text NOT NULL
   );
   ```
2. Подключает `TenantSqlGuard` с custom `ScopeDescriptor` (`type='workspace'`, `columnName='workspace_id'`, `storedValue=WORKSPACE_A`).
3. Доказывает на живом PG 16:
   - **INSERT с `workspace_id = WORKSPACE_A`** через Eloquent-модель (`Deal`) → **успешно**, строка записана в PG;
   - **INSERT с чужим `workspace_id = WORKSPACE_B`** → **отклонён** `LogicException` (`Cross-scope data access is forbidden`);
   - **SELECT с `"rtpg_crm_deals"."workspace_id" = ?` (`WORKSPACE_A`)** → **успешно**;
   - **SELECT без предиката `workspace_id`** или **SELECT с `WORKSPACE_B`** → **отклонён** `LogicException`;
   - **Raw `DB::table('rtpg_crm_deals')->get()` вне allowlist** → **отклонён** `LogicException`;
   - **UPDATE `SET workspace_id = WORKSPACE_B`** → **отклонён** `LogicException`;
   - **Nullable scope:** с `allowsNullableScope() === true` разрешён предикат `("rtpg_crm_deals"."workspace_id" = ? or "rtpg_crm_deals"."workspace_id" is null)` для `WORKSPACE_A`, но по-прежнему отклонён произвольный `OR`.
   - **Metadata cache:** `TenantSchoolColumnMetadataCache::hasScopeColumn($db, 'rtpg_crm_deals', 'workspace_id') === true` и `hasScopeColumn($db, 'rtpg_crm_deals', 'school_id') === false` одновременно без коллизии ключей кэша!

---

## 5. Ratchet-тест `ChassisProductLiteralTest.php` и Baseline

### 5.1. Текущее состояние литералов в `packages/*/src/` (`6503d7ba6`)
По фактическому скану исходников `packages/*/src/**/*.php` (исключая `vendor/`, `tests/`, `tests-pgsql/`):
- `school_id`: `56` (`kernel: 22`, `outbox: 17`, `runtime: 9`, `testing: 8`)
- `ministry`: `7` (`outbox: 6`, `kernel: 1`)
- `club`: `7` (`outbox: 6`, `kernel: 1`)
- `student`: `0`
- `edufy`: `358` (в основном namespace `Edufy\...` и заголовки `Edufy-*` — для `edufy` в ratchet-тесте отделяются PHP `namespace`/`use Edufy\` декларации от строковых/бизнес-литералов либо фиксируются пофайловым счётчиком в baseline!).

### 5.2. Формат `architecture/manifests/chassis-product-literals-baseline.json`
Чтобы избежать ложных срабатываний на `namespace Edufy\...` и при этом строго блокировать **любые новые** продуктовые литералы в `packages/*`:

```json
{
  "schema_version": "edufy.chassis-product-literals-baseline.v1",
  "source_revision": "6503d7ba675645364dd5475f927e4c42a0a94125",
  "policy": "Ratchet only: counts may decrease or stay equal; ANY new file or increased count fails ChassisProductLiteralTest.",
  "tracked_literals": ["school_id", "ministry", "club", "student", "edufy"],
  "excluded_line_patterns": [
    "^\\s*(?:namespace|use)\\s+Edufy\\\\"
  ],
  "files": {
    "packages/kernel/src/Tenancy/TenantKey.php": {
      "school_id": 4,
      "ministry": 1,
      "club": 1,
      "student": 0,
      "edufy": 0
    }
  }
}
```

### 5.3. Логика `tools/tests/static-arch/ChassisProductLiteralTest.php`
Тест пишется в точном стиле `tools/tests/static-arch/run.php` (`it(...)`, `expect(...)->toBeEmpty()`, `base_path()`, `File::allFiles()`):
1. Читает `architecture/manifests/chassis-product-literals-baseline.json`.
2. Сканирует все `packages/*/src/**/*.php` (через `File::allFiles(base_path('packages'))`, пропуская `/tests/`, `/tests-pgsql/`, `/vendor/`).
3. В каждом файле построчно (пропуская строки, совпадающие с `excluded_line_patterns`) считает вхождения по word-boundary `/\b(school_id|ministry|club|student|edufy)\b/i`.
4. **Правила ratchet:**
   - Файл отсутствует в `baseline.files` и имеет `count > 0` для любого из 5 литералов → **FAIL** (`new product literal in chassis`).
   - Файл присутствует в `baseline.files`, и для какого-либо литерала `actual > baseline` → **FAIL** (`product literal regression`).
   - Если `actual < baseline` → **PASS** (ratchet допускает и поощряет снижение, а для `TenantSqlGuard.php` и `TenantSchoolColumnMetadataCache.php` после `T42` количество `school_id` реально уменьшается!).
   - Новые файлы `ScopeDescriptor.php` и `DefaultScopeDescriptor.php`:
     - `ScopeDescriptor.php` обязан иметь `0` вхождений всех 5 литералов (`school_id=0, ministry=0, club=0, student=0, edufy=0`)!
     - `DefaultScopeDescriptor.php` разрешает ровно `1` (`'school_id'` как дефолт Edufy) и фиксируется в baseline.

## 6. Чеклист ловушек ревьюера
- [ ] `ScopeDescriptor.php` в `packages/kernel/src/Tenancy/` не содержит **ни одного** продуктового литерала (`school_id`, `ministry`, `club`, `student`).
- [ ] `TenantKey` сохраняет 100% обратной совместимости (константа `TYPES`, `storedId()`, `assertColumn()`, тексты `LogicException`).
- [ ] `TenantSchoolColumnMetadataCache` включает имя колонки в ключ кэша (`connection\0schema\0table\0column`), а `forgetTable()` удаляет записи для всех колонок этой таблицы.
- [ ] `ScopeDescriptorSqlGuardTest.php` выполняется на **реальном PostgreSQL 16** (`tools/bin/test package runtime --suite pgsql`) с таблицей `rtpg_crm_deals(id, workspace_id, title)` без колонки `school_id`.
- [ ] `php tools/tests/static-arch/run.php` запускает `ChassisProductLiteralTest.php` и проходит с `exit 0`; добавление фиктивного `'school_id'` или `'student'` в новый файл в `packages/kernel/src/` (проверяется через `STATIC_ARCH_ROOT`) даёт `exit 1`.
- [ ] Ни один из 21 модулей Edufy не был затронут в `T42`.
