---
id: T04
slug: intent-worker-crash-recovery
wave: 1
kind: source
depends_on: [T01]
specs: [S00, S06]
audits: [OUT]
evidence: plan/core-ench/evidence/T04.json
log_dir: storage/hybrid/modernization/T04
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T04: Fenced `claim_token`, lease и crash-recovery для `IntentWorker` (`carrier_intents`)

## 1. Цель и наблюдаемый дефект

В базовом снимке `6503d7ba675645364dd5475f927e4c42a0a94125` реализация `packages/outbox/src/IntentWorker.php:16-51` и таблица `carrier_intents` (`packages/outbox/database/migrations/2026_10_10_100200_delivery_fence_carriers.php:40-50`) содержат три критических дефекта надёжности:

1. **Неограниченный по риску batch-claim без lease (`IntentWorker.php:29-34`):** воркер переводит сразу до `20` строк из `state = 'pending'` в `state = 'submitting'` в одной транзакции без `claim_token` и без `submitting_lease_until`. Если процесс падает (`SIGKILL` / OOM) на 1-м внешнем вызове, остальные 19 строк остаются **навсегда зависшими в `submitting`**.
2. **Отсутствие crash-recovery (`IntentWorker.php:25-50`):** нет механизма перевода просроченных `submitting`-строк в `uncertain` — зависшие строки никогда не попадают на явную сверку (`reconcile`) по `idempotency_key`.
3. **Неограждённый (unfenced) UPDATE при завершении (`IntentWorker.php:42,45`):** `UPDATE carrier_intents SET state = 'confirmed' WHERE id = ?::uuid AND state = 'submitting'` не проверяет `claim_token` и актуальность lease (`submitting_lease_until > clock_timestamp()`). Медленный/зависший воркер после истечения lease может ошибочно перезаписать состояние строки поверх recovery.

## 2. Предусловия и обязательное чтение

Предусловия: `depends_on: [T01]` (`plan/core-ench/evidence/T01.json` имеет `status: "done"`).

Обязательно прочитать перед началом правок:
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–3, §5.
2. `plan/core-ench/specs/S06-delivery-and-intent-leases.md`:
   - `§2` (`L172-406`) — дефекты `IntentWorker`, полная схема миграции `2026_11_30_000200_add_intent_claim_leases.php`, эталонная реализация `IntentWorker.php` (`recoverExpired()`, `run()`, fenced `claim_token` и `submitting_lease_until > clock_timestamp()`);
   - `§5` (`L549-558`) — пункты чеклиста, относящиеся к `IntentWorker`.
3. `plan/core-ench/decisions.md` — решение `D05` (абзац по `IntentWorker`).
4. `read_scope` задачи (из `plan/core-ench/write-scopes.json`):
   - `packages/outbox/database/migrations/2026_10_10_100200_delivery_fence_carriers.php`

## 3. Строгий `write_scope` и границы

Точные пути из `plan/core-ench/write-scopes.json` (`uses_gen_set: false`):

- **`modify`:**
  - `packages/outbox/src/IntentWorker.php`
  - `tools/tests/delivery-fence.php`
  - `packages/outbox/README.md`
- **`create`:**
  - `packages/outbox/database/migrations/2026_11_30_000200_add_intent_claim_leases.php`
  - `tools/tests/intent-worker-recovery.php`
- **`evidence`:**
  - `plan/core-ench/evidence/T04.json`
- **`read_scope`:**
  - `packages/outbox/database/migrations/2026_10_10_100200_delivery_fence_carriers.php`

### Не трогать / Out-of-Scope
- `tools/bin/db` (`integration.deliveries`, `out_of_order_deferrals`, `MAX_ATTEMPTS = 12`, Equal Jitter) — это задача `T18` (Wave 5). **Не менять** `MAX_ATTEMPTS` (в `T04` в `tools/tests/delivery-fence.php:271` всё ещё `8` попыток!).
- `packages/outbox/src/FencedConsumer.php`, `packages/outbox/src/Relay.php`, `packages/outbox/src/OutboxWriter.php` — не входят в `write_scope` `T04`.
- `packages/outbox/database/migrations/2026_10_10_100200_delivery_fence_carriers.php` — историческая миграция, только чтение!
- Любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json` — обновляются на барьере `T08`.

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать миграцию `packages/outbox/database/migrations/2026_11_30_000200_add_intent_claim_leases.php`
Реализовать миграцию строго по `S06` §2.2 (`L183-233`):
1. В `up()`:
   - Добавить в `carrier_intents` колонки:
     - `claim_token uuid NULL`
     - `submitting_lease_until timestamptz NULL`
     - `updated_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP` (`$table->timestampTz('updated_at')->useCurrent()`)
     - `attempt_count integer NOT NULL DEFAULT 0`
   - Добавить ограничение: `ALTER TABLE carrier_intents ADD CONSTRAINT carrier_intents_attempt_count_chk CHECK (attempt_count >= 0)`.
   - Добавить 2 частичных индекса:
     - `CREATE INDEX carrier_intents_pending_idx ON carrier_intents (created_at, id) WHERE state = 'pending'`
     - `CREATE INDEX carrier_intents_submitting_lease_idx ON carrier_intents (submitting_lease_until, id) WHERE state = 'submitting'`
2. В `down()`:
   - Удалить оба индекса (`DROP INDEX IF EXISTS ...`), удалить `CHECK` constraint (`DROP CONSTRAINT IF EXISTS ...`), затем удалить 4 добавленные колонки.

### Шаг 2. Реализовать fenced `IntentWorker` (`packages/outbox/src/IntentWorker.php`)
Обновить `packages/outbox/src/IntentWorker.php` строго по эталону `S06` §2.3 (`L242-403`):
1. Константы:
   - `public const int DEFAULT_LIMIT = 1;`
   - `public const int DEFAULT_LEASE_SECONDS = 60;`
2. Метод `public function recoverExpired(int $limit = 100): int`:
   - Валидирует `$limit >= 1` (иначе `InvalidArgumentException`).
   - Внутри `($this->transaction)(...)` атомарно через CTE `WITH expired AS (... FOR UPDATE SKIP LOCKED LIMIT ?)` выбирает строки `WHERE state = 'submitting' AND (submitting_lease_until IS NULL OR submitting_lease_until <= clock_timestamp())` и переводит их **строго в `state = 'uncertain'`** (НИКОГДА в `'pending'`!), сбрасывая `claim_token = NULL`, `submitting_lease_until = NULL`, обновляя `updated_at = clock_timestamp()`.
   - Возвращает `count($recovered)`.
3. Метод `public function run(callable $external, int $limit = self::DEFAULT_LIMIT, int $leaseSeconds = self::DEFAULT_LEASE_SECONDS): int`:
   - Валидирует `$limit >= 1 && $leaseSeconds >= 1` (иначе `InvalidArgumentException`).
   - Перед claim вызывает `$this->recoverExpired()`.
   - Внутри `($this->transaction)(...)` атомарно через CTE `WITH picked AS (... WHERE state = 'pending' ORDER BY created_at, id FOR UPDATE SKIP LOCKED LIMIT ?)` обновляет выбранные строки:
     - `state = 'submitting'`
     - `claim_token = gen_random_uuid()`
     - `submitting_lease_until = clock_timestamp() + make_interval(secs => ?)`
     - `attempt_count = attempt_count + 1`
     - `updated_at = clock_timestamp()`
     - `RETURNING ci.id::text AS id, ci.event_id::text AS event_id, ci.consumer_key, ci.kind, ci.idempotency_key, ci.claim_token::text AS claim_token, ci.attempt_count`.
   - Для каждой строки `$row` вне SQL-транзакции:
     - Вызывает `$external($row)`.
     - При успехе выполняет **fenced** `UPDATE carrier_intents SET state = 'confirmed', claim_token = NULL, submitting_lease_until = NULL, updated_at = clock_timestamp() WHERE id = ?::uuid AND state = 'submitting' AND claim_token = ?::uuid AND submitting_lease_until > clock_timestamp() RETURNING id::text AS id`. Увеличивает `$done++` **только** если `$updated !== []`.
     - В `catch (Throwable)` выполняет **fenced** `UPDATE carrier_intents SET state = 'uncertain', claim_token = NULL, submitting_lease_until = NULL, updated_at = clock_timestamp() WHERE id = ?::uuid AND state = 'submitting' AND claim_token = ?::uuid`.

### Шаг 3. Обновить `tools/tests/delivery-fence.php` для применения новой миграции `carrier_intents`
1. Проверить в `tools/tests/delivery-fence.php`, где создаётся таблица `carrier_intents` (проверить, применяет ли скрипт миграцию `2026_10_10_100200_delivery_fence_carriers.php` или `CREATE TABLE carrier_intents` напрямую!).
2. Добавить в схему `carrier_intents` внутри `tools/tests/delivery-fence.php` новые колонки (`claim_token`, `submitting_lease_until`, `updated_at`, `attempt_count`) и убедиться, что секция проверки `IntentWorker` (`L273-299`) проверяет:
   - после `run()` строка перешла в `confirmed`, `claim_token IS NULL`, `submitting_lease_until IS NULL`, `attempt_count === 1`;
   - все остальные проверки `delivery-fence.php` (`L1-333`, включая `8` попыток до `T18`) остаются без изменений.

### Шаг 4. Создать live-PG тест `tools/tests/intent-worker-recovery.php`
Написать автономный PHP-тест против live PostgreSQL (используя изолированную схему/временную БД или схему в disposable БД по паттерну `tools/tests/delivery-fence.php` + прямой запуск новой миграции `2026_11_30_000200_add_intent_claim_leases.php` up → down → up), проверяющий все 6 сценариев:
1. **Bounded default claim (`DEFAULT_LIMIT = 1`):** вставить 3 `pending`-строки в `carrier_intents` → вызвать `$worker->run(...)` без 2-го аргумента → подтвердить, что обработана ровно `1` строка (`confirmed`, `attempt_count = 1`, `claim_token IS NULL`), а 2 остальные остались `pending` (`attempt_count = 0`).
2. **Crash-recovery просроченного `submitting` → `uncertain` (НИКОГДА не `pending`):**
   - Сымитировать краш воркера: строка в `state = 'submitting'`, `claim_token = <uuid>`, `submitting_lease_until = clock_timestamp() - interval '5 seconds'`, `attempt_count = 1`.
   - Вызвать `$worker->recoverExpired()` (и проверить вызов внутри `run()`): возвращается `1`, строка в `state = 'uncertain'`, `claim_token IS NULL`, `submitting_lease_until IS NULL`, внешний коллбек **НЕ вызывается** (`0` вызовов!).
   - Также проверить legacy-строку с `state = 'submitting'` и `submitting_lease_until IS NULL` → тоже переводится в `uncertain`.
3. **Fenced completion после recovery (stale worker не затирает `uncertain`):**
   - Внутри `$external($row)` (пока воркер A держит строку с `claim_token = T1`), вторым подключением принудительно состарить `submitting_lease_until` и вызвать `recoverExpired()` (строка перешла в `uncertain`, `claim_token = NULL`).
   - Воркер A возвращается из `$external($row)` без исключения → его fenced `UPDATE ... WHERE id = ? AND state = 'submitting' AND claim_token = T1 AND submitting_lease_until > clock_timestamp()` обновляет `0` строк, `run()` возвращает `0`, строка в БД остаётся **`uncertain`**!
4. **Fenced completion при истечении lease ДО запуска `recoverExpired()`:**
   - Внутри `$external($row)` состарить `submitting_lease_until = clock_timestamp() - interval '1 second'` (без вызова `recoverExpired()`).
   - Воркер A возвращается из `$external($row)` → из-за условия `AND submitting_lease_until > clock_timestamp()` строка **НЕ** становится `confirmed`, `run()` возвращает `0`; следующий `recoverExpired()` переводит её в `uncertain`.
5. **Исключение во внешнем вызове:** `$external($row)` бросает `RuntimeException` → fenced `UPDATE` переводит строку в `uncertain`, `claim_token IS NULL`, `submitting_lease_until IS NULL`, `run()` возвращает `0`.
6. **Конкурентные воркеры (`FOR UPDATE SKIP LOCKED`):** 2 строки `pending`; воркер A переводит 1-ю в `submitting` с активным lease; воркер B при `run()` не трогает 1-ю (lease не истёк) и берёт строго 2-ю строку.

### Шаг 5. Обновить документацию `packages/outbox/README.md`
Задокументировать в `packages/outbox/README.md`:
- Новые колонки `carrier_intents` (`claim_token`, `submitting_lease_until`, `updated_at`, `attempt_count`) и миграцию `2026_11_30_000200_add_intent_claim_leases.php`.
- Контракт `IntentWorker`: `DEFAULT_LIMIT = 1`, `DEFAULT_LEASE_SECONDS = 60`, `recoverExpired()`, правило «просроченный `submitting` → `uncertain`, никогда слепо не в `pending`».

### Шаг 6. Записать `canonical_metadata_deltas` в `plan/core-ench/evidence/T04.json`
```json
"canonical_metadata_deltas": [
  {
    "target_barrier": "T08",
    "kind": "workspace_manifests_and_catalogs",
    "reason": "Added packages/outbox/database/migrations/2026_11_30_000200_add_intent_claim_leases.php",
    "commands": [
      "php tools/bin/workspace manifest --write",
      "php tools/bin/workspace check"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Намеренно обновляется:** `tools/tests/delivery-fence.php` — добавление 4 новых колонок в фикстуру таблицы `carrier_intents` и проверка сброса `claim_token` / `submitting_lease_until` + `attempt_count = 1` после `IntentWorker::run()`.
- **Сохраняется без изменений:** все проверки `FencedConsumer`, `Relay`, `delivery-fence` (`8` попыток до `T18`), ACL изоляции и retention inbox в `tools/tests/delivery-fence.php`.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T04

php tools/tests/intent-worker-recovery.php \
  2>&1 | tee storage/hybrid/modernization/T04/intent-worker-recovery.log

bash tools/tests/delivery-fence.sh \
  2>&1 | tee storage/hybrid/modernization/T04/delivery-fence.log

php tools/bin/plan-check --verify-evidence T04 \
  2>&1 | tee storage/hybrid/modernization/T04/verify-evidence.log

php tools/bin/plan-check --verify-diff T04 \
  2>&1 | tee storage/hybrid/modernization/T04/verify-diff.log
```

Ожидаемые результаты:
- `tools/tests/intent-worker-recovery.php` проходит все 6 live-PG сценариев с `exit 0`.
- `bash tools/tests/delivery-fence.sh` завершается с `exit 0` (`0 failed`).
- `plan-check --verify-evidence T04` и `--verify-diff T04` завершаются с `exit 0`.

## 7. Совместимость и безопасный откат

- Все 4 новые колонки в `carrier_intents` безопасны для online expand (`claim_token` и `submitting_lease_until` nullable, `updated_at` и `attempt_count` имеют `DEFAULT`).
- Старый код `IntentWorker` (если вдруг работает во время rolling deploy) продолжает писать `state = 'submitting'`, оставляя `submitting_lease_until = NULL`, что новый `recoverExpired()` корректно подхватывает (`submitting_lease_until IS NULL OR submitting_lease_until <= clock_timestamp()`).
- Откат: откатить код `IntentWorker.php` и выполнить `down()` миграции `2026_11_30_000200_add_intent_claim_leases.php`.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `plan/core-ench/evidence/T04.json` (`reviewer_traps_verified`):

- [ ] `IntentWorker::DEFAULT_LIMIT === 1` (не 20!) и настраивается параметром `$limit`; `DEFAULT_LEASE_SECONDS === 60`.
- [ ] Просроченный `submitting` переводится **строго в `uncertain`** (НИКОГДА не возвращается слепо в `pending`!).
- [ ] Fenced `UPDATE` при переходе в `confirmed` проверяет **все 4 условия**: `id = ?::uuid`, `state = 'submitting'`, `claim_token = ?::uuid` и `submitting_lease_until > clock_timestamp()`, и использует `RETURNING` для подсчёта `$done`.
- [ ] Fenced `UPDATE` в `catch (Throwable)` также проверяет `claim_token = ?::uuid` и очищает `claim_token = NULL, submitting_lease_until = NULL`.
- [ ] Миграция `2026_11_30_000200_add_intent_claim_leases.php` содержит `CHECK (attempt_count >= 0)`, оба частичных индекса и чистый обратимый `down()`.
- [ ] `tools/tests/intent-worker-recovery.php` проверяет stale worker после recovery и истечение lease до recovery против live PostgreSQL.
- [ ] `tools/bin/db` и все `GEN`-файлы не тронуты; `plan-check --verify-diff T04` прошёл с `exit 0`.
