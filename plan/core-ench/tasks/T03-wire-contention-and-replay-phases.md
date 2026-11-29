---
id: T03
slug: wire-contention-and-replay-phases
wave: 1
kind: source
depends_on: [T01]
specs: [S00, S01]
audits: [WIRE, NEW]
evidence: plan/core-ench/evidence/T03.json
log_dir: storage/hybrid/modernization/T03
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T03: Неблокирующий `try_lock` (`409 command_in_progress`) и фазы `observeReplay` до `prepareCommand`

## 1. Цель и наблюдаемый дефект

В базовом снимке `6503d7ba675645364dd5475f927e4c42a0a94125` протокол Wire-команд содержит три взаимосвязанных дефекта конкурентности и повторного воспроизведения (`S01` §§1–4):

1. **Блокирующий advisory lock удерживает PHP-FPM воркеры и PostgreSQL-сессии (`packages/wire/src/Server/PostgresIdempotencyRegistry.php:46`):** `runCommand()` вызывает блокирующий `SELECT pg_advisory_xact_lock(hashtextextended(?, 6051))` с ключом `hash('sha256', $this->owner."\0".$this->activeKey)`. При ретрае той же команды во время выполнения первого запроса второй воркер висит в ожидании замка (либо падает по `lock_timeout` с неразличимым `503 unavailable`) вместо немедленного явного `409 command_in_progress` с `Retry-After: 1`.
2. **Вызов `prepareCommand()` на ветке replay (`packages/wire/src/Server/WireKernel.php:84`):** `WireKernel::handle()` вызывает `$this->handlers->prepareCommand($request, $hash, $binding)` безусловно до проверки существующего сохранённого исхода `$this->registry->find(...)` (который происходит только в `dispatch()` на `L112`). При этом нельзя просто удалить шаг перед `runCommand()`, потому что:
   - `RunRequestsHandlers::revalidate()` (`modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php:143-152`) и `RunRequestWireTest.php:187-208,314` требуют актуальной проверки `consent`/`entitlement` вне SQL-транзакции и заполненного контекста `$run`/`$handle` на replay;
   - `ReviewerAdmissionHandlers.php:36-46` и `ReviewerPreparation.php:47-165` опираются на `$pending`/`$final`, подготовленные до входа в `ReviewerCommandRegistry::runCommand()`.
3. **Флейки-тест конкурентности (`modules/commerce/Billing/tests/Feature/Reservations/WireDurabilityTest.php:272-324`):** тест запускает 3 `pcntl_fork` процесса без детерминированного барьера удержания замка и ожидает, что все 3 синхронно дождутся блокирующего lock и получат `200` (2 реплея), что ломается при переходе на fast-fail `try_lock` и не доказывает поведение при активной конкуренции и аварийном падении (crash).

## 2. Предусловия и обязательное чтение

Предусловия: `depends_on: [T01]` (`plan/core-ench/evidence/T01.json` имеет `status: "done"`).

Обязательно прочитать перед началом правок:
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–3, §5.
2. `plan/core-ench/specs/S01-wire-command-lifecycle.md`:
   - `§1` (`L15-54`) — контракт `ErrorCode::CommandInProgress = 'command_in_progress'`, HTTP `409`, `retryable = true`, `outcome = unknown`, заголовок `Retry-After: 1`, reader-first rollout guard;
   - `§2` (`L55-91`) — неблокирующий `pg_try_advisory_xact_lock`, сохранение seed `6051` и формулы ключа, защита `runCommand()` от записи busy-ответа;
   - `§3` (`L92-142`) — целевой жизненный цикл `WireKernel`, контракт `HandlerRegistry::observeReplay()`;
   - `§4` (`L143-153`) — детерминированный сценарий конкурентности и crash-освобождения;
   - `§5` (`L154-160`) — чеклист ловушек ревьюера.
3. `plan/core-ench/decisions.md` — решения `D02`, `D03`.
4. `read_scope` задачи (из `plan/core-ench/write-scopes.json`):
   - `modules/files/Files/src/Application/Prepare/PreparedStatus.php` (строка `40` — идентичная формула `hashtextextended(?, 6051)`!)
   - `modules/school/Contingent/tests/Feature/Enrollment/ConcurrentEnrollmentTest.php` (доменный замок seed `0` — не трогать!)
5. Также прочитать (входят в `modify` задачи):
   - `packages/wire/src/Server/AtomicIdempotencyRegistry.php` (read-only — НЕ в `write_scope`!)
   - `modules/ai/AiCore/src/AiCoreServiceProvider.php:451-475` (read-only — НЕ в `write_scope`, важно для корректной работы `RunRequestsHandlers` на replay!).

## 3. Строгий `write_scope` и границы

Точные пути из `plan/core-ench/write-scopes.json` (`uses_gen_set: false`):

- **`modify`:**
  - `packages/wire/src/Server/WireKernel.php`
  - `packages/wire/src/Server/PostgresIdempotencyRegistry.php`
  - `packages/wire/src/Server/HandlerRegistry.php`
  - `packages/wire/src/ErrorCode.php`
  - `packages/wire/src/WireException.php`
  - `packages/wire/src/Client/WireClient.php`
  - `packages/wire/src/Client/WireResult.php`
  - `packages/wire/tests/KernelTest.php`
  - `packages/wire/tests/ContractsTest.php`
  - `packages/wire/tests/PrincipalClientTest.php`
  - `packages/wire/README.md`
  - `contracts/_shared/errors.json`
  - `contracts/_shared/error.schema.json`
  - `contracts/README.md`
  - `modules/commerce/Billing/tests/Feature/Reservations/WireDurabilityTest.php`
  - `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php`
  - `modules/ai/AiCore/tests/Feature/Boundary/RunRequestWireTest.php`
  - `modules/government/Government/src/Presentation/Internal/ReviewerAdmissionHandlers.php`
  - `modules/government/Government/src/Application/Vetting/ReviewerCommandRegistry.php`
  - `modules/government/Government/src/Application/Vetting/ReviewerPreparation.php`
  - `modules/government/Government/tests/Feature/Vetting/ReviewerPreparationOwnerTest.php`
- **`create`:**
  - `tools/tests/wire-command-contention.php`
- **`evidence`:**
  - `plan/core-ench/evidence/T03.json`
- **`read_scope`:**
  - `modules/files/Files/src/Application/Prepare/PreparedStatus.php`
  - `modules/school/Contingent/tests/Feature/Enrollment/ConcurrentEnrollmentTest.php`

### Не трогать / Out-of-Scope
- `packages/wire/src/Server/AtomicIdempotencyRegistry.php` — не входит в `write_scope`; сигнатура `PostgresIdempotencyRegistry::runCommand()` обязана оставаться LSP-совместимой с `AtomicIdempotencyRegistry::runCommand(string $caller, string $operationId, callable $operation): WireResponse`.
- `modules/ai/AiCore/src/AiCoreServiceProvider.php` — не входит в `write_scope` (см. Шаг 5 ниже о том, как `RunRequestsHandlers` корректно работает без правки сервис-провайдера).
- `modules/files/Files/src/Application/Prepare/PreparedStatus.php` — только чтение; формула ключа `hash('sha256', $owner."\0".$caller."\0".$operationId)` и seed `6051` остаются неизменными.
- `modules/school/Contingent/` — доменный advisory lock `enrollment:<school>:<student>` (seed `0`) не трогается.
- Канонизация JCS (`JsonCanonicalizer` / `jcs-sha256-v1:`) и расширение колонок `input_hash` — это `T10` и `T19` (не делать в `T03`).
- Persistent cURL transport и deadlines `X-Edufy-Deadline-Ms` — это `T28` (не делать в `T03`).
- Любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json` (включая экспортированные OpenAPI-контракты `contracts/<owner>/http/v1/openapi.generated.json`) — обновляются на барьере `T08`.

## 4. Пошаговая инструкция реализации

### Шаг 1. Reader-First: добавить `command_in_progress` в каталог ошибок, `ErrorCode`, `WireException`, `WireResult` и `WireClient`
1. **`contracts/_shared/errors.json`:** добавить запись после `idempotency_conflict`:
   ```json
   {
     "code": "command_in_progress",
     "http": 409,
     "retryable": true,
     "outcome": "unknown",
     "client_only": false
   }
   ```
2. **`contracts/_shared/error.schema.json`:** добавить `"command_in_progress"` в `properties.code.enum` (`L18-29`).
3. **`contracts/README.md` и `packages/wire/README.md`:** задокументировать `command_in_progress` (HTTP `409`, `retryable = true`, `outcome = unknown`, `Retry-After: 1`, не записывается в `*_wire_commands`, `WireClient` не делает автоповторов, и описать reader-first rollout через `WIRE_IDEMPOTENCY_FAIL_FAST`).
4. **`packages/wire/src/ErrorCode.php`:**
   - Добавить `case CommandInProgress = 'command_in_progress';`.
   - `http()`: добавить `self::CommandInProgress` в ветку `409`.
   - `retryable()`: добавить `self::CommandInProgress` в список retryable (`[self::CommandInProgress, self::RateLimited, self::Unavailable, self::Timeout]`).
   - `defaultOutcome()`: добавить `self::CommandInProgress` в список `Outcome::Unknown` (`[self::CommandInProgress, self::Timeout, self::ContractViolation]`).
   - `forHttpStatus(409)` оставить `self::Conflict` (fallback для не-Wire 409).
5. **`packages/wire/src/WireException.php`:** убедиться, что `new WireException(ErrorCode::CommandInProgress)` допустим (`clientOnly() === false`), и при необходимости добавить опциональный `public readonly ?int $retryAfterSeconds = null` в конце конструктора (по умолчанию `null`, либо `1` для `CommandInProgress`).
6. **`packages/wire/src/Client/WireResult.php`:**
   - Добавить в конец конструктора и `WireResult::failure(...)` опциональное свойство `public ?int $retryAfterSeconds = null` (по умолчанию `null`, чтобы 100% существующих вызовов `WireResult::failure(...)` остались совместимыми).
7. **`packages/wire/src/Client/WireClient.php`:**
   - В `call()` (`L118-141`): парсить заголовок `Retry-After` (положительное целое число секунд, иначе `null`), передавать в `WireResult::failure(..., retryAfterSeconds: $retryAfter)` для error-ответов (включая `409 command_in_progress` и `429 rate_limited`).
   - **Строго сохранить:** `WireClient` **никогда не выполняет автоматических повторов** при `command_in_progress`!

### Шаг 2. Перевести `PostgresIdempotencyRegistry` на неблокирующий `pg_try_advisory_xact_lock` с Rollout Guard
В `packages/wire/src/Server/PostgresIdempotencyRegistry.php`:
1. Добавить в конец конструктора опциональный параметр:
   ```php
   private readonly ?bool $failFastOnContention = null,
   ```
   Вычислять эффективный режим: если `$this->failFastOnContention !== null`, использовать его; иначе читать `getenv('WIRE_IDEMPOTENCY_FAIL_FAST')` — при значении `'0'` / `'false'` / `'off'` использовать `false` (блокирующий `pg_advisory_xact_lock` для reader-first rolling deploy), во всех остальных случаях по умолчанию `true`.
2. В `runCommand(string $caller, string $operationId, callable $operation): WireResponse` (сигнатура остаётся строго совместимой с `AtomicIdempotencyRegistry`!):
   - Формулу ключа и seed **НЕ МЕНЯТЬ**: `$lockKey = hash('sha256', $this->owner."\0".$this->activeKey);`, seed `6051`.
   - Если эффективный `failFastOnContention === true`:
     ```php
     $rows = ($this->query)(
         'SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6051)) AS acquired',
         [$lockKey],
     );
     $acquired = in_array($rows[0]->acquired ?? false, [true, 't', '1', 1], true);
     if (! $acquired) {
         throw new WireException(ErrorCode::CommandInProgress, outcome: Outcome::Unknown, retryAfterSeconds: 1);
     }
     ```
     **Почему `throw new WireException(ErrorCode::CommandInProgress, ...)` внутри `($this->transaction)(...)` оптимален:**
     - `($this->transaction)(...)` автоматически откатывает пустую SQL-транзакцию (ничего не записывается в `*_wire_commands`, `$operation()` не вызывается, `remember()` не вызывается);
     - `WireKernel::handle()` перехватывает `WireException` (строка `L91`), имеет точные `$operationId` и `$correlationId`, и формирует канонический `WireResponse(409, ..., ['Retry-After' => '1'])`;
     - Не требуется менять интерфейс `AtomicIdempotencyRegistry` (который вне `write_scope`!).
   - Если `failFastOnContention === false`: сохранить прежний `($this->query)('SELECT pg_advisory_xact_lock(hashtextextended(?, 6051))', [$lockKey]);`.
   - В `remember()`: добавить защиту, что `ErrorCode::CommandInProgress` (`$outcome->status === 409 && ($outcome->body['code'] ?? null) === ErrorCode::CommandInProgress->value`) **никогда не записывается** (бросать `LogicException`).

### Шаг 3. Разделить фазы `observeReplay` и `prepareCommand` в `HandlerRegistry` и `WireKernel`
1. **`packages/wire/src/Server/HandlerRegistry.php`:**
   - Добавить поле `/** @var array<string, callable(OperationRequest, string, string): void> */ private array $replayObservers = [];`.
   - Расширить `bind()` опциональным 6-м параметром `?callable $observeReplay = null` (сохраняя имена существующих параметров `authorize`, `prepare`, `revalidate` для named arguments в `AiCoreServiceProvider.php:459-460`!):
     ```php
     public function bind(
         string $operationId,
         callable $handler,
         ?callable $authorize = null,
         ?callable $prepare = null,
         ?callable $revalidate = null,
         ?callable $observeReplay = null,
     ): void
     ```
   - Добавить методы:
     - `public function hasReplayObserver(string $operationId): bool`
     - `public function observeReplay(OperationRequest $request, string $hash, string $binding): void` — вызывает зарегистрированный `$observeReplay($request, $hash, $binding)` (если отсутствует — no-op).
2. **`packages/wire/src/Server/WireKernel.php`:**
   - В `error(...)` (`L176-182`): добавить опциональный параметр `array $headers = []` (или автоматически добавлять `'Retry-After' => (string) ($retryAfter ?? 1)` при `$code === ErrorCode::CommandInProgress`):
     ```php
     $headers = $code === ErrorCode::CommandInProgress ? ['Retry-After' => (string) max(1, $retryAfterSeconds ?? 1)] : [];
     return new WireResponse((int) $code->http(), [...], $headers);
     ```
     В `catch (WireException $error)` (`L91-92`) передавать `$error->retryAfterSeconds`.
   - В `handle()` (`L77-90`) реализовать точный 4-фазный жизненный цикл из `S01` §3:
     ```php
     if ($op->isCommand()) {
         $binding = $this->handlers->authorizationBinding($request);
         if ($binding === null || $binding === '') {
             return $this->error(ErrorCode::NotImplemented, $operationId, $correlationId);
         }
         // Read-only lookup ДО prepareCommand() и строго вне SQL-транзакции.
         $preStored = $this->registry->find($caller->service, $operationId);
         if ($preStored !== null) {
             if ($preStored->authorizationBinding === null || ! hash_equals($preStored->authorizationBinding, $binding)) {
                 return $this->error(ErrorCode::Forbidden, $operationId, $correlationId);
             }
             if (! hash_equals($preStored->inputHash, $hash)) {
                 return $this->error(ErrorCode::IdempotencyConflict, $operationId, $correlationId);
             }
             // Ветка REPLAY: prepareCommand() НЕ вызывается; запускается только read-only observeReplay().
             $this->handlers->observeReplay($request, $hash, $binding);
         } else {
             // Ветка FRESH: подготовка вне SQL-транзакции.
             $this->handlers->prepareCommand($request, $hash, $binding);
         }
     }
     ```
   - В `dispatch()` (`L108-123`): сохранить вызов `$this->handlers->revalidateCommand($request, $binding)` и повторный `$this->registry->find($caller->service, $operationId)` под `try_lock` (на случай гонки с другим воркером между `$preStored === null` и захватом замка!), а также проверку `authorizationBinding` (`403`) и `inputHash` (`409 idempotency_conflict`).
   - В `dispatch()` (`L128`): убедиться, что `WireException(ErrorCode::CommandInProgress)` имеет `$e->error->retryable() === true`, следовательно `remember()` **никогда** не вызывается для него.

### Шаг 4. Обновить `Government` (`ReviewerAdmissionHandlers`, `ReviewerCommandRegistry`, `ReviewerPreparation`)
1. **`modules/government/Government/src/Application/Vetting/ReviewerPreparation.php`:**
   - Добавить публичный read-only метод `public function observeReplay(OperationRequest $request, #[SensitiveParameter] ReviewerActorContext $context, array $initial, string $hash): array`:
     - Вызывает `VettingOwnerReads::outsideTransaction()`.
     - Читает существующий `VettingApprovalIntent` через `$this->find($request->operationId)` (без `INSERT`, без вызова `$this->files->prepare()` и без `$this->files->status()`!).
     - Если `$intent === null` → `throw new WireException(ErrorCode::NotFound)`.
     - Проверяет `$this->binding($intent, $request, $initial)`, `hash_equals($intent->input_hash, $this->actorHash($initial, $hash))` (иначе `IdempotencyConflict`), `ReviewerAdmission::matchesSnapshot($intent->snapshot, $initial['snapshot'], $intent->state === 'approved')` (иначе `StaleRevision`).
     - Возвращает `$this->refresh($request, $context, $initial, $intent)` (заполняет `$final` для `revalidate()` без каких-либо мутаций!).
   - В `ReviewerPreparation::prepare()`: в `self::fence($request->operationId)` оставить существующий flow для fresh-подготовки, а при конкурентном `runCommand` `ReviewerCommandRegistry` делегирует в обновлённый `PostgresIdempotencyRegistry` (который использует `pg_try_advisory_xact_lock` с `failFastOnContention`).
2. **`modules/government/Government/src/Presentation/Internal/ReviewerAdmissionHandlers.php`:**
   - Зарегистрировать 6-й коллбек `observeReplay` в `$handlers->bind('government.vetting.approve', ..., observeReplay: ...)`:
     - `prepare` записывает `$pending = ['mode' => 'prepare', 'request' => $request, 'hash' => $hash];`
     - `observeReplay` записывает `$pending = ['mode' => 'replay', 'request' => $request, 'hash' => $hash];`
   - В замыкании `ReviewerCommandRegistry`: при `$pending['mode'] === 'replay'` вызывать `$final = $this->preparation->observeReplay($request, $context, $initial, $hash);`, иначе `$final = $this->preparation->prepare($request, $context, $initial, $hash);`.
3. **`modules/government/Government/src/Application/Vetting/ReviewerCommandRegistry.php`:**
   - Сохранить делегирование в `PostgresIdempotencyRegistry` (при необходимости пробрасывать `failFastOnContention` из конструктора по умолчанию `null` → env/true). Убедиться, что `WireException(ErrorCode::CommandInProgress)` пробрасывается из `runCommand()` наружу в `WireKernel` без записи в `gov_wire_commands`.

### Шаг 5. Обновить `AiCore` (`RunRequestsHandlers.php`) без изменения `AiCoreServiceProvider.php`
> **Критическая особенность `write_scope`:** `modules/ai/AiCore/src/AiCoreServiceProvider.php` НЕ входит в `write_scope` `T03` и вызывает `$handlers->bind('ai.runs.request', ..., prepare: ..., revalidate: ...)` без аргумента `observeReplay`. При этом `WireKernel` на ветке `$preStored !== null` **НЕ вызывает** `prepareCommand()`.

Чтобы на ветке replay `RunRequestsHandlers::prepare()` **никогда не вызывался**, а все инварианты `RunRequestWireTest` (включая `test_current_membership_entitlement_and_consent_are_required_on_admission_and_replay` и `assertAuthorityOutsideTransactions()`) оставались 100% зелёными:
1. В `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php`:
   - Добавить публичный метод `public function observeReplay(OperationRequest $request, string $hash, string $binding): void`, который:
     - читает `RunRequestAdmission` (read-only `first()`, без `DB::transaction`, без `pg_advisory_xact_lock(..., 6052)` и без `INSERT`!),
     - проверяет `$this->assertBinding($admission->input_hash, $admission->authorization_binding, $hash, $binding)`,
     - конструирует `$run` с `operationId: $admission->run_operation_id`,
     - проверяет существование `AiTask` (иначе `WireException(ErrorCode::NotFound)`),
     - перепроверяет текущие `entitlement`/`consent` вне SQL-транзакции (через read-only вызов `$this->runner->run($run)` для уже существующего `operationId`, который не создаёт новую задачу и не вызывает `CommerceReservations::reserve()`) и сохраняет `$this->prepared[$request] = [...$context, 'run' => $run, 'handle' => $handle]`.
   - В `authorize(OperationRequest $request)` (после построения `$run`, `$binding` и записи `$this->prepared[$request]`):
     - выполнить read-only проверку `$stored = $this->outcomes->find($request->caller->service, $request->operationId)`.
     - Если `$stored !== null` И `$stored->authorizationBinding !== null` И `hash_equals($stored->authorizationBinding, $binding)`:
       - прочитать `RunRequestAdmission` read-only (`first()`), если найден — построить `$replayRun` с `operationId: $admission->run_operation_id`;
       - внутри `$this->tenant->runFor($key, ...)`: найти `AiTask` по `operation_id`; если `AiTask` отсутствует → `throw new WireException(ErrorCode::NotFound)`;
       - если `hash_equals((string) $task->request_hash, $replayRun->requestHash())` (т.е. вход совпадает — это настоящий replay, а не `409 idempotency_conflict` с изменённым промптом!), вызвать `$handle = $this->runner->run($replayRun)` (строго вне SQL TX — проверяет `consent` и `entitlement`!) и сохранить `['run' => $replayRun, 'handle' => $handle]` в `$this->prepared[$request]`.
       - (Если `requestHash` не совпадает, ничего не бросать из `authorize()` — сразу после возврата `WireKernel` сравнит `$preStored->inputHash` с `$hash` и вернёт точный `409 idempotency_conflict`!)
   - В `observeReplay()`: если `$this->prepared[$request]['handle'] !== null`, не дублировать вызов `$this->runner->run()` повторно (идемпотентность при будущем явном подключении `observeReplay:` в `AiCoreServiceProvider`).
   - В `prepare()` добавить защитную проверку/счётчик: на replay `WireKernel` сюда больше вообще не заходит!

### Шаг 6. Обновить тесты и создать детерминированный `tools/tests/wire-command-contention.php`
1. **`packages/wire/tests/ContractsTest.php`:** проверка `errors.json == ErrorCode::cases()` автоматически покроет `command_in_progress`; добавить явную проверку валидации примера error envelope с `code = "command_in_progress"`, `retryable = true`, `outcome = "unknown"` против `contracts/_shared/error.schema.json`.
2. **`packages/wire/tests/KernelTest.php`:**
   - Добавить тест: на ветке replay `prepareCommand()` вызывается `0` раз, `observeReplay()` вызывается `1` раз (вне SQL TX), `revalidateCommand()` вызывается под замком; если `revalidateCommand()` возвращает `false` (отозванные права) → возвращается `403`, а НЕ сохранённый `200`!
   - Добавить тест: при `WireException(ErrorCode::CommandInProgress)` возвращается `409`, `code = "command_in_progress"`, `retryable = true`, `outcome = "unknown"`, заголовок `Retry-After: 1`, и `registry->remember()` НЕ вызывается.
3. **`packages/wire/tests/PrincipalClientTest.php`:**
   - Проверить, что `WireClient::call()` при получении `409 command_in_progress` с `Retry-After: 1` возвращает `WireResult` с `error = ErrorCode::CommandInProgress`, `retryable = true`, `outcome = Outcome::Unknown`, `mustReconcile() === true`, `retryAfterSeconds === 1`, и делает **ровно 1 HTTP-запрос** (0 автоповторов!).
4. **`modules/commerce/Billing/tests/Feature/Reservations/WireDurabilityTest.php` (`L272-324`):**
   - Заменить недетерминированную гонку 3 процессов на детерминированный сценарий с явным барьером удержания `pg_advisory_xact_lock(hashtextextended(?, 6051))` (через дочерний процесс / отдельное PDO-соединение):
     - Процесс A удерживает замок операции `capture` → Процесс B вызывает ту же операцию и за `< 250 ms` получает `409`, `code = "command_in_progress"`, `retryable = true`, `outcome = "unknown"`, заголовок `Retry-After: 1`, в `bil_wire_commands` `0` строк.
     - Процесс A фиксирует операцию (commit) → Процесс B повторяет тот же `operation_id` и получает `200`, `Edufy-Idempotent-Replay: true`, ровно `1` debit в `bil_credit_entries`, баланс `7.5000`.
     - Аварийный сценарий: процесс A держит замок и завершается (`SIGKILL` / rollback) → процесс B успешно исполняет и фиксирует команду с тем же `operation_id`.
5. **`modules/ai/AiCore/tests/Feature/Boundary/RunRequestWireTest.php`:**
   - Добавить проверку, что на replay `RunRequestsHandlers::prepare()` НЕ вызывается (подтверждается отсутствием блокировки/записи в `prepare` и `CommerceReservations::reserve()->once()`), тогда как отозванный consent/entitlement всё равно возвращает `403`.
6. **`modules/government/Government/tests/Feature/Vetting/ReviewerPreparationOwnerTest.php`:**
   - Добавить проверку, что на replay `government.vetting.approve` используется `observeReplay` (не вызывается `Files::prepare()` повторно), а при удержании замка `6051` второй запрос немедленно получает `409 command_in_progress` с `Retry-After: 1`.
7. **`tools/tests/wire-command-contention.php` (новый скрипт):**
   - Live-PG доказательство с двумя реальными PDO-соединениями против `PostgresIdempotencyRegistry` + `WireKernel`:
     1. Соединение A удерживает `pg_advisory_xact_lock(hashtextextended(hash('sha256', $owner."\0".$caller."\0".$opId), 6051))` внутри открытой TX → Соединение B вызывает `WireKernel::handle()` → `< 250 ms`, `409`, `command_in_progress`, `Retry-After: 1`, `0` записей в таблице wire-команд.
     2. Соединение A откатывает/рвёт сессию (`$pdoA = null`) → замок освобождается → Соединение B успешно исполняет команду (`200`, `1` запись).
     3. Повторный вызов на Соединении B → `200`, `Edufy-Idempotent-Replay: true`, счётчик вызовов `prepareCommand` === `1` (на replay не вызывался), `observeReplay` === `1`.
     4. Проверка rollout guard (`failFastOnContention: false` / `WIRE_IDEMPOTENCY_FAIL_FAST=0`): режим ожидания по-прежнему использует `pg_advisory_xact_lock` для безопасного rolling deploy.

### Шаг 7. Записать `canonical_metadata_deltas` в `plan/core-ench/evidence/T03.json`
```json
"canonical_metadata_deltas": [
  {
    "target_barrier": "T08",
    "kind": "contracts_export",
    "reason": "contracts/_shared/errors.json and contracts/_shared/error.schema.json updated with command_in_progress",
    "commands": [
      "php tools/bin/contracts check"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Намеренно обновляются:**
  - `modules/commerce/Billing/tests/Feature/Reservations/WireDurabilityTest.php:272-324` — замена недетерминированной гонки 3 процессов (рассчитанной на блокирующий `pg_advisory_xact_lock`) на детерминированный тест fast-fail `409 command_in_progress` + последующий replay `200` + crash-recovery.
  - `packages/wire/tests/ContractsTest.php`, `KernelTest.php`, `PrincipalClientTest.php` — расширение проверок на `command_in_progress`, `Retry-After` и `observeReplay`.
  - `modules/ai/AiCore/tests/Feature/Boundary/RunRequestWireTest.php` и `modules/government/Government/tests/Feature/Vetting/ReviewerPreparationOwnerTest.php` — добавление ассертов на `observeReplay` и `409 command_in_progress`.
- **Сохраняются без изменений:**
  - `modules/school/Contingent/tests/Feature/Enrollment/ConcurrentEnrollmentTest.php` (доменный lock seed `0`).
  - `modules/files/Files/src/Application/Prepare/PreparedStatus.php:40` (совместимость ключа и seed `6051`).
  - Все существующие тесты `RunRequestWireTest` (`test_request_requires_principal_school_and_operation_on_every_replay`, `test_changed_input_actor_and_scope_cannot_adopt_an_operation`, `test_current_membership_entitlement_and_consent_are_required_on_admission_and_replay`, `test_unknown_reservation_retains_binding_and_reconciles_the_same_operation_outside_locks`, `test_lost_wire_receipt_recovers_the_committed_task_without_repeating_dispatch`).

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T03

php tools/tests/wire-command-contention.php \
  2>&1 | tee storage/hybrid/modernization/T03/wire-command-contention.log

tools/bin/suite commerce Billing integration --filter=WireDurabilityTest \
  2>&1 | tee storage/hybrid/modernization/T03/billing-wire-durability.log

tools/bin/suite ai AiCore integration --filter=RunRequestWireTest \
  2>&1 | tee storage/hybrid/modernization/T03/ai-run-request-wire.log

tools/bin/suite government Government integration --filter=ReviewerPreparationOwnerTest \
  2>&1 | tee storage/hybrid/modernization/T03/gov-reviewer-preparation.log

php tools/bin/plan-check --verify-evidence T03 \
  2>&1 | tee storage/hybrid/modernization/T03/verify-evidence.log

php tools/bin/plan-check --verify-diff T03 \
  2>&1 | tee storage/hybrid/modernization/T03/verify-diff.log
```

Дополнительно прогнать unit-тесты пакета `packages/wire` (через `php tools/bin/test` или vendor phpunit контейнера `tools`) и `tools/bin/suite school Contingent integration --filter=ConcurrentEnrollmentTest` (подтвердить, что доменный замок seed `0` не сломан), записав логи в `storage/hybrid/modernization/T03/`.

## 7. Совместимость и безопасный откат

- **Reader-first rollout:** на этапе выкатки достаточно задать `WIRE_IDEMPOTENCY_FAIL_FAST=0` до обновления всех клиентов `WireClient` — сервер сохранит блокирующий `pg_advisory_xact_lock`, пока все клиенты не получат `ErrorCode::CommandInProgress`. После выкатки клиентов флаг снимается (default `true`).
- Откат в проде без релиза кода: выставить `WIRE_IDEMPOTENCY_FAIL_FAST=0` (возвращает блокирующий lock мгновенно).

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `plan/core-ench/evidence/T03.json` (`reviewer_traps_verified`):

- [ ] `WireClient` не выполняет автоповторов при `409 command_in_progress` и парсит `Retry-After` в `WireResult::$retryAfterSeconds`.
- [ ] Формула ключа `hash('sha256', $this->owner."\0".$this->activeKey)` и seed `6051` побайтово совпадают с `modules/files/Files/src/Application/Prepare/PreparedStatus.php:40`.
- [ ] `409 command_in_progress` никогда не записывается в `*_wire_commands` (`remember()` не вызывается, пустая транзакция откатывается).
- [ ] `Contingent` `ConcurrentEnrollmentTest` зелёный и его доменный lock (seed `0`) не изменялся.
- [ ] На ветке replay `prepareCommand()` не вызывается (подтверждено в `KernelTest`, `wire-command-contention.php`, `RunRequestWireTest` и `ReviewerPreparationOwnerTest`).
- [ ] `revalidateCommand()` на replay при отозванных правах возвращает `403`, а не сохранённый `200`/`202`.
- [ ] В `WireDurabilityTest.php` и `tools/tests/wire-command-contention.php` используется детерминированный барьер удержания lock, а не случайная гонка 3 процессов; проверен также crash/rollback освобождения замка.
- [ ] `AtomicIdempotencyRegistry.php`, `AiCoreServiceProvider.php` и все `GEN`-файлы не затронуты; `plan-check --verify-diff T03` прошёл с `exit 0`.
