---
id: T22
slug: ai-owned-partition-maintenance
wave: 5
kind: source
depends_on: [T17]
specs: [S00, S09]
audits: [DB]
evidence: plan/core-ench/evidence/T22.json
log_dir: storage/hybrid/modernization/T22
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T22: AI-owned `DETACH PARTITION CONCURRENTLY` + `FINALIZE` maintenance adapter и журнал шагов

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` обслуживание и ретеншн недельных партиций таблицы `ai.ai_task_payloads` (`modules/ai/AiCore/database/migrations/2026_09_18_080200_create_ai_task_payloads_table.php:20-43`) сломаны по четырём причинам:

1. **Заглушка `PlatformPartitionRetentionPort` вместо локальной реализации владельца:**
   - В `modules/ai/AiCore/src/AiCoreServiceProvider.php:537` интерфейс `PartitionRetentionPort` привязан к `PlatformPartitionRetentionPort` (Unavailable-заглушка), поэтому любой вызов `AiTaskPayloadRetentionPolicy::purge()` (`modules/ai/AiCore/src/Infrastructure/Lifecycle/AiTaskPayloadRetentionPolicy.php:50-88`) падает с `CapabilityUnavailable`.
   - При этом `modules/platform/Platform/src/Infrastructure/Lifecycle/PartitionRetentionRepository.php:23-33` намеренно обслуживает только `audit_log` под ролью `platform_maintenance` — Platform не имеет права и не должен выполнять DDL в схеме `ai`.
2. **Опасный паттерн блокирующего `ACCESS EXCLUSIVE` при наличии `DEFAULT` партиции:**
   - Эталонный `PartitionRetentionRepository.php:123-150` при наличии `DEFAULT` партиции откатывается к `LOCK TABLE parent IN ACCESS EXCLUSIVE MODE` + синхронному `DETACH PARTITION`, что недопустимо для `ai.ai_task_payloads` под рабочей нагрузкой.
3. **Отсутствие журнала шагов и восстановления прерванных `inhdetachpending` партиций:**
   - `modules/ai/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php:13-63` создаёт партиции на горизонт `HORIZON_WEEKS = 4`, но не проверяет роль `session_user = ai_maintenance` (допуская попытки DDL под `ai_runtime`) и не умеет доводить прерванные `DETACH CONCURRENTLY` (`pg_inherits.inhdetachpending = true`) через `FINALIZE`.
4. **Неполная проверка legal holds и мёртвый код в `AiTaskPayloadRetentionPolicy`:**
   - В `AiTaskPayloadRetentionPolicy.php:59-86` проверяется только окно retention (`confirmDays` / `prescreenDays`), но нет fail-closed проверки активных удержаний (`RetentionHoldFacts`), вычисляется неиспользуемая переменная `$prescreenList` (`L65-68`), и имя `$partition` подставляется в `FROM "{$partition}"` (`L73`) без валидации идентификатора.

**Цель задачи:** создать журнал шагов `ai_partition_maintenance_steps`, реализовать локальный AI-owned адаптер `LocalAiPartitionRetention` (строго под `ai_maintenance`, вне SQL-транзакции, через `DETACH PARTITION CONCURRENTLY` + `FINALIZE`, fail-closed при наличии `DEFAULT` партиции и при подмене OID, с reattach при срабатывании guard перед `DROP`), перепривязать `PartitionRetentionPort` в `AiCoreServiceProvider`, усилить `AiTaskPayloadRetentionPolicy` и `EnsureTaskPartitions` / `EnsureAiPartitionsCommand`, и доказать все сценарии в `AiPartitionMaintenanceTest`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Задача `T15` (Wave 3) и барьер `T17` завершены со статусом `"done"` (табличный lease `AiCore` готов, базовые миграции `AiCore` актуальны).

### Обязательное чтение
1. `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §3, §5.
2. `plan/core-ench/specs/S09-ai-consent-and-partitions.md` — Часть II (`§2.1`–`§2.6`: DDL `ai_partition_maintenance_steps`, `LocalAiPartitionRetention`, проверки безопасности, 6-шаговый crash-safe алгоритм `purgeStep()`, `AiTaskPayloadRetentionPolicy`, `EnsureTaskPartitions`, 8 обязательных тестов `AiPartitionMaintenanceTest.php`), чеклист ловушек ревьюера.
3. Обязательный файл `read_scope`:
   - `modules/platform/Platform/src/Infrastructure/Lifecycle/PartitionRetentionRepository.php`

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`)
- `modules/ai/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php`
- `modules/ai/AiCore/src/Presentation/Console/EnsureAiPartitionsCommand.php`
- `modules/ai/AiCore/src/Infrastructure/Lifecycle/AiTaskPayloadRetentionPolicy.php`
- `modules/ai/AiCore/src/AiCoreServiceProvider.php`

### Разрешено создавать (`create`)
- `modules/ai/AiCore/src/Infrastructure/Lifecycle/LocalAiPartitionRetention.php`
- `modules/ai/AiCore/database/migrations/2026_11_30_000700_create_ai_partition_maintenance_steps.php`
- `modules/ai/AiCore/tests/Feature/Lifecycle/AiPartitionMaintenanceTest.php`

### Файл квитанции доказательств (`evidence`)
- `plan/core-ench/evidence/T22.json`

### Только для чтения (`read_scope`)
- `modules/platform/Platform/src/Infrastructure/Lifecycle/PartitionRetentionRepository.php`

### Не трогать / Out-of-Scope
- **НЕ изменять** `modules/platform/Platform/src/Infrastructure/Lifecycle/PartitionRetentionRepository.php` (он в `read_scope`, Platform обслуживает только `audit_log`).
- **НЕ изменять** `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php` (занят параллельной задачей `T19` в Wave 5!).
- **НЕ изменять** `modules/ai/AiCore/src/Application/Interactive/Consent/` (завершено в `T15`).
- **НЕ изменять** `tools/bin/db` (занят параллельной задачей `T18` в Wave 5! Роль `ai_maintenance` уже существует в `tools/bin/db:14-15,32-33,65,125,179,1147-1158`).
- **НЕ изменять** ни один файл из `plan/core-ench/inventory/generated-files.json` (включая `architecture/generated/modules/AiCore.json`, `apps/ai/bootstrap/catalog/data-ownership.json` — обновление на барьере `T25`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать миграцию `modules/ai/AiCore/database/migrations/2026_11_30_000700_create_ai_partition_maintenance_steps.php`
Создать таблицу `ai_partition_maintenance_steps` в текущей схеме владельца `ai` (без жёсткого префикса `ai.`, через `OwnerAdmission::require('ai.migrations.execute')` аналогично остальным миграциям `AiCore`) строго по DDL из `S09` §2.2:
- Колонки: `id bigserial PRIMARY KEY`, `parent_table varchar(63) NOT NULL`, `partition_name varchar(63) NOT NULL`, `relation_oid bigint NOT NULL`, `lower_bound timestamptz NOT NULL`, `upper_bound timestamptz NOT NULL`, `status varchar(20) NOT NULL DEFAULT 'attached'`, `last_action varchar(32) NULL`, `last_skip_reason varchar(64) NULL`, `last_error text NULL`, `detached_at timestamptz NULL`, `dropped_at timestamptz NULL`, `created_at timestamptz NOT NULL DEFAULT clock_timestamp()`, `updated_at timestamptz NOT NULL DEFAULT clock_timestamp()`.
- Ограничения:
  - `ai_part_steps_parent_chk`: `CHECK (parent_table = 'ai_task_payloads')`
  - `ai_part_steps_status_chk`: `CHECK (status IN ('attached', 'detaching', 'detached', 'dropped'))`
  - `ai_part_steps_bounds_chk`: `CHECK (lower_bound < upper_bound)`
  - `ai_part_steps_identity_uniq`: `UNIQUE (parent_table, partition_name, relation_oid)`
- Индекс `ai_part_steps_parent_status_idx` на `(parent_table, status, id)`.
- В `down()`: `Schema::dropIfExists('ai_partition_maintenance_steps')`.

### Шаг 2. Создать `modules/ai/AiCore/src/Infrastructure/Lifecycle/LocalAiPartitionRetention.php`
Реализовать `final readonly class LocalAiPartitionRetention implements PartitionRetentionPort` строго по `S09` §2.3:
1. **Предварительные проверки (`assertMaintenanceRoleAndContext(string $parent)`):**
   - Белый список родителя: `$parent === 'ai_task_payloads'` (иначе `LogicException`).
   - Проверка `session_user`: `SELECT session_user AS session_user` → если `'ai_runtime'`, бросить `LogicException('ai_runtime is refused before partition DDL.')`; если не `'ai_maintenance'`, бросить `LogicException("AI partition DDL requires session_user ai_maintenance, got '{$login}'.")`. (Сверить, как тестовая роль `platform_maintenance` / `ai_maintenance` подключается в `modules/platform/Platform/tests/` — не ослаблять проверку для `ai_runtime` ни при каких условиях!)
   - Проверка отсутствия транзакции: `DB::transactionLevel() !== 0` → `LogicException('DETACH PARTITION CONCURRENTLY must execute outside a SQL transaction.')`.
   - Проверка контекста платформы: `! $this->tenant->isPlatform()` → `LogicException`.
2. **Ограничение `lock_timeout`:**
   - Сохранить текущее `SHOW lock_timeout`, выставить `SET lock_timeout = '3s'`, в `finally` восстановить исходное через `SELECT pg_catalog.set_config('lock_timeout', ?, false)`.
3. **Проверка родителя и сбор партиций (`capture()`):**
   - Проверить `pg_get_partkeydef(to_regclass('ai_task_payloads')) === 'RANGE (created_at)'`.
   - Проверить отсутствие `DEFAULT` партиции (`pg_get_expr(c.relpartbound, c.oid) = 'DEFAULT'`) → при обнаружении **явно бросить `LogicException`** без какого-либо отката на `LOCK TABLE ai_task_payloads IN ACCESS EXCLUSIVE MODE`!
   - Считать существующие RANGE-партиции `ai_task_payloads` из `pg_inherits` + `pg_class` + `pg_namespace` (`n.nspname = current_schema()`), разобрать `FOR VALUES FROM ('...') TO ('...')`, записать/синхронизировать строки в `ai_partition_maintenance_steps` (`ON CONFLICT (parent_table, partition_name, relation_oid) DO NOTHING`).
   - Валидировать каждое имя партиции регулярным выражением `/^[a-z_][a-z0-9_]*$/D`.
4. **Crash-safe 6-шаговый `purgeStep()` (строго по `S09` §2.3):**
   - Шаг 1: если `status === 'dropped'` → `return`.
   - Шаг 2: проверить наличие отношения в `pg_class` текущей схемы (`relkind = 'r'`):
     - если отсутствует и `status ∈ ['detaching', 'detached']` → отметить `status = 'dropped'`, `dropped_at = clock_timestamp()`, `last_action = 'crash_reconciled_dropped'` → `return`;
     - если отсутствует и `status === 'attached'` → `LogicException('Attached partition disappeared outside retention.')`;
     - если `(int) $relation->oid !== (int) $step->relation_oid` → `LogicException('Partition OID mismatch: relation was replaced outside retention.')`.
   - Шаг 3: проверить `inhdetachpending` в `pg_inherits`.
   - Шаг 4 (Фаза A — проверка guard под `SHARE MODE` только на самой партиции):
     - В короткой `DB::transaction`: `LOCK TABLE "{$partition}" IN SHARE MODE;`, вызвать `$reason = $guard($partition, $upperBound, $at)`.
     - Если `$reason !== null`: записать `last_skip_reason = $reason`; если `inhdetachpending === true`, выполнить вне TX `ALTER TABLE "ai_task_payloads" DETACH PARTITION "{$partition}" FINALIZE`, затем в короткой TX `ALTER TABLE "ai_task_payloads" ATTACH PARTITION "{$partition}" FOR VALUES FROM (...) TO (...)` и обновить `status = 'attached'`, `last_action = 'reattached_after_guard_skip'`; зафиксировать skip в `RetentionResult` и вернуть.
   - Шаг 5 (Фаза B — неблокирующий detach **вне SQL-транзакции**):
     - Обновить журнал: `status = 'detaching'`, `last_action = ($inhdetachpending ? 'finalize' : 'detach_concurrently')`.
     - Если `inhdetachpending === true` → `ALTER TABLE "ai_task_payloads" DETACH PARTITION "{$partition}" FINALIZE`.
     - Иначе если связь в `pg_inherits` существует → `ALTER TABLE "ai_task_payloads" DETACH PARTITION "{$partition}" CONCURRENTLY`.
     - Обновить журнал: `status = 'detached'`, `detached_at = clock_timestamp()`, `last_action = 'detached'`.
   - Шаг 6 (Фаза C — финальная перепроверка + `DROP` в короткой TX под `ACCESS EXCLUSIVE` только на отсоединённой партиции):
     - В `DB::transaction`: `LOCK TABLE "{$partition}" IN ACCESS EXCLUSIVE MODE;`.
     - Повторно проверить: (1) relation в `current_schema()` с тем же `oid === $step->relation_oid`; (2) запись в `pg_inherits` отсутствует; (3) повторно вызвать `$guard($partition, $upperBound, $at)`.
     - Если `$guard` вернул `$reason !== null`: выполнить `ALTER TABLE "ai_task_payloads" ATTACH PARTITION "{$partition}" FOR VALUES FROM (...) TO (...)`, обновить `status = 'attached'`, `last_skip_reason = $reason`, `last_action = 'reattached_before_drop'`, зафиксировать skip.
     - Иначе: `DROP TABLE "{$partition}"`, обновить `status = 'dropped'`, `dropped_at = clock_timestamp()`, `last_action = 'dropped'`, `last_skip_reason = null`, инкрементировать purged в `RetentionResult`.

### Шаг 3. Перепривязать порт в `modules/ai/AiCore/src/AiCoreServiceProvider.php`
На строке `L537` заменить:
- Было: `$this->app->bind(PartitionRetentionPort::class, PlatformPartitionRetentionPort::class);`
- Стало: `$this->app->bind(PartitionRetentionPort::class, LocalAiPartitionRetention::class);`
(Проверить конструктор `LocalAiPartitionRetention` — все зависимости вроде `TenantContext` должны разрешаться из контейнера без ошибок.)

### Шаг 4. Усилить `modules/ai/AiCore/src/Infrastructure/Lifecycle/AiTaskPayloadRetentionPolicy.php`
1. Добавить опциональную зависимость `private RetentionHoldFacts|false|null $holds = null` в конструктор (с дефолтом `null` для сохранения обратной совместимости; сверить точное имя интерфейса `RetentionHoldFacts` в `modules/ai/AiCore/src/Application/Ports/` или `Edufy\Kernel\Lifecycle\`).
2. Удалить мёртвую переменную `$prescreenList` (`L65-68`).
3. Добавить валидацию идентификатора `$partition` регулярным выражением `/^[a-z_][a-z0-9_]*$/D` перед подстановкой в `FROM "{$partition}"`.
4. Внутри guard проверять все три условия:
   - `$upper > $at->subDays(min($confirmDays, $prescreenDays))` → `'retention'`;
   - по каждой группе `agent_code` (`Moderation`/`Crisis` → `$prescreenDays`, остальные → `$confirmDays`) `$upper > $at->subDays($days) || CarbonImmutable::parse($group->newest) >= $at->subDays($days)` → `'retention'`;
   - **Fail-closed проверка legal holds:** разрешить `RetentionHoldFacts` через `OwnerAdmission::resolve($this->holds, RetentionHoldFacts::class)` (в `try/catch (CapabilityUnavailable)` → вернуть `'capability_unavailable'`!); проверить наличие активных удержаний для `AiTaskPayload::class` / `AiTask::class` (по задачам в партиции или через контракт `RetentionHoldFacts`) → при не-`null` причине вернуть её и запретить `DROP`!

### Шаг 5. Усилить `EnsureTaskPartitions.php` и `EnsureAiPartitionsCommand.php`
1. В `modules/ai/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php`:
   - Добавить проверку `session_user`: немедленный отказ `LogicException` для `ai_runtime` и требование `ai_maintenance`.
   - Использовать идемпотентное создание партиций (`CREATE TABLE IF NOT EXISTS ...`) и проверку отсутствия конфликтующей `inhdetachpending` партиции с тем же именем.
   - Добавить метод `recoverPendingDetaches(): int`: находит в `pg_inherits` партиции `ai_task_payloads` с `inhdetachpending = true`, проверяет `DB::transactionLevel() === 0`, выполняет `ALTER TABLE "ai_task_payloads" DETACH PARTITION "<partition>" FINALIZE` и обновляет `ai_partition_maintenance_steps` (`status = 'detached'`, `last_action = 'finalize'`).
2. В `modules/ai/AiCore/src/Presentation/Console/EnsureAiPartitionsCommand.php`:
   - Сохранить существующий контракт команды `ai:ensure-partitions` (вывод и `self::SUCCESS`).
   - Добавить опциональный флаг `--finalize-pending`, вызывающий `EnsureTaskPartitions::recoverPendingDetaches()`.

### Шаг 6. Создать интеграционный тест `modules/ai/AiCore/tests/Feature/Lifecycle/AiPartitionMaintenanceTest.php`
Реализовать все 8 обязательных сценариев из `S09` §2.6:
1. **Отказ для `ai_runtime`:** при `session_user = ai_runtime` вызов `LocalAiPartitionRetention::purge()` и `EnsureTaskPartitions::execute()` бросает `LogicException` до любого DDL.
2. **Запрет запуска внутри SQL-транзакции:** внутри `DB::transaction(...)` вызов `purge()` бросает `LogicException`.
3. **Отказ при наличии `DEFAULT` партиции:** создать временную `DEFAULT` партицию на `ai_task_payloads` → `purge()` бросает `LogicException`, ни одна партиция не удалена.
4. **Нормальный цикл `DETACH CONCURRENTLY -> DROP`:** создать истёкшую недельную партицию под `ai_maintenance`, прогнать `purge()` → партиция удалена из `pg_class`, в `ai_partition_maintenance_steps` `status === 'dropped'`, заполнены `detached_at` и `dropped_at`, `result->purged === 1`.
5. **Восстановление зависшего `inhdetachpending = true` (`FINALIZE`):** симулировать прерванный `DETACH CONCURRENTLY` через второе соединение с открытой TX, читающей `ai_task_payloads`, и отмену первого запроса (`statement_timeout` / `pg_cancel_backend`), убедиться в `pg_inherits.inhdetachpending === true`, закрыть мешающую TX, затем повторный запуск `LocalAiPartitionRetention::purge()` выполняет `DETACH PARTITION ... FINALIZE`, перепроверяет guard и завершает `DROP` (`status === 'dropped'`).
6. **Reattach при срабатывании guard перед `DROP`:** имитировать ситуацию, когда при первом вызове guard (Фаза A) возвращается `null`, а при повторном вызове guard (Фаза C, после detach) возвращается `'legal_hold'` → партиция не удаляется, переподключается обратно (`ATTACH PARTITION`), в `pg_inherits` связь восстановлена, в `ai_partition_maintenance_steps` `status === 'attached'`, `last_skip_reason === 'legal_hold'`.
7. **Защита от подмены OID:** изменить `relation_oid` в строке `ai_partition_maintenance_steps` → `purge()` бросает `LogicException('Partition OID mismatch...')` и не трогает таблицу.
8. **Проверка привязки в контейнере и fail-closed legal hold в `AiTaskPayloadRetentionPolicy`:** `app(PartitionRetentionPort::class)` является экземпляром `LocalAiPartitionRetention`; при недоступном `RetentionHoldFacts` или активном hold `AiTaskPayloadRetentionPolicy::purge()` не удаляет партицию.

### Шаг 7. Зафиксировать `canonical_metadata_deltas` для барьера `T25`
В `plan/core-ench/evidence/T22.json` записать:
```json
[
  {
    "target_barrier": "T25",
    "kind": "workspace_manifest_and_ast_facts",
    "reason": "New migration ai_partition_maintenance_steps and PartitionRetentionPort binding switched from PlatformPartitionRetentionPort to LocalAiPartitionRetention in AiCore",
    "commands": [
      "php tools/bin/workspace manifest --write",
      "php tools/bin/isolation ai --emit-ast-facts"
    ]
  }
]
```
(Примечание: убедиться, что новая таблица `ai_partition_maintenance_steps` отражена в `data-ownership.json` на барьере `T25` или проверить, требуется ли запись в `data-ownership.json` — в `T22` сам `data-ownership.json` НЕ трогать, так как он вне `write_scope` `T22`; если `workspace check` на барьере `T25` потребует регистрации таблицы в `data-ownership.json`, отразить это в `canonical_metadata_deltas`.)

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без изменений:**
  - Все существующие тесты `AiCore` (включая `ConsentWorkerRecoveryTest`, `ConsentCascadeDeliveryTest` из `T15`, `RunRequestWireTest`).
  - Все тесты `Platform` по `PartitionRetentionRepository` (`audit_log`).
- **Намеренно обновляются:**
  - Существующие тесты не изменяются; добавляется новый `modules/ai/AiCore/tests/Feature/Lifecycle/AiPartitionMaintenanceTest.php`.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T22

# 1. Интеграционный тест AI-owned обслуживания партиций
tools/bin/suite ai AiCore integration --filter=AiPartitionMaintenanceTest \
  2>&1 | tee storage/hybrid/modernization/T22/ai-partition-maintenance.log

# 2. Регрессия EnsureTaskPartitions / существующих Lifecycle тестов AiCore
tools/bin/suite ai AiCore integration --filter='Partition|Retention' \
  2>&1 | tee storage/hybrid/modernization/T22/ai-lifecycle-regression.log

# 3. Валидация write_scope и квитанции
php tools/bin/plan-check --verify-diff T22 \
  2>&1 | tee storage/hybrid/modernization/T22/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T22 \
  2>&1 | tee storage/hybrid/modernization/T22/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit_code === 0`, 0 skipped/incomplete тестов.
- В `ai-partition-maintenance.log` подтверждены все 8 сценариев: отказ `ai_runtime`, запрет внутри TX, отказ при `DEFAULT` партиции, `DETACH CONCURRENTLY -> DROP`, восстановление `inhdetachpending` через `FINALIZE`, reattach при legal hold, защита от подмены OID и DI-биндинг `LocalAiPartitionRetention`.

## 7. Совместимость и безопасный откат

- **Совместимость:**
  - Новая таблица `ai_partition_maintenance_steps` изолирована внутри схемы `ai` и не затрагивает hot-path чтения/записи `ai_task_payloads`.
  - Контракт команды `ai:ensure-partitions` обратно совместим (`--finalize-pending` опционален).
- **Безопасный откат:**
  - `git revert` коммита `T22` возвращает `PartitionRetentionPort` на `PlatformPartitionRetentionPort` (Unavailable), что безопасно останавливает автоматический purge без потери данных; таблицу журнала `ai_partition_maintenance_steps` откатывать не требуется (или через стандартный `down()`).

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T22.json` заполнить `reviewer_traps_verified`:

1. **Строгая изоляция роли `ai_maintenance`:** `LocalAiPartitionRetention` и `EnsureTaskPartitions` разрешают DDL только для `ai_task_payloads` и только под `session_user = ai_maintenance` (`ai_runtime` получает `LogicException` до любого DDL; Platform не трогает схему `ai`).
2. **`DETACH CONCURRENTLY` и `FINALIZE` строго вне SQL-транзакции:** `DB::transactionLevel() !== 0` отвергается с `LogicException`.
3. **Fail-closed на `DEFAULT` партиции:** при обнаружении `DEFAULT` партиции бросается `LogicException` — никакого отката к блокирующему `LOCK TABLE ai_task_payloads IN ACCESS EXCLUSIVE MODE`.
4. **Восстановление `inhdetachpending = true` через `FINALIZE`:** подтверждено реальным конкурентным тестом в PostgreSQL 16 (второе соединение удерживает чтение, отменяет `DETACH CONCURRENTLY`, последующий прогон завершает `FINALIZE -> DROP`).
5. **Двойная проверка guard + OID + reattach перед `DROP`:** в Фазе C перед `DROP TABLE` повторно проверяются `relation_oid`, отсутствие записи в `pg_inherits` и повторный вызов `$guard`; при активном hold выполняется `ATTACH PARTITION` обратно.
6. **Fail-closed `RetentionHoldFacts` в `AiTaskPayloadRetentionPolicy`:** недоступность порта или активный hold запрещают `DROP`; мёртвый `$prescreenList` удалён, `$partition` валидируется regex.
