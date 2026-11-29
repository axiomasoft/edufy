# S09: AI Biometric Consent Durable Lease и AI-owned Partition Maintenance (`DETACH CONCURRENTLY`)

> **Применяется к задачам:** `T15` (табличный lease воркера отзывов биометрического согласия), `T22` (AI-owned обслуживание и ретеншн партиций `ai_task_payloads`)
> **Реальные исходники (`6503d7ba6`):**
> - `modules/ai/AiCore/src/Application/Interactive/Consent/ApplyBiometricConsentRevocations.php:27-407` (критическая зона сессионного lock: `L306-380`)
> - `modules/ai/AiCore/src/Presentation/Console/ApplyConsentRevocationsCommand.php:10-23`
> - `modules/ai/AiCore/src/Presentation/Console/ReconcileConsentRevocationsCommand.php:12-46`
> - `modules/ai/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php:13-63`
> - `modules/ai/AiCore/src/Presentation/Console/EnsureAiPartitionsCommand.php:11-26`
> - `modules/ai/AiCore/src/Infrastructure/Lifecycle/AiTaskPayloadRetentionPolicy.php:17-89`
> - `modules/ai/AiCore/src/AiCoreServiceProvider.php:537` (`PartitionRetentionPort` → `PlatformPartitionRetentionPort` Unavailable)
> - `modules/ai/AiCore/database/migrations/2026_09_18_080200_create_ai_task_payloads_table.php:20-43`
> - `modules/platform/Platform/src/Infrastructure/Lifecycle/PartitionRetentionRepository.php:16-259` (эталонная логика Platform только для `audit_log`, критическая зона: `L120-200`)
> - `tools/bin/db:14-15,32-33,65,125,179,1147-1158` (`ai_maintenance` LOGIN, `CONNECTION LIMIT 1`, `SET ROLE ai_owner`)

---

## Часть I. Табличный Lease воркера отзывов биометрического согласия (`T15`)

### 1.1. Почему текущий механизм (`L306-380`) дефектен

В `ApplyBiometricConsentRevocations.php:306-380`:
1. `withAdvisoryLock()` захватывает **сессионный** `pg_try_advisory_lock(0x4149_434F, 0x4E53_454E)` (`L310`) и держит одно соединение PostgreSQL открытым через весь цикл внешних вызовов `$this->gate->enforceActive(...)` (`L81`, `L186`) на батче до 20 строк.
2. `applyLockGuard()` (`L348-362`) и `isPinnedSessionAlive()` (`L364-380`) опираются на `pg_backend_pid()` и `pg_locks`.
3. Последствия:
   - Несовместимо с будущим PgBouncer transaction-pooling (trigger-gated, D01) и с авто-переподключением Laravel при сетевом сбое.
   - При подвисании внешнего IO или TCP half-open соединении сессионный замок висит до TCP keepalive (минуты/часы), полностью блокируя и автоматический `ai:consents:apply`, и операторский `ai:consents:reconcile`.
   - Занимает слот соединения PostgreSQL на время внешнего сетевого IO.

### 1.2. DDL таблицы `ai_consent_worker_leases`

Миграция: `modules/ai/AiCore/database/migrations/2026_11_30_000600_add_consent_worker_lease.php` (создаётся в схеме `ai`, как и все таблицы `AiCore`, через `OwnerAdmission::require('ai.migrations.execute')`).

```sql
CREATE TABLE ai_consent_worker_leases (
    lease_key        varchar(64) PRIMARY KEY,
    owner_token      uuid        NOT NULL,
    owner_label      varchar(120) NOT NULL DEFAULT 'worker',
    acquired_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    heartbeat_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
    lease_expires_at timestamptz NOT NULL,
    CONSTRAINT ai_consent_worker_leases_expiry_chk
        CHECK (lease_expires_at > heartbeat_at)
);

CREATE INDEX ai_consent_worker_leases_expires_idx
    ON ai_consent_worker_leases (lease_expires_at);
```

> **Правило схемы:** в миграциях `AiCore` таблица создаётся без жёсткого префикса `ai.` (используется `search_path` владельца `ai_migrator` → `ai`, аналогично `carrier_intents` и `ai_task_payloads`). При прямых SQL-проверках извне обращение идёт к `ai.ai_consent_worker_leases`.
> **Константа ключа:** `ConsentRevocationLease::DEFAULT_KEY = 'biometric_consent_revocations'`.

### 1.3. Контракт и стейт-машина `ConsentRevocationLease`

Новый класс: `modules/ai/AiCore/src/Application/Interactive/Consent/ConsentRevocationLease.php`.

#### Инварианты
1. **Никакого SQL-транзакционного контекста и никакого `pg_advisory_lock` вокруг внешнего IO:** каждая операция lease (`acquire`, `renew`, `isOwned`, `release`) — короткий атомарный одиночный SQL-запрос (вне открытой `DB::transaction`, либо `isOwned`/fenced-update внутри короткой локальной TX `reconcile` только для записи `confirmed` + `audit`).
2. **Атомарный Compare-and-Takeover только по истёкшему lease:** новый владелец может забрать существующую строку **только** при `ai_consent_worker_leases.lease_expires_at <= clock_timestamp()`. Живой чужой lease **никогда** не перезаписывается.
3. **Token-fenced записи в `carrier_intents`:** каждый `UPDATE carrier_intents` в `ApplyBiometricConsentRevocations` (переход `pending -> submitting`, `submitting -> confirmed`, `submitting -> uncertain`, и `submitting|uncertain -> confirmed|uncertain` в `reconcile()`) **обязан** нести SQL-предикат `WHERE EXISTS (...)` по действующему `owner_token` и `lease_expires_at > clock_timestamp()`.
4. **Heartbeat до истечения TTL:** `DEFAULT_TTL_SECONDS = 30`. Перед каждым элементом батча и после внешнего IO (если с последнего heartbeat прошло `>= 10s`) вызывается `renew()`. Если `renew()` вернул `false` — воркер **немедленно** прерывает батч исключением `RuntimeException` (lease потерян/перехвачен после паузы GC/IO) и НЕ пишет в `carrier_intents`.
5. **Безопасное освобождение (`release`):** `DELETE FROM ai_consent_worker_leases WHERE lease_key = ? AND owner_token = ?`. Чужой токен никогда не удаляется.

#### Эталонный SQL и PHP-реализация `ConsentRevocationLease`

```php
<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Consent;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class ConsentRevocationLease
{
    public const string DEFAULT_KEY = 'biometric_consent_revocations';

    public const int DEFAULT_TTL_SECONDS = 30;

    public const int MIN_TTL_SECONDS = 5;

    public const int MAX_TTL_SECONDS = 300;

    public function acquire(
        string $leaseKey = self::DEFAULT_KEY,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        string $ownerLabel = 'worker',
    ): string {
        $this->assertValidTtl($ttlSeconds);
        $token = (string) Str::uuid7();
        $label = mb_substr(trim($ownerLabel) !== '' ? trim($ownerLabel) : 'worker', 0, 120);

        // Атомарная вставка или перехват ИСКЛЮЧИТЕЛЬНО просроченного lease.
        $row = DB::selectOne(
            <<<'SQL'
            INSERT INTO ai_consent_worker_leases (
                lease_key, owner_token, owner_label, acquired_at, heartbeat_at, lease_expires_at
            )
            VALUES (
                ?, ?::uuid, ?, clock_timestamp(), clock_timestamp(),
                clock_timestamp() + make_interval(secs => ?)
            )
            ON CONFLICT (lease_key) DO UPDATE
                SET owner_token      = EXCLUDED.owner_token,
                    owner_label      = EXCLUDED.owner_label,
                    acquired_at      = clock_timestamp(),
                    heartbeat_at     = clock_timestamp(),
                    lease_expires_at = clock_timestamp() + make_interval(secs => ?)
                WHERE ai_consent_worker_leases.lease_expires_at <= clock_timestamp()
            RETURNING owner_token
            SQL,
            [$leaseKey, $token, $label, $ttlSeconds, $ttlSeconds],
        );

        if (! is_object($row) || strtolower((string) ($row->owner_token ?? '')) !== strtolower($token)) {
            throw new RuntimeException('Biometric consent worker lease is already held by another active owner.');
        }

        return $token;
    }

    public function renew(
        string $token,
        string $leaseKey = self::DEFAULT_KEY,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): bool {
        $this->assertValidTtl($ttlSeconds);

        $affected = DB::affectingStatement(
            <<<'SQL'
            UPDATE ai_consent_worker_leases
            SET heartbeat_at     = clock_timestamp(),
                lease_expires_at = clock_timestamp() + make_interval(secs => ?)
            WHERE lease_key = ?
              AND owner_token = ?::uuid
              AND lease_expires_at > clock_timestamp()
            SQL,
            [$ttlSeconds, $leaseKey, $token],
        );

        return $affected === 1;
    }

    public function isHeldBy(string $token, string $leaseKey = self::DEFAULT_KEY): bool
    {
        $row = DB::selectOne(
            <<<'SQL'
            SELECT 1 AS held
            FROM ai_consent_worker_leases
            WHERE lease_key = ?
              AND owner_token = ?::uuid
              AND lease_expires_at > clock_timestamp()
            SQL,
            [$leaseKey, $token],
        );

        return is_object($row);
    }

    public function release(string $token, string $leaseKey = self::DEFAULT_KEY): bool
    {
        $affected = DB::affectingStatement(
            'DELETE FROM ai_consent_worker_leases WHERE lease_key = ? AND owner_token = ?::uuid',
            [$leaseKey, $token],
        );

        return $affected === 1;
    }

    /**
     * Добавляет token-fenced предикат к любому UPDATE на carrier_intents.
     * Сработает в том же SQL-запросе, исключая TOCTOU между проверкой lease и записью состояния.
     */
    public function applyFence(Builder $query, string $token, string $leaseKey = self::DEFAULT_KEY): Builder
    {
        return $query->whereExists(function (Builder $sub) use ($token, $leaseKey): void {
            $sub->select(DB::raw('1'))
                ->from('ai_consent_worker_leases')
                ->where('lease_key', $leaseKey)
                ->whereRaw('owner_token = ?::uuid', [$token])
                ->whereRaw('lease_expires_at > clock_timestamp()');
        });
    }

    private function assertValidTtl(int $ttlSeconds): void
    {
        if ($ttlSeconds < self::MIN_TTL_SECONDS || $ttlSeconds > self::MAX_TTL_SECONDS) {
            throw new InvalidArgumentException(
                sprintf('Consent worker lease TTL must be between %d and %d seconds.', self::MIN_TTL_SECONDS, self::MAX_TTL_SECONDS)
            );
        }
    }
}
```

### 1.4. Рефакторинг `ApplyBiometricConsentRevocations` и консольных команд

1. **Конструктор:** добавить `private ConsentRevocationLease $lease = new ConsentRevocationLease()` (или инжектить через контейнер; дефолтное значение / DI сохраняет обратную совместимость существующих тестов).
2. **Удалить** `withAdvisoryLock()`, `assertPinnedSession()`, `applyLockGuard()`, `isPinnedSessionAlive()`, а также любые вызовы `pg_try_advisory_lock`, `pg_advisory_unlock`, `pg_backend_pid`, `pg_locks`.
   - Константы `LOCK_CLASS_ID` / `LOCK_OBJ_ID` удалить, если на них нет ссылок в тестах, либо проверить `grep -rn LOCK_CLASS_ID modules/ai` и удалить/заменить во всех тестах.
3. **Заменить на `withLease(string $ownerLabel, callable $operation)`:**
   - Проверка `DB::transactionLevel() !== 0` остаётся в самом начале `execute()` и `reconcile()`.
   - `$token = $this->lease->acquire(ownerLabel: $ownerLabel);`
   - В `finally`: `$this->lease->release($token);` (внутри `try/catch (Throwable)` чтобы ошибка сети при release не затирала исходное исключение — lease истечёт сам по TTL).
4. **Внутри цикла по строкам батча (`execute` и `reconcile`):**
   - Перед claim строки: `$this->renewOrFail($token)` (продлевает lease; если вернул `false` — `throw new RuntimeException('Biometric consent worker lease expired or was taken over.')`).
   - Claim (`pending -> submitting`) с `$this->lease->applyFence(..., $token)`.
   - Внешний вызов `$this->tenant->runFor(TenantKey::platform(), fn () => $this->gate->enforceActive($row->idempotency_key))` выполняется **строго вне SQL-транзакции** и без удержания advisory lock.
   - После внешнего IO: `$this->renewOrFail($token)` перед фиксацией `confirmed`.
   - Фиксация `submitting -> confirmed` (в `reconcile()` — внутри короткой `DB::transaction` вместе с `$this->audit->write(...)`) с `$this->lease->applyFence(..., $token)`.
   - В ветке `catch (Throwable $error)`: если `! $this->lease->isHeldBy($token)` — **НЕ** обновлять строку в `uncertain` (её мог уже подхватить или откатить другой процесс), сразу пробросить `RuntimeException`; если lease всё ещё наш — обновить в `uncertain` с `$this->lease->applyFence(..., $token)`.
5. **Консольные команды (`ApplyConsentRevocationsCommand`, `ReconcileConsentRevocationsCommand`):**
   - В `ApplyConsentRevocationsCommand::handle()`: корректно обрабатывать `RuntimeException` при занятом lease (выводить понятное сообщение в stderr и возвращать `self::FAILURE` без необработанного стектрейса, если это contention — или сохранять контракт exit code из существующих тестов `ConsentCascadeDeliveryTest`, обязательно сверить ожидания теста!).
   - В `ReconcileConsentRevocationsCommand::handle()`: `RuntimeException` уже ловится в `L36-40`, передаётся `ownerLabel: 'reconcile:'.($operator ?? 'console')`.

### 1.5. Обязательные тесты `ConsentWorkerRecoveryTest.php` (`T15`)

Файл: `modules/ai/AiCore/tests/Feature/Interactive/ConsentWorkerRecoveryTest.php` (проверка: `tools/bin/suite ai AiCore integration --filter='ConsentWorkerRecoveryTest|ConsentCascadeDeliveryTest'`).

1. **Активный lease блокирует второго воркера:** `acquire()` возвращает `$tokenA`; повторный `acquire()` бросает `RuntimeException`, строка в `ai_consent_worker_leases` сохраняет `$tokenA`.
2. **Истёкший lease перехватывается атомарно (crash recovery):** искусственно сдвинуть `lease_expires_at = now() - interval '1 second'` (симуляция краша воркера A); воркер B вызывает `acquire()` → получает новый `$tokenB`; воркер A с устаревшим `$tokenA` пытается выполнить `renew($tokenA)` → `false`, и пытается выполнить fenced `UPDATE carrier_intents` через `applyFence(..., $tokenA)` → `0` затронутых строк (stale writer заблокирован!).
3. **Защита от чужого `release()`:** `release($tokenA)` после перехвата `$tokenB` возвращает `false` и НЕ удаляет строку `$tokenB`.
4. **Нет `pg_locks` advisory locks во время внешнего IO:** во время выполнения фейкового `InteractiveConsentGate::enforceActive()` тест запрашивает `SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()` и `DB::transactionLevel()` → оба значения равны `0`!
5. **Потеря lease во время внешнего IO прерывает фиксацию:** внутри фейкового `enforceActive()` тест вручную перехватывает lease новым токеном → `execute()` бросает `RuntimeException` и НЕ переводит строку в `confirmed` / `uncertain` от имени старого токена.
6. **Совместимость с `ConsentCascadeDeliveryTest`:** все существующие тесты прохождения и reconciliation остаются зелёными.

---

## Часть II. AI-owned Partition Maintenance (`T22`)

### 2.1. Почему текущий код неработоспособен

1. В `AiCoreServiceProvider.php:537` порт `PartitionRetentionPort` привязан к `PlatformPartitionRetentionPort` (Unavailable-заглушка — любой запуск `AiTaskPayloadRetentionPolicy::purge()` падает с `CapabilityUnavailable`).
2. `Platform\Infrastructure\Lifecycle\PartitionRetentionRepository.php:23-33` намеренно отказывается работать с любой таблицей кроме `audit_log` и требует роль `platform_maintenance`. **Platform не имеет права и не должен выполнять DDL в схеме `ai`!**
3. `EnsureTaskPartitions.php:17-62` создаёт недельные партиции `ai_task_payloads_yYYYY_wWW` на горизонт `HORIZON_WEEKS = 4`, но не проверяет роль `ai_maintenance` (при случайном вызове под `ai_runtime` упадёт с низкоуровневой ошибкой PG вместо явного fail-closed guard) и не умеет чистить/доводить прерванные `inhdetachpending` партиции.
4. `PartitionRetentionRepository.php:123-150` при наличии `DEFAULT` партиции откатывается к блокирующему `LOCK TABLE parent IN ACCESS EXCLUSIVE MODE` + синхронному `DETACH PARTITION`. Для `ai_task_payloads` в `LocalAiPartitionRetention` это **запрещено**: при обнаружении `DEFAULT` партиции требуется явный fail-closed отказ (без `ACCESS EXCLUSIVE` на родительскую таблицу!).

### 2.2. DDL журнала `ai_partition_maintenance_steps`

Миграция: `modules/ai/AiCore/database/migrations/2026_11_30_000700_create_ai_partition_maintenance_steps.php`.

```sql
CREATE TABLE ai_partition_maintenance_steps (
    id                bigserial    PRIMARY KEY,
    parent_table      varchar(63)  NOT NULL,
    partition_name    varchar(63)  NOT NULL,
    relation_oid      bigint       NOT NULL,
    lower_bound       timestamptz  NOT NULL,
    upper_bound       timestamptz  NOT NULL,
    status            varchar(20)  NOT NULL DEFAULT 'attached',
    last_action       varchar(32)  NULL,
    last_skip_reason  varchar(64)  NULL,
    last_error        text         NULL,
    detached_at       timestamptz  NULL,
    dropped_at        timestamptz  NULL,
    created_at        timestamptz  NOT NULL DEFAULT clock_timestamp(),
    updated_at        timestamptz  NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT ai_part_steps_parent_chk
        CHECK (parent_table = 'ai_task_payloads'),
    CONSTRAINT ai_part_steps_status_chk
        CHECK (status IN ('attached', 'detaching', 'detached', 'dropped')),
    CONSTRAINT ai_part_steps_bounds_chk
        CHECK (lower_bound < upper_bound),
    CONSTRAINT ai_part_steps_identity_uniq
        UNIQUE (parent_table, partition_name, relation_oid)
);

CREATE INDEX ai_part_steps_parent_status_idx
    ON ai_partition_maintenance_steps (parent_table, status, id);
```

### 2.3. Архитектура и инварианты `LocalAiPartitionRetention`

Новый класс: `modules/ai/AiCore/src/Infrastructure/Lifecycle/LocalAiPartitionRetention.php` реализует `AiCore\Application\Ports\Platform\PartitionRetentionPort`.

В `AiCoreServiceProvider.php:537` заменить привязку:
```php
// БЫЛО:
// $this->app->bind(PartitionRetentionPort::class, PlatformPartitionRetentionPort::class);
// СТАЛО:
$this->app->bind(PartitionRetentionPort::class, LocalAiPartitionRetention::class);
```

#### Обязательные проверки безопасности перед любым DDL (`assertMaintenanceRoleAndContext`)

1. **Строгий whitelist родительской таблицы:** `$parent === 'ai_task_payloads'` (иначе `LogicException('AI partition retention DDL is only allowed for ai_task_payloads.')`).
2. **Строгая проверка роли PostgreSQL (`session_user`):**
   ```php
   $session = DB::selectOne('SELECT session_user AS session_user');
   $login = is_object($session) ? (string) $session->session_user : '';
   if ($login === 'ai_runtime') {
       throw new LogicException('ai_runtime is refused before partition DDL.');
   }
   if ($login !== 'ai_maintenance') {
       throw new LogicException("AI partition DDL requires session_user ai_maintenance, got '{$login}'.");
   }
   ```
   > **Примечание для интеграционных тестов:** в тестовой среде `tools/bin/suite` подключение может идти под ролью БД, конфигурируемой окружением, либо тест явно открывает соединение под `ai_maintenance` (аналогично `Platform` `PartitionRetentionTest` — проверить как тестируется `platform_maintenance` в `modules/platform/Platform/tests/`). В продакшне и в строгом режиме роль **всегда** `ai_maintenance` (запуск через `php tools/bin/db maintenance ai ...`). Никогда не ослабляйте проверку для `ai_runtime`!
3. **Запрет запуска внутри SQL-транзакции:** `DB::transactionLevel() !== 0` → `throw new LogicException('DETACH PARTITION CONCURRENTLY must execute outside a SQL transaction.')`.
   - PostgreSQL 16 физически запрещает `ALTER TABLE ... DETACH PARTITION ... CONCURRENTLY` внутри блока транзакции (`ERROR: ALTER TABLE ... DETACH CONCURRENTLY cannot run inside a transaction block`).
4. **Контекст платформы:** `! $this->tenant->isPlatform()` → `LogicException`.
5. **Ограничение `lock_timeout`:** на время выполнения `SET lock_timeout = '3s'`, восстановление исходного значения в `finally` через `SELECT set_config('lock_timeout', ?, false)`.
6. **Проверка структуры родителя в `capture()`:**
   - `pg_get_partkeydef(to_regclass('ai_task_payloads'))` обязан быть равен `'RANGE (created_at)'`.
   - Проверка **отсутствия `DEFAULT` партиции** на родителе:
     ```sql
     SELECT c.relname
     FROM pg_inherits i
     JOIN pg_class c ON c.oid = i.inhrelid
     JOIN pg_namespace n ON n.oid = c.relnamespace
     WHERE i.inhparent = to_regclass(?)
       AND n.nspname = current_schema()
       AND pg_get_expr(c.relpartbound, c.oid) = 'DEFAULT'
     ```
     Если `DEFAULT` партиция обнаружена → **явный отказ** (`throw new LogicException('Refusing partition detach on ai_task_payloads while a DEFAULT partition exists: PG 16 forbids DETACH CONCURRENTLY with DEFAULT partition, and blocking ACCESS EXCLUSIVE on parent is forbidden.')`). Не делать silent fallback на `LOCK TABLE ai_task_payloads IN ACCESS EXCLUSIVE MODE`!

#### Пошаговый алгоритм `purgeStep()` (устойчивый к падению на любой строке)

```text
1. Загрузить/освежить строку журнала ai_partition_maintenance_steps (если status = 'dropped' → return).
2. Проверить физический объект в pg_class текущей схемы:
   SELECT c.oid
   FROM pg_class c
   JOIN pg_namespace n ON n.oid = c.relnamespace
   WHERE c.relname = ? AND n.nspname = current_schema() AND c.relkind = 'r'
   - Если relation === null:
       - status ∈ ['detaching', 'detached'] → обновить status = 'dropped', dropped_at = clock_timestamp(), last_action = 'crash_reconciled_dropped' → return.
       - Иначе (status = 'attached') → throw LogicException('Attached partition disappeared outside retention.').
   - Если (int) $relation->oid !== (int) $step->relation_oid:
       → throw LogicException('Partition OID mismatch: relation was replaced outside retention.').
3. Проверить состояние наследования в pg_inherits:
   SELECT inhdetachpending FROM pg_inherits
   WHERE inhparent = to_regclass(?) AND inhrelid = ?::oid
4. Фаза A — Предварительная проверка retention/legal-hold под SHARE LOCK на самой партиции (НЕ на родителе!):
   DB::transaction(function () {
       LOCK TABLE "<partition>" IN SHARE MODE;
       return $guard($partition, $step->upper_bound, $at);
   });
   Если $reason !== null:
     - Записать last_skip_reason = $reason в журнал.
     - Если партиция зависла в inhdetachpending = true → выполнить вне TX:
         ALTER TABLE "ai_task_payloads" DETACH PARTITION "<partition>" FINALIZE;
       и затем (в короткой TX под ACCESS EXCLUSIVE на партиции) переподключить обратно:
         ALTER TABLE "ai_task_payloads" ATTACH PARTITION "<partition>" FOR VALUES FROM (...) TO (...);
       обновить status = 'attached', last_action = 'reattached_after_guard_skip'.
     - $result->skip($reason); return.
5. Фаза B — Неблокирующее отсоединение ВНЕ SQL-транзакции:
   Обновить журнал: status = 'detaching', last_action = ($inhdetachpending ? 'finalize' : 'detach_concurrently').
   - Если $inherited !== null && $inherited->inhdetachpending === true:
       ALTER TABLE "ai_task_payloads" DETACH PARTITION "<partition>" FINALIZE
   - Иначе если $inherited !== null:
       ALTER TABLE "ai_task_payloads" DETACH PARTITION "<partition>" CONCURRENTLY
   - Обновить журнал: status = 'detached', detached_at = clock_timestamp(), last_action = 'detached'.
6. Фаза C — Финальная перепроверка retention + legal holds + OID перед DROP (в короткой TX):
   DB::transaction(function () {
       LOCK TABLE "<partition>" IN ACCESS EXCLUSIVE MODE; -- только на УЖЕ отсоединённой партиции!
       Повторно проверить:
         1) relation существует в current_schema() и oid === $step->relation_oid
         2) pg_inherits НЕ содержит связи (parent, oid) (партиция действительно detached)
         3) Повторно вызвать $guard($partition, $step->upper_bound, $at) (проверяет актуальные retention days, task contour и legal holds!)
       Если $guard вернул $reason !== null:
         - Reattach партицию обратно в ai_task_payloads
         - Обновить журнал: status = 'attached', last_skip_reason = $reason, last_action = 'reattached_before_drop'
         - return $reason
       Иначе:
         - DROP TABLE "<partition>"
         - Обновить журнал: status = 'dropped', dropped_at = clock_timestamp(), last_action = 'dropped', last_skip_reason = null
         - return null
   });
```

### 2.4. Усиление `AiTaskPayloadRetentionPolicy` (проверка legal holds перед DROP)

В `AiTaskPayloadRetentionPolicy.php`:
1. Добавить опциональную зависимость `private RetentionHoldFacts|false|null $holds = null` (или вызывать `OwnerAdmission::resolve($this->holds, RetentionHoldFacts::class)`), чтобы guard внутри `purge()` проверял **три** условия:
   - `upper_bound <= $at->subDays(min($confirmDays, $prescreenDays))` (как сейчас в `L60-63`);
   - По каждой группе `agent_code` (`Moderation`/`Crisis` используют `$prescreenDays`, остальные — `$confirmDays`) ни `upper_bound`, ни `MAX(p.created_at)` не младше окна retention (`L70-83`);
   - **Legal hold / RetentionHoldFacts (fail-closed):** перед разрешением `DROP` проверить, нет ли активного удержания для `AiTaskPayload::class` / `AiTask::class` (по задачам в партиции или через `RetentionHoldFacts::skipReason(...)`). Если адаптер `RetentionHoldFacts` недоступен или возвращает non-null причину (например `'legal_hold'` или `'capability_unavailable'`), guard **обязан** вернуть эту причину и **запретить DROP** (fail-closed!).
   - *Замечание по SQL в `L65-76`:* убрать мёртвую переменную `$prescreenList` (`L65-68` сейчас вычисляется, но не используется), добавить проверку имени `$partition` через `/^[a-z_][a-z0-9_]*$/D` перед подстановкой в `FROM "{$partition}"`.

### 2.5. Усиление `EnsureTaskPartitions` и `EnsureAiPartitionsCommand`

1. `EnsureTaskPartitions::execute()`:
   - Проверять `session_user` (отказывать для `ai_runtime`, требовать `ai_maintenance`, вне SQL-транзакции при необходимости).
   - Идемпотентное создание партиций: использовать `CREATE TABLE IF NOT EXISTS ...` (или сохранять `partitionExists` + проверять отсутствие конфликтующей `inhdetachpending` партиции с тем же именем).
   - Добавить опциональный метод `recoverPendingDetaches(): int` (или вызывать восстановление в `EnsureAiPartitionsCommand --recover-pending`), который находит в `pg_inherits` партиции `ai_task_payloads` с `inhdetachpending = true` и завершает их через `DETACH PARTITION ... FINALIZE` вне транзакции, фиксируя шаг в `ai_partition_maintenance_steps`.
2. `EnsureAiPartitionsCommand`:
   - Сохранить существующий контракт команды `ai:ensure-partitions` (вывод числа созданных партиций и `self::SUCCESS`), добавить опциональный флаг `--purge` или `--finalize-pending` только при необходимости, не ломая существующих вызовов.

### 2.6. Обязательные тесты `AiPartitionMaintenanceTest.php` (`T22`)

Файл: `modules/ai/AiCore/tests/Feature/Lifecycle/AiPartitionMaintenanceTest.php` (проверка: `tools/bin/suite ai AiCore integration --filter=AiPartitionMaintenanceTest`).

1. **Отказ для `ai_runtime`:** при `session_user = ai_runtime` вызов `LocalAiPartitionRetention::purge()` немедленно бросает `LogicException` до любого DDL.
2. **Запрет запуска внутри SQL-транзакции:** внутри `DB::transaction(...)` вызов `purge()` бросает `LogicException`.
3. **Отказ при наличии `DEFAULT` партиции:** создать временную `DEFAULT` партицию на `ai_task_payloads` → `purge()` бросает `LogicException` (никакого `ACCESS EXCLUSIVE` на родителе и никакого удаления партиции).
4. **Нормальный путь `DETACH CONCURRENTLY -> DROP`:** создать истёкшую недельную партицию, прогнать `purge()` под `ai_maintenance` → партиция удалена из `pg_class`, в `ai_partition_maintenance_steps` статус `'dropped'`, заполнены `detached_at` и `dropped_at`, `result->purged === 1`.
5. **Восстановление зависшего `inhdetachpending = true` (`FINALIZE`):** симулировать прерванный `DETACH CONCURRENTLY` (например, второе соединение держит открытую TX с чтением родителя, первое начинает `DETACH CONCURRENTLY` и отменяется `pg_cancel_backend` / `statement_timeout`, оставляя `pg_inherits.inhdetachpending = true`) → повторный запуск `LocalAiPartitionRetention::purge()` обнаруживает `inhdetachpending = true`, выполняет `DETACH PARTITION ... FINALIZE`, затем перепроверяет guard и завершает `DROP`, приводя журнал к `'dropped'`.
6. **Перепроверка retention/legal-hold перед `DROP` (reattach):** если между detach и drop guard возвращает причину удержания (например `'legal_hold'`), партиция **не удаляется**, а переподключается обратно (`ATTACH PARTITION`), в журнале `status = 'attached'`, `last_skip_reason = 'legal_hold'`.
7. **Защита от подмены OID:** изменить `relation_oid` в строке `ai_partition_maintenance_steps` → `purge()` бросает `LogicException('Partition OID mismatch...')` и не трогает таблицу.
8. **Проверка привязки в контейнере:** `app(PartitionRetentionPort::class)` разрешается в `LocalAiPartitionRetention` (а не в `PlatformPartitionRetentionPort`).

---

## Чеклист ловушек ревьюера (`S09`)

- [ ] В `ApplyBiometricConsentRevocations.php` полностью отсутствуют `pg_try_advisory_lock`, `pg_advisory_unlock`, `pg_backend_pid` и запросы к `pg_locks`.
- [ ] `ai_consent_worker_leases` использует `clock_timestamp()` (а не `now()`/`CURRENT_TIMESTAMP`, которые заморожены на старте транзакции!) в `acquire`, `renew`, `isHeldBy` и `applyFence`.
- [ ] `acquire()` перехватывает существующую строку **строго** при `lease_expires_at <= clock_timestamp()`.
- [ ] Внешний IO `$this->gate->enforceActive(...)` выполняется при `DB::transactionLevel() === 0` и `0` advisory locks в `pg_locks`.
- [ ] Любой `UPDATE carrier_intents` защищён `applyFence($query, $token)` в том же SQL-запросе (нет TOCTOU окна).
- [ ] `LocalAiPartitionRetention` разрешает DDL **только** для `ai_task_payloads` и **только** под `session_user = ai_maintenance` (никакого Platform DDL в схеме `ai`).
- [ ] `DETACH PARTITION ... CONCURRENTLY` и `DETACH PARTITION ... FINALIZE` выполняются строго при `DB::transactionLevel() === 0`.
- [ ] При наличии `DEFAULT` партиции `LocalAiPartitionRetention` падает fail-closed, а не скатывается к блокирующему `LOCK TABLE ai_task_payloads IN ACCESS EXCLUSIVE MODE`.
- [ ] `AiTaskPayloadRetentionPolicy` проверяет `RetentionHoldFacts` fail-closed (ошибка или активный hold → запрет DROP).
- [ ] Перед `DROP TABLE` на отсоединённой партиции проверяются `relation_oid`, отсутствие записи в `pg_inherits` и повторный вызов `$guard`.
