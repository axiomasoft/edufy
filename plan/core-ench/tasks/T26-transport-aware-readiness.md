---
id: T26
slug: transport-aware-readiness
wave: 7
kind: source
depends_on: [T25]
specs: [S00, S06]
audits: [OUT, OPS, NEW]
evidence: plan/core-ench/evidence/T26.json
log_dir: storage/hybrid/modernization/T26
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T26: Узкая SQL-функция диагностики `integration.deliveries` и раздельные сигналы producer/consumer в `/ready`

## 1. Цель и наблюдаемый дефект

### Наблюдаемый дефект (снимок `6503d7ba675645364dd5475f927e4c42a0a94125`)
1. В `packages/runtime/src/Observability/CarrierMetrics.php:14-53` и `packages/runtime/src/Http/ReadinessController.php:35-58` эндпоинт `/ready` оценивает **только** исходящую (producer) сторону шины E1 (`carrier_outbox` → проверки `outbox_age` и `outbox_dead` на `ReadinessController.php:54-57`). Входящий консьюмерский контур `integration.deliveries` полностью невидим для readiness-пробы: сервис может накопить сотни `dead` (`exhausted`) или часами зависших `pending` доставок в `integration.deliveries` и при этом отдавать `200 ready`.
2. У `<schema>_runtime` ролей в `tools/bin/db:796-821` **нет** прямого `SELECT` на `integration.deliveries` (и его запрещено выдавать, чтобы сохранить изоляцию чужих событий, `payload`, `event_id` и `last_error`). При этом среди разрешённых функций `integration.*` в `tools/bin/db:798-814` и allowlist `matrix()` (`tools/bin/db:1670`) отсутствует узкая агрегатная диагностическая функция для текущего `session_user`.
3. После `T18` в `integration.deliveries` появились `out_of_order_deferrals` и разделение `disposition` (`out_of_order`, `exhausted`, `unknown_version`/`quarantined`), однако `/ready` и runbook `docs/operations/runbooks/health-and-recovery.md` не различают:
   - реальный консьюмерский лаг (`consumer_lag`) и исчерпанные доставки (`consumer_dead` → `dead_exhausted`);
   - карантин неизвестных версий (`consumer_quarantined` → `dead_quarantined`);
   - временный out-of-order gap (`consumer_gap` → `pending_out_of_order`), который **не должен** ронять `/ready` в `503`.

### Цель задачи
1. Добавить в `tools/bin/db` (`installIntegration()`) узкую `SECURITY DEFINER` SQL-функцию `integration.consumer_diagnostics_v1()` с `SET search_path = pg_catalog, integration, pg_temp`, фильтрующую строго по `c.role_name = session_user` и возвращающую только 6 агрегатных счётчиков/возрастов (без `payload`, `event_id`, `last_error` и чужих сервисов).
2. Расширить `CarrierMetrics` методом `consumerDeliveries(): ?array` (fail-closed на `42501`, мягкий `null` только на `42883`/`3F000`) и добавить раздельные consumer-сигналы (`consumer_lag`, `consumer_dead`, `consumer_quarantined`, `consumer_gap`) в `ReadinessController` при 100% сохранении producer-сигналов `outbox_age` и `outbox_dead`.
3. Обновить `CarrierFixtureConnection`, `ReadinessTest`, `docs/operations/runbooks/health-and-recovery.md` и создать live-PG тест `tools/tests/delivery-diagnostics.php`.

---

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T25` (Wave 6) завершён (`plan/core-ench/evidence/T25.json` имеет `status === "done"`), включая результаты `T18` (`out_of_order_deferrals`, `disposition = 'out_of_order'`, `MAX_ATTEMPTS = 12`).

### Обязательное чтение перед правками
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–5 (контракт исполнения, `write_scope`, `canonical_metadata_deltas`, `plan/core-ench/evidence/T26.json`).
2. `plan/core-ench/specs/S06-delivery-and-intent-leases.md` — §3 (`3.1` SQL-функция `integration.consumer_diagnostics_v1()`, `3.2` контракт `CarrierMetrics::consumerDeliveries()` и `ReadinessController`), §5 (чеклист ловушек ревьюера).
3. `plan/core-ench/decisions.md` — `D05`, `D08`.
4. Изменяемые исходники (`read_scope` в `plan/core-ench/write-scopes.json` пуст, читаются напрямую файлы из `modify`):
   - `tools/bin/db` (`L790-835`, `L1475-1495`, `L1665-1695`)
   - `packages/runtime/src/Observability/CarrierMetrics.php` (`L1-53`)
   - `packages/runtime/src/Http/ReadinessController.php` (`L1-59`)
   - `packages/runtime/tests/ReadinessTest.php` (`L1-251`)
   - `packages/runtime/tests/CarrierFixtureConnection.php` (`L1-76`)
   - `docs/operations/runbooks/health-and-recovery.md`

---

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`, строго из `plan/core-ench/write-scopes.json`)
- `tools/bin/db`
- `packages/runtime/src/Observability/CarrierMetrics.php`
- `packages/runtime/src/Http/ReadinessController.php`
- `packages/runtime/tests/ReadinessTest.php`
- `packages/runtime/tests/CarrierFixtureConnection.php`
- `docs/operations/runbooks/health-and-recovery.md`

### Разрешено создавать (`create`, строго из `plan/core-ench/write-scopes.json`)
- `tools/tests/delivery-diagnostics.php`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T26.json`

### Только для чтения (`read_scope`, строго из `plan/core-ench/write-scopes.json`)
- `[]` (пустой список — внешние файлы вне `modify` не требуются)

### Не трогать / Out-of-Scope
- `architecture/manifests/data-ownership.json` (вне `write_scope` `T26`; для прохождения `tools/bin/db verify` на `integration.consumer_diagnostics_v1` допустимо учитывать встроенную диагностическую функцию внутри `tools/bin/db` и зафиксировать метаданные в `canonical_metadata_deltas` для барьера `T33`, не редактируя сам `data-ownership.json`).
- Любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json` (обновляются строго в барьере `T33`).
- `packages/outbox/src/FencedConsumer.php`, `packages/outbox/src/Relay.php`, `packages/outbox/src/IntentWorker.php` (не входят в `T26`).
- `packages/runtime/src/RuntimeServiceProvider.php`, `packages/runtime/src/Logging/CorrelationContext.php`, `packages/runtime/src/Http/Middleware/CorrelationId.php` (принадлежат параллельной задаче `T28` в Wave 7).
- Не выдавать `<schema>_runtime` прямой `SELECT` на таблицы схемы `integration`.

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Добавить `integration.consumer_diagnostics_v1()` в `tools/bin/db`
1. В `installIntegration()` (`tools/bin/db`, перед `RESET ROLE` на `L795`) добавить создание функции точно по `S06` §3.1:
   - Сигнатура: `CREATE OR REPLACE FUNCTION integration.consumer_diagnostics_v1()` с `RETURNS TABLE (pending_ready bigint, pending_out_of_order bigint, leased bigint, dead_exhausted bigint, dead_quarantined bigint, oldest_pending_age_seconds bigint)`.
   - Атрибуты: `LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, integration, pg_temp`.
   - Владелец: создаётся под активным `SET ROLE integration_owner` (как все остальные функции `installIntegration()`).
   - Входной guard:
     ```sql
     IF session_user !~ '^[a-z0-9_]+_runtime$' THEN
         RAISE EXCEPTION 'consumer_diagnostics_v1 denied' USING ERRCODE = '42501';
     END IF;
     ```
   - Тело запроса: `FROM integration.consumers AS c LEFT JOIN integration.deliveries AS d ON d.consumer_key = c.consumer_key WHERE c.role_name = session_user`, со всеми 6 агрегатами из `S06` §3.1:
     - `pending_ready`: `d.state = 'pending' AND COALESCE(d.disposition, '') <> 'out_of_order'`
     - `pending_out_of_order`: `d.state = 'pending' AND d.disposition = 'out_of_order'`
     - `leased`: `d.state = 'leased'`
     - `dead_exhausted`: `d.state = 'dead' AND COALESCE(d.disposition, 'exhausted') = 'exhausted'`
     - `dead_quarantined`: `d.state = 'dead' AND d.disposition IN ('unknown_version', 'quarantined')`
     - `oldest_pending_age_seconds`: `COALESCE(pg_catalog.floor(EXTRACT(EPOCH FROM pg_catalog.clock_timestamp() - pg_catalog.min(d.available_at) FILTER (WHERE d.state = 'pending' AND d.available_at <= pg_catalog.clock_timestamp() AND COALESCE(d.disposition, '') <> 'out_of_order'))), 0)::bigint`
   - Все вызовы функций внутри тела квалифицированы (`pg_catalog.count`, `pg_catalog.floor`, `pg_catalog.clock_timestamp`, `pg_catalog.min`).
2. В массив `$fns` (`tools/bin/db:798-814`) добавить `'consumer_diagnostics_v1()'`, чтобы каждый `<schema>_runtime` получил `GRANT EXECUTE ON FUNCTION integration.consumer_diagnostics_v1() TO <schema>_runtime` (при сохранённом `REVOKE ALL ON ALL FUNCTIONS IN SCHEMA integration FROM PUBLIC` на `L797`).
3. В `matrix()` (`tools/bin/db:1670`) добавить `'consumer_diagnostics_v1'` в список разрешённых функций `n.nspname = 'integration' AND p.proname IN (...)`.
4. В `verify()` (`tools/bin/db:1477-1483`) учесть, что `integration.consumer_diagnostics_v1` — встроенная техническая функция `integration` (не вызывать ложный `V1` до регистрации в `data-ownership.json`, при этом **строго сохранять** проверки `V6` на владельца `integration_owner` и `pg_proc` `SECURITY DEFINER` + `pg_temp` из `T02`).

### Шаг 2. Реализовать `CarrierMetrics::consumerDeliveries()`
1. В `packages/runtime/src/Observability/CarrierMetrics.php` импортировать `Illuminate\Database\QueryException`.
2. Сохранить без изменений существующие методы `outbox()` (`L19-39`) и `inbox()` (`L42-52`).
3. Добавить метод `consumerDeliveries(): ?array` строго по `S06` §3.2:
   - Выполняет `$this->db->connection()->selectOne('SELECT pending_ready, pending_out_of_order, leased, dead_exhausted, dead_quarantined, oldest_pending_age_seconds FROM integration.consumer_diagnostics_v1()')`.
   - При `QueryException`:
     - если `in_array((string) ($error->errorInfo[0] ?? ''), ['42883', '3F000'], true)` (схема `integration` или функция не развёрнуты в модульном/SQLite окружении) — вернуть `null`;
     - **любой другой SQLSTATE, особенно `42501` (`insufficient_privilege`), пробрасывается дальше (`throw $error`)** — никаких тихих глотаний ошибок прав!
   - Если `$row === null` — вернуть `null`.
   - Вернуть строго 6 целочисленных ключей: `pending_ready`, `pending_out_of_order`, `leased`, `dead_exhausted`, `dead_quarantined`, `oldest_pending_age_seconds` (с `max(0, (int) $row->oldest_pending_age_seconds)`).

### Шаг 3. Раздельные сигналы producer/consumer в `ReadinessController`
1. В `packages/runtime/src/Http/ReadinessController.php`:
   - В `schemaChecks()` сохранить существующую проверку `select 1` (`database`) и `outbox()` → `outbox_age` / `outbox_dead` **с точными прежними именами ключей, полями и порогами** (`runtime.readiness.outbox_max_age_seconds` default `300`, `runtime.readiness.dead_max` default `0`).
   - Важно: даже если `outbox === null` (сервис является чистым консьюмером без `carrier_outbox`), проверка `consumerDeliveries()` всё равно должна выполняться!
   - Обернуть `$metrics->consumerDeliveries()` в `try { ... } catch (Throwable) { return $checks + ['consumer_deliveries' => ['status' => 'fail']]; }` (никогда не утекать сообщения исключений/DSN/секреты в JSON-ответ!).
   - Когда `$consumer !== null`, добавить ровно 4 раздельных ключа в `$checks`:
     - `consumer_lag`:
       ```php
       $consumerMaxAge = (int) $config->get('runtime.readiness.consumer_max_age_seconds', 300);
       'consumer_lag' => [
           'status' => $consumer['oldest_pending_age_seconds'] > $consumerMaxAge ? 'fail' : 'ok',
           'seconds' => $consumer['oldest_pending_age_seconds'],
           'max' => $consumerMaxAge,
       ]
       ```
     - `consumer_dead`:
       ```php
       $consumerDeadMax = (int) $config->get('runtime.readiness.consumer_dead_max', 0);
       'consumer_dead' => [
           'status' => $consumer['dead_exhausted'] > $consumerDeadMax ? 'fail' : 'ok',
           'count' => $consumer['dead_exhausted'],
           'max' => $consumerDeadMax,
       ]
       ```
     - `consumer_quarantined`:
       ```php
       $quarantinedMax = $config->get('runtime.readiness.consumer_quarantined_max');
       $quarantinedFailed = is_numeric($quarantinedMax) && $consumer['dead_quarantined'] > (int) $quarantinedMax;
       'consumer_quarantined' => [
           'status' => $quarantinedFailed ? 'fail' : 'ok',
           'count' => $consumer['dead_quarantined'],
       ] + (is_numeric($quarantinedMax) ? ['max' => (int) $quarantinedMax] : [])
       ```
     - `consumer_gap`:
       ```php
       'consumer_gap' => [
           'status' => 'ok',
           'count' => $consumer['pending_out_of_order'],
       ]
       ```
       (`pending_out_of_order` **НИКОГДА** не переводит `/ready` в `503`!)

### Шаг 4. Обновить `CarrierFixtureConnection` и `ReadinessTest`
1. В `packages/runtime/tests/CarrierFixtureConnection.php`:
   - Добавить свойства `public ?object $consumerDeliveries = null;` и `public ?string $failConsumerSqlState = null;`.
   - Добавить fluent-метод:
     ```php
     public function withConsumerDeliveries(
         int $pendingReady = 0,
         int $pendingOutOfOrder = 0,
         int $leased = 0,
         int $deadExhausted = 0,
         int $deadQuarantined = 0,
         int $oldestPendingAgeSeconds = 0,
     ): self
     ```
   - В `selectOne()` перехватывать запрос, содержащий `'integration.consumer_diagnostics_v1()'`:
     - записать запрос в `$this->queries[]`;
     - если `$this->failConsumerSqlState !== null`, бросить `QueryException` с `PDOException` и `errorInfo = [$this->failConsumerSqlState, 0, 'simulated error dsn=pgsql://user:hunter2@db.internal']`;
     - если `$this->consumerDeliveries === null`, бросить `QueryException` со SQLSTATE `42883` (имитация отсутствия функции в SQLite, чтобы `consumerDeliveries()` вернул `null` по умолчанию и все прежние тесты `ReadinessTest` не сломались);
     - иначе вернуть `$this->consumerDeliveries`.
2. В `packages/runtime/tests/ReadinessTest.php` добавить новые тест-кейсы (не ломая ни один существующий):
   - Healthy consumer (`pending_ready=2, oldest=10, dead_exhausted=0`) → `200 ready`, присутствуют `consumer_lag`, `consumer_dead`, `consumer_quarantined`, `consumer_gap`.
   - `consumer_lag` > порога → `503 not_ready`, `checks.consumer_lag.status === 'fail'`, producer `outbox_age` остаётся `'ok'`.
   - `consumer_dead` (`dead_exhausted > 0`) → `503 not_ready`, `checks.consumer_dead.status === 'fail'`.
   - `dead_quarantined > 0` при `dead_exhausted = 0` и без `consumer_quarantined_max` → `200 ready` (`consumer_quarantined.status === 'ok'`, `count` отражён, не смешан с `consumer_dead`), а при заданном `runtime.readiness.consumer_quarantined_max = 0` → `503 not_ready`.
   - `pending_out_of_order = 50` (out-of-order gap) при `oldest_pending_age_seconds = 0, dead_exhausted = 0` → **`200 ready`**, `checks.consumer_gap === ['status' => 'ok', 'count' => 50]`.
   - `failConsumerSqlState = '42501'` → `503 not_ready`, `checks.consumer_deliveries.status === 'fail'`, ответ **не** содержит `hunter2`, DSN или текст ошибки БД.
   - Сервис без `carrier_outbox` (только consumer) всё равно проверяет `consumerDeliveries()`.

### Шаг 5. Создать live-PG тест `tools/tests/delivery-diagnostics.php`
Создать автономный PHP-скрипт `tools/tests/delivery-diagnostics.php`, который подключается к живому PostgreSQL 16 (по образцу `tools/tests/delivery-fence.php`) и проверяет:
1. Вызов `tools/bin/db` (инсталляция/проверка `integration.consumer_diagnostics_v1()`), сверка `pg_proc`:
   - `proowner` = `integration_owner`;
   - `prosecdef = true`;
   - `proconfig` содержит `search_path=pg_catalog, integration, pg_temp`.
2. `tools/bin/db matrix` проходит с `0` нарушений (включая `consumer_diagnostics_v1` в allowlist).
3. Под двумя разными реальными runtime-ролями (например `school_runtime` и `notifications_runtime`, зарегистрировав их консьюмеров через `integration.regconsumer(...)`):
   - Засидить события и доставки для обоих сервисов во всех состояниях: `pending` (ready, старше 120s), `pending` (`disposition = 'out_of_order'`), `leased`, `dead` (`exhausted`), `dead` (`unknown_version`).
   - Вызвать `SELECT * FROM integration.consumer_diagnostics_v1()` под `school_runtime`:
     - возвращает ровно 6 ожидаемых колонок (никаких `payload`, `event_id`, `last_error`);
     - счётчики отражают **только** доставки `school_runtime` (0 утечки строк `notifications_runtime`);
     - `oldest_pending_age_seconds >= 120` и игнорирует `out_of_order` / будущие `available_at > clock_timestamp()`.
   - Вызвать `integration.consumer_diagnostics_v1()` под `notifications_runtime` — видит только свои счётчики.
4. Негативные проверки доступа:
   - Попытка прямого `SELECT * FROM integration.deliveries` под `school_runtime` → SQLSTATE `42501`.
   - Попытка вызвать `integration.consumer_diagnostics_v1()` под не-runtime ролью (например `school_migrator` или `edufy_baseline`) → SQLSTATE `42501` (`consumer_diagnostics_v1 denied` или `permission denied`).
5. Убрать тестовые строки/временную схему в `finally`.

### Шаг 6. Обновить runbook `docs/operations/runbooks/health-and-recovery.md`
Добавить раздел о раздельных producer/consumer сигналах `/ready`:
- Producer: `outbox_age`, `outbox_dead` (из локальной `carrier_outbox`).
- Consumer: `consumer_lag`, `consumer_dead`, `consumer_quarantined`, `consumer_gap` (из `integration.consumer_diagnostics_v1()`).
- Таблица порогов (`runtime.readiness.consumer_max_age_seconds`, `consumer_dead_max`, `consumer_quarantined_max`) и инструкция реагирования оператора (почему `consumer_gap` не валит `/ready` в `503` и как разбирать `dead_exhausted` vs `dead_quarantined`).

### Шаг 7. Записать `plan/core-ench/evidence/T26.json`
Сформировать `plan/core-ench/evidence/T26.json` по схеме `S00` §2. Если требуется фиксация метаданных/проверка `GEN` на барьере, добавить запись в `canonical_metadata_deltas` с `target_barrier: "T33"`.

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

### Сохраняется без изменений поведения
- Все существующие тесты в `packages/runtime/tests/ReadinessTest.php` (проверки `process`, `database`, `outbox_age`, `outbox_dead`, санитайзинг ошибок без утечки DSN/паролей, отсутствие схемы для BFF).
- Все существующие тесты `tools/tests/delivery-fence.php` и `bash tools/tests/delivery-fence.sh`.
- Изоляция матрицы прав `tools/bin/db matrix` (никаких новых `SELECT` привилегий на таблицы `integration`).

### Намеренно обновляется
- `packages/runtime/tests/CarrierFixtureConnection.php`: добавляется `withConsumerDeliveries(...)` и симуляция SQLSTATE `42883` по умолчанию (для обратной совместимости старых кейсов) и `42501` для негативных тестов.
- `packages/runtime/tests/ReadinessTest.php`: добавляются тест-кейсы раздельных consumer-сигналов (`consumer_lag`, `consumer_dead`, `consumer_quarantined`, `consumer_gap`, `42501` fail-closed, consumer-only сервис).

---

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T26` и выполнить все команды с сохранением логов:

```bash
mkdir -p storage/hybrid/modernization/T26

# 1. Live PG верификация SQL-функции, изоляции session_user и матрицы прав
php tools/tests/delivery-diagnostics.php \
  2>&1 | tee storage/hybrid/modernization/T26/delivery-diagnostics.log

# 2. Юнит/компонентные тесты пакета runtime (включая ReadinessTest)
docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_runtime --entrypoint bash tools -c 'cd packages/runtime && vendor/bin/phpunit' \
  2>&1 | tee storage/hybrid/modernization/T26/package-runtime.log

# 3. Регрессия delivery-fence (подтверждает целостность installIntegration в tools/bin/db)
bash tools/tests/delivery-fence.sh \
  2>&1 | tee storage/hybrid/modernization/T26/delivery-fence.log

# 4. Проверка write_scope и квитанции доказательств
php tools/bin/plan-check --verify-diff T26 \
  2>&1 | tee storage/hybrid/modernization/T26/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T26 \
  2>&1 | tee storage/hybrid/modernization/T26/plan-check-evidence.log
```

### Ожидаемые результаты
- Все команды завершаются с exit code `0`, `skipped = 0`.
- `delivery-diagnostics.php` подтверждает: `prosecdef = true`, `search_path = pg_catalog, integration, pg_temp`, строгую изоляцию `session_user`, отказ `42501` при прямом `SELECT integration.deliveries` и при вызове под не-runtime ролью.
- `package runtime` подтверждает зелёный проход всех старых и новых кейсов `ReadinessTest`.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - `outbox_age` и `outbox_dead` в `/ready` сохраняют прежние ключи и пороги.
  - Если `integration.consumer_diagnostics_v1()` ещё не установлена в БД на момент rolling upgrade (`42883`/`3F000`), `CarrierMetrics::consumerDeliveries()` безопасно возвращает `null` и `/ready` работает в прежнем producer-режиме (reader-safe).
  - Временные `out_of_order` доставки (`consumer_gap`) не переводят `/ready` в `503`.
- **Безопасный откат:**
  - При откате кода `packages/runtime` функция `integration.consumer_diagnostics_v1()` в схеме `integration` безвредна (read-only, не меняет схему таблиц и не влияет на существующие консьюмеры).
  - При полном откате достаточно выполнить `DROP FUNCTION IF EXISTS integration.consumer_diagnostics_v1();` от имени `integration_owner` и откатить коммит `T26`.

---

## 8. Ловушки ревьюера

Чеклист обязательной проверки для `plan/core-ench/evidence/T26.json` (`reviewer_traps_verified`):

- [ ] `integration.consumer_diagnostics_v1()` имеет `SECURITY DEFINER`, владельца `integration_owner` и `SET search_path = pg_catalog, integration, pg_temp` (все функции внутри квалифицированы через `pg_catalog.*`).
- [ ] Функция фильтрует строго по `WHERE c.role_name = session_user` и отклоняет не-runtime роли с SQLSTATE `42501` (`session_user !~ '^[a-z0-9_]+_runtime$'`).
- [ ] Функция возвращает ровно 6 агрегатных `bigint`-колонок и **никогда** не отдаёт `payload`, `event_id`, `last_error` или данные другого сервиса.
- [ ] `<schema>_runtime` роли **не** получили `SELECT` на `integration.deliveries`; `tools/bin/db matrix` проходит с `0` утечек.
- [ ] `CarrierMetrics::consumerDeliveries()` глотает **только** `42883`/`3F000` (возвращая `null`), но **никогда** не глотает `42501` или ошибки соединения.
- [ ] В `ReadinessController` сохранены `outbox_age` и `outbox_dead`, а `consumer_gap` (`pending_out_of_order`) **никогда** не возвращает `503`, `consumer_quarantined` не смешан с `consumer_dead` (`dead_exhausted`), и при сбое БД в JSON не утекают DSN/пароли/driver messages.
- [ ] `git diff --name-only` строго внутри `write_scope` `T26` (не затронуты `architecture/manifests/data-ownership.json` и `GEN`-файлы).
