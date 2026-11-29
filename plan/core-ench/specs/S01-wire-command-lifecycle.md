# S01: Жизненный цикл Wire-команд, конкурентность (`409 command_in_progress`) и фазы Replay

> **Применяется к задачам:** `T03` (основная), `T12`, `T19`, `T28`
> **Реальные исходники (`6503d7ba6`):**
> - `packages/wire/src/Server/WireKernel.php:19-196`
> - `packages/wire/src/Server/PostgresIdempotencyRegistry.php:17-94`
> - `packages/wire/src/Server/HandlerRegistry.php:14-88`
> - `packages/wire/src/ErrorCode.php`
> - `packages/wire/src/Client/WireClient.php:23-143`
> - `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php:92-152`
> - `modules/government/Government/src/Presentation/Internal/ReviewerAdmissionHandlers.php:36`
> - `modules/files/Files/src/Application/Prepare/PreparedStatus.php:40`
> - `modules/commerce/Billing/tests/Feature/Reservations/WireDurabilityTest.php:272-322`

## 1. Контракт нового кода ошибки `command_in_progress`

Нельзя переиспользовать `conflict` или `idempotency_conflict` — оба объявлены как `retryable = false` в `ErrorCode.php` и `contracts/_shared/errors.json`.

### 1.1. Изменения в `packages/wire/src/ErrorCode.php` и `contracts/_shared/errors.json`

| Поле | Значение | Пояснение |
|---|---|---|
| Enum case | `ErrorCode::CommandInProgress = 'command_in_progress'` | Уникальный код конкурентного выполнения той же операции |
| HTTP Status | `409` | Соответствует IETF `Idempotency-Key` draft |
| `retryable()` | `true` | Клиент может повторить запрос с **тем же** `operation_id` (не автоматически в `WireClient`!) |
| `defaultOutcome()` | `Outcome::Unknown` | Другой процесс прямо сейчас может зафиксировать операцию |
| Заголовок ответа | `Retry-After: 1` | Сигнал вызывающему (или reconciler) о паузе 1 с |
| Запись в `*_wire_commands` | **ЗАПРЕЩЕНА** | Busy-ответ — не terminal outcome |

Пример HTTP-ответа `409 command_in_progress`:

```http
HTTP/1.1 409 Conflict
Content-Type: application/json
Retry-After: 1

{
  "code": "command_in_progress",
  "operation_id": "019ab340-1234-7000-8000-000000000001",
  "correlation_id": "019ab340-1234-7000-8000-000000000002",
  "retryable": true,
  "outcome": "unknown",
  "details": []
}
```

### 1.2. Reader-First совместимость (Rollout Guard)

Старые инстансы `WireClient` вызывают `ErrorCode::from($body['code'])` (`WireClient.php:131`). Если сервер начнёт отдавать `command_in_progress` до обновления клиентов, старый клиент упадёт с `ValueError`!

Поэтому:
1. **Клиент и общие схемы обновляются безусловно:** `ErrorCode::CommandInProgress` добавляется в `packages/wire/src/ErrorCode.php`, `contracts/_shared/errors.json` и `contracts/_shared/error.schema.json`. В `WireClient::call()` парсится заголовок `Retry-After` (попадает в `WireResult::$retryAfterSeconds`).
2. **Серверный переключатель в `PostgresIdempotencyRegistry`:** конструктор получает параметр `private readonly bool $failFastOnContention = true` (в сервисах читается из env `WIRE_IDEMPOTENCY_FAIL_FAST`, default `true` в новой версии; во время rolling deploy можно выставить `false` до выкатки новых клиентов, сохраняя блокирующий `pg_advisory_xact_lock`).

## 2. Неблокирующий SQL `pg_try_advisory_xact_lock` с сохранением seed `6051`

> **Критично:** `modules/files/Files/src/Application/Prepare/PreparedStatus.php:40` разделяет ту же формулу `hashtextextended(?, 6051)` и ключ `hash('sha256', $owner."\0".$caller."\0".$operationId)`. Формулу и seed **НЕ МЕНЯТЬ**!
> **Критично:** доменный замок `Contingent` (`enrollment:<school>:<student>`, seed `0`) **НЕ ТРОГАТЬ** — `ConcurrentEnrollmentTest.php:42` намеренно тестирует `wait_event_type = 'Lock'`.

```php
// packages/wire/src/Server/PostgresIdempotencyRegistry.php
$lockKey = hash('sha256', $this->owner."\0".$this->activeKey);

if ($this->failFastOnContention) {
    $rows = ($this->query)(
        'SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6051)) AS acquired',
        [$lockKey],
    );
    $acquired = (bool) ($rows[0]->acquired ?? false);
    if (! $acquired) {
        return new WireResponse(
            409,
            [
                'code' => ErrorCode::CommandInProgress->value,
                'operation_id' => $operationId,
                'correlation_id' => $correlationId,
                'retryable' => true,
                'outcome' => Outcome::Unknown->value,
                'details' => [],
            ],
            ['Retry-After' => '1'],
        );
    }
} else {
    ($this->query)('SELECT pg_advisory_xact_lock(hashtextextended(?, 6051))', [$lockKey]);
}
```

**Важнейшая ловушка `PostgresIdempotencyRegistry::runCommand()` (`L48-51`):**
Сейчас `runCommand()` бросает `LogicException` и откатывает транзакцию при `($response->body['outcome'] ?? null) === 'unknown'`. Для `409 command_in_progress` мы возвращаем `WireResponse` **ДО** вызова `$operation()` (транзакция ничего не изменяла — rollback/commit пустой транзакции безопасен; но чтобы не вызывать лишний `throw` внутри `runCommand`, верните `$rollbackResponse = $busyResponse` и откатите пустую транзакцию либо верните `$busyResponse` до вызова `$operation()` без вызова `remember()`). Никогда не вызывайте `remember()` для `command_in_progress`!

## 3. Целевой порядок фаз `WireKernel`: `observeReplay` vs `prepareCommand`

### Почему нельзя просто сделать ранний `return $stored` или перенести `prepareCommand` внутрь `runCommand`
1. `runCommand()` открывает SQL-транзакцию; `WireClient::refuseInsideTransaction` немедленно убьёт любой внешний вызов в `prepareCommand()` с ошибкой `wire.in_transaction`.
2. `AiCore\Presentation\Internal\RunRequestsHandlers::revalidate()` (`L143-152`) и `Government\Presentation\Internal\ReviewerAdmissionHandlers` (`L36`) **читают состояние**, заполненное на шаге подготовки (`$run`, `$handle`, `$final`). Если на replay просто пропустить подготовку и сразу войти в `revalidateCommand()`, `revalidate()` упадёт или вернёт ложный `403`!

### Целевой жизненный цикл (4 ветви)

```text
1. route + authenticate (401) + allowlist (403) + JSON/schema (422)
2. $binding = $this->handlers->authorizationBinding($request)      # текущие права актора (вне SQL TX)
3. $preStored = $this->registry->find($caller->service, $opId)     # read-only lookup (вне SQL TX)
4. IF $preStored !== null:
     # Ветка REPLAY: НЕ вызывать prepareCommand() (нет повторного reserve/create!)
     # Вызвать опциональный read-only observer, заполняющий контекст для revalidateCommand()
     $this->handlers->observeReplay($request, $hash, $binding)
     -> $this->registry->runCommand(..., fn () => $this->dispatch(...))
       -> под try_lock: revalidateCommand() -> повторный find() -> проверка binding (403) -> проверка hash (409) -> 200/202 + Edufy-Idempotent-Replay: true
   ELSE:
     # Ветка FRESH:
     $this->handlers->prepareCommand($request, $hash, $binding)    # вне SQL TX
     -> $this->registry->runCommand(..., fn () => $this->dispatch(...))
       -> под try_lock: revalidateCommand() -> повторный find() (на случай гонки с другим воркером!)
          -> если уже найден: проверка binding/hash -> replay
          -> иначе: $handler($request) + $this->registry->remember(...)
```

### Контракт `HandlerRegistry::observeReplay()`

```php
// packages/wire/src/Server/HandlerRegistry.php
/**
 * Optional read-only observation executed OUTSIDE the SQL transaction when a retained command outcome
 * already exists. Must NEVER perform side effects (no reserve, no create, no external mutation).
 *
 * @param  (callable(OperationRequest, string, string): void)|null  $observeReplay
 */
public function bind(
    string $operationId,
    callable $handler,
    ?callable $authorizer = null,
    ?callable $preparer = null,
    ?callable $revalidator = null,
    ?callable $observeReplay = null,
): void
```

- В `RunRequestsHandlers.php`: `observeReplay` загружает read-only существующий `admission` / `run` / `handle` без создания нового резерва в Commerce и без вызова LLM runner.
- В `ReviewerAdmissionHandlers.php` / `ReviewerPreparation.php`: `observeReplay` подгружает read-only состояние `$final` без повторной записи admission.
- Если `observeReplay` не зарегистрирован для операции, шаг является no-op, а `revalidateCommand()` работает как прежде.

## 4. Детерминированный тест конкурентности (замена флейки-теста `WireDurabilityTest.php:272`)

Нельзя полагаться на одновременный старт 3 случайных процессов (быстрая операция завершится до возникновения гонки).

### Обязательный сценарий `tools/tests/wire-command-contention.php` и обновления `WireDurabilityTest.php`
1. **Процесс A** открывает SQL-транзакцию, берёт `pg_advisory_xact_lock(hashtextextended(?, 6051))` (или держит барьер внутри handler через PG advisory barrier / named pipe) и сигнализирует о готовности.
2. **Процесс B** вызывает ту же команду с тем же `operation_id` → гарантированно получает `409`, `code = command_in_progress`, `retryable = true`, `outcome = unknown`, `Retry-After: 1` за время `< 250 ms` (значительно меньше `lock_timeout = 1000 ms`), **не** вызывает `prepareCommand` повторно после фиксации и **не** записывает строку в `*_wire_commands`.
3. **Процесс A** завершает транзакцию (commit) → освобождает замок.
4. **Процесс B** повторяет запрос с **тем же** `operation_id` → получает `200`, `Edufy-Idempotent-Replay: true`, ровно 1 debit в `bil_credit_entries`, ровно 1 запись в `bil_wire_commands`, баланс не изменился.
5. **Аварийное завершение (crash):** процесс A удерживает замок и завершается (`SIGKILL`/rollback) → транзакционный advisory lock освобождается PostgreSQL автоматически → процесс B с тем же `operation_id` успешно исполняет команду и фиксирует результат.

## 5. Чеклист ловушек ревьюера
- [ ] `WireClient` по-прежнему НЕ делает автоповторов при `409 command_in_progress`.
- [ ] Seed `6051` и ключ замка совпадают побайтово с `Files\Application\Prepare\PreparedStatus.php:40`.
- [ ] `Contingent` `ConcurrentEnrollmentTest` зелёный и не менял свой доменный замок (seed `0`).
- [ ] На ветке replay `prepareCommand()` НЕ вызывается (подтверждается счётчиком вызовов в `KernelTest` и `RunRequestWireTest`).
- [ ] `revalidateCommand()` на replay при отозванных правах возвращает `403`, а НЕ отдаёт сохранённый `200`!
- [ ] В `WireDurabilityTest.php` и `wire-command-contention.php` используется детерминированный барьер, а не `sleep`/гонка 3 процессов.
