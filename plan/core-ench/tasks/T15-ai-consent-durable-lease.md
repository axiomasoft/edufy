---
id: T15
slug: ai-consent-durable-lease
wave: 3
kind: source
depends_on: [T08]
specs: [S00, S09]
audits: [DB, OUT]
evidence: plan/core-ench/evidence/T15.json
log_dir: storage/hybrid/modernization/T15
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T15: Заменить сессионный `pg_try_advisory_lock` в `AiCore` consent worker на табличный lease + token

## 1. Цель и наблюдаемый дефект

На базовом коммите `6503d7ba675645364dd5475f927e4c42a0a94125` воркер применения и сверки отзывов биометрического согласия в `modules/ai/AiCore/src/Application/Interactive/Consent/ApplyBiometricConsentRevocations.php:306-380` использует **сессионный advisory lock PostgreSQL**:

1. `withAdvisoryLock()` (`L306-346`) захватывает `pg_try_advisory_lock(0x4149_434F, 0x4E53_454E)` (`L310`) и держит одно физическое соединение PostgreSQL открытым на всём протяжении батча (до 20 строк) поверх сетевых вызовов `$this->gate->enforceActive(...)` (`L81`, `L186`).
2. `applyLockGuard()` (`L348-362`) и `isPinnedSessionAlive()` (`L364-380`) привязаны к `pg_backend_pid()` и `pg_locks`.
3. **Последствия:**
   - Несовместимость с transaction-pooling (`PgBouncer`, trigger-gated по `D01`) и авто-переподключением Laravel после сетевого сбоя.
   - При подвисании внешнего IO или TCP half-open соединении сессионный lock удерживается до TCP keepalive (минуты/часы), полностью парализуя как автоматический `ai:consents:apply`, так и операторский `ai:consents:reconcile`.
   - Занимает слот БД-соединения `ai_runtime` на время внешнего сетевого IO.

**Цель задачи:** создать таблицу `ai_consent_worker_leases` и класс `ConsentRevocationLease` (атомарный `acquire` с перехватом строго по истёкшему `lease_expires_at <= clock_timestamp()`, `renew`, `isHeldBy`, `release`, `applyFence`), полностью вычистить `pg_try_advisory_lock`/`pg_advisory_unlock`/`pg_backend_pid`/`pg_locks` из `ApplyBiometricConsentRevocations.php`, обновить консольные команды `ApplyConsentRevocationsCommand` и `ReconcileConsentRevocationsCommand`, и доказать crash-recovery и token-fencing тестом `ConsentWorkerRecoveryTest.php`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T08` завершён (`plan/core-ench/evidence/T08.json` имеет `status: "done"`).

### Обязательное чтение перед правками
- `plan/core-ench/decisions.md`: `D01` (совместимость с будущим PgBouncer transaction-pooling), `D05` (fenced workers).
- `plan/core-ench/specs/S00-execution-contract.md`: §1–§3, §5.
- `plan/core-ench/specs/S09-ai-consent-and-partitions.md`: Часть I (§1.1–§1.5) и чеклист ловушек ревьюера (`S09`).
- Из `read_scope` и `modify`:
  - `modules/ai/AiCore/src/AiCoreServiceProvider.php` (проверка привязок `ApplyBiometricConsentRevocations` и `OwnerAdmission`)
  - `modules/ai/AiCore/src/Application/Interactive/Consent/ApplyBiometricConsentRevocations.php` (`L1-407`)
  - `modules/ai/AiCore/src/Presentation/Console/ApplyConsentRevocationsCommand.php` (`L1-23`)
  - `modules/ai/AiCore/src/Presentation/Console/ReconcileConsentRevocationsCommand.php` (`L1-46`)
  - Существующий тест `modules/ai/AiCore/tests/Feature/Interactive/ConsentCascadeDeliveryTest.php` (только чтение, чтобы точно сохранить все ожидания по exit code и поведению!)

## 3. Строгий `write_scope` и границы

Скопировано буквально из `plan/core-ench/write-scopes.json` (`scopes.T15`):

### Разрешено изменять (`modify`)
- `modules/ai/AiCore/src/Application/Interactive/Consent/ApplyBiometricConsentRevocations.php`
- `modules/ai/AiCore/src/Presentation/Console/ApplyConsentRevocationsCommand.php`
- `modules/ai/AiCore/src/Presentation/Console/ReconcileConsentRevocationsCommand.php`

### Разрешено создавать (`create`)
- `modules/ai/AiCore/src/Application/Interactive/Consent/ConsentRevocationLease.php`
- `modules/ai/AiCore/database/migrations/2026_11_30_000600_add_consent_worker_lease.php`
- `modules/ai/AiCore/tests/Feature/Interactive/ConsentWorkerRecoveryTest.php`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T15.json`

### Область чтения (`read_scope`)
- `modules/ai/AiCore/src/AiCoreServiceProvider.php`

### Не трогать / Out-of-Scope
- `modules/ai/AiCore/src/AiCoreServiceProvider.php` (только чтение; в `ApplyBiometricConsentRevocations` параметр `ConsentRevocationLease` задаётся через DI с дефолтным `new ConsentRevocationLease()`, поэтому править провайдер не требуется).
- Обслуживание партиций `ai_task_payloads` (`EnsureTaskPartitions`, `AiTaskPayloadRetentionPolicy`, `LocalAiPartitionRetention` — это задача `T22`).
- `modules/ai/AiCore/tests/Feature/Interactive/ConsentCascadeDeliveryTest.php` (не редактируется; обязан остаться полностью зелёным!).
- Любые файлы из `plan/core-ench/inventory/generated-files.json` и `architecture/manifests/data-ownership.json` (передаётся через `canonical_metadata_deltas` в барьер `T17`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать миграцию `2026_11_30_000600_add_consent_worker_lease.php`
Точно воспроизвести DDL из `S09` §1.2 (в схеме `ai` через `search_path` мигратора, без хардкода префикса схемы, с вызовом `OwnerAdmission::require('ai.migrations.execute')`):
- Таблица `ai_consent_worker_leases`:
  - `lease_key varchar(64) PRIMARY KEY`
  - `owner_token uuid NOT NULL`
  - `owner_label varchar(120) NOT NULL DEFAULT 'worker'`
  - `acquired_at timestamptz NOT NULL DEFAULT clock_timestamp()`
  - `heartbeat_at timestamptz NOT NULL DEFAULT clock_timestamp()`
  - `lease_expires_at timestamptz NOT NULL`
  - `CONSTRAINT ai_consent_worker_leases_expiry_chk CHECK (lease_expires_at > heartbeat_at)`
- Индекс `ai_consent_worker_leases_expires_idx ON ai_consent_worker_leases (lease_expires_at)`.
- В `down()`: `OwnerAdmission::require('ai.migrations.execute')` + `Schema::dropIfExists('ai_consent_worker_leases')`.

### Шаг 2. Создать `ConsentRevocationLease.php`
Реализовать `modules/ai/AiCore/src/Application/Interactive/Consent/ConsentRevocationLease.php` точно по `S09` §1.3:
- Константы: `DEFAULT_KEY = 'biometric_consent_revocations'`, `DEFAULT_TTL_SECONDS = 30`, `MIN_TTL_SECONDS = 5`, `MAX_TTL_SECONDS = 300`.
- **`acquire(string $leaseKey, int $ttlSeconds, string $ownerLabel): string`:**
  - Валидация TTL (`5..300`), генерация `$token = (string) Str::uuid7()`.
  - Атомарный `INSERT ... ON CONFLICT (lease_key) DO UPDATE ... WHERE ai_consent_worker_leases.lease_expires_at <= clock_timestamp() RETURNING owner_token` с использованием **`clock_timestamp()`** (НИКОГДА `now()` / `CURRENT_TIMESTAMP`!).
  - Если возвращённый `owner_token` отсутствует или не совпадает с `$token` → `throw new RuntimeException('Biometric consent worker lease is already held by another active owner.')`.
- **`renew(string $token, string $leaseKey, int $ttlSeconds): bool`:**
  - `UPDATE ai_consent_worker_leases SET heartbeat_at = clock_timestamp(), lease_expires_at = clock_timestamp() + make_interval(secs => ?) WHERE lease_key = ? AND owner_token = ?::uuid AND lease_expires_at > clock_timestamp()` → `return $affected === 1`.
- **`isHeldBy(string $token, string $leaseKey): bool`:**
  - `SELECT 1 AS held FROM ai_consent_worker_leases WHERE lease_key = ? AND owner_token = ?::uuid AND lease_expires_at > clock_timestamp()`.
- **`release(string $token, string $leaseKey): bool`:**
  - `DELETE FROM ai_consent_worker_leases WHERE lease_key = ? AND owner_token = ?::uuid` → `return $affected === 1` (чужой токен никогда не удаляется!).
- **`applyFence(Builder $query, string $token, string $leaseKey): Builder`:**
  - Добавляет `WHERE EXISTS (SELECT 1 FROM ai_consent_worker_leases WHERE lease_key = ? AND owner_token = ?::uuid AND lease_expires_at > clock_timestamp())` непосредственно в тот же SQL `UPDATE` на `carrier_intents`, исключая TOCTOU-окно.

### Шаг 3. Рефакторинг `ApplyBiometricConsentRevocations.php`
1. Добавить в конструктор `private ConsentRevocationLease $lease = new ConsentRevocationLease()` (с дефолтным значением для 100% совместимости с существующими вызовами/тестами).
2. Полностью удалить `withAdvisoryLock()`, `assertPinnedSession()`, `applyLockGuard()`, `isPinnedSessionAlive()`, а также любые упоминания `pg_try_advisory_lock`, `pg_advisory_unlock`, `pg_backend_pid`, `pg_locks`. Проверить `LOCK_CLASS_ID` / `LOCK_OBJ_ID` через `grep -rn LOCK_CLASS_ID modules/ai` — если в существующих тестах на них нет ссылок, удалить; если есть ссылки в read-only тесте, учесть совместимость.
3. Реализовать `withLease(string $ownerLabel, callable $operation)`:
   - Сохранить проверку `if (DB::transactionLevel() !== 0)` в самом начале `execute()` и `reconcile()`.
   - Захватить `$token = $this->lease->acquire(ownerLabel: $ownerLabel)`.
   - В `finally`: выполнить `$this->lease->release($token)` внутри `try / catch (Throwable)`, чтобы сетевой сбой при release не затирал исходное исключение.
4. Внутри циклов `execute()` и `reconcile()`:
   - Перед claim строки: `$this->renewOrFail($token)`.
   - Claim (`pending -> submitting`) с `$this->lease->applyFence(..., $token)`.
   - Внешний вызов `$this->tenant->runFor(TenantKey::platform(), fn () => $this->gate->enforceActive($row->idempotency_key))` выполняется **строго вне SQL-транзакции** и без advisory locks.
   - После внешнего IO: `$this->renewOrFail($token)` перед записью `confirmed`.
   - Фиксация `submitting -> confirmed` (в `reconcile()` — внутри короткой `DB::transaction` вместе с `$this->audit->write(...)`) с `$this->lease->applyFence(..., $token)`. Если `UPDATE` затронул `0` строк (lease потерян или строка изменена), не молча продолжать, а бросить `RuntimeException`!
   - В ветке `catch (Throwable $error)`: если `! $this->lease->isHeldBy($token)` — **НЕ обновлять** строку в `uncertain`, сразу пробросить `RuntimeException`; если lease всё ещё наш — обновить в `uncertain` с `$this->lease->applyFence(..., $token)`.

### Шаг 4. Обновить консольные команды
1. `ApplyConsentRevocationsCommand.php`: передавать `ownerLabel: 'apply:console'` (или явную метку) и корректно обрабатывать contention `RuntimeException` (сохраняя контракт exit code, ожидаемый в `ConsentCascadeDeliveryTest`!).
2. `ReconcileConsentRevocationsCommand.php`: передавать `ownerLabel: 'reconcile:'.($operator ?? 'console')`, сохраняя обработку `RuntimeException` (`L36-40`).

### Шаг 5. Создать `ConsentWorkerRecoveryTest.php` и зафиксировать `canonical_metadata_deltas`
1. Создать `modules/ai/AiCore/tests/Feature/Interactive/ConsentWorkerRecoveryTest.php` со всеми 5 обязательными сценариями из `S09` §1.5:
   - Активный lease блокирует второго воркера (`RuntimeException`, `$tokenA` сохранён);
   - Истёкший lease (`lease_expires_at = clock_timestamp() - interval '1 second'`) перехватывается атомарно новым `$tokenB`, при этом `renew($tokenA)` → `false`, fenced `UPDATE carrier_intents` через `applyFence(..., $tokenA)` затрагивает `0` строк;
   - `release($tokenA)` после перехвата возвращает `false` и не удаляет строку `$tokenB`;
   - Во время фейкового `InteractiveConsentGate::enforceActive()` выполняются SQL-проверки `SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()` === `0` и `DB::transactionLevel()` === `0`;
   - Перехват lease во время внешнего `enforceActive()` заставляет `execute()` бросить `RuntimeException` и оставляет строку `carrier_intents` нетронутой старым воркером (не переводит её в `confirmed` или `uncertain` от имени старого токена).
2. В `plan/core-ench/evidence/T15.json` добавить `canonical_metadata_deltas` для барьера `T17`:
   - `target_barrier: "T17"`, `kind: "migration_added"`, `reason: "Added ai.ai_consent_worker_leases table via 2026_11_30_000600_add_consent_worker_lease.php"`, `commands: ["php tools/bin/workspace manifest --write", "php tools/bin/workspace check"]`.

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняется без изменений:**
  - `modules/ai/AiCore/tests/Feature/Interactive/ConsentCascadeDeliveryTest.php` не редактируется и обязан остаться полностью зелёным.
- **Намеренно обновляется:**
  - Существующие тесты не изменяются; добавляется новый интеграционный тест `ConsentWorkerRecoveryTest.php`.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T15

tools/bin/suite ai AiCore integration \
  --filter='ConsentWorkerRecoveryTest|ConsentCascadeDeliveryTest' \
  2>&1 | tee storage/hybrid/modernization/T15/ai-consent-integration.log

php tools/bin/plan-check --verify-diff T15 \
  2>&1 | tee storage/hybrid/modernization/T15/plan-check-diff.log

php tools/bin/plan-check --verify-evidence T15 \
  2>&1 | tee storage/hybrid/modernization/T15/plan-check-evidence.log
```

**Ожидаемые результаты:**
- `ai-consent-integration.log`: `exit 0`, 0 skipped, оба тест-класса (`ConsentWorkerRecoveryTest` и `ConsentCascadeDeliveryTest`) зелёные.
- `grep -rn 'pg_try_advisory_lock\|pg_advisory_unlock\|pg_backend_pid\|pg_locks' modules/ai/AiCore/src/Application/Interactive/Consent/` возвращает `0` строк.
- `plan-check --verify-diff T15` и `--verify-evidence T15`: `exit 0`.

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Таблица `ai_consent_worker_leases` строго аддитивна; таблица `carrier_intents` не меняется.
  - Дефолтный аргумент `ConsentRevocationLease $lease = new ConsentRevocationLease()` сохраняет полную совместимость с ручным инстанцированием `ApplyBiometricConsentRevocations` в существующих тестах.
- **Безопасный откат:**
  - Миграция имеет обратимый `down()`; откат кода и миграции возможен после остановки `ai-worker`/`ai-scheduler` (или завершения текущего тика `ai:consents:apply`).

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `reviewer_traps_verified` файла `plan/core-ench/evidence/T15.json`:

- [ ] В `ApplyBiometricConsentRevocations.php` полностью отсутствуют `pg_try_advisory_lock`, `pg_advisory_unlock`, `pg_backend_pid` и запросы к `pg_locks`.
- [ ] `ConsentRevocationLease` везде использует `clock_timestamp()` (нигде не используется `now()` / `CURRENT_TIMESTAMP`, которые заморожены на старте транзакции!).
- [ ] `acquire()` перехватывает существующую строку строго при условии `ai_consent_worker_leases.lease_expires_at <= clock_timestamp()`.
- [ ] Во время внешнего вызова `$this->gate->enforceActive(...)` тест доказывает `DB::transactionLevel() === 0` и `0` advisory locks в `pg_locks`.
- [ ] Каждый `UPDATE carrier_intents` защищён `applyFence($query, $token)` непосредственно в том же SQL-запросе (нет TOCTOU-окна), и при потере lease во время внешнего IO старый воркер не пишет `confirmed` или `uncertain`.
- [ ] `release($staleToken)` не удаляет чужой активный lease.
- [ ] Миграция содержит `OwnerAdmission::require('ai.migrations.execute')` и `CHECK (lease_expires_at > heartbeat_at)`.
- [ ] `ConsentCascadeDeliveryTest` не редактировался и остаётся зелёным; `plan-check --verify-diff T15` возвращает `exit 0`.
