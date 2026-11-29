# S06: Outbox Delivery Deferrals, Equal Jitter, Intent Leases, Consumer Readiness и W3C Trace Propagation

> **Применяется к задачам:** `T04` (IntentWorker leases), `T18` (deferrals, `max_attempts=12`, Equal Jitter), `T26` (consumer diagnostics & `/ready`), `T36` (carrier `traceparent`)
> **Закрытое решение:** `D05` (`plan/core-ench/decisions.md`), `S03` §4 (`plan/core-ench/specs/S03-deadlines-and-tracing.md`)
> **Реальные исходники (`6503d7ba6`):**
> - `tools/bin/db:279-830` (`installIntegration`, `integration.deliveries`, `claimdelivery:450`, `lockdelivery:490`, `ackdelivery:542-597`, `releasedelivery:598`, `retrydelivery:619-654`, `quarantine:655`, `replaydelivery:675`, `reclaimdelivery:691`)
> - `packages/outbox/src/FencedConsumer.php:18-151`
> - `packages/outbox/src/IntentWorker.php:16-51`
> - `packages/outbox/src/Relay.php:29-338`
> - `packages/outbox/src/OutboxWriter.php:17-71`
> - `packages/outbox/database/migrations/2026_10_10_100200_delivery_fence_carriers.php:11-56`
> - `packages/kernel/src/Events/EventEnvelopeData.php:11-36`
> - `packages/runtime/src/Http/ReadinessController.php:18-59`
> - `packages/runtime/src/Observability/CarrierMetrics.php:14-53`
> - `packages/runtime/src/Logging/CorrelationContext.php:10-43`
> - `packages/runtime/tests/ReadinessTest.php:16-251`
> - `packages/runtime/tests/CarrierFixtureConnection.php:17-76`
> - `tools/tests/delivery-fence.php:1-333`

---

## 1. Деферралы (`out_of_order_deferrals`), `MAX_ATTEMPTS = 12` и Equal Jitter (`T18`)

### 1.1. Проблемы снимка `6503d7ba6`
1. `integration.claimdelivery` (`tools/bin/db:481`) увеличивает `attempts = attempts + 1`, а при out-of-order gap (`FencedConsumer.php:84-87`) `integration.releasedelivery` (`tools/bin/db:613-616`) возвращает доставку в `pending` с фиксированным `+ interval '1 second'` и **НЕ откатывает `attempts`**. В результате 8 обычных out-of-order проверок убивают валидное событие в `state = 'dead'` (`exhausted`)!
2. `integration.retrydelivery` (`tools/bin/db:650`) использует детерминированный backoff без джиттера (`5 * power(2, attempts - 1)`), что создаёт thundering herd при восстановлении консьюмера.
3. Лимит `attempts >= 8` захардкожен в 4 местах: `FencedConsumer::MAX_ATTEMPTS` (`L20`), `claimdelivery` (`L473`), `retrydelivery` (`L642`), `reclaimdelivery` (`L708`), плюс `Relay::failLocked()` (`L319`) и тесты `delivery-fence.php:257,271` / `platform-delivery-fence.php`.

### 1.2. Изменения схемы `integration.deliveries` (`tools/bin/db`)

В `installIntegration()` (`tools/bin/db:315-371`):
```sql
ALTER TABLE integration.deliveries
    ADD COLUMN IF NOT EXISTS out_of_order_deferrals integer NOT NULL DEFAULT 0;

DO $do$ BEGIN
    ALTER TABLE integration.deliveries
        ADD CONSTRAINT deliveries_attempts_nonneg_chk CHECK (attempts >= 0);
EXCEPTION WHEN duplicate_object THEN NULL;
END $do$;

DO $do$ BEGIN
    ALTER TABLE integration.deliveries
        ADD CONSTRAINT deliveries_deferrals_nonneg_chk CHECK (out_of_order_deferrals >= 0);
EXCEPTION WHEN duplicate_object THEN NULL;
END $do$;
```

### 1.3. Таблица переходов `attempts` и `out_of_order_deferrals`

| Операция | Предусловие (Fence) | Изменение `state` | Изменение `attempts` | Изменение `out_of_order_deferrals` | `available_at` / `disposition` |
|---|---|---|---|---|---|
| `claimdelivery(p_key)` | `state='pending' AND available_at <= clock_timestamp()` OR `(state='leased' AND lease_expires_at <= clock_timestamp())` | Если `attempts >= 12` → `'dead'`; иначе → `'leased'` | Если `< 12` → `attempts + 1`; если `>= 12` → без изменений | Без изменений | `lease_expires_at = clock_timestamp() + interval '30 seconds'` (или `disposition = 'exhausted'`) |
| `reclaimdelivery(p_event_id, p_key)` | `state='leased' AND lease_expires_at <= clock_timestamp()` | Если `attempts >= 12` → `'dead'`; иначе остаётся `'leased'` | Если `< 12` → `attempts + 1` | Без изменений | Новый `lease_token`, `lease_expires_at = +30s` (или `disposition = 'exhausted'`) |
| `releasedelivery(p_event_id, p_key, p_token)` | `state='leased' AND lease_token = p_token AND lease_expires_at > clock_timestamp()` (иначе `RAISE EXCEPTION 'fence' USING ERRCODE = '40001'`) | `'pending'` | `GREATEST(attempts - 1, 0)` | `out_of_order_deferrals + 1` | `disposition = 'out_of_order'`, Equal Jitter `[B/2, B]` где `B = min(30, 1 * 2^min(new_deferrals - 1, 5))` |
| `retrydelivery(p_event_id, p_key, p_token)` | `state='leased' AND lease_token = p_token` (иначе silent `RETURN`) | Если `attempts >= 12` → `'dead'`; иначе → `'pending'` | Без изменений (инкремент уже сделан в `claimdelivery`/`reclaimdelivery`) | Без изменений | Если `< 12`: Equal Jitter `[B/2, B]` где `B = min(3600, 5 * 2^min(GREATEST(attempts - 1, 0), 10))`; если `>= 12`: `disposition = 'exhausted'` |
| `ackdelivery(..., p_disposition)` | `state='leased' AND lease_token = p_token AND lease_expires_at > clock_timestamp()` | `'completed'` | Без изменений | Без изменений | `disposition = p_disposition`, `lease_token = NULL`, `lease_expires_at = NULL` |
| `quarantine(p_event_id, p_key, p_token)` | `state='leased' AND lease_token = p_token AND lease_expires_at > clock_timestamp()` | `'dead'` | Без изменений | Без изменений | `disposition = 'unknown_version'`, `last_error = 'unknown-version'` |
| `replaydelivery(p_event_id, p_key)` | `state='dead'` | `'pending'` | `0` | `0` | `available_at = clock_timestamp()`, `last_error = NULL`, `disposition = NULL` |

> **Проверка инварианта `FencedConsumer::retentionCoversReplay()` (`FencedConsumer.php:33-36`):**
> `MAX_ATTEMPTS = 12`, `BACKOFF_CAP_SECONDS = 3600`, `RETENTION_SECONDS = 14 * 24 * 3600 = 1_209_600`.
> `12 * 3600 = 43_200 <= 1_209_600` → инвариант сохраняется с большим запасом!

### 1.4. Точный PostgreSQL SQL для Equal Jitter

#### `integration.releasedelivery(p_event_id uuid, p_key text, p_token uuid)`
```sql
CREATE OR REPLACE FUNCTION integration.releasedelivery(p_event_id uuid, p_key text, p_token uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, integration, pg_temp AS $body$
DECLARE
    v_state text;
    v_token uuid;
    v_expires timestamptz;
    v_deferrals integer;
    v_next_deferrals integer;
    v_base double precision;
    v_delay double precision;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM integration.consumers WHERE consumer_key = p_key AND role_name = session_user) THEN
        RAISE EXCEPTION 'releasedelivery denied' USING ERRCODE = '42501';
    END IF;
    SELECT state, lease_token, lease_expires_at, out_of_order_deferrals
    INTO v_state, v_token, v_expires, v_deferrals
    FROM integration.deliveries
    WHERE event_id = p_event_id AND consumer_key = p_key
    FOR UPDATE;
    IF NOT FOUND OR v_state IS DISTINCT FROM 'leased' OR v_token IS DISTINCT FROM p_token OR v_expires <= clock_timestamp() THEN
        RAISE EXCEPTION 'fence' USING ERRCODE = '40001';
    END IF;
    v_next_deferrals := v_deferrals + 1;
    -- Equal Jitter: B = min(30, 1 * 2^min(out_of_order_deferrals - 1, 5)), delay in [B/2, B]
    v_base := LEAST(30.0, 1.0 * power(2.0, LEAST(GREATEST(v_next_deferrals - 1, 0), 5)));
    v_delay := (v_base / 2.0) + (pg_catalog.random() * (v_base / 2.0));
    UPDATE integration.deliveries
    SET state = 'pending',
        disposition = 'out_of_order',
        attempts = GREATEST(attempts - 1, 0),
        out_of_order_deferrals = v_next_deferrals,
        available_at = clock_timestamp() + pg_catalog.make_interval(secs => v_delay),
        lease_token = NULL,
        lease_expires_at = NULL
    WHERE event_id = p_event_id AND consumer_key = p_key;
END;
$body$;
```

Таблица границ задержки `releasedelivery`:
- 1-й deferral: `B = 1s` → `[0.5s, 1.0s]`
- 2-й deferral: `B = 2s` → `[1.0s, 2.0s]`
- 3-й deferral: `B = 4s` → `[2.0s, 4.0s]`
- 4-й deferral: `B = 8s` → `[4.0s, 8.0s]`
- 5-й deferral: `B = 16s` → `[8.0s, 16.0s]`
- 6+-й deferral: `B = 30s` → `[15.0s, 30.0s]`

#### `integration.retrydelivery(p_event_id uuid, p_key text, p_token uuid)`
```sql
CREATE OR REPLACE FUNCTION integration.retrydelivery(p_event_id uuid, p_key text, p_token uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, integration, pg_temp AS $body$
DECLARE
    v_state text;
    v_token uuid;
    v_attempts integer;
    v_base double precision;
    v_delay double precision;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM integration.consumers WHERE consumer_key = p_key AND role_name = session_user) THEN
        RAISE EXCEPTION 'retrydelivery denied' USING ERRCODE = '42501';
    END IF;
    SELECT state, lease_token, attempts INTO v_state, v_token, v_attempts
    FROM integration.deliveries WHERE event_id = p_event_id AND consumer_key = p_key FOR UPDATE;
    IF NOT FOUND OR v_state IS DISTINCT FROM 'leased' OR v_token IS DISTINCT FROM p_token THEN
        RETURN;
    END IF;
    IF v_attempts >= 12 THEN
        UPDATE integration.deliveries
        SET state = 'dead', last_error = COALESCE(last_error, 'exhausted'), disposition = 'exhausted',
            lease_token = NULL, lease_expires_at = NULL
        WHERE event_id = p_event_id AND consumer_key = p_key;
        RETURN;
    END IF;
    -- Equal Jitter: B = min(3600, 5 * 2^min(GREATEST(attempts - 1, 0), 10)), delay in [B/2, B]
    v_base := LEAST(3600.0, 5.0 * power(2.0, LEAST(GREATEST(v_attempts - 1, 0), 10)));
    v_delay := (v_base / 2.0) + (pg_catalog.random() * (v_base / 2.0));
    UPDATE integration.deliveries
    SET state = 'pending',
        available_at = clock_timestamp() + pg_catalog.make_interval(secs => v_delay),
        lease_token = NULL,
        lease_expires_at = NULL
    WHERE event_id = p_event_id AND consumer_key = p_key;
END;
$body$;
```

#### Синхронное обновление в `claimdelivery`, `reclaimdelivery`, `FencedConsumer` и `Relay::failLocked`
- `claimdelivery` (`L473`): `IF v_attempts >= 12 THEN ...`
- `reclaimdelivery` (`L708`): `IF v_attempts >= 12 THEN ...`
- `replaydelivery` (`L684`): добавить `out_of_order_deferrals = 0`.
- `FencedConsumer::MAX_ATTEMPTS = 12;` (`FencedConsumer.php:20`).
- `Relay::failLocked()` (`Relay.php:319-324`):
  ```php
  $attempts = $row->attempts + 1;
  $dead = $attempts >= $this->limit('outbox_max_attempts', 12, 20);
  $baseSeconds = $this->limit('outbox_backoff_base_seconds', 5, 300);
  $cap = min(3600, $baseSeconds * (2 ** min(max($attempts - 1, 0), 10)));
  $half = max(1, intdiv($cap, 2));
  $backoff = random_int($half, max($half, $cap));
  ```

---

## 2. Fenced Leases и Crash-Recovery для `IntentWorker` (`T04`)

### 2.1. Проблемы снимка `6503d7ba6` (`IntentWorker.php:25-50`)
1. Воркер берёт до 20 строк в `state = 'submitting'` за одну транзакцию без lease и без `claim_token`.
2. При падении процесса (`SIGKILL`/OOM) между `submitting` и `confirmed` строка **навсегда зависает в `submitting`** (нет таймера истечения).
3. При медленном внешнем вызове (или после recovery) нет fenced `WHERE id = ? AND claim_token = ?` — запоздавший воркер может перезаписать `state = 'confirmed'` поверх уже переведённого состояния!

### 2.2. Миграция: `2026_11_30_000200_add_intent_claim_leases.php`

Путь: `packages/outbox/database/migrations/2026_11_30_000200_add_intent_claim_leases.php`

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
        Schema::table('carrier_intents', function (Blueprint $table): void {
            $table->uuid('claim_token')->nullable();
            $table->timestampTz('submitting_lease_until')->nullable();
            $table->timestampTz('updated_at')->useCurrent();
            $table->integer('attempt_count')->default(0);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE carrier_intents
                ADD CONSTRAINT carrier_intents_attempt_count_chk CHECK (attempt_count >= 0)
        SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX carrier_intents_pending_idx
                ON carrier_intents (created_at, id)
                WHERE state = 'pending'
        SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX carrier_intents_submitting_lease_idx
                ON carrier_intents (submitting_lease_until, id)
                WHERE state = 'submitting'
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS carrier_intents_submitting_lease_idx');
        DB::statement('DROP INDEX IF EXISTS carrier_intents_pending_idx');
        DB::statement('ALTER TABLE carrier_intents DROP CONSTRAINT IF EXISTS carrier_intents_attempt_count_chk');

        Schema::table('carrier_intents', function (Blueprint $table): void {
            $table->dropColumn(['claim_token', 'submitting_lease_until', 'updated_at', 'attempt_count']);
        });
    }
};
```

### 2.3. Эталонная реализация `packages/outbox/src/IntentWorker.php`

Ключевые правила (`D05`):
- **Bounded claim по умолчанию `1`** (`$limit = 1`, настраиваемый в параметре `run(callable $external, int $limit = 1, int $leaseSeconds = 60)` — не оставлять 19 чужих строк в `submitting` при падении 1-го внешнего вызова!).
- **Recovery просроченных `submitting` → `uncertain` (НИКОГДА не слепой возврат в `pending`!):** истечение lease НЕ доказывает, что внешний вызов не дошёл до получателя; перевод в `uncertain` передаёт строку в явный reconcile по `idempotency_key`.
- **Fenced completion:** финализация (`confirmed` или `uncertain`) выполняется строго `WHERE id = ?::uuid AND state = 'submitting' AND claim_token = ?::uuid RETURNING id::text AS id`. Если за время внешнего вызова lease истёк и recovery уже перевёл строку в `uncertain` (обнулив `claim_token`), запоздавший воркер обновит `0` строк и **не затрёт** `uncertain`!

```php
<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Runs saved intents outside the delivery transaction with fenced claim_token leases.
 * Expired submitting leases recover to `uncertain` (never blindly re-run as `pending`).
 *
 * @phpstan-type Query Closure(string, list<mixed>): list<object>
 * @phpstan-type Transaction Closure(callable(): mixed): mixed
 */
final readonly class IntentWorker
{
    public const int DEFAULT_LIMIT = 1;

    public const int DEFAULT_LEASE_SECONDS = 60;

    /**
     * @param  Query  $query
     * @param  Transaction  $transaction
     */
    public function __construct(private Closure $query, private Closure $transaction) {}

    /**
     * Переводит просроченные `submitting` (submitting_lease_until <= clock_timestamp()) в `uncertain`
     * с обнулением claim_token и submitting_lease_until. Возвращает число переведённых строк.
     */
    public function recoverExpired(int $limit = 100): int
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Intent recovery limit must be positive.');
        }

        /** @var list<object> $recovered */
        $recovered = ($this->transaction)(function () use ($limit): array {
            return ($this->query)(
                <<<'SQL'
                WITH expired AS (
                    SELECT id
                    FROM carrier_intents
                    WHERE state = 'submitting'
                      AND (submitting_lease_until IS NULL OR submitting_lease_until <= clock_timestamp())
                    ORDER BY submitting_lease_until NULLS FIRST, id
                    FOR UPDATE SKIP LOCKED
                    LIMIT ?
                )
                UPDATE carrier_intents AS ci
                SET state = 'uncertain',
                    claim_token = NULL,
                    submitting_lease_until = NULL,
                    updated_at = clock_timestamp()
                FROM expired
                WHERE ci.id = expired.id
                  AND ci.state = 'submitting'
                RETURNING ci.id::text AS id
                SQL,
                [$limit],
            );
        });

        return count($recovered);
    }

    /**
     * @param  callable(object): void  $external
     */
    public function run(
        callable $external,
        int $limit = self::DEFAULT_LIMIT,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
    ): int {
        if ($limit < 1 || $leaseSeconds < 1) {
            throw new InvalidArgumentException('IntentWorker limit and leaseSeconds must be positive.');
        }

        // Сначала безопасно переводим зависшие/просроченные submitting в uncertain.
        $this->recoverExpired();

        /** @var list<object> $claimed */
        $claimed = ($this->transaction)(function () use ($limit, $leaseSeconds): array {
            return ($this->query)(
                <<<'SQL'
                WITH picked AS (
                    SELECT id
                    FROM carrier_intents
                    WHERE state = 'pending'
                    ORDER BY created_at, id
                    FOR UPDATE SKIP LOCKED
                    LIMIT ?
                )
                UPDATE carrier_intents AS ci
                SET state = 'submitting',
                    claim_token = gen_random_uuid(),
                    submitting_lease_until = clock_timestamp() + make_interval(secs => ?),
                    attempt_count = attempt_count + 1,
                    updated_at = clock_timestamp()
                FROM picked
                WHERE ci.id = picked.id
                  AND ci.state = 'pending'
                RETURNING
                    ci.id::text AS id,
                    ci.event_id::text AS event_id,
                    ci.consumer_key,
                    ci.kind,
                    ci.idempotency_key,
                    ci.claim_token::text AS claim_token,
                    ci.attempt_count
                SQL,
                [$limit, $leaseSeconds],
            );
        });

        $done = 0;
        foreach ($claimed as $row) {
            try {
                $external($row);
                $updated = ($this->query)(
                    <<<'SQL'
                    UPDATE carrier_intents
                    SET state = 'confirmed',
                        claim_token = NULL,
                        submitting_lease_until = NULL,
                        updated_at = clock_timestamp()
                    WHERE id = ?::uuid
                      AND state = 'submitting'
                      AND claim_token = ?::uuid
                      AND submitting_lease_until > clock_timestamp()
                    RETURNING id::text AS id
                    SQL,
                    [$row->id, $row->claim_token],
                );
                if ($updated !== []) {
                    $done++;
                }
            } catch (Throwable) {
                ($this->query)(
                    <<<'SQL'
                    UPDATE carrier_intents
                    SET state = 'uncertain',
                        claim_token = NULL,
                        submitting_lease_until = NULL,
                        updated_at = clock_timestamp()
                    WHERE id = ?::uuid
                      AND state = 'submitting'
                      AND claim_token = ?::uuid
                    SQL,
                    [$row->id, $row->claim_token],
                );
            }
        }

        return $done;
    }
}
```

> **Обратите внимание на условие `AND submitting_lease_until > clock_timestamp()` при переходе в `confirmed`:** если внешний вызов занял больше `leaseSeconds`, даже до запуска `recoverExpired()` воркер **не подтвердит** просроченный lease — строка будет корректно переведена в `uncertain` при следующем `recoverExpired()` для явной сверки с внешней системой!

---

## 3. Узкая диагностика консьюмера `integration.consumer_diagnostics_v1()` и `/ready` (`T26`)

### 3.1. SQL-функция `integration.consumer_diagnostics_v1()` (`tools/bin/db`)

Добавляется в `installIntegration()` (`tools/bin/db`), владелец `integration_owner`, права `GRANT EXECUTE` всем `<schema>_runtime` (добавить `'consumer_diagnostics_v1()'` в `$fns` на `tools/bin/db:798-814`, в allowlist `matrix()` на `L1670`, и в `architecture/manifests/data-ownership.json` с `owner_service = "integration"`!).

Функция возвращает **только агрегатные счётчики и возраст** для консьюмеров текущего `session_user` — **никогда** не отдаёт `payload`, `event_id`, `last_error` или чужие сервисы!

```sql
CREATE OR REPLACE FUNCTION integration.consumer_diagnostics_v1()
RETURNS TABLE (
    pending_ready bigint,
    pending_out_of_order bigint,
    leased bigint,
    dead_exhausted bigint,
    dead_quarantined bigint,
    oldest_pending_age_seconds bigint
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, integration, pg_temp
AS $body$
BEGIN
    IF session_user !~ '^[a-z0-9_]+_runtime$' THEN
        RAISE EXCEPTION 'consumer_diagnostics_v1 denied' USING ERRCODE = '42501';
    END IF;

    RETURN QUERY
    SELECT
        pg_catalog.count(*) FILTER (
            WHERE d.state = 'pending'
              AND COALESCE(d.disposition, '') <> 'out_of_order'
        )::bigint AS pending_ready,
        pg_catalog.count(*) FILTER (
            WHERE d.state = 'pending'
              AND d.disposition = 'out_of_order'
        )::bigint AS pending_out_of_order,
        pg_catalog.count(*) FILTER (
            WHERE d.state = 'leased'
        )::bigint AS leased,
        pg_catalog.count(*) FILTER (
            WHERE d.state = 'dead'
              AND COALESCE(d.disposition, 'exhausted') = 'exhausted'
        )::bigint AS dead_exhausted,
        pg_catalog.count(*) FILTER (
            WHERE d.state = 'dead'
              AND d.disposition IN ('unknown_version', 'quarantined')
        )::bigint AS dead_quarantined,
        COALESCE(
            pg_catalog.floor(
                EXTRACT(
                    EPOCH FROM pg_catalog.clock_timestamp() - pg_catalog.min(d.available_at) FILTER (
                        WHERE d.state = 'pending'
                          AND d.available_at <= pg_catalog.clock_timestamp()
                          AND COALESCE(d.disposition, '') <> 'out_of_order'
                    )
                )
            ),
            0
        )::bigint AS oldest_pending_age_seconds
    FROM integration.consumers AS c
    LEFT JOIN integration.deliveries AS d ON d.consumer_key = c.consumer_key
    WHERE c.role_name = session_user;
END;
$body$;
```

### 3.2. Контракт `CarrierMetrics::consumerDeliveries()` и `ReadinessController`

В `packages/runtime/src/Observability/CarrierMetrics.php`:
```php
/**
 * @return array{
 *     pending_ready: int,
 *     pending_out_of_order: int,
 *     leased: int,
 *     dead_exhausted: int,
 *     dead_quarantined: int,
 *     oldest_pending_age_seconds: int
 * }|null
 */
public function consumerDeliveries(): ?array
{
    try {
        $row = $this->db->connection()->selectOne(
            'SELECT pending_ready, pending_out_of_order, leased, dead_exhausted, dead_quarantined, oldest_pending_age_seconds FROM integration.consumer_diagnostics_v1()'
        );
    } catch (QueryException $error) {
        $state = (string) ($error->errorInfo[0] ?? '');
        // 42883/3F000: интеграционная схема не развёрнута (модульные/SQLite тесты); 42501 НИКОГДА не глотается.
        if (in_array($state, ['42883', '3F000'], true)) {
            return null;
        }
        throw $error;
    }

    if ($row === null) {
        return null;
    }

    return [
        'pending_ready' => (int) $row->pending_ready,
        'pending_out_of_order' => (int) $row->pending_out_of_order,
        'leased' => (int) $row->leased,
        'dead_exhausted' => (int) $row->dead_exhausted,
        'dead_quarantined' => (int) $row->dead_quarantined,
        'oldest_pending_age_seconds' => max(0, (int) $row->oldest_pending_age_seconds),
    ];
}
```

В `packages/runtime/src/Http/ReadinessController.php`:
- Producer-сигналы **`outbox_age`** и **`outbox_dead`** сохраняются **без изменения имён и семантики** (обратная совместимость с `ReadinessTest.php` и ops-мониторингом!).
- Когда `consumerDeliveries()` возвращает не-`null`, добавляются отдельные consumer-сигналы:
  - `consumer_lag`: `status = oldest_pending_age_seconds > $consumerMaxAge ? 'fail' : 'ok'` (default `runtime.readiness.consumer_max_age_seconds = 300`).
  - `consumer_dead`: `status = dead_exhausted > $consumerDeadMax ? 'fail' : 'ok'` (default `runtime.readiness.consumer_dead_max = 0`).
  - `consumer_quarantined`: `status = 'ok'` (или `fail` только если явно задан строгий порог `consumer_quarantined_max`, default `null`/отдельно от `dead_exhausted`, чтобы poison/unknown-version карантин **не** смешивался с `exhausted` dead letters!).
  - `consumer_gap`: `['status' => 'ok', 'count' => $consumer['pending_out_of_order']]` — временный out-of-order gap **никогда** не валит `/ready` в `503` (иначе временная перестановка событий на шине выведет сервис из балансировщика и усугубит отставание!).
- `CarrierFixtureConnection.php` обновляется методом `withConsumerDeliveries(...)`, возвращая `null` по умолчанию (чтобы все существующие тесты в `ReadinessTest.php` оставались 100% зелёными, а новые тесты покрывали `consumer_lag`, `consumer_dead`, `consumer_quarantined`, `consumer_gap` и `42501` fail-closed!).

---

## 4. Проброс W3C `traceparent` через Outbox и `integration` (`T36`)

См. формат W3C в `S03` §4. Точные изменения по шине E1:

1. **Миграция `packages/outbox/database/migrations/2026_11_30_000900_add_carrier_traceparent.php`:**
   - Добавляет `traceparent varchar(55) NULL` в `carrier_outbox` с `CHECK (traceparent IS NULL OR traceparent ~ '^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$')`.
2. **`tools/bin/db` (`installIntegration`):**
   - `ALTER TABLE integration.publications ADD COLUMN IF NOT EXISTS traceparent varchar(55);`
   - Новая перегрузка `integration.appendevt(..., p_explicit_platform boolean, p_traceparent text DEFAULT NULL)` (или добавление `p_traceparent text DEFAULT NULL` к 13-аргументной сигнатуре — **осторожно**: в PostgreSQL `CREATE OR REPLACE FUNCTION` не может менять число параметров; нужно сохранить 13-аргументную обёртку для N-1 совместимости и добавить 14-аргументную перегрузку + `GRANT EXECUTE` + обновить `Relay::APPEND_SQL`!).
   - `integration.lockdelivery` дополняется возвращаемой колонкой `traceparent text` (из `v_publication.traceparent`).
3. **`EventEnvelopeData.php`:** опциональный параметр `public ?string $traceparent = null` в конце конструктора (не входит в `payload`!).
4. **`OutboxWriter.php`:** при вставке в `carrier_outbox` читает текущий валидный `traceparent` из `CorrelationContext` (если контекст зарегистрирован и валиден) и записывает в колонку `traceparent`.
5. **`Relay.php` и `FencedConsumer.php`:**
   - `Relay::appendIntegration()` передаёт `$field($row, 'traceparent')` в 14-аргументный `integration.appendevt`.
   - `Relay::runHandler()` сохраняет предыдущий `CorrelationContext`, вызывает `$correlation->adopt(incomingCorrelationId: null, traceparent: $row->traceparent)` (сохраняя `trace-id`, генерируя дочерний `span-id`), передаёт `traceparent` в `EventEnvelopeData`, и в блоке `finally` восстанавливает прежний `CorrelationContext`.

---

## 5. Чеклист ловушек ревьюера

- [ ] `releasedelivery` откатывает `attempts = GREATEST(attempts - 1, 0)` и инкрементирует `out_of_order_deferrals` **только после** проверки lease fence (`state = 'leased'`, `lease_token`, `lease_expires_at > clock_timestamp()`).
- [ ] `MAX_ATTEMPTS = 12` синхронно обновлён во всех 5 местах (`FencedConsumer`, `claimdelivery`, `retrydelivery`, `reclaimdelivery`, `Relay::failLocked`) и в обоих тестах (`delivery-fence.php`, `platform-delivery-fence.php`).
- [ ] Формулы Equal Jitter в `retrydelivery` и `releasedelivery` используют `LEAST(..., power(2.0, LEAST(..., cap_exp)))` — нет integer overflow при больших счётчиках и задержка строго в `[B/2, B]`.
- [ ] `IntentWorker` по умолчанию берёт **1** строку (`DEFAULT_LIMIT = 1`), выставляет `claim_token` и `submitting_lease_until`, и при просрочке переводит в **`uncertain`** (НИКОГДА не в `pending`!).
- [ ] `IntentWorker` подтверждает завершение только при совпадении `id`, `state = 'submitting'`, `claim_token` и `submitting_lease_until > clock_timestamp()`.
- [ ] `integration.consumer_diagnostics_v1()` фильтрует строго по `c.role_name = session_user`, не возвращает `payload`/`event_id`/`last_error`, добавлена в `data-ownership.json`, `$fns` и `matrix()` allowlist.
- [ ] `out_of_order` (`gap`) и `quarantined` отделены от `dead_exhausted` в `/ready`; `out_of_order` не возвращает `503`.
- [ ] `traceparent` валидируется regex, никогда не вызывает отказ доставки при `NULL`/malformed значении и восстанавливает `CorrelationContext` в `finally`.
