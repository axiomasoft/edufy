---
id: T42
slug: chassis-scope-descriptor-seam
wave: 11
kind: source
depends_on: [T41]
specs: [S00, S17]
audits: [CRM]
evidence: plan/core-ench/evidence/T42.json
log_dir: storage/hybrid/modernization/T42
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T42: Шов `ScopeDescriptor` + параметризация `TenantSqlGuard` (с non-school фикстурой) и ratchet запрета новых продуктовых литералов в шасси

## 1. Цель и наблюдаемый дефект

Подготовить внутренние пакеты шасси (`packages/kernel` и `packages/runtime`) к переиспользованию в будущих продуктах (например, Flex CRM с колонкой изоляции `workspace_id`), **не ломая ни один из 21 модулей Edufy** и не выполняя преждевременного выноса в внешний Packagist/Copier-репозиторий (ADR `D11`).

Наблюдаемые дефекты в ревизии `6503d7ba675645364dd5475f927e4c42a0a94125`:
1. **`packages/kernel/src/Tenancy/TenantKey.php:10-74`**: константа `TYPES = ['school', 'ministry', 'club', 'person', 'platform']` (`L12`), `storedId()` (`L45-55`) и `assertColumn()` (`L57-73`) жёстко завязаны на Edufy-сущность `'school'` и колонку `school_id`, а абстракции продуктово-нейтрального дескриптора области (`ScopeDescriptor`) в `packages/kernel` нет.
2. **`packages/runtime/src/Database/Tenancy/TenantSchoolColumnMetadataCache.php:10-81`**: кэш жёстко ищет только колонку `'school_id'` (`L31`: `hasColumn(table: $table, column: 'school_id')`), ключ кэша (`L76-81`) формируется из 3 сегментов `connection\0schema\0table` без имени колонки, а `forgetTable()` (`L53-63`) опирается на `str_ends_with($key, "\0".$table)`. Для таблицы с произвольной колонкой изоляции (например, `workspace_id`) кэш невозможно использовать без коллизий ключей.
3. **`packages/runtime/src/Database/Tenancy/TenantSqlGuard.php:30-171`**: имя колонки `'school_id'` захардкожено в четырёх местах (`L115` в `INSERT`, `L129` в nullable-scope регулярке, `L145` в проверке предиката alias, `L158` в проверке `UPDATE SET`), вызов кэша на `L65` привязан к `hasSchoolColumn()`, а проверка значения на `L170` напрямую вызывает `TenantKey::assertColumn($tenant, $schoolId)`.
4. **`packages/runtime/src/RuntimeServiceProvider.php:123-126`**: в контейнере не зарегистрирована привязка `ScopeDescriptor::class` по умолчанию (`bindIf`), из-за чего внешний продукт или тест не может переопределить дескриптор области без правки `packages/runtime`.
5. **Отсутствие архитектурного ratchet-барьера в `tools/tests/static-arch/`**: по фактическому скану исходников в `packages/kernel/src`, `packages/outbox/src`, `packages/runtime/src`, `packages/testing/src` присутствует `56` вхождений `school_id` (`kernel: 22`, `outbox: 17`, `runtime: 9`, `testing: 8`), `7` `ministry`, `7` `club`, `0` `student`, и ни один статический тест не блокирует появление **новых** продуктовых литералов в пакетах шасси.

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьерная задача `T41` завершена (`plan/core-ench/evidence/T41.json` имеет `"status": "done"`).
- Задачи `T43` и `T44` могут выполняться параллельно в волне 11: их `write_scope` не пересекаются с `T42`.

### Обязательное чтение перед правками
1. `plan/core-ench/specs/S00-execution-contract.md` (§1, §2, §5 — формат квитанции `plan/core-ench/evidence/T42.json`, правила `canonical_metadata_deltas`, запрет правок вне `write_scope`).
2. `plan/core-ench/specs/S17-chassis-scope-seams.md` (§1–§6 целиком — интерфейс `ScopeDescriptor`, мост в `TenantKey`, `DefaultScopeDescriptor`, параметризация `TenantSchoolColumnMetadataCache` и `TenantSqlGuard`, PG-тест `rtpg_crm_deals`, схема baseline и ratchet-теста `ChassisProductLiteralTest`).
3. `plan/core-ench/decisions.md` (`D11` — границы Chassis Purity).
4. Реальные исходники и существующие тесты-стражники (read-only проверка контрактов):
   - `packages/kernel/src/Tenancy/TenantKey.php`
   - `packages/runtime/src/Database/Tenancy/TenantSqlGuard.php`
   - `packages/runtime/src/Database/Tenancy/TenantSchoolColumnMetadataCache.php`
   - `packages/runtime/src/RuntimeServiceProvider.php`
   - `packages/runtime/tests-pgsql/TenantSqlGuardMetadataTest.php` (паттерн fail-closed подключения к `edufy_<run>_test` с маркером `edufy-test-run:<run>`)
   - `tools/tests/static-arch/run.php` (API мини-раннера `it()`, `expect()`, `base_path()`, `File::allFiles()`)
   - `tools/tests/static-arch/TenantSqlGuardMetadataSeamTest.php` (**КРИТИЧЕСКИ ВАЖНО:** содержит жёсткую проверку `expect($guard)->toContain('schoolColumnCache->hasSchoolColumn')` на `L11` и `policies->allowsNullableSchoolScope` на `L20`!).

## 3. Строгий `write_scope` и границы

Список файлов скопирован 1-в-1 из `plan/core-ench/write-scopes.json` для `T42` (`uses_gen_set: false`):

### Разрешено модифицировать (`modify`)
- `packages/kernel/src/Tenancy/TenantKey.php`
- `packages/runtime/src/Database/Tenancy/TenantSqlGuard.php`
- `packages/runtime/src/Database/Tenancy/TenantSchoolColumnMetadataCache.php`
- `packages/runtime/src/RuntimeServiceProvider.php`

### Разрешено создать (`create`)
- `packages/kernel/src/Tenancy/ScopeDescriptor.php`
- `packages/runtime/src/Database/Tenancy/DefaultScopeDescriptor.php`
- `packages/kernel/tests/ScopeDescriptorTest.php`
- `packages/runtime/tests-pgsql/ScopeDescriptorSqlGuardTest.php`
- `tools/tests/static-arch/ChassisProductLiteralTest.php`
- `architecture/manifests/chassis-product-literals-baseline.json`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T42.json`

### Дополнительное чтение (`read_scope`)
- `plan/core-ench/decisions.md`

### Не трогать / Out-of-Scope
- **Ни один из 21 модулей Edufy** в каталоге `modules/` (полная обратная совместимость без единой правки модулей).
- **Ни один из 14 сервисов** в каталоге `apps/` и их `composer.json` / `composer.lock`.
- **Ни один сгенерированный файл** из `plan/core-ench/inventory/generated-files.json` (запрещено запускать `workspace manifest --write` или менять `GEN`-артефакты; любые метаданные оформляются в `canonical_metadata_deltas` для барьера `T45`).
- `tools/tests/static-arch/TenantSqlGuardMetadataSeamTest.php` и `tools/tests/static-arch/run.php` (остаются нетронутыми; код `T42` обязан полностью удовлетворять их существующим проверкам).
- `packages/outbox/`, `packages/wire/`, `packages/testing/` и файлы `packages/runtime/src/Database/Tenancy/TenantSqlTransaction.php` (T20) — не входят в `write_scope` `T42`.
- Внешний Packagist/Satis репозиторий, Copier-шаблон, расщепление монорепо — строго запрещены (`D11`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать `packages/kernel/src/Tenancy/ScopeDescriptor.php`
Создать интерфейс строго по `S17` §2.1 в namespace `Edufy\Kernel\Tenancy`:
- Методы:
  - `public function type(): string;`
  - `public function columnName(): ?string;`
  - `public function storedValue(): ?string;`
  - `public function allowsNullableScope(): bool;`
- **Критическое требование чистоты (`S17` §5.3 и §6):** сам файл `packages/kernel/src/Tenancy/ScopeDescriptor.php` (включая PHPDoc-комментарии!) **НЕ ДОЛЖЕН содержать ни одного продуктового литерала** из отслеживаемого списка `school_id`, `ministry`, `club`, `student`, `edufy` (за исключением строки `namespace Edufy\Kernel\Tenancy;`, которая отфильтровывается `excluded_line_patterns`). Проверьте комментарии: не пишите в PHPDoc слова `school_id`, `Edufy`, `student`, `ministry`, `club`! Пишите нейтрально: e.g. `Product-neutral tenant/scope descriptor for chassis SQL guards and metadata caches (e.g. 'workspace_id').`

### Шаг 2. Реализовать `ScopeDescriptor` в `packages/kernel/src/Tenancy/TenantKey.php`
В `packages/kernel/src/Tenancy/TenantKey.php` (`S17` §2.2):
1. Изменить объявление класса на `final readonly class TenantKey implements ScopeDescriptor`.
2. **Не менять** константу `TYPES`, конструктор (`L14-29`), `platform()`, `isPlatform()`, `storedId()` (`L45-55`), `assertColumn()` (`L57-73`) и ни одного существующего русского текста `LogicException`.
3. Добавить 4 метода интерфейса:
   - `public function type(): string { return $this->type; }`
   - `public function columnName(): ?string { return 'school_id'; }`
   - `public function storedValue(): ?string { return $this->storedId(); }`
   - `public function allowsNullableScope(): bool { return false; }`
4. Добавить обобщённый статический валидатор `TenantKey::assertScopeValue(ScopeDescriptor $scope, mixed $columnValue): void` точно по `S17` §2.2:
   - Если `$columnValue !== null && ! is_string($columnValue)` → `throw new LogicException('Scope column value must be a string or null.');`
   - `$expected = $scope->storedValue();`
   - Если `$expected !== null`: при `$columnValue !== $expected` → `throw new LogicException('Cross-scope data access is forbidden.');`, иначе `return`.
   - Если `$expected === null` и `$columnValue !== null` → `throw new LogicException('Cross-scope data access is forbidden.');`.

### Шаг 3. Создать `packages/runtime/src/Database/Tenancy/DefaultScopeDescriptor.php`
Создать `final readonly class DefaultScopeDescriptor implements ScopeDescriptor` в namespace `Edufy\Runtime\Database\Tenancy` точно по `S17` §3.1:
- Конструктор: `(private TenantContext $tenant, private string $column = 'school_id', private bool $nullableScope = false)`.
- Методы: `type(): string` → `$this->tenant->key()->type()`, `columnName(): ?string` → `$this->column`, `storedValue(): ?string` → `$this->tenant->key()->storedValue()`, `allowsNullableScope(): bool` → `$this->nullableScope`, `withNullableScope(bool $allowed): self`, и статическая фабрика `forTable(TenantContext $tenant, TenantSqlCarrierPolicies $policies, string $table, string $column = 'school_id'): self` (вычисляющая `nullableScope: $policies->allowsNullableSchoolScope($table)`).
- **Чистота литералов:** убедитесь, что в файле (включая PHPDoc!) ровно `1` вхождение `school_id` (дефолт параметра конструктора; в `forTable()` передавайте `$column = 'school_id'`? Нет — если написать `'school_id'` дважды, счётчик станет `2`! Лучше определить `public const string DEFAULT_COLUMN = 'school_id';` и использовать `self::DEFAULT_COLUMN` в обоих параметрах, тогда `school_id` встречается ровно `1` раз, `edufy` вне `use`/`namespace` = `0`, `ministry`/`club`/`student` = `0` — идеально соответствует `S17` §5.3!).

### Шаг 4. Параметризовать `packages/runtime/src/Database/Tenancy/TenantSchoolColumnMetadataCache.php`
В `packages/runtime/src/Database/Tenancy/TenantSchoolColumnMetadataCache.php` (`S17` §3.2):
1. Добавить публичный метод `public function hasScopeColumn(Connection $connection, string $table, string $column): bool`:
   - Валидация имени колонки: `if (preg_match('/^[a-z_][a-z0-9_]*$/', $column) !== 1) { throw new LogicException('Кэш metadata SQL требует валидное имя scope-колонки.'); }`
   - Вычисление ключа `$key = $this->key(connection: $connection, table: $table, column: $column);`.
   - Попадание в кэш → `$this->touch(key: $key); return $this->entries[$key];`.
   - Промах → `$present = $connection->getSchemaBuilder()->hasColumn(table: $table, column: $column); $this->store(key: $key, present: $present); return $present;`.
2. Оставить `hasSchoolColumn(Connection $connection, string $table): bool` однострочным делегатом:
   `return $this->hasScopeColumn(connection: $connection, table: $table, column: 'school_id');`.
3. Обновить `private function key(Connection $connection, string $table, string $column): string` на 4-сегментный формат:
   `$connectionName."\0".$this->schemaName(connection: $connection)."\0".$table."\0".$column`.
4. Обновить `forgetTable(string $connectionName, string $table): void`:
   - Разбирать каждый ключ через `$parts = explode("\0", $key);`
   - Удалять запись при `count($parts) === 4 && $parts[0] === $connectionName && $parts[2] === $table` (очищает кэш для **всех** колонок указанной таблицы на этом соединении), затем вызывать `$this->compactOrder();`.
5. Убедиться, что `count()`, `forgetConnection()`, `flush()`, `isDdl()`, `LIMIT = 128`, LRU-вытеснение сохраняют точное прежнее поведение.

### Шаг 5. Параметризовать `packages/runtime/src/Database/Tenancy/TenantSqlGuard.php` и `packages/runtime/src/RuntimeServiceProvider.php`
1. В `packages/runtime/src/Database/Tenancy/TenantSqlGuard.php` (`S17` §3.3):
   - Добавить опциональный 6-й параметр конструктора: `private readonly ?Closure $scopeResolver = null` (с `use Closure;`, `use Edufy\Kernel\Tenancy\ScopeDescriptor;`). Все существующие вызовы с 5 аргументами остаются валидными.
   - Добавить helper `private function resolveScope(TenantContext $tenant, string $table): ScopeDescriptor`:
     1. Если `$this->scopeResolver !== null` → вернуть `($this->scopeResolver)($table)`.
     2. Иначе если `$this->container->bound(ScopeDescriptor::class)` → разрешить `$resolved = $this->container->make(ScopeDescriptor::class)`. Если `$resolved instanceof DefaultScopeDescriptor` и `! $resolved->allowsNullableScope()` и `$this->policies->allowsNullableSchoolScope($table)`, вернуть `$resolved->withNullableScope(true)` (чтобы при дефолтном `bindIf` в `RuntimeServiceProvider` политика `allowsNullableSchoolScope($table)` для Edufy-таблиц не терялась!).
     3. Иначе → вернуть `DefaultScopeDescriptor::forTable($tenant, $this->policies, $table)`.
   - В `check()` для каждой `$table`:
     - Получить `$scope = $this->resolveScope($tenant, $table);` и `$column = $scope->columnName();`.
     - Если `$column === null`, пропустить проверку носителя для этой таблицы (`$hasScopeColumn = false`).
     - Иначе внутри `try { ... } finally { $this->inspecting = false; }` выполнить:
       ```php
       $hasScopeColumn = $column === 'school_id'
           ? $this->schoolColumnCache->hasSchoolColumn(connection: $connection, table: $table)
           : $this->schoolColumnCache->hasScopeColumn(connection: $connection, table: $table, column: $column);
       ```
       **ПОЧЕМУ ЭТО ОБЯЗАТЕЛЬНО:** `tools/tests/static-arch/TenantSqlGuardMetadataSeamTest.php:11` (вне `write_scope` `T42`) проверяет `expect($guard)->toContain('schoolColumnCache->hasSchoolColumn')`! Такая запись одновременно сохраняет static-arch контракт и вызывает `hasScopeColumn()` для любой не-школьной колонки (`workspace_id`).
   - В `checkSchoolCarrier()` передавать `ScopeDescriptor $scope` и `string $column`:
     - Получать `$scopeValue = $scope->storedValue();`.
     - Заменить все 4 хардкода `'school_id'` на `$column` / `preg_quote($column, '/')`:
       - `INSERT`: `$index = array_search($column, $columns, true);` (сообщение ошибки для `$column === 'school_id'` оставить `'Школьный INSERT требует явный school_id.'`, для прочих — `'Scoped INSERT requires an explicit '.$column.' column.'`).
       - Nullable scope (`L128-129`):
         ```php
         $allowsNullable = $scope->allowsNullableScope() || ($column === 'school_id' && $this->policies->allowsNullableSchoolScope($table));
         $quotedColumn = preg_quote($column, '/');
         $hasAllowedNullableScope = $scopeValue !== null && $allowsNullable
             && preg_match('/\("?'.preg_quote($table, '/').'"?\."?'.$quotedColumn.'"?\s*=\s*\?\s+or\s+"?'.preg_quote($table, '/').'"?\."?'.$quotedColumn.'"?\s+is\s+null\)/i', $sql);
         ```
         Это одновременно сохраняет строку `policies->allowsNullableSchoolScope` (требуется в `TenantSqlGuardMetadataSeamTest.php:20`!) и параметризует регулярку под любой `$column`.
       - Проверка предиката для каждого `$alias` (`L145`):
         `$predicate = '/"'.preg_quote($alias, '/').'"\."'.$quotedColumn.'"\s*'.($scopeValue === null ? 'is null' : '=\s*\?').'/i';`
       - Проверка `UPDATE SET` (`L158`):
         `preg_match('/"?'.$quotedColumn.'"?\s*=\s*\?/', $update[1], $assignment, PREG_OFFSET_CAPTURE)`
     - Заменить `assertSchoolBinding()` на `assertScopeBinding(TenantContext $tenant, ScopeDescriptor $scope, string $column, mixed $value): void`:
       - Если `$column === 'school_id' && ($scope instanceof DefaultScopeDescriptor || $scope instanceof TenantKey)`: вызывать прежнюю проверку и `TenantKey::assertColumn($tenant, $value)` (100% сохранение текстов `LogicException` для всех 21 модулей Edufy!).
       - Иначе: вызывать `TenantKey::assertScopeValue($scope, $value)`.
2. В `packages/runtime/src/RuntimeServiceProvider.php`:
   - Импортировать `Edufy\Kernel\Tenancy\ScopeDescriptor` и `Edufy\Runtime\Database\Tenancy\DefaultScopeDescriptor`.
   - В `register()` сразу после `$this->app->scopedIf(TenantContext::class, TenantContextResolver::class);` (`L121`) добавить:
     ```php
     $this->app->bindIf(ScopeDescriptor::class, fn ($app): ScopeDescriptor => new DefaultScopeDescriptor(
         tenant: $app->make(TenantContext::class),
     ));
     ```
   - Сохранить `singleton(TenantSchoolColumnMetadataCache::class)` и `singleton(TenantSqlGuard::class)` без изменения их имён и порядка.

### Шаг 6. Написать юнит-тест `packages/kernel/tests/ScopeDescriptorTest.php` и PG-тест `packages/runtime/tests-pgsql/ScopeDescriptorSqlGuardTest.php`
1. `packages/kernel/tests/ScopeDescriptorTest.php` (`S17` §4.1):
   - Проверить `TenantKey` как `ScopeDescriptor`:
     - `school` UUID → `type() === 'school'`, `columnName() === 'school_id'`, `storedValue() === $uuid`, `allowsNullableScope() === false`.
     - `TenantKey::platform()` → `type() === 'platform'`, `columnName() === 'school_id'`, `storedValue() === null`.
     - `ministry`, `club`, `person` → `storedValue()` бросает `LogicException('Контур не хранит school_id.')`.
   - Создать локальный тестовый класс `WorkspaceScopeDescriptor implements ScopeDescriptor` (`type='workspace'`, `columnName='workspace_id'`, `storedValue=$wsUuid`, `allowsNullableScope=false`):
     - `TenantKey::assertScopeValue($ws, $wsUuid)` не бросает исключение;
     - чужой UUID, `null` и не-строка (`123`) бросают `LogicException`.
     - Global scope (`storedValue() === null`): `null` разрешён, не-`null` бросает `LogicException`.
2. `packages/runtime/tests-pgsql/ScopeDescriptorSqlGuardTest.php` (`S17` §4.2):
   - Скопировать fail-closed boilerplate `setUp()` / `tearDown()` из `TenantSqlGuardMetadataTest.php:47-94` (с отдельным именем схемы `rtpg_scope` и обязательной проверкой `TEST_RUN_ID`, маркера `.edufy-test-run`, `DB_HOST=pgsql`, `shobj_description = 'edufy-test-run:'.$run`).
   - Создать в PostgreSQL таблицу `rtpg_crm_deals (id uuid primary key, workspace_id uuid not null, title text not null)` **БЕЗ колонки `school_id`** и nullable-таблицу `rtpg_crm_templates (id uuid primary key, workspace_id uuid null, title text not null)`.
   - Забиндить в `$this->app` кастомный `ScopeDescriptor` (`type='workspace'`, `columnName='workspace_id'`, `storedValue=WORKSPACE_A`) — доказывая, что `RuntimeServiceProvider` позволяет переопределение без правки `packages/runtime`!
   - Проверить все 8 сценариев из `S17` §4.2 на живом PostgreSQL 16:
     1. Eloquent `INSERT` с `workspace_id = WORKSPACE_A` → успешно записано в PG.
     2. Eloquent `INSERT` с `workspace_id = WORKSPACE_B` → `LogicException('Cross-scope data access is forbidden.')`.
     3. Eloquent `SELECT` с `"rtpg_crm_deals"."workspace_id" = ?` (`WORKSPACE_A`) → успешно возвращает строку.
     4. Eloquent `SELECT` без предиката `workspace_id` и `SELECT` с `WORKSPACE_B` → `LogicException`.
     5. Raw `DB::table('rtpg_crm_deals')->get()` вне allowlist → `LogicException`.
     6. `UPDATE rtpg_crm_deals SET workspace_id = WORKSPACE_B WHERE workspace_id = WORKSPACE_A` → `LogicException`.
     7. Nullable scope (`allowsNullableScope() === true` на `rtpg_crm_templates`): предикат `("rtpg_crm_templates"."workspace_id" = ? or "rtpg_crm_templates"."workspace_id" is null)` с `WORKSPACE_A` разрешён, произвольный `OR title = ?` по-прежнему отклонён `LogicException`.
     8. `TenantSchoolColumnMetadataCache`: `hasScopeColumn($db, 'rtpg_crm_deals', 'workspace_id') === true` и `hasScopeColumn($db, 'rtpg_crm_deals', 'school_id') === false` одновременно (2 записи в кэше, без коллизии); `forgetTable($db->getName(), 'rtpg_crm_deals')` удаляет обе записи.

### Шаг 7. Создать `architecture/manifests/chassis-product-literals-baseline.json` и `tools/tests/static-arch/ChassisProductLiteralTest.php`
1. Построить `architecture/manifests/chassis-product-literals-baseline.json` строго по формату `S17` §5.2 (`schema_version: "edufy.chassis-product-literals-baseline.v1"`, `tracked_literals: ["school_id", "ministry", "club", "student", "edufy"]`, `excluded_line_patterns: ["^\\s*(?:namespace|use)\\s+Edufy\\\\"]`), просканировав все PHP-файлы в `packages/kernel/src`, `packages/outbox/src`, `packages/runtime/src`, `packages/testing/src`, `packages/wire/src` ПОСЛЕ внесения правок шагов 1–5!
   - Ключи в `files` отсортировать по алфавиту (`ksort`), включать только файлы с суммой > 0 (или явно с точными счётчиками после правок `T42`).
   - Убедиться, что `packages/kernel/src/Tenancy/ScopeDescriptor.php` имеет `0` по всем 5 литералам (и не попадает в `files`, либо проверяется явно на 0!).
   - Убедиться, что `packages/runtime/src/Database/Tenancy/DefaultScopeDescriptor.php` имеет ровно `school_id: 1`, `ministry: 0`, `club: 0`, `student: 0`, `edufy: 0`.
2. Создать `tools/tests/static-arch/ChassisProductLiteralTest.php` (`S17` §5.3) в стиле `tools/tests/static-arch/run.php`:
   - Использовать `EdufyTools\StaticArch\File`, `base_path()`, `it(...)`, `expect($violations)->toBeEmpty()`.
   - Проверить все PHP-файлы внутри `base_path('packages')`, у которых относительный путь соответствует `^packages/[^/]+/src/.*\.php$` (исключая `tests/`, `tests-pgsql/`, `vendor/`).
   - Для каждой строки файла пропустить строки, совпадающие с `excluded_line_patterns`, и подсчитать вхождения `/\b(school_id|ministry|club|student|edufy)\b/i`.
   - Формировать нарушение при:
     - новом файле вне `baseline['files']` с любым `count > 0`;
     - росте любого счётчика (`actual > allowed`) в файле из `baseline['files']`;
     - наличии любого литерала в `packages/kernel/src/Tenancy/ScopeDescriptor.php` (`actual > 0`).
   - Допускать снижение счётчика (`actual <= allowed`), поощряя дальнейшую очистку шасси.

### Шаг 8. Оформить `canonical_metadata_deltas` и квитанцию `plan/core-ench/evidence/T42.json`
В `plan/core-ench/evidence/T42.json` указать `canonical_metadata_deltas` для барьера `T45`:
```json
"canonical_metadata_deltas": [
  {
    "target_barrier": "T45",
    "kind": "workspace_manifests_and_static_gates",
    "reason": "Added ScopeDescriptor seam in packages/kernel and packages/runtime plus chassis-product-literals-baseline.json and ChassisProductLiteralTest",
    "commands": [
      "php tools/bin/workspace manifest --write",
      "php tools/bin/workspace check",
      "php tools/tests/static-arch/run.php",
      "php tools/bin/gate"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без изменений и обязаны проходить:**
  - `packages/kernel/tests/KernelTest.php`, `ModulePathTest.php`, `TenantQueryBuilderTest.php`, `TenantSqlPoliciesTest.php`
  - `packages/runtime/tests/RuntimeTest.php`, `FileSecretsTest.php`, `LoggingTest.php`, `ReadinessTest.php`, `ProgressCheckTest.php`, `RuntimePolicyTest.php` (созданный в `T34`)
  - `packages/runtime/tests-pgsql/TenantSqlGuardMetadataTest.php` (включая кэширование `school_id`, DDL-инвалидацию, `forgetTable`, тексты `LogicException`)
  - `packages/runtime/tests-pgsql/TenantSqlTransactionTest.php` (созданный в `T20`)
  - `tools/tests/static-arch/TenantSqlGuardMetadataSeamTest.php` и все остальные тесты `tools/tests/static-arch/run.php`
  - Все тесты 21 модулей Edufy (ни один модуль не требует правок)
- **Намеренно обновляемых существующих тестов нет** (`T42` добавляет только новые тесты `ScopeDescriptorTest.php`, `ScopeDescriptorSqlGuardTest.php`, `ChassisProductLiteralTest.php`).

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T42` и выполнить все проверки, сохраняя логи строго в `storage/hybrid/modernization/T42/`:

1. **Юнит-тесты `packages/kernel`:**
   ```bash
   php packages/kernel/vendor/bin/phpunit -c packages/kernel/phpunit.xml \
     | tee storage/hybrid/modernization/T42/kernel-phpunit.log
   ```
   Ожидаемый результат: `exit 0`, включая все тесты `ScopeDescriptorTest`, `0 skipped`.
2. **Юнит-тесты `packages/runtime`:**
   ```bash
   php packages/runtime/vendor/bin/phpunit -c packages/runtime/phpunit.xml \
     | tee storage/hybrid/modernization/T42/runtime-phpunit.log
   ```
   Ожидаемый результат: `exit 0`, `0 skipped`.
3. **PostgreSQL 16 тесты `packages/runtime` (включая `ScopeDescriptorSqlGuardTest` и `TenantSqlGuardMetadataTest`):**
   ```bash
   TEST_RUN_ID=t42scope php tools/bin/test package runtime --suite pgsql \
     | tee storage/hybrid/modernization/T42/runtime-pgsql.log
   ```
   *(Выполнять в tools-контейнере с доступным disposable PostgreSQL `pgsql:5432`.)*
   Ожидаемый результат: `exit 0`, реальная таблица `rtpg_crm_deals(id, workspace_id, title)` без `school_id` проверена на живом PG 16, `binding_mode: "live_pg"`, `0 skipped`.
4. **Статические архитектурные правила (включая `ChassisProductLiteralTest` и `TenantSqlGuardMetadataSeamTest`):**
   ```bash
   php tools/tests/static-arch/run.php \
     | tee storage/hybrid/modernization/T42/static-arch.log
   ```
   Ожидаемый результат: `exit 0`, строка `ok   ChassisProductLiteralTest.php: ...` и `ok   TenantSqlGuardMetadataSeamTest.php: ...`.
5. **Негативная проверка ratchet-теста через `STATIC_ARCH_ROOT` (во временной копии вне репозитория):**
   - Скопировать дерево (или `packages/` + `architecture/manifests/chassis-product-literals-baseline.json` и нужные каталоги для `run.php`) в `/tmp/t42-ratchet-neg`, добавить фиктивный файл `packages/kernel/src/Tenancy/NegativeProbe.php` со строкой `'student'` и запустить `STATIC_ARCH_ROOT=/tmp/t42-ratchet-neg php tools/tests/static-arch/run.php` → обязан вернуть `exit 1` с упоминанием `NegativeProbe.php`. Затем удалить `/tmp/t42-ratchet-neg`. Записать результат в `storage/hybrid/modernization/T42/ratchet-negative.log`.
6. **Контракт плана (`plan-check`):**
   ```bash
   php tools/bin/plan-check --verify-diff T42 | tee storage/hybrid/modernization/T42/plan-check-diff.log
   php tools/bin/plan-check --verify-evidence T42 | tee storage/hybrid/modernization/T42/plan-check-evidence.log
   ```
   Ожидаемый результат: `exit 0` на обеих командах.

## 7. Совместимость и безопасный откат

- **Обратная совместимость:** 100% сохранена. `TenantKey` реализует `ScopeDescriptor`, не меняя констант, сигнатур и текстов исключений; `DefaultScopeDescriptor` привязывается через `bindIf` и делегирует в `TenantContext` + `'school_id'`; 6-й аргумент `TenantSqlGuard::__construct()` опционален; `TenantSchoolColumnMetadataCache::hasSchoolColumn()` остаётся публичным делегатом `hasScopeColumn()`.
- **Безопасный откат:** атомарный `git revert` коммита `T42` полностью возвращает `TenantKey`, `TenantSqlGuard`, `TenantSchoolColumnMetadataCache`, `RuntimeServiceProvider` к исходному состоянию и удаляет 6 новых файлов (миграций БД и изменений контрактов нет).

## 8. Ловушки ревьюера

Чеклист, каждый пункт которого обязан быть подтверждён в `reviewer_traps_verified` файла `plan/core-ench/evidence/T42.json`:
1. **`ScopeDescriptor.php` абсолютно чист:** 0 вхождений `school_id`, `ministry`, `club`, `student`, `edufy` (включая PHPDoc-комментарии; исключается только `namespace Edufy\Kernel\Tenancy;`).
2. **`TenantSqlGuardMetadataSeamTest.php:11,20` не сломан:** в `TenantSqlGuard.php` сохранены вызовы `schoolColumnCache->hasSchoolColumn` (для `'school_id'`) и `policies->allowsNullableSchoolScope`, а для прочих колонок вызывается `hasScopeColumn`.
3. **4-сегментный ключ и очистка в `TenantSchoolColumnMetadataCache`:** ключ включает `$column` (`connection\0schema\0table\0column`), а `forgetTable()` разбирает сегменты по `"\0"` и очищает все колонки указанной таблицы.
4. **Неизменность сообщений ошибок Edufy:** `TenantKey::assertColumn()` и `TenantSqlGuard` для дефолтного `school_id` сохраняют прежние русские сообщения `LogicException`, чтобы не сломать тесты 21 модулей.
5. **Настоящий PG 16 в `ScopeDescriptorSqlGuardTest.php`:** таблица `rtpg_crm_deals` действительно не имеет колонки `school_id`, тест выполнен через `tools/bin/test package runtime --suite pgsql` (не mock/SQLite, `0 skipped`).
6. **Ratchet реально срабатывает на регрессию:** негативная проверка через `STATIC_ARCH_ROOT` подтвердила `exit 1` при добавлении нового литерала в `packages/kernel/src/`.
7. **Нулевой blast radius вне `write_scope`:** ни один файл в `modules/`, `apps/` и `plan/core-ench/inventory/generated-files.json` не изменён; `plan-check --verify-diff T42` и `--verify-evidence T42` вернули `exit 0`.
