# S03: Дедлайны (`Edufy-Deadline-Remaining-Ms`), W3C `traceparent` и `curl_share_init_persistent`

> **Применяется к задачам:** `T28` (WireClient + Middleware), `T35` (AiCore fan-out budget), `T36` (Carrier trace propagation)
> **Реальные исходники (`6503d7ba6`):**
> - `packages/wire/src/Client/WireClient.php:23-143`
> - `packages/wire/src/Client/WireResult.php:11-53`
> - `packages/runtime/src/Logging/CorrelationContext.php:17-24`
> - `packages/runtime/src/Http/Middleware/CorrelationId.php:15-30`
> - `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php:46-141`

## 1. Выравнивание таймаутов и формула `Edufy-Deadline-Remaining-Ms`

### Проблема снимка `6503d7ba6`
- `WireClient::BUDGETS`: `connect = 0.5s`, `default = 2.0s`, `sensitive = 8.0s`.
- `resource-budgets.json`: `runtime_statement = 5000ms` (длинее `default = 2.0s` → фантомные коммиты в окне 2.1–4.9s!).
- `ai.runs.request` (`sensitive = 8.0s`) делает до 6–7 последовательных downstream-вызовов без передачи остатка дедлайна (в худшем случае 10–16s > 8.0s).

### Целевая модель `Edufy\Wire\Deadline`

```php
<?php

declare(strict_types=1);

namespace Edufy\Wire;

final readonly class Deadline
{
    public const HEADER = 'Edufy-Deadline-Remaining-Ms';
    public const SAFETY_MARGIN_MS = 50;
    public const MIN_CALL_BUDGET_MS = 100;

    public function __construct(
        private float $expiresAtMonotonicNs,
    ) {}

    public static function fromRemainingMs(int $remainingMs): self
    {
        $clamped = max(0, $remainingMs);

        return new self(hrtime(true) + ($clamped * 1_000_000));
    }

    public function remainingMs(): int
    {
        $diffNs = $this->expiresAtMonotonicNs - hrtime(true);

        return $diffNs <= 0 ? 0 : (int) intdiv((int) $diffNs, 1_000_000);
    }

    /**
     * Вычисляет бюджет для следующего исходящего HTTP-вызова:
     * min(localClassBudgetMs, remainingMs - SAFETY_MARGIN_MS).
     * Если результат < MIN_CALL_BUDGET_MS — вызов не стартует (возврат Timeout/NotApplied!).
     */
    public function outboundBudgetMs(int $localClassBudgetMs): ?int
    {
        $available = $this->remainingMs() - self::SAFETY_MARGIN_MS;
        if ($available < self::MIN_CALL_BUDGET_MS) {
            return null;
        }

        return min($localClassBudgetMs, $available);
    }
}
```

### Правила проброса и ограничения на каждом hop
1. **На входе (Middleware `WireDeadline`):** читает заголовок `Edufy-Deadline-Remaining-Ms`, парсит положительное целое, **всегда ограничивает сверху** локальным максимумом класса операции (`default: 2000ms`, `sensitive: 8000ms`) — клиент не может запросить бесконечный таймаут!
2. **На SQL-выполнении:** внутри `default`-операции локальный `SET LOCAL statement_timeout` ограничивается `min(remainingMs - 100, 1500)` ms (строго меньше `2.0s` HTTP-бюджета!), а для `sensitive` — `min(remainingMs - 100, 5000)` ms (строго меньше `8.0s`).
3. **На исходящем вызове `WireClient::call()`:**
   - Если `Deadline` в `CallContext` уже исчерпан (`outboundBudgetMs(...) === null`) — HTTP-запрос **не отправляется**, немедленно возвращается `WireResult::failure($opId, null, ErrorCode::Timeout, Outcome::NotApplied, retryable: true)` (так как запрос гарантированно не покинул сервис!).
   - Иначе передаётся заголовок `Edufy-Deadline-Remaining-Ms: <outboundBudgetMs>` и `timeout = $outboundBudgetMs / 1000.0`.
   - `connect_timeout = min($budget['connect'], $outboundBudgetMs / 1000.0)`.

## 2. `#[\NoDiscard]` (PHP 8.5) на `WireClient::call()`

В PHP 8.5 атрибут `#[\NoDiscard]` на методе `WireClient::call()` (и статических фабриках `WireResult`) превращает случайное игнорирование результата (и статуса `Outcome::Unknown`) в ошибку/предупреждение PHP 8.5 и ошибку PHPStan 2.3:

```php
#[\NoDiscard('WireResult carries outcome (applied/not_applied/unknown) and must be inspected.')]
public function call(string $operationId, array $payload, CallContext $context): WireResult
```

## 3. PHP 8.5 `curl_share_init_persistent` в `PersistentCurlTransport`

> **Запрещено** шарить `CURL_LOCK_DATA_COOKIE`! Только `CURL_LOCK_DATA_DNS` и `CURL_LOCK_DATA_CONNECT` (плюс `CURL_LOCK_DATA_SSL_SESSION` при однородных TLS-конфигах, но безопасно начинать с DNS + CONNECT).

```php
<?php

declare(strict_types=1);

namespace Edufy\Wire\Client;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

final class PersistentCurlTransport
{
    public static function createClient(array $config = []): ClientInterface
    {
        $curlOptions = $config['curl'] ?? [];

        if (function_exists('curl_share_init_persistent')) {
            $share = curl_share_init_persistent([
                \CURL_LOCK_DATA_DNS,
                \CURL_LOCK_DATA_CONNECT,
            ]);
            $curlOptions[\CURLOPT_SHARE] = $share;
        }

        return new Client(array_merge([
            'http_errors' => false,
            'allow_redirects' => false,
        ], $config, [
            'curl' => $curlOptions,
        ]));
    }
}
```

- Если в конструктор `WireClient` передан явный `$http` (например, `DoubleServer` или mock в тестах) — используется переданный `$http` без подмены.

## 4. Сквозной W3C `traceparent` (HTTP + Outbox/Integration)

Формат W3C Trace Context v1: `00-<32-hex trace-id>-<16-hex parent-id>-<2-hex trace-flags>` (запрещены все нули в `trace-id` и `parent-id`).

### Правила генерации child span
1. **Входящий HTTP (`CorrelationId` middleware):**
   - Парсит `traceparent` по строгому regex `/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/D` (и проверяет, что `trace-id !== str_repeat('0', 32)` и `parent-id !== str_repeat('0', 16)`).
   - При некорректном/отсутствующем заголовке — генерирует свежий `trace-id` (16 random bytes hex) и `span-id` (8 random bytes hex), `flags = '01'`. Malformed `traceparent` **никогда** не вызывает 400/500 и никогда не влияет на авторизацию.
2. **Исходящий HTTP (`WireClient::call()`):**
   - Сохраняет текущий `trace-id` и `flags`, генерирует **новый** 16-hex `child-span-id` и отправляет заголовок `traceparent: 00-<trace-id>-<child-span-id>-<flags>` наряду с `X-Correlation-Id`.
3. **Асинхронная шина E1 (`T36`):**
   - `EventEnvelopeData` получает nullable поле `?string $traceparent = null` (не входит в business `payload` и не меняет бизнес-хеши!).
   - Новая nullable колонка `traceparent varchar(55) NULL` в `carrier_outbox` и `integration.publications`.
   - `OutboxWriter` записывает текущий `traceparent` (если валиден); `Relay` передаёт его в `integration.appendevt` (обратно-совместимая перегрузка с `DEFAULT NULL`); `FencedConsumer` перед вызовом `$handler($row)` открывает дочерний контекст в `CorrelationContext` с новым `span-id` и тем же `trace-id`, а в `finally` восстанавливает предыдущий контекст.

## 5. Бюджетирование fan-out в `AiCore` (`T35`)

Проблема в `RunRequestsHandlers.php:46-141`:
`authorize()` + `prepare()` выполняют до 6–7 последовательных вызовов (`Identity::accountId`, `School::inSchool`, `Commerce::isAgentEnabled`, `Identity::consent`, `Platform::erasureRequests` ×2, `Commerce::reserve`).

Целевые правила в `T35`:
1. Ввести per-request контейнер `RunRequestObservations` (живёт **строго в рамках одного HTTP-запроса** — НИКОГДА не кешируется в Redis/между запросами, чтобы не создавать окно утечки после отзыва согласия!).
2. Дедуплицировать повторные обращения к одному владельцу внутри одного запроса (`RunRequestsHandlers::authorize` → `StartAgentRun` → `RunDataAdmission`).
3. Пробрасывать `Deadline` из `WireDeadline` middleware во все downstream `CallContext`, проверяя остаток бюджета **до** старта `CommerceReservations::reserve()`. Если на момент `reserve` бюджет исчерпан — возвращать `Timeout / NotApplied` **до** резервирования кредитов!
4. Независимые read-only проверки (например, два scope-вызова `Platform::erasureRequests(school)` и `Platform::erasureRequests(platform)`) объединять или ограничивать по бюджету, не запуская зависимый `reserve` параллельно с `RunDataAdmission`.

## 6. Чеклист ловушек ревьюера
- [ ] Входящий `Edufy-Deadline-Remaining-Ms` всегда зажат локальным потолком операции (клиент не может раздуть таймаут).
- [ ] При истёкшем дедлайне до вызова `WireClient` возвращает `Outcome::NotApplied` (не `Unknown`), запрос не уходит в сеть.
- [ ] `CURL_LOCK_DATA_COOKIE` НЕ включён в `curl_share_init_persistent`.
- [ ] `traceparent` никогда не используется для авторизации, никогда не ломает обработку при malformed входе и не попадает в business payload событий E1.
- [ ] `RunRequestObservations` в AiCore не кеширует согласие между запросами.
