---
id: T18
slug: delivery-deferrals-and-retry-policy
wave: 5
kind: source
depends_on: [T17]
specs: [S00, S06]
audits: [OUT]
evidence: plan/core-ench/evidence/T18.json
log_dir: storage/hybrid/modernization/T18
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T18: Отдельный `out_of_order_deferrals`, fenced `attempts-1`, `max_attempts=12` и Equal Jitter в `integration.*`

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` транспортная схема `integration` в `tools/bin/db` содержит три системных дефекта политики повторов и out-of-order доставки:

1. **Out-of-order gap сжигает лимит попыток до `dead` (`exhausted`):**
   - `integration.claimdelivery` (`tools/bin/db:481`) инкрементирует `attempts = attempts + 1` при каждом взятии доставки.
   - Когда консьюмер (`packages/outbox/src/FencedConsumer.php:84-87`) получает событие с `aggregate_revision > cursor + 1`, вызывается `integration.releasedelivery` (`tools/bin/db:598-617`), который возвращает строку в `state = 'pending'` с фиксированной задержкой `clock_timestamp() + interval '1 second'` (`tools/bin/db:614`) и **не откатывает `attempts`**.
   - В результате 8 штатных out-of-order перестановок без единой реальной ошибки обработчика переводят валидное событие в `state = 'dead'` (`disposition = 'exhausted'`).
2. **Отсутствие джиттера и риск integer overflow в backoff:**
   - `integration.retrydelivery` (`tools/bin/db:650`) использует детерминированный экспоненциальный backoff `least(3600, (5 * power(2, GREATEST(v_attempts - 1, 0)))::int)` без случайного разброса — при массовом восстановлении консьюмера возникает thundering herd, а отсутствие верхнего ограничения на показатель степени `power(2, ...)` допускает переполнение `int` при больших значениях `attempts`.
3. **Заниженный порог `attempts >= 8` и отсутствие защиты от отрицательных счётчиков:**
   - В `integration.deliveries` (`tools/bin/db:315-327`) отсутствует колонка `out_of_order_deferrals`, отсутствуют `CHECK (attempts >= 0)` и `CHECK (out_of_order_deferrals >= 0)`.
   - Лимит `v_attempts >= 8` жёстко задан в `claimdelivery` (`tools/bin/db:473`), `retrydelivery` (`tools/bin/db:642`), `reclaimdelivery` (`tools/bin/db:708`) и в тесте `tools/tests/delivery-fence.php:257,271`.
   - `integration.replaydelivery` (`tools/bin/db:683-686`) сбрасывает `attempts = 0`, но не сбрасывает `out_of_order_deferrals = 0`.

**Цель задачи:** обновить схему `integration.deliveries` и 5 SQL-функций (`claimdelivery`, `releasedelivery`, `retrydelivery`, `reclaimdelivery`, `replaydelivery`) в `tools/bin/db`, внедрив отдельный счётчик `out_of_order_deferrals`, fenced-откат `attempts = GREATEST(attempts - 1, 0)`, порог `12` попыток и Equal Jitter, а также закрепить инварианты тестами `tools/tests/delivery-fence.php`, `tools/tests/platform-delivery-fence.php` и новым `tools/tests/delivery-retry-policy.php`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T17` завершён со статусом `"done"` в `plan/core-ench/evidence/T17.json`.
- Задача `T02` (Wave 1) уже закалила `SET search_path` в `SECURITY DEFINER` функциях `tools/bin/db` — при правках функций в `T18` обязательно сохранять `SET search_path = pg_catalog, integration, pg_temp`!

### Обязательное чтение
1. `plan/core-ench/specs/S00-execution-contract.md` — §1 (front matter), §2 (формат `plan/core-ench/evidence/T18.json` и `canonical_metadata_deltas`), §3 (`plan-check`), §5 (антипаттерны).
2. `plan/core-ench/specs/S06-delivery-and-intent-leases.md` — §1 (`§1.1` проблемы, `§1.2` DDL `integration.deliveries`, `§1.3` таблица переходов, `§1.4` эталонный SQL Equal Jitter), §5 (чеклист ловушек ревьюера).
3. `plan/core-ench/decisions.md` — решение `D05` (Outbox `FencedConsumer` и `IntentWorker`).
4. Обязательные файлы `read_scope`:
   - `packages/outbox/src/FencedConsumer.php`
   - `packages/outbox/src/Relay.php`

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`)
- `tools/bin/db`
- `tools/tests/delivery-fence.php`
- `tools/tests/platform-delivery-fence.php`
- `packages/outbox/src/FencedConsumer.php`
- `packages/outbox/src/Relay.php`

### Разрешено создавать (`create`)
- `tools/tests/delivery-retry-policy.php`

### Файл квитанции доказательств (`evidence`)
- `plan/core-ench/evidence/T18.json`

### Только для чтения (`read_scope`)
- *(все изменяемые транспортные файлы включены в `modify` выше; `IntentWorker.php` только для справки при необходимости)*

### Не трогать / Out-of-Scope
- **НЕ изменять** `packages/outbox/src/IntentWorker.php` и миграции `carrier_intents` (зона `T04`).
- **НЕ добавлять** `integration.consumer_diagnostics_v1()` (зона `T26`) и `traceparent` в `integration.publications` / `appendevt` / `lockdelivery` / `FencedConsumer` / `Relay` (зона `T36` — в `T18` в `FencedConsumer.php` меняется ТОЛЬКО `MAX_ATTEMPTS = 12`, а в `Relay.php` — ТОЛЬКО Equal Jitter в `failLocked()`!).
- **НЕ изменять** ни один файл из `plan/core-ench/inventory/generated-files.json` и не запускать `workspace manifest --write` в source-волне.

## 4. Пошаговая инструкция реализации

### Шаг 1. Расширить таблицу `integration.deliveries` в `tools/bin/db` (`installIntegration`)
В `tools/bin/db` (блок `CREATE TABLE IF NOT EXISTS integration.deliveries` около `L315-327` и блок `ALTER TABLE` около `L349-371`):
1. Добавить колонку `out_of_order_deferrals integer NOT NULL DEFAULT 0` в `CREATE TABLE IF NOT EXISTS integration.deliveries` и идемпотентный `ALTER TABLE integration.deliveries ADD COLUMN IF NOT EXISTS out_of_order_deferrals integer NOT NULL DEFAULT 0;` для обновления существующих баз.
2. После существующего `DO $do$ ... deliveries_state_chk` добавить два идемпотентных `CHECK`-ограничения:
   - `deliveries_attempts_nonneg_chk`: `CHECK (attempts >= 0)` (перехват `EXCEPTION WHEN duplicate_object THEN NULL;`).
   - `deliveries_deferrals_nonneg_chk`: `CHECK (out_of_order_deferrals >= 0)` (перехват `EXCEPTION WHEN duplicate_object THEN NULL;`).

### Шаг 2. Обновить `integration.claimdelivery` и `integration.reclaimdelivery` до `attempts >= 12`
1. В `integration.claimdelivery(p_key text)` (`tools/bin/db:450-489`):
   - Сохранить `SECURITY DEFINER SET search_path = pg_catalog, integration, pg_temp`.
   - Изменить условие исчерпания попыток (`L473`) с `IF v_attempts >= 8 THEN` на `IF v_attempts >= 12 THEN`.
2. В `integration.reclaimdelivery(p_event_id uuid, p_key text)` (`tools/bin/db:691-721`):
   - Сохранить `SECURITY DEFINER SET search_path = pg_catalog, integration, pg_temp`.
   - Изменить условие исчерпания попыток (`L708`) с `IF v_attempts >= 8 THEN` на `IF v_attempts >= 12 THEN`.

### Шаг 3. Переписать `integration.releasedelivery` с fenced `attempts - 1`, `out_of_order_deferrals + 1` и Equal Jitter
В `tools/bin/db:598-618` привести `integration.releasedelivery(p_event_id uuid, p_key text, p_token uuid)` строго к эталону `S06` §1.4:
1. Оставить проверку роли `IF NOT EXISTS (SELECT 1 FROM integration.consumers WHERE consumer_key = p_key AND role_name = session_user)` → `RAISE EXCEPTION 'releasedelivery denied' USING ERRCODE = '42501'`.
2. Выбрать под `FOR UPDATE`: `SELECT state, lease_token, lease_expires_at, out_of_order_deferrals INTO v_state, v_token, v_expires, v_deferrals`.
3. **Строго ДО любых изменений** проверить lease fence:
   `IF NOT FOUND OR v_state IS DISTINCT FROM 'leased' OR v_token IS DISTINCT FROM p_token OR v_expires <= clock_timestamp() THEN RAISE EXCEPTION 'fence' USING ERRCODE = '40001'; END IF;`
4. Рассчитать новый счётчик и Equal Jitter:
   - `v_next_deferrals := v_deferrals + 1;`
   - `v_base := LEAST(30.0, 1.0 * power(2.0, LEAST(GREATEST(v_next_deferrals - 1, 0), 5)));`
   - `v_delay := (v_base / 2.0) + (pg_catalog.random() * (v_base / 2.0));`
5. Выполнить `UPDATE integration.deliveries`:
   - `state = 'pending'`
   - `disposition = 'out_of_order'`
   - `attempts = GREATEST(attempts - 1, 0)`
   - `out_of_order_deferrals = v_next_deferrals`
   - `available_at = clock_timestamp() + pg_catalog.make_interval(secs => v_delay)`
   - `lease_token = NULL, lease_expires_at = NULL`.

### Шаг 4. Переписать `integration.retrydelivery` на `attempts >= 12` и Equal Jitter
В `tools/bin/db:627-654` привести `integration.retrydelivery(p_event_id uuid, p_key text, p_token uuid)` строго к эталону `S06` §1.4:
1. Сохранить проверку роли (`42501`) и silent `RETURN` при несовпадении `state = 'leased'` / `lease_token = p_token`.
2. Заменить `IF v_attempts >= 8 THEN` на `IF v_attempts >= 12 THEN` (перевод в `state = 'dead'`, `disposition = 'exhausted'`, `last_error = COALESCE(last_error, 'exhausted')`).
3. Для `v_attempts < 12` вычислить Equal Jitter без риска переполнения:
   - `v_base := LEAST(3600.0, 5.0 * power(2.0, LEAST(GREATEST(v_attempts - 1, 0), 10)));`
   - `v_delay := (v_base / 2.0) + (pg_catalog.random() * (v_base / 2.0));`
   - `available_at = clock_timestamp() + pg_catalog.make_interval(secs => v_delay)`.
4. Убедиться, что все вызовы встроенных функций (`random`, `make_interval`, `power`) совместимы с `SET search_path = pg_catalog, integration, pg_temp`.

### Шаг 5. Обновить `integration.replaydelivery`, `FencedConsumer::MAX_ATTEMPTS` и Equal Jitter в `Relay::failLocked()`
1. В `tools/bin/db:675-690`:
   - В `UPDATE integration.deliveries` добавить `out_of_order_deferrals = 0` рядом с `attempts = 0`, чтобы переигрывание dead-события начинало счётчик отложенных out-of-order проверок с нуля.
2. В `packages/outbox/src/FencedConsumer.php:20`:
   - Синхронно обновить `public const MAX_ATTEMPTS = 12;` (инвариант `retentionCoversReplay()` сохраняется: `12 * 3600 = 43 200 <= 1 209 600`).
3. В `packages/outbox/src/Relay.php:320` (`failLocked()`):
   - Заменить детерминированный backoff `min(3600, $base * 2 ** ($attempts - 1))` на Equal Jitter строго по `S06` §1.4: `$base = min(3600, $this->limit('outbox_backoff_base_seconds', 5, 300) * (2 ** min(max($attempts - 1, 0), 10))); $delay = random_int(max(1, intdiv($base, 2)), $base);`. Не трогать `traceparent` в `Relay`/`FencedConsumer` (это зона `T36`).

### Шаг 6. Обновить существующие тесты `delivery-fence.php` и `platform-delivery-fence.php`
1. В `tools/tests/delivery-fence.php`:
   - В блоке проверки исчерпания попыток (`L254-271`) обновить цикл с `8` на `12` попыток (`for ($attempt = 0; $attempt < 12; $attempt++)`), а проверку `$failures === 12 && $deadRow->state === 'dead' && (int) $deadRow->attempts === 12` и текст ассерта привести к 12 попыткам.
   - В блоке out-of-order (`L230-243`) дополнительно убедиться, что после `$gap === 'gap'` у `$gapRow` значения `(int) $gapRow->attempts === 0` и `(int) $gapRow->out_of_order_deferrals === 1`.
2. В `tools/tests/platform-delivery-fence.php`:
   - Добавить проверку совместимости с обновлённым `integration.deliveries`: при `releasedelivery` / `retrydelivery` после отката `Platform` relay сохраняется fence, а `out_of_order_deferrals` остаётся `0` для обычного retry.

### Шаг 7. Создать автономный тест `tools/tests/delivery-retry-policy.php`
Создать `tools/tests/delivery-retry-policy.php`, запускаемый на живой тестовой БД PostgreSQL 16 (аналогично `tools/tests/delivery-fence.php`, с проверкой маркера тестовой БД и под реальными runtime-ролями):
1. **Проверка DDL и CHECK constraints:**
   - Существует колонка `integration.deliveries.out_of_order_deferrals` (`integer NOT NULL DEFAULT 0`).
   - Попытка напрямую вставить/обновить `attempts = -1` или `out_of_order_deferrals = -1` под admin-соединением падает с `SQLSTATE 23514` (`check_violation`).
2. **20+ последовательных out-of-order deferrals не убивают событие:**
   - Опубликовать событие с `aggregate_revision = 2` (без `revision = 1`).
   - Выполнить 20 циклов `claimdelivery` → `releasedelivery` (сдвигая `available_at` в прошлое между итерациями).
   - После каждого шага проверить: `state === 'pending'`, `disposition === 'out_of_order'`, `attempts === 0`, `out_of_order_deferrals === $i`, и задержка `EXTRACT(EPOCH FROM available_at - clock_timestamp())` попадает в интервал `[B/2 - tolerance, B + tolerance]`, где `B = min(30, 2^min($i - 1, 5))` (с допустимым дрейфом часов ~0.25s).
   - После 20 deferrals опубликовать и применить `revision = 1`, затем применить `revision = 2` → успешно `state === 'completed'`.
3. **Fence на `releasedelivery`:**
   - Вызов `releasedelivery` с чужим `lease_token` или при истёкшем `lease_expires_at <= clock_timestamp()` бросает `SQLSTATE 40001` (`fence`), при этом `attempts` и `out_of_order_deferrals` **не изменяются**!
4. **`MAX_ATTEMPTS = 12` и Equal Jitter в `retrydelivery`:**
   - Выполнить 12 циклов `claimdelivery` → `retrydelivery`.
   - На попытках `1..11`: `state === 'pending'`, задержка в `[B/2, B]` где `B = min(3600, 5 * 2^min(attempts - 1, 10))`, `out_of_order_deferrals === 0`.
   - На 12-й попытке: `state === 'dead'`, `disposition === 'exhausted'`, `attempts === 12`.
   - Статистическая проверка джиттера (на серии ≥ 10 вызовов `retrydelivery` с `attempts = 5`, где `B = 80s`, диапазон `[40s, 80s]`): не все задержки идентичны (дисперсия > 0), и 100% значений строго внутри `[40s, 80s]`.
5. **Сброс `out_of_order_deferrals` при `replaydelivery`:**
   - Событие с `out_of_order_deferrals > 0` довести до `dead` (через `quarantine` или 12 ошибок), затем вызвать `replaydelivery` → `state === 'pending'`, `attempts === 0`, `out_of_order_deferrals === 0`.
6. **Отсутствие overflow при больших значениях:**
   - Проверить `claimdelivery`/`reclaimdelivery` при `attempts = 12` → перевод в `dead` без SQL-ошибок.

### Шаг 8. Зафиксировать `canonical_metadata_deltas` для барьера `T25`
В `plan/core-ench/evidence/T18.json` поле `canonical_metadata_deltas` заполнить так:
```json
[
  {
    "target_barrier": "T25",
    "kind": "db_integration_schema_verification",
    "reason": "integration.deliveries gained out_of_order_deferrals and CHECK constraints; integration.* functions updated to max_attempts=12 and Equal Jitter",
    "commands": [
      "bash tools/tests/delivery-fence.sh",
      "php tools/tests/delivery-retry-policy.php"
    ]
  }
]
```
(PHP-константа `FencedConsumer::MAX_ATTEMPTS = 12` и Equal Jitter в `Relay::failLocked()` синхронизируются атомарно в `T18` вместе с SQL в `tools/bin/db`, исключая рассинхронизацию между Wave 5 и Wave 9.)

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без изменений:**
  - Все проверки прав ролей (`42501`), дубликатов, карантина (`unknown-version`), `ackdelivery` fence (`40001`), `IntentWorker` recovery (`tools/tests/intent-worker-recovery.php`), и изоляции `Platform` relay (`tools/tests/platform-delivery-fence.php` существующие 12 проверок).
- **Намеренно обновляются:**
  - `tools/tests/delivery-fence.php:257,271` — цикл и ассерт на `8` попыток намеренно обновляются на `12` попыток в соответствии с `D05` и `S06` §1.3; дополнительно проверяется `attempts === 0` и `out_of_order_deferrals === 1` после `gap`.
  - `tools/tests/platform-delivery-fence.php` — добавляется проверка инвариантов `out_of_order_deferrals` и fence после обновлений `integration.deliveries`.

## 6. Новые проверки и команды верификации

Все живые логи складывать строго в `storage/hybrid/modernization/T18/` (`mkdir -p storage/hybrid/modernization/T18`).

```bash
mkdir -p storage/hybrid/modernization/T18

# 1. Основной delivery fence (включая platform-delivery-fence и 12 попыток)
bash tools/tests/delivery-fence.sh \
  2>&1 | tee storage/hybrid/modernization/T18/delivery-fence.log

# 2. Новая проверка политики deferrals, Equal Jitter и max_attempts=12
php tools/tests/delivery-retry-policy.php \
  2>&1 | tee storage/hybrid/modernization/T18/delivery-retry-policy.log

# 3. Контроль SECURITY DEFINER search_path после правки функций в tools/bin/db
php tools/tests/db-function-security.php \
  2>&1 | tee storage/hybrid/modernization/T18/db-function-security.log

# 4. Валидация границ write_scope и квитанции
php tools/bin/plan-check --verify-diff T18 \
  2>&1 | tee storage/hybrid/modernization/T18/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T18 \
  2>&1 | tee storage/hybrid/modernization/T18/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все 5 команд завершаются с `exit_code === 0`.
- В `delivery-fence.log` отсутствуют строки `FAIL`, подтверждены `12` попыток и прохождение `platform-fence`.
- В `delivery-retry-policy.log` подтверждены: `20` последовательных deferrals с `attempts = 0`, fence `40001`, Equal Jitter в интервалах `[B/2, B]` для `releasedelivery` и `retrydelivery`, `dead` на 12-й попытке, сброс `out_of_order_deferrals = 0` на `replaydelivery`, `23514` на отрицательные значения.
- В `db-function-security.log` подтверждено, что все `SECURITY DEFINER` функции `integration.*` сохранили `pg_temp` в `search_path`.

## 7. Совместимость и безопасный откат

- **Прямая и обратная совместимость БД:**
  - `ADD COLUMN IF NOT EXISTS out_of_order_deferrals integer NOT NULL DEFAULT 0` в PostgreSQL 16 выполняется мгновенно (metadata-only `DEFAULT 0`, без перезаписи таблицы).
  - Сигнатуры всех 5 функций `integration.*` не изменяются — существующие N-1 консьюмеры (`FencedConsumer`, `Relay`) продолжают работать без рестарта и без ошибок сигнатур.
  - Инвариант `FencedConsumer::retentionCoversReplay()`: `12 * 3600 = 43 200 <= 1 209 600` (14 суток), запас почти 28x.
- **Безопасный откат:**
  - Откат кода сводится к `git revert` коммита `T18` и повторному прогону `php tools/bin/db init` / установки функций `integration.*` прежней версии; колонку `out_of_order_deferrals` удалять не требуется (неиспользуемая колонка с `DEFAULT 0` полностью совместима со старым кодом).

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T18.json` заполнить `reviewer_traps_verified` по каждому пункту:

1. **Fence раньше мутации в `releasedelivery`:** откат `attempts = GREATEST(attempts - 1, 0)` и инкремент `out_of_order_deferrals = out_of_order_deferrals + 1` выполняются строго ПОСЛЕ проверки `v_state = 'leased'`, `v_token = p_token`, `v_expires > clock_timestamp()` (просроченный/чужой токен бросает `40001` и не меняет счётчики).
2. **Единый лимит `12` во всех SQL-точках:** порог `>= 12` синхронно обновлён в `claimdelivery`, `retrydelivery` и `reclaimdelivery`, а в `tools/bin/db` не осталось старого `v_attempts >= 8`.
3. **Защита от переполнения степени и корректный Equal Jitter:** в `releasedelivery` используется `LEAST(30.0, 1.0 * power(2.0, LEAST(GREATEST(v_next_deferrals - 1, 0), 5)))`, в `retrydelivery` — `LEAST(3600.0, 5.0 * power(2.0, LEAST(GREATEST(v_attempts - 1, 0), 10)))`, задержка строго `[B/2, B]` через `pg_catalog.random()`.
4. **Сохранение `SECURITY DEFINER` hardening из `T02`:** все изменённые функции `integration.*` имеют `SET search_path = pg_catalog, integration, pg_temp` и проходят `php tools/tests/db-function-security.php`.
5. **Сброс `out_of_order_deferrals` в `replaydelivery`:** при переигрывании dead-доставки сбрасываются и `attempts = 0`, и `out_of_order_deferrals = 0`.
6. **Атомарная синхронизация PHP и SQL + чистота `write_scope`:** `FencedConsumer::MAX_ATTEMPTS === 12` совпадает с SQL-порогом `12`, `Relay::failLocked()` использует Equal Jitter (без правки `traceparent`, который относится к `T36`), `plan-check --verify-diff T18` вернул `0`.
