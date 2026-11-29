---
id: T28
slug: wire-deadlines-tracing-and-transport
wave: 7
kind: source
depends_on: [T25]
specs: [S00, S03]
audits: [WIRE]
evidence: plan/core-ench/evidence/T28.json
log_dir: storage/hybrid/modernization/T28
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T28: `Edufy-Deadline-Remaining-Ms`, outbound W3C `traceparent`, `#[\NoDiscard]` и PHP 8.5 `curl_share_init_persistent` в `WireClient`

## 1. Цель и наблюдаемый дефект

### Наблюдаемый дефект (снимок `6503d7ba675645364dd5475f927e4c42a0a94125`)
1. В `packages/wire/src/Client/WireClient.php:25,102-116` и `packages/wire/src/Client/CallContext.php:14-59` отсутствует распространение остатка дедлайна между сервисами (`Edufy-Deadline-Remaining-Ms`): каждый downstream-hop получает полный локальный бюджет (`default = 2.0s`, `sensitive = 8.0s`), а вызовы стартуют даже тогда, когда бюджет вызывающего уже исчерпан (порождая каскадные таймауты и фантомные коммиты при `runtime_statement = 5000ms > 2000ms`).
2. `packages/runtime/src/Logging/CorrelationContext.php:17-42` и `packages/runtime/src/Http/Middleware/CorrelationId.php:15-30` парсят входящий `traceparent` только в `traceId`, не хранят `spanId` / `traceFlags`, не генерируют дочерний W3C `traceparent` (`00-<trace-id>-<child-span-id>-<flags>`) и не передают `traceparent` в исходящих HTTP-запросах `WireClient::call()` (`WireClient.php:105-106` отправляет только `X-Correlation-Id`).
3. Метод `WireClient::call()` (`WireClient.php:86`) не помечен атрибутом PHP 8.5 `#[\NoDiscard]`, поэтому случайное игнорирование возвращаемого `WireResult` (и его `Outcome::Unknown` / `Outcome::NotApplied`) не пресекается на уровне рантайма и PHPStan 2.3.
4. `WireClient::__construct()` (`WireClient.php:56`) создаёт обычный `new Client(...)` без PHP 8.5 `curl_share_init_persistent`, теряя переиспользование DNS и TCP/TLS-соединений между запросами PHP-FPM.

### Цель задачи
1. Ввести immutable value-object `Edufy\Wire\Deadline` (`packages/wire/src/Deadline.php`), расширить `CallContext` опциональными `?Deadline $deadline = null` и `?string $traceparent = null`, и реализовать в `WireClient::call()` pre-flight проверку исчерпанного дедлайна (`Timeout / Outcome::NotApplied` без отправки HTTP), передачу `Edufy-Deadline-Remaining-Ms`, исходящий child W3C `traceparent` и атрибут `#[\NoDiscard]`.
2. Ввести `Edufy\Wire\Client\PersistentCurlTransport` с PHP 8.5 `curl_share_init_persistent([CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_CONNECT])` (строго **без** `CURL_LOCK_DATA_COOKIE`!) как default HTTP-клиент `WireClient`, сохраняя переданный `$http` без подмены.
3. Расширить `CorrelationContext`, `CorrelationId` middleware, добавить `WireDeadline` middleware (`packages/runtime/src/Http/Middleware/WireDeadline.php`) с потолком локального класса операции и SQL `SET LOCAL statement_timeout` cap, и зарегистрировать их в `RuntimeServiceProvider`.

---

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T25` (Wave 6) завершён (`plan/core-ench/evidence/T25.json` имеет `status === "done"`), включая результаты `T03` (`ErrorCode::CommandInProgress`) и `T19` (версионный JCS).

### Обязательное чтение перед правками
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–5.
2. `plan/core-ench/specs/S03-deadlines-and-tracing.md` — §1 (модель `Edufy\Wire\Deadline` и правила проброса/ограничения на каждом hop), §2 (`#[\NoDiscard]`), §3 (`PersistentCurlTransport` и запрет `CURL_LOCK_DATA_COOKIE`), §4 (сквозной W3C `traceparent`), §6 (чеклист ловушек ревьюера).
3. Файл `read_scope`:
   - `packages/wire/src/Client/WireResult.php` (`L1-53`)
4. Изменяемые файлы:
   - `packages/wire/src/Client/WireClient.php` (`L1-143`)
   - `packages/wire/src/Client/CallContext.php` (`L1-59`)
   - `packages/wire/tests/ClientOverHttpTest.php`
   - `packages/wire/tests/PrincipalClientTest.php`
   - `packages/wire/tests/TransactionGuardTest.php`
   - `packages/runtime/src/Logging/CorrelationContext.php` (`L1-43`)
   - `packages/runtime/src/Http/Middleware/CorrelationId.php` (`L1-31`)
   - `packages/runtime/src/RuntimeServiceProvider.php`

---

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`, строго из `plan/core-ench/write-scopes.json`)
- `packages/wire/src/Client/WireClient.php`
- `packages/wire/src/Client/CallContext.php`
- `packages/wire/tests/ClientOverHttpTest.php`
- `packages/wire/tests/PrincipalClientTest.php`
- `packages/wire/tests/TransactionGuardTest.php`
- `packages/runtime/src/Logging/CorrelationContext.php`
- `packages/runtime/src/Http/Middleware/CorrelationId.php`
- `packages/runtime/src/RuntimeServiceProvider.php`

### Разрешено создавать (`create`, строго из `plan/core-ench/write-scopes.json`)
- `packages/wire/src/Client/PersistentCurlTransport.php`
- `packages/wire/src/Deadline.php`
- `packages/wire/tests/DeadlinePropagationTest.php`
- `packages/runtime/src/Http/Middleware/WireDeadline.php`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T28.json`

### Только для чтения (`read_scope`, строго из `plan/core-ench/write-scopes.json`)
- `packages/wire/src/Client/WireResult.php`

### Не трогать / Out-of-Scope
- `packages/wire/src/Client/WireResult.php` — находится строго в `read_scope`, **не** в `modify`! Атрибут `#[\NoDiscard]` ставится на `WireClient::call()` (а не на `WireResult.php`).
- `packages/runtime/src/Observability/CarrierMetrics.php`, `packages/runtime/src/Http/ReadinessController.php`, `packages/runtime/tests/ReadinessTest.php`, `packages/runtime/tests/CarrierFixtureConnection.php` (принадлежат параллельной задаче `T26` в Wave 7).
- `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php` (fan-out бюджет `AiCore` выполняется в `T35`).
- `packages/outbox/src/OutboxWriter.php`, `packages/outbox/src/Relay.php`, `packages/outbox/src/FencedConsumer.php`, `packages/kernel/src/Events/EventEnvelopeData.php` (проброс `traceparent` по шине E1 выполняется в `T36`).
- Любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`.

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать `packages/wire/src/Deadline.php`
Реализовать `final readonly class Deadline` в namespace `Edufy\Wire` строго по `S03` §1:
- Константы:
  - `public const string HEADER = 'Edufy-Deadline-Remaining-Ms';`
  - `public const int SAFETY_MARGIN_MS = 50;`
  - `public const int MIN_CALL_BUDGET_MS = 100;`
- Конструктор `public function __construct(private int|float $expiresAtMonotonicNs)` (используется монотонный `hrtime(true)`).
- Статические фабрики:
  - `public static function fromRemainingMs(int $remainingMs): self` (зажимает снизу `max(0, $remainingMs)`).
  - `public static function fromIncomingHeader(?string $headerValue, int $localMaxMs): self` — парсит строго целое положительное число (`/^[0-9]{1,9}$/D`), **всегда зажимает сверху** `min($localMaxMs, $parsed)`! Если заголовок отсутствует, пуст или невалиден — возвращает `self::fromRemainingMs($localMaxMs)` (если передан `'0'` — возвращает `fromRemainingMs(0)`).
- Методы:
  - `public function remainingMs(): int` — `<= 0` → `0`, иначе `intdiv((int) $diffNs, 1_000_000)`.
  - `public function isExhausted(): bool` — `$this->remainingMs() <= 0`.
  - `public function outboundBudgetMs(int $localClassBudgetMs): ?int` — `$available = $this->remainingMs() - self::SAFETY_MARGIN_MS; if ($available < self::MIN_CALL_BUDGET_MS) { return null; } return min($localClassBudgetMs, $available);`.
  - `public function sqlStatementTimeoutMs(string $timeoutClass = 'default'): int` — для `'sensitive'` возвращает `max(100, min($this->remainingMs() - 100, 5000))`, для `'default'` — `max(100, min($this->remainingMs() - 100, 1500))` (строго меньше `2.0s` / `8.0s` HTTP-бюджетов).

### Шаг 2. Создать `packages/wire/src/Client/PersistentCurlTransport.php`
Реализовать `final class PersistentCurlTransport` точно по `S03` §3:
- `public const array SHARED_LOCK_DATA = [\CURL_LOCK_DATA_DNS, \CURL_LOCK_DATA_CONNECT];` (публичная константа для явной проверки в тестах отсутствия `CURL_LOCK_DATA_COOKIE`!).
- `public static function createClient(array $config = []): ClientInterface`:
  - Если `function_exists('curl_share_init_persistent')`, инициализирует `$share = curl_share_init_persistent(self::SHARED_LOCK_DATA);` и присваивает `$curlOptions[\CURLOPT_SHARE] = $share;`.
  - **Строго запрещено** включать `\CURL_LOCK_DATA_COOKIE`!
  - Возвращает `new Client(array_merge(['http_errors' => false, 'allow_redirects' => false], $config, ['curl' => $curlOptions]))`.

### Шаг 3. Обновить `packages/wire/src/Client/CallContext.php`
1. В конце конструктора добавить два опциональных параметра с дефолтом `null` (100% обратная совместимость со всеми существующими вызовами):
   - `public ?Deadline $deadline = null`
   - `public ?string $traceparent = null`
2. Если `$traceparent !== null`, провалидировать его regex `/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/D` + запрет all-zero `trace-id` и all-zero `parent-id`. Malformed `traceparent` **не должен** ронять бизнес-вызов с исключением — лучше не передавать невалидное значение (или нормализовать через метод `validTraceparent(): ?string`, чтобы `CallContext` и `WireClient` никогда не ломались от malformed заголовка).
3. Сохранить `envelope()` (`L34-43`) без изменений — `deadline` и `traceparent` передаются **только** в HTTP-заголовках и **никогда** не попадают в JSON `envelope` (чтобы не менять `input_hash` / JCS и не ломать JSON-схемы контрактов!).
4. Сохранить `__debugInfo()` с `[redacted]` для `actorCredential`.

### Шаг 4. Обновить `packages/wire/src/Client/WireClient.php`
1. В конструкторе (`L56`): заменить `$this->http = $http ?? new Client(['http_errors' => false, 'allow_redirects' => false]);` на `$this->http = $http ?? PersistentCurlTransport::createClient();`. Если `$http` передан явно (тесты / `DoubleServer` / mock), использовать переданный `$http` без подмены.
2. На методе `call()` (`L86`) добавить атрибут PHP 8.5:
   ```php
   #[\NoDiscard('WireResult carries outcome (applied/not_applied/unknown) and must be inspected.')]
   public function call(string $operationId, array $payload, CallContext $context): WireResult
   ```
3. В теле `WireClient::call()` (после проверки `insideTransaction()` на `L99-101` и до `$this->http->request(...)` на `L104`):
   - Вычислить локальный бюджет класса в миллисекундах:
     `$localClassBudgetSeconds = $op->timeoutClass === 'sensitive' ? $budget['sensitive'] : $budget['default'];`
     `$localClassBudgetMs = max(Deadline::MIN_CALL_BUDGET_MS, (int) round($localClassBudgetSeconds * 1000));`
   - Если `$context->deadline !== null`:
     - Вычислить `$outboundMs = $context->deadline->outboundBudgetMs($localClassBudgetMs);`.
     - Если `$outboundMs === null` (дедлайн исчерпан до отправки запроса):
       - **НЕ отправлять HTTP-запрос**;
       - немедленно вернуть `WireResult::failure($context->operationId, null, ErrorCode::Timeout, Outcome::NotApplied, true, [['reason' => 'wire.deadline_exceeded']])`!
     - Иначе установить:
       - `$timeoutSeconds = $outboundMs / 1000.0;`
       - `$connectTimeoutSeconds = min($budget['connect'], $timeoutSeconds);`
       - заголовок `Deadline::HEADER => (string) $outboundMs`.
   - Если `$context->deadline === null`:
     - `$timeoutSeconds = $localClassBudgetSeconds;`
     - `$connectTimeoutSeconds = min($budget['connect'], $timeoutSeconds);`
     - заголовок `Deadline::HEADER => (string) $localClassBudgetMs`.
   - Сформировать исходящий дочерний W3C `traceparent`:
     - Если `$context->traceparent` валиден (`/^(00)-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/D` с ненулевыми `trace-id` и `parent-id`), сохранить `trace-id` и `flags` и сгенерировать **новый** 16-hex `child-span-id` (`bin2hex(random_bytes(8))`, перегенерировать если вдруг все нули).
     - Если `$context->traceparent` отсутствует или невалиден, сгенерировать свежий валидный W3C `traceparent` с `trace-id` из `str_replace('-', '', strtolower($context->correlationId))` (если не all-zero, иначе `bin2hex(random_bytes(16))`), новым `child-span-id` и `flags = '01'`.
     - Добавить заголовок `'traceparent' => $childTraceparent` к `headers` наряду с `'X-Correlation-Id' => $context->correlationId`.

### Шаг 5. Обновить `CorrelationContext`, `CorrelationId` и создать `WireDeadline` middleware
1. В `packages/runtime/src/Logging/CorrelationContext.php`:
   - Добавить приватные поля `?string $spanId = null;` и `?string $traceFlags = null;` (плюс `?Deadline $deadline = null;` или отдельный держатель дедлайна, очищаемый в `clear()`).
   - В `adopt(?string $incomingCorrelationId, ?string $traceparent = null): string`:
     - Строгий regex `/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/D` + проверка `$m[1] !== str_repeat('0', 32) && $m[2] !== str_repeat('0', 16)`.
     - При валидном входящем `traceparent`: сохранить `traceId = $m[1]`, `traceFlags = $m[3]`, сгенерировать локальный `spanId = bin2hex(random_bytes(8))` (не all-zero).
     - При отсутствии или malformed `traceparent`: сгенерировать свежий `traceId` (16 random bytes hex или корреляция без дефисов), `spanId` (8 random bytes hex), `traceFlags = '01'`. Никогда не бросать исключение на malformed входе!
   - Добавить методы:
     - `public function spanId(): ?string`
     - `public function traceFlags(): ?string`
     - `public function traceparent(): ?string` — возвращает `'00-'.$this->traceId.'-'.$this->spanId.'-'.($this->traceFlags ?? '01')` (или `null`, если контекст не инициализирован).
     - `public function childTraceparent(): ?string` — сохраняет `$this->traceId` и `$this->traceFlags`, генерирует **новый** 16-hex `child-span-id`.
     - `public function snapshot(): array{correlationId: ?string, traceId: ?string, spanId: ?string, traceFlags: ?string}` и `public function restore(array $snapshot): void` (пригодится для `finally` и `T36`).
   - В `clear()` сбрасывать все поля в `null`.
2. В `packages/runtime/src/Http/Middleware/CorrelationId.php`:
   - После `$this->context->adopt(...)` сохранить текущую логику эха `X-Correlation-Id` в ответе и очистку в `finally`.
   - При наличии `$this->context->traceparent()` не ломать существующие заголовки ответа и обеспечивать очистку в `finally`.
3. Создать `packages/runtime/src/Http/Middleware/WireDeadline.php`:
   - Хранит текущий `Deadline` запроса (или устанавливает его в scoped-объект/контейнер и атрибут `$request->attributes->set('edufy.deadline', $deadline)`).
   - Поддерживает параметр класса таймаута в сигнатуре `handle(Request $request, Closure $next, string $timeoutClass = 'default'): Response`:
     - локальный потолок: `$localMaxMs = $timeoutClass === 'sensitive' ? 8000 : 2000;`;
     - вычисляет `$deadline = Deadline::fromIncomingHeader($request->headers->get(Deadline::HEADER), $localMaxMs);`;
     - если входящий заголовок задан как `'0'` или бюджет уже исчерпан — может сразу завершать или прокидывать истёкший `Deadline`, гарантируя clamp сверху (`<= $localMaxMs`);
     - предоставляет статический/инжектируемый helper `current(): ?Deadline` и `applySqlTimeout(Connection $conn, string $timeoutClass = 'default'): void` (внутри активной `pgsql` транзакции выставляет `SELECT pg_catalog.set_config('statement_timeout', ?, true)` со значением `$deadline->sqlStatementTimeoutMs($timeoutClass).'ms'`);
     - в `finally` очищает текущий request-scoped `Deadline`.
4. В `packages/runtime/src/RuntimeServiceProvider.php`:
   - Зарегистрировать `WireDeadline` (scoped-сервис/middleware alias `'edufy.wire.deadline'` в роутере, не ломая существующий middleware pipeline и порядок `CorrelationId`).

### Шаг 6. Обновить существующие тесты и создать `packages/wire/tests/DeadlinePropagationTest.php`
1. Проверить `packages/wire/tests/ClientOverHttpTest.php`, `PrincipalClientTest.php`, `TransactionGuardTest.php`:
   - Если где-то результат `$client->call(...)` игнорировался без присваивания (теперь с `#[\NoDiscard]` это вызовет предупреждение PHP 8.5), присвоить/проверить возвращаемый `WireResult` (или использовать `(void)` только если тест намеренно проверяет побочный эффект, но предпочтительно явный assert на `WireResult`).
   - Убедиться, что существующие проверки заголовков не сломаны добавлением `Edufy-Deadline-Remaining-Ms` и `traceparent`.
2. Создать `packages/wire/tests/DeadlinePropagationTest.php`, покрывающий:
   - `Deadline::fromIncomingHeader()` зажимает входящий `999999` сверху до `2000` (`default`) и `8000` (`sensitive`), игнорирует мусор (`'abc'`, `'-5'`).
   - `Deadline::outboundBudgetMs()`: формула `min(localClassBudgetMs, remainingMs - 50)`, возврат `null` при `< 100ms`.
   - `WireClient::call()` при истёкшем `Deadline` (`fromRemainingMs(80)`) **не вызывает** HTTP-транспорт (0 исходящих запросов!) и возвращает `ErrorCode::Timeout`, `Outcome::NotApplied`, `retryable: true`.
   - `WireClient::call()` с активным `Deadline` передаёт заголовок `Edufy-Deadline-Remaining-Ms` (`<= remainingMs - 50`), выставляет `timeout = outboundMs / 1000.0` и `connect_timeout = min(0.5, timeout)`.
   - `WireClient::call()` пробрасывает `traceparent` с тем же `trace-id`, тем же `flags`, но **новым** `span-id` (отличным от родительского!).
   - Malformed входящий `traceparent` (`'00-00000000000000000000000000000000-1111111111111111-01'`, `'not-a-trace'`) безопасно заменяется свежим валидным W3C `traceparent` без ошибок.
   - `PersistentCurlTransport::SHARED_LOCK_DATA` содержит `CURL_LOCK_DATA_DNS` и `CURL_LOCK_DATA_CONNECT` и **НЕ** содержит `CURL_LOCK_DATA_COOKIE`; `PersistentCurlTransport::createClient()` возвращает `ClientInterface` и не подменяет явно переданный `$http` в `WireClient`.
   - Рефлексия подтверждает наличие атрибута `NoDiscard` на `WireClient::call`.

### Шаг 7. Записать `plan/core-ench/evidence/T28.json`
Собрать квитанцию по схеме `S00` §2; если `packages/wire` или `packages/runtime` добавили новые классы (требующие проверки `workspace check` / `ast-facts` на барьере), записать дельту в `canonical_metadata_deltas` для `T33`.

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

### Сохраняется без изменений поведения
- Все существующие тесты пакета `wire` (`KernelTest`, `ContractsTest`, `CanonicalFingerprintTest`, и др.) и пакета `runtime` (`ReadinessTest`, `RuntimeTest`, `FileSecretsTest`, и др.).
- Защита `wire.in_transaction` (`TransactionGuardTest`) остаётся первой проверкой до сетевого вызова.
- Формат JSON-конверта `CallContext::envelope()` не меняется (дедлайн и трейс живут строго в HTTP-заголовках).

### Намеренно обновляется
- `packages/wire/tests/ClientOverHttpTest.php`, `PrincipalClientTest.php`, `TransactionGuardTest.php`: приведение вызовов `$client->call(...)` к строгому использованию `WireResult` (под PHP 8.5 `#[\NoDiscard]`) и проверка новых заголовков `Edufy-Deadline-Remaining-Ms` / `traceparent`.

---

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T28

# 1. Полный пакет тестов wire (включая DeadlinePropagationTest, ClientOverHttpTest, PrincipalClientTest, TransactionGuardTest)
docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_wire --entrypoint bash tools -c 'cd packages/wire && vendor/bin/phpunit' \
  2>&1 | tee storage/hybrid/modernization/T28/package-wire.log

# 2. Полный пакет тестов runtime (включая CorrelationContext, CorrelationId, WireDeadline, RuntimeServiceProvider)
docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_runtime --entrypoint bash tools -c 'cd packages/runtime && vendor/bin/phpunit' \
  2>&1 | tee storage/hybrid/modernization/T28/package-runtime.log

# 3. Проверка write_scope и квитанции доказательств
php tools/bin/plan-check --verify-diff T28 \
  2>&1 | tee storage/hybrid/modernization/T28/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T28 \
  2>&1 | tee storage/hybrid/modernization/T28/plan-check-evidence.log
```

### Ожидаемые результаты
- Все команды завершаются с exit code `0`, `skipped = 0`, без предупреждений PHP 8.5 о проигнорированном `#[\NoDiscard]`.
- `DeadlinePropagationTest` подтверждает clamping дедлайна, ранний отказ `Timeout / NotApplied` без HTTP-вызова, child `span-id` в `traceparent` и отсутствие `CURL_LOCK_DATA_COOKIE`.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Новые параметры `CallContext` (`$deadline`, `$traceparent`) опциональны (`= null`), поэтому все 14 сервисов продолжают работать без правок вызывающего кода.
  - Серверы, ещё не читающие `Edufy-Deadline-Remaining-Ms` или `traceparent`, безопасно игнорируют эти HTTP-заголовки.
  - Если `curl_share_init_persistent` недоступен (например, нестандартная сборка PHP), `PersistentCurlTransport` мягко откатывается к обычному `GuzzleHttp\Client`.
- **Безопасный откат:**
  - Откат коммита `T28` не требует миграций БД или изменений контрактов (`contracts/` не затронуты).

---

## 8. Ловушки ревьюера

Чеклист обязательной проверки для `plan/core-ench/evidence/T28.json` (`reviewer_traps_verified`):

- [ ] Входящий `Edufy-Deadline-Remaining-Ms` в `Deadline::fromIncomingHeader()` / `WireDeadline` middleware всегда ограничен сверху локальным потолком операции (`2000ms` default, `8000ms` sensitive) — клиент не может запросить бесконечный таймаут.
- [ ] При истёкшем дедлайне до вызова (`outboundBudgetMs() === null`) `WireClient::call()` НЕ отправляет HTTP-запрос и возвращает `ErrorCode::Timeout` + `Outcome::NotApplied` (НЕ `Outcome::Unknown`).
- [ ] `PersistentCurlTransport` шарит только `CURL_LOCK_DATA_DNS` и `CURL_LOCK_DATA_CONNECT`; `CURL_LOCK_DATA_COOKIE` гарантированно исключён; явно переданный `$http` в `WireClient` не подменяется.
- [ ] Исходящий W3C `traceparent` сохраняет `trace-id` и `flags`, генерирует новый ненулевой 16-hex `child-span-id`, никогда не ломает запрос при malformed входе, не используется для авторизации и не попадает в JSON-конверт `CallContext::envelope()`.
- [ ] Метод `WireClient::call()` помечен атрибутом `#[\NoDiscard(...)]`, а `packages/wire/src/Client/WireResult.php` (из `read_scope`) не изменён.
- [ ] `git diff --name-only` строго внутри `write_scope` `T28` (не затронуты файлы `T26` и `GEN`-файлы).
