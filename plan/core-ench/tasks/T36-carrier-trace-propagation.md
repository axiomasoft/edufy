---
id: T36
slug: carrier-trace-propagation
wave: 9
kind: source
depends_on: [T33]
specs: [S00, S03, S06]
audits: [OUT, OPS]
evidence: plan/core-ench/evidence/T36.json
log_dir: storage/hybrid/modernization/T36
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T36: Сквозной W3C `traceparent` через `EventEnvelopeData`, `carrier_outbox`, `integration.publications` и `FencedConsumer`

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` (после `T28`, добавившего сквозной W3C `traceparent` в HTTP `CorrelationContext` и `WireClient`) асинхронная шина событий E1 полностью разрывает распределённую трассу:

1. `packages/outbox/src/OutboxWriter.php:39-51`: при записи в `carrier_outbox` не сохраняет текущий `traceparent` из `CorrelationContext`.
2. `packages/outbox/database/migrations/2026_10_10_100200_delivery_fence_carriers.php` и `tools/bin/db:305-348`: ни `carrier_outbox`, ни `integration.publications` не имеют колонки `traceparent`.
3. `tools/bin/db:385-448,490-541,798-814`: `integration.appendevt` (13-аргументная версия) не принимает `traceparent`, а `integration.lockdelivery` не возвращает `traceparent` консьюмеру.
4. `packages/kernel/src/Events/EventEnvelopeData.php:17-35`: не имеет опционального поля `?string $traceparent = null`.
5. `packages/outbox/src/Relay.php:34,173-197,233-263` и `packages/outbox/src/FencedConsumer.php:69-72`: `Relay::APPEND_SQL` передаёт 13 аргументов, `FencedConsumer::apply()` не выбирает `traceparent` из `integration.lockdelivery`, а `Relay::runHandler()` не открывает дочерний span в `CorrelationContext` (с сохранением `trace-id` и новым 16-hex `span-id`) и не восстанавливает контекст в `finally`.

**Цель задачи:** провести W3C `traceparent` сквозь всю цепочку E1 (`HTTP -> CorrelationContext -> OutboxWriter -> carrier_outbox -> Relay -> integration.appendevt -> integration.publications -> integration.lockdelivery -> FencedConsumer -> Relay::runHandler -> EventEnvelopeData + дочерний CorrelationContext`), сохраняя 100% N/N-1 обратную совместимость и гарантируя, что `traceparent` никогда не попадает в business `payload` и никогда не ломает доставку при `NULL` или malformed значении.

---

## 2. Предусловия и обязательное чтение

Перед началом реализации прочитать:
- `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §5.
- `plan/core-ench/specs/S03-deadlines-and-tracing.md` — §4 (формат W3C `traceparent`, правила генерации child span, E1) и §6.
- `plan/core-ench/specs/S06-delivery-and-intent-leases.md` — §4 (проброс W3C `traceparent` через Outbox и `integration`) и §5 (чеклист ловушек ревьюера).
- `read_scope`:
  - `packages/runtime/src/Logging/CorrelationContext.php` (проверить точные имена методов после `T28`, включая `adopt()`, `traceId()`, `traceparent()`, `clear()` / snapshot-восстановление).
- Проверить статус `plan/core-ench/evidence/T33.json` (`status === "done"`).

---

## 3. Строгий `write_scope` и границы

### Разрешено модифицировать (`modify`)
- `tools/bin/db`
- `packages/kernel/src/Events/EventEnvelopeData.php`
- `packages/outbox/src/OutboxWriter.php`
- `packages/outbox/src/Relay.php`
- `packages/outbox/src/FencedConsumer.php`
- `packages/outbox/src/OutboxServiceProvider.php`
- `tools/tests/outbox-transport.php`

### Разрешено создать (`create`)
- `packages/outbox/database/migrations/2026_11_30_000900_add_carrier_traceparent.php`
- `tools/tests/carrier-tracing.php`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T36.json`

### Только для чтения (`read_scope`)
- `packages/runtime/src/Logging/CorrelationContext.php`

### Не трогать / Out-of-Scope
- **НЕ редактировать `packages/runtime/src/Logging/CorrelationContext.php`** (уже обновлён в `T28`, здесь строго `read_scope`).
- **НЕ удалять** существующие 5-, 12- и 13-аргументные перегрузки `integration.appendevt` в `tools/bin/db` (они нужны для N-1 совместимости при поэтапном rollout!).
- **НЕ ослаблять** `SET search_path = pg_catalog, integration, pg_temp` (требование `T02` / `db verify`) и не трогать формулы `releasedelivery` / `retrydelivery` / `consumer_diagnostics_v1` из `T18`/`T26`.
- **НЕ редактировать `GEN`-файлы** из `plan/core-ench/inventory/generated-files.json` и файлы других задач волны 9 (`T34`, `T35`, `T37`, `T38`, `T39`, `T40`).

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Миграция `packages/outbox/database/migrations/2026_11_30_000900_add_carrier_traceparent.php`
Создать миграцию, добавляющую nullable колонку `traceparent` в `carrier_outbox` с защитой от невалидного формата на уровне БД:
```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('carrier_outbox')) {
            return;
        }
        if (! Schema::hasColumn('carrier_outbox', 'traceparent')) {
            Schema::table('carrier_outbox', function (Blueprint $table): void {
                $table->string('traceparent', 55)->nullable();
            });
        }
        DB::statement(<<<'SQL'
            DO $do$ BEGIN
                ALTER TABLE carrier_outbox
                    ADD CONSTRAINT carrier_outbox_traceparent_chk
                    CHECK (
                        traceparent IS NULL
                        OR (
                            traceparent ~ '^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$'
                            AND substr(traceparent, 4, 32) <> '00000000000000000000000000000000'
                            AND substr(traceparent, 37, 16) <> '0000000000000000'
                        )
                    );
            EXCEPTION WHEN duplicate_object THEN NULL;
            END $do$;
        SQL);
    }

    public function down(): void
    {
        if (! Schema::hasTable('carrier_outbox')) {
            return;
        }
        DB::statement('ALTER TABLE carrier_outbox DROP CONSTRAINT IF EXISTS carrier_outbox_traceparent_chk');
        if (Schema::hasColumn('carrier_outbox', 'traceparent')) {
            Schema::table('carrier_outbox', function (Blueprint $table): void {
                $table->dropColumn('traceparent');
            });
        }
    }
};
```

### Шаг 2. Обновить `tools/bin/db` (`installIntegration()`, `$fns` и `matrix()` allowlist)
1. В `installIntegration()` (`tools/bin/db:338-348`) добавить колонку:
   ```sql
   ALTER TABLE integration.publications ADD COLUMN IF NOT EXISTS traceparent varchar(55);
   ```
2. **Сохранить** 5-, 12- и 13-аргументные перегрузки `integration.appendevt(...)` без изменения их сигнатур (для N-1 совместимости!) и добавить **14-аргументную перегрузку**:
   ```sql
   CREATE OR REPLACE FUNCTION integration.appendevt(
       p_producer text, p_event_id uuid, p_name text, p_version integer, p_recipients text[],
       p_payload jsonb, p_aggregate_id text, p_revision bigint, p_occurred_at timestamptz,
       p_actor_type text, p_actor_id uuid, p_school_id uuid, p_explicit_platform boolean,
       p_traceparent text
   ) RETURNS boolean
   LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, integration, pg_temp AS $body$
   DECLARE
       created boolean;
       v_traceparent text;
   BEGIN
       IF p_explicit_platform IS NULL OR (p_school_id IS NULL) IS DISTINCT FROM p_explicit_platform THEN
           RAISE EXCEPTION 'inconsistent explicit origin' USING ERRCODE = '22023';
       END IF;
       -- Malformed traceparent НИКОГДА не ломает публикацию: очищается до NULL.
       v_traceparent := CASE
           WHEN p_traceparent IS NOT NULL
                AND p_traceparent ~ '^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$'
                AND pg_catalog.substr(p_traceparent, 4, 32) <> '00000000000000000000000000000000'
                AND pg_catalog.substr(p_traceparent, 37, 16) <> '0000000000000000'
           THEN p_traceparent
           ELSE NULL
       END;
       created := integration.appendevt(p_producer, p_event_id, p_name, p_version, p_recipients,
           p_payload, p_aggregate_id, p_revision, p_occurred_at, p_actor_type, p_actor_id, p_school_id, p_explicit_platform);
       IF created AND v_traceparent IS NOT NULL THEN
           UPDATE integration.publications SET traceparent = v_traceparent
           WHERE producer = p_producer AND event_id = p_event_id;
       END IF;
       RETURN created;
   END;
   $body$;
   ```
   > **КРИТИЧЕСКАЯ ЛОВУШКА:** обязательно использовать `SET search_path = pg_catalog, integration, pg_temp` (инвариант `T02`!).
3. **Обновить `integration.lockdelivery(uuid, text, uuid)` (`tools/bin/db:490-541`):**
   - **КРИТИЧЕСКАЯ ЛОВУШКА POSTGRESQL:** `CREATE OR REPLACE FUNCTION` не может добавлять колонку в `RETURNS TABLE(...)` (ошибка `42P13`). Перед `CREATE FUNCTION` обязательно поставить:
     `DROP FUNCTION IF EXISTS integration.lockdelivery(uuid, text, uuid);`
   - Добавить `traceparent text` в конец `RETURNS TABLE (...)`, присвоить `traceparent := v_publication.traceparent;` перед `RETURN NEXT;`, сохранив `SET search_path = pg_catalog, integration, pg_temp`.
4. В массив `$fns` (`tools/bin/db:798-814`) добавить 14-аргументную сигнатуру:
   `'appendevt(text, uuid, text, integer, text[], jsonb, text, bigint, timestamp with time zone, text, uuid, uuid, boolean, text)'`
   Проверить, что `REVOKE ALL ... FROM PUBLIC` и `GRANT EXECUTE ... TO <schema>_runtime` выполняются после `DROP/CREATE FUNCTION integration.lockdelivery`, и при необходимости обновить список допустимых функций в `matrix()`/`verify()` в `tools/bin/db`.

### Шаг 3. Обновить `packages/kernel/src/Events/EventEnvelopeData.php`
1. Добавить в конец конструктора опциональный параметр:
   `public ?string $traceparent = null,`
   (в конце, чтобы 100% существующих позиционных и именованных вызовов оставались обратно совместимыми!).
2. В `jsonSerialize()`:
   - **НЕ добавлять `traceparent` внутрь `payload`!**
   - При наличии `$this->traceparent !== null` (или всегда как nullable-ключ в метаданных конверта — проверить, не ломают ли существующие тесты `assertSame` на `jsonSerialize()`!):
     - Проверить все обращения к `EventEnvelopeData::jsonSerialize()` в репозитории (`Relay.php:260` и unit-тесты `packages/kernel`). Если существующие тесты проверяют точный массив из 7 ключей при `traceparent === null`, включать `'traceparent' => $this->traceparent` только когда `$this->traceparent !== null` (тогда при `null` сериализация побайтово идентична legacy!).

### Шаг 4. Обновить `packages/outbox/src/OutboxWriter.php` и `packages/outbox/src/OutboxServiceProvider.php`
1. Добавить строгий helper-валидатор W3C `traceparent` (regex `/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/D` с проверкой, что `trace-id !== str_repeat('0', 32)` и `parent-id !== str_repeat('0', 16)`).
2. В `OutboxWriter`:
   - Добавить опциональный параметр конструктора `private ?Closure $traceparentProvider = null` (в конце конструктора для обратной совместимости!), который возвращает `?string`.
   - В `OutboxServiceProvider::register()` (`L33-36`) при регистрации `OutboxWriter` передать `$traceparentProvider`, читающий текущий `CorrelationContext` из контейнера (`$this->app->bound(CorrelationContext::class)`) и формирующий валидный W3C `traceparent` (используя текущий `trace-id` + текущий/дочерний `span-id` + flags, как реализовано в `T28`).
   - В `OutboxWriter::append()`: если полученный `traceparent` проходит строгий W3C regex (и не all-zero) — добавить `'traceparent' => $traceparent` в `$row` (при `$this->table === 'carrier_outbox'`; для пользовательских/legacy таблиц без колонки не ломать вставку — при `traceparent === null` можно вообще не включать ключ или проверять только валидный non-null!).
   - **Инвариант:** malformed или отсутствующий `traceparent` просто даёт `NULL` и **никогда** не бросает исключение в `OutboxWriter::append()`.

### Шаг 5. Обновить `packages/outbox/src/FencedConsumer.php` и `packages/outbox/src/Relay.php`
1. В `packages/outbox/src/FencedConsumer.php:70`:
   - Обновить `SELECT` из `integration.lockdelivery(?::uuid, ?, ?::uuid)`, добавив колонку `traceparent` в список выбираемых полей (`..., school_id::text AS school_id, traceparent`).
2. В `packages/outbox/src/Relay.php`:
   - Обновить `APPEND_SQL` (`L34`) до 14 аргументов (`..., ?::boolean, ?::text) AS created`).
   - В `appendIntegration()` (`L182-187`) передать 14-м аргументом валидированный `$field($row, 'traceparent')` (если строка не проходит W3C regex — передать `null`).
   - В `Relay::__construct()` добавить опциональный параметр `private readonly ?CorrelationContext $correlation = null` (в конце, либо разрешать через `app()->bound(CorrelationContext::class)` при вызове, чтобы не ломать существующие ручные конструкторы `new Relay(...)` в тестах!).
   - В `Relay::runHandler()` (`L233-263`):
     - Прочитать `$incomingTraceparent = is_string($row->traceparent ?? null) ? $row->traceparent : null;` (валидировать W3C regex; невалидный → `null`).
     - Сохранить предыдущее состояние `CorrelationContext` (`prevCorrelationId`, `prevTraceId`, `prevSpanId`/`prevTraceparent` в соответствии с API `CorrelationContext` после `T28`).
     - В блоке `try`:
       - Открыть дочерний контекст в `CorrelationContext`: сохранить `trace-id` из `$incomingTraceparent` (если валиден), сгенерировать **новый** 16-hex `child-span-id` (отличный от `parent-id` входящего `traceparent`!), получить итоговый `$childTraceparent = "00-{$traceId}-{$childSpanId}-{$flags}"`.
       - Передать `traceparent: $childTraceparent` (или `$incomingTraceparent` — **согласно `S03` §4.3 и `S06` §4.5:** `CorrelationContext` открывает дочерний контекст с тем же `trace-id` и новым `span-id`, и в `EventEnvelopeData` передаётся `traceparent` текущего дочернего контекста, чтобы логи и исходящие Wire-вызовы из обработчика события продолжили ту же трассу!).
       - Убедиться, что `payload` в `EventEnvelopeData` **не содержит** ключ `traceparent`.
       - Выполнить `$this->tenant->runFor(...)` и `Log::info('domain-event.processed', ...)`.
     - В блоке `finally`: **обязательно восстановить предыдущий `CorrelationContext`** (даже если `$handler` выбросил исключение!).

### Шаг 6. Обновить `tools/tests/outbox-transport.php` и создать `tools/tests/carrier-tracing.php`
1. В `tools/tests/outbox-transport.php`:
   - Сохранить все существующие проверки (rollback, crash before/after append, pinned recipients, retire recipient, 5-arg N-1 `appendevt`).
   - Добавить проверку 14-аргументного `integration.appendevt(..., true/false, $traceparent)`:
     - валидный W3C `traceparent` сохраняется в `integration.publications.traceparent` и возвращается из `integration.lockdelivery`;
     - malformed `traceparent` (`"not-a-trace"` или `"00-00000000000000000000000000000000-1111111111111111-01"`) **не роняет** `appendevt` и записывается как `NULL`;
     - legacy 13-аргументный `appendevt` продолжает работать без ошибок (N-1 совместимость).
2. Создать `tools/tests/carrier-tracing.php` (автономный или запускаемый в `tools` / disposable PG):
   - **End-to-end E1 trace test:**
     1. Установить в `CorrelationContext` входящий `traceparent = "00-<32hex>-<parent16hex>-01"`.
     2. Вызвать `OutboxWriter::append($event)` внутри транзакции → проверить, что в `carrier_outbox.traceparent` записан тот же `<32hex>` `trace-id`, а `payload` НЕ содержит `traceparent`.
     3. Прогнать `Relay::publishPending()` → проверить, что в `integration.publications.traceparent` записан валидный `traceparent` с тем же `<32hex>` `trace-id`.
     4. Прогнать `Relay::consumeLocal()` / `FencedConsumer` → внутри обработчика события проверить:
        - `CorrelationContext::traceId()` === исходный `<32hex>` `trace-id`;
        - новый `span-id` (16 hex) **отличается** от `<parent16hex>` (дочерний span!);
        - `$event->traceparent` валиден и несёт тот же `<32hex>`, а `array_key_exists('traceparent', $event->payload) === false`.
     5. После завершения `consumeLocal()` (и в отдельном негативном тесте после исключения в обработчике!) проверить, что исходный `CorrelationContext` полностью восстановлен блоком `finally` (нет утечки `trace_id` в следующее событие!).
   - **Malformed / NULL test:** событие с `traceparent = NULL` и событие с мусорным `traceparent` доставляются штатно, генерируя свежий валидный `trace-id` для обработчика без ошибок.

### Шаг 7. Записать `canonical_metadata_deltas` в `plan/core-ench/evidence/T36.json`
Добавить дельту для барьера `T41`:
```json
{
  "target_barrier": "T41",
  "kind": "outbox_migration_and_integration_schema",
  "reason": "Added 2026_11_30_000900_add_carrier_traceparent.php migration and 14-arg integration.appendevt + lockdelivery traceparent column",
  "commands": [
    "php tools/bin/workspace manifest --write",
    "php tools/bin/workspace check"
  ]
}
```

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без ослабления:**
  - `tools/tests/delivery-fence.sh`, `tools/tests/outbox-transport.sh` (все проверки rollback, идемпотентности, pinned recipients, 5/12/13-аргументного `appendevt`).
  - `docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_kernel --entrypoint bash tools -c 'cd packages/kernel && vendor/bin/phpunit'`, `php tools/bin/test package outbox` (если есть package suite), `tools/tests/db-function-security.php` (из `T02`).
- **Намеренно обновляются:**
  - `tools/tests/outbox-transport.php`: дополняется проверкой 14-аргументного `appendevt`, возврата `traceparent` из `lockdelivery` и безопасной деградации при malformed `traceparent`.
  - Новый тест `tools/tests/carrier-tracing.php`: полный сквозной тест проброса W3C `traceparent` через `OutboxWriter -> Relay -> integration -> FencedConsumer -> EventEnvelopeData + CorrelationContext` с проверкой восстановления в `finally`.

---

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T36` и выполнить:

```bash
# 1. Сквозной тест carrier tracing (из execution.json)
php tools/tests/carrier-tracing.php 2>&1 | tee storage/hybrid/modernization/T36/carrier-tracing.log

# 2. Живой transport-тест на disposable PostgreSQL (из execution.json)
bash tools/tests/outbox-transport.sh 2>&1 | tee storage/hybrid/modernization/T36/outbox-transport.log

# 3. Регрессия delivery-fence и безопасности SECURITY DEFINER (из T02/T18)
bash tools/tests/delivery-fence.sh 2>&1 | tee storage/hybrid/modernization/T36/delivery-fence.log
php tools/tests/db-function-security.php 2>&1 | tee storage/hybrid/modernization/T36/db-function-security.log

# 4. Проверка пакетов kernel и runtime
docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_kernel --entrypoint bash tools -c 'cd packages/kernel && vendor/bin/phpunit' 2>&1 | tee storage/hybrid/modernization/T36/package-kernel.log

# 5. Проверка соблюдения write_scope и квитанции
php tools/bin/plan-check --verify-diff T36 2>&1 | tee storage/hybrid/modernization/T36/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T36 2>&1 | tee storage/hybrid/modernization/T36/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit 0`.
- `carrier-tracing.php` подтверждает сохранение `trace-id`, смену `span-id`, чистоту `payload`, восстановление `CorrelationContext` после исключения и обработку `NULL`/malformed `traceparent`.
- `db-function-security.php` подтверждает, что 14-аргументный `integration.appendevt` и обновлённый `integration.lockdelivery` имеют защищённый `SET search_path = pg_catalog, integration, pg_temp`.

---

## 7. Совместимость и безопасный откат

- **N/N-1 совместимость:**
  - Старые 5-, 12- и 13-аргументные вызовы `integration.appendevt` сохранены и продолжают работать во время rolling-обновления.
  - Колонка `traceparent` nullable в обеих таблицах (`carrier_outbox`, `integration.publications`).
  - Конструктор `EventEnvelopeData` имеет опциональный `?string $traceparent = null` в конце; `payload` не изменяется.
- **Безопасный откат:**
  - Откат кода возвращает `Relay` на 13-аргументный `appendevt` (который сохранён в БД); `traceparent` в `carrier_outbox` / `integration.publications` остаётся nullable и не мешает старому коду. При необходимости миграция откатывается штатным `down()`.

---

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T36.json` (`reviewer_traps_verified[]`) подтвердить каждый пункт:
- [ ] Перед `CREATE FUNCTION integration.lockdelivery(...)` выполнен `DROP FUNCTION IF EXISTS integration.lockdelivery(uuid, text, uuid)` (иначе PostgreSQL падает с `42P13` при добавлении колонки `traceparent` в `RETURNS TABLE`), и `GRANT EXECUTE` выдан всем `<schema>_runtime`.
- [ ] 14-аргументная перегрузка `integration.appendevt` добавлена в `$fns` (`tools/bin/db:798-814`) с сохранением 5-, 12- и 13-аргументных перегрузок для N-1 совместимости.
- [ ] Все новые/обновлённые `SECURITY DEFINER` функции в `tools/bin/db` имеют `SET search_path = pg_catalog, integration, pg_temp` (`db-function-security.php` зелёный).
- [ ] `traceparent` валидируется строгим W3C regex (включая запрет all-zero `trace-id` и `parent-id`), никогда не ломает запись/доставку при `NULL` или malformed значении и **не** используется для авторизации.
- [ ] `traceparent` **не** попадает в `EventEnvelopeData::$payload` и не меняет бизнес-хеши событий.
- [ ] `Relay::runHandler()` генерирует **новый** дочерний 16-hex `span-id` с сохранением `trace-id` и гарантированно восстанавливает прежний `CorrelationContext` в блоке `finally` (в т.ч. при исключении обработчика).
- [ ] `packages/runtime/src/Logging/CorrelationContext.php` и `GEN`-файлы не изменены.
