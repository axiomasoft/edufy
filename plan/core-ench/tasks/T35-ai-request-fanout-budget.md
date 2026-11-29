---
id: T35
slug: ai-request-fanout-budget
wave: 9
kind: source
depends_on: [T33]
specs: [S00, S03]
audits: [WIRE, TX]
evidence: plan/core-ench/evidence/T35.json
log_dir: storage/hybrid/modernization/T35
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T35: Бюджетирование и дедупликация наблюдений в `ai.runs.request` под 8s sensitive deadline

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` обработка Wire-команды `ai.runs.request` (`sensitive` бюджет `8.0s` в `WireClient::BUDGETS`) выполняет каскад последовательных downstream-вызовов без дедупликации и без контроля остатка дедлайна:

1. `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php:46-141`:
   - `authorize()` (`L56, L72`) вызывает `ActorPrincipal::accountId()` (Identity) и `SchoolMembershipReader::inSchool()` (School).
   - `prepare()` (`L128`) вызывает `$this->runner->run($run)` (`StartAgentRun::run()`).
2. `modules/ai/AiCore/src/Application/Run/StartAgentRun.php:50-97`:
   - Вызывает `EntitlementPort::isAgentEnabled()` (`L61`, Commerce), `ResolveSubjectScope::resolve()` (`L65`), `RunDataAdmission::observe()` (`L67`), и затем `RunIntentGate::admit()` (`L93`, вызывает `CommerceReservations::reserve()`).
3. `modules/ai/AiCore/src/Application/Run/RunDataAdmission.php:23-43`:
   - Выполняет `ConsentService::current()` (`L30`, Identity), затем **два последовательных вызова** `ErasureReviewSource::requests($studentId)` (`L32` в школьном скоупе и `L33` в `TenantKey::platform()`), и при `lesson_summary`/`recommendations` — `ProfileWriteAdmission::assertProfileUpdatesAllowed()` (`L37`).
4. **Суммарный риск:** 6–7 последовательных синхронных HTTP-вызовов (по `2.0s` каждый = до `12–14s` > `8.0s` sensitive deadline) приводят к тому, что клиент обрывается по таймауту уже **после** того, как `CommerceReservations::reserve()` списал/зарезервировал кредиты, либо повторные обращения внутри одного запроса тратят бюджет впустую.
5. В `modules/ai/AiCore/src/Application/Run/ConfirmRunAdmission.php:20-33` отсутствует привязка к per-request бюджету/контексту наблюдения, из-за чего `ai.runs.decide` / подтверждение также не защищено от старта при исчерпанном дедлайне.

**Цель задачи:** ввести строго per-request контейнер `RunRequestObservations` (без межапросных кэшей!), дедуплицировать повторные наблюдения внутри одного HTTP-запроса и проверять остаток `Edufy\Wire\Deadline` (созданного в `T28`) на каждом шаге — гарантированно отказывая с `ErrorCode::Timeout` + `Outcome::NotApplied` **до** вызова `CommerceReservations::reserve()`, если бюджета недостаточно.

---

## 2. Предусловия и обязательное чтение

Перед началом реализации прочитать:
- `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §5.
- `plan/core-ench/specs/S03-deadlines-and-tracing.md` — §1 (`Edufy\Wire\Deadline`, `SAFETY_MARGIN_MS`, `MIN_CALL_BUDGET_MS`, `outboundBudgetMs()`), §5 (бюджетирование fan-out в `AiCore`), §6 (чеклист ловушек ревьюера).
- `plan/core-ench/decisions.md` — `D03`.
- `read_scope`:
  - `packages/wire/src/Deadline.php` (точные сигнатуры `Deadline::fromRemainingMs()`, `remainingMs()`, `outboundBudgetMs()`, `HEADER`, созданные в `T28`).
- Проверить, как `WireDeadline` middleware (созданный в `T28`) привязывает текущий `Deadline` в контейнере/запросе, и убедиться, что `plan/core-ench/evidence/T33.json` имеет `status === "done"`.

---

## 3. Строгий `write_scope` и границы

### Разрешено модифицировать (`modify`)
- `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php`
- `modules/ai/AiCore/src/Application/Run/StartAgentRun.php`
- `modules/ai/AiCore/src/Application/Run/ConfirmRunAdmission.php`
- `modules/ai/AiCore/src/Application/Run/RunDataAdmission.php`
- `modules/ai/AiCore/tests/Feature/Boundary/RunRequestWireTest.php`

### Разрешено создать (`create`)
- `modules/ai/AiCore/src/Application/Run/RunRequestObservations.php`
- `modules/ai/AiCore/tests/Feature/Run/RunRequestBudgetTest.php`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T35.json`

### Только для чтения (`read_scope`)
- `packages/wire/src/Deadline.php`

### Не трогать / Out-of-Scope
- **НЕ редактировать `packages/wire/src/Deadline.php`**, `WireClient.php`, `WireKernel.php` (это зона `T03`/`T28`).
- **НЕ редактировать `modules/ai/AiCore/src/AiCoreServiceProvider.php`** (не входит в `write_scope`; `RunRequestObservations` создаётся/передаётся per-request внутри `RunRequestsHandlers` / `StartAgentRun` / `RunDataAdmission` через `WeakMap`/опциональный параметр или локальный scope-стек без изменения провайдера!).
- **НЕ добавлять кеширование согласий или entitlements в Redis/DB/static-свойства между запросами** — это создаёт критическую уязвимость после отзыва согласия!
- **НЕ редактировать `GEN`-файлы** из `plan/core-ench/inventory/generated-files.json` и файлы других задач волны 9 (`T34`, `T36`, `T37`, `T38`, `T39`, `T40`).

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать per-request контейнер `modules/ai/AiCore/src/Application/Run/RunRequestObservations.php`
Создать `final class RunRequestObservations` со строгим жизненным циклом **одного HTTP-запроса / одного вызова**:
1. **Хранилище в памяти экземпляра (НЕ `static`, НЕ Redis, НЕ Laravel `Cache`!):**
   - `private array $entitlements = [];` (ключ `"{$schoolId}\0{$agentCode}"` → `bool`)
   - `private array $consents = [];` (ключ `"{$schoolId}\0{$studentId}\0{$type}"` → `?object` / результат `ConsentService::current`)
   - `private array $erasures = [];` (ключ `"{$scopeType}\0{$scopeId}\0{$studentId}"` → `array`)
   - `private array $memberships = [];` (ключ `"{$schoolId}\0{$actorId}"` → `object`)
   - `private ?Deadline $deadline = null;`
   - `private int $downstreamCalls = 0;` (диагностический счётчик реальных промахов/вызовов для метрик и тестов).
2. **Константные пороги бюджета (под 8s sensitive deadline):**
   - `public const int SENSITIVE_BUDGET_MS = 8000;`
   - `public const int READ_STEP_BUDGET_MS = 2000;` (один read-only вызов: principal/membership/entitlement/consent/erasure)
   - `public const int RESERVE_MIN_REMAINING_MS = 1500;` (минимальный остаток дедлайна, необходимый ДО старта `CommerceReservations::reserve()`, чтобы успеть выполнить reserve + локальный `DB::transaction` создания `AiTask` без orphan-резервации!).
3. **Методы:**
   - `public function __construct(?Deadline $deadline = null)` (если `$deadline === null`, разрешить текущий `Deadline` из контейнера `app()->bound(Deadline::class) ? app(Deadline::class) : null`).
   - `public function deadline(): ?Deadline`
   - `public function remainingMs(): ?int`
   - `public function requireBudget(int $minRequiredMs, string $stage): void` — если `$this->deadline !== null` и `$this->deadline->outboundBudgetMs($minRequiredMs) === null` (либо `$this->deadline->remainingMs() < $minRequiredMs`), выбрасывает `new WireException(ErrorCode::Timeout, outcome: Outcome::NotApplied, message: "AI request deadline exhausted before {$stage}.")`.
   - `public function rememberEntitlement(string $schoolId, string $agentCode, callable $loader): bool` — при наличии результата в `$this->entitlements` возвращает его без повторного сетевого вызова; иначе проверяет `requireBudget(Deadline::MIN_CALL_BUDGET_MS, 'commerce.entitlement')`, вызывает `$loader()`, инкрементирует `$this->downstreamCalls`, сохраняет и возвращает.
   - `public function rememberConsent(string $schoolId, string $studentId, string $type, callable $loader): mixed` — аналогичная дедупликация строго внутри экземпляра + проверка бюджета до вызова.
   - `public function rememberErasures(string $scopeKey, string $studentId, callable $loader): array` — аналогично; **важно**: если school-scope уже вернул непустой массив заявок на удаление, platform-scope вообще не вызывается (short-circuit экономит целый RTT!).
   - `public function rememberMembership(string $schoolId, string $actorId, callable $loader): mixed` — дедупликация проверки членства в школе.
   - `public function downstreamCallCount(): int` — для утверждений в `RunRequestBudgetTest.php`.
   - **Scoped binding без правки `AiCoreServiceProvider`:** статический вспомогательный метод `RunRequestObservations::runWith(self $observations, callable $callback): mixed` (через `try { $prev = self::$active; self::$active = $observations; return $callback(); } finally { self::$active = $prev; }`, с `public static function current(): ?self`). Это гарантирует:
     - 100% очистку в `finally` после завершения запроса (никогда не протекает в следующий запрос даже при исключении!);
     - отсутствие необходимости редактировать `AiCoreServiceProvider.php`.

### Шаг 2. Обновить `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php`
Сохранить все изменения фаз `observeReplay()` / `prepare()` из `T03` и JCS из `T19`:
1. В `authorize(OperationRequest $request)`:
   - Определить активный `Deadline` из текущего запроса/контейнера (если `app()->bound(Deadline::class)` — использовать его; иначе создать `Deadline::fromRemainingMs(RunRequestObservations::SENSITIVE_BUDGET_MS)`).
   - Создать **свежий** `new RunRequestObservations($deadline)` и сохранить его в `$this->prepared[$request]['observations']` (`WeakMap`, привязанный строго к объекту `$request`, автоматически освобождаемый GC после запроса!).
   - Перед `$this->principals->accountId(...)` вызвать `$observations->requireBudget(Deadline::MIN_CALL_BUDGET_MS, 'identity.principal')`.
   - Проверку `$this->memberships->inSchool($actor, $key->id)` выполнить через `$observations->rememberMembership(...)` с предварительной проверкой бюджета.
2. В `observeReplay()` (из `T03`, если есть) и `prepare(OperationRequest $request, string $hash, string $binding)`:
   - Достать `$observations = $context['observations']` (из `$this->prepared[$request]`).
   - Обернуть вызов `$this->runner->run($run)` в `RunRequestObservations::runWith($observations, fn () => $this->runner->run($run))`.
   - **КРИТИЧНО:** в блоке `catch` (`L129-138`) **НЕ перехватывать `WireException` как `CapabilityUnavailable`!** `WireException(ErrorCode::Timeout, outcome: Outcome::NotApplied)` обязан пробрасываться наверх напрямую с `Outcome::NotApplied`, чтобы клиент точно знал, что резервация НЕ произошла!

### Шаг 3. Обновить `modules/ai/AiCore/src/Application/Run/StartAgentRun.php`
1. Прочитать текущий `$observations = RunRequestObservations::current();` (если вызван напрямую вне Wire — `$observations` равен `null`, поведение 100% обратно совместимо!).
2. Проверку `EntitlementPort::isAgentEnabled()` (`L61`) выполнить через `$observations !== null ? $observations->rememberEntitlement(...) : ...`.
3. Вызов `RunDataAdmission::observe()` (`L67`) передаёт/использует текущий `RunRequestObservations::current()`.
4. **Критическая точка отсечки ПЕРЕД `RunIntentGate::admit()` (`L93`, где вызывается `CommerceReservations::reserve()`):**
   - После проверок `findOperationTask()` (`L69`) и `findActiveTask()` (`L73`) — но **СТРОГО ДО** `$intentGate->admit(...)` (`L93`) — выполнить:
     ```php
     $observations?->requireBudget(RunRequestObservations::RESERVE_MIN_REMAINING_MS, 'commerce.reserve');
     ```
   - Если бюджет исчерпан (`remainingMs < RESERVE_MIN_REMAINING_MS` или `outboundBudgetMs(...) === null`) — немедленно выбрасывается `WireException(ErrorCode::Timeout, outcome: Outcome::NotApplied)` **до** резервирования кредитов и **до** создания `AiRunIntent`!
5. Проверить, что `DB::transaction()` (`L99`) по-прежнему **не содержит** никаких сетевых вызовов (сохраняется `outsideLocalTransaction()` на `L54`).

### Шаг 4. Обновить `modules/ai/AiCore/src/Application/Run/RunDataAdmission.php`
1. В `observe(string $schoolId, ?string $studentId, string $agentCode): ?string` (`L23-43`):
   - Использовать `$observations = RunRequestObservations::current()`.
   - Запрос согласия `$this->consents->current(...)` (`L30`) выполнять через `$observations->rememberConsent($schoolId, $studentId, 'personal_data', fn () => ...)`.
   - Если согласие отсутствует или отозвано (`$consent === null || ! $consent->granted || ...`) — **немедленный short-circuit** `ValidationException` без вызовов `ErasureReviewSource` (уже соблюдается благодаря `||`, но сохранить порядок строго явным!).
   - Проверку `ErasureReviewSource::requests($studentId)`:
     - сначала school-scope через `$observations->rememberErasures("school:{$schoolId}", $studentId, fn () => $this->erasure->requests($studentId))`;
     - если массив не пуст → немедленный `ValidationException` (не делать 2-й вызов в platform-scope!);
     - иначе проверить бюджет (`requireBudget(Deadline::MIN_CALL_BUDGET_MS, 'platform.erasure.platform')`) и выполнить platform-scope через `$observations->rememberErasures('platform:platform', $studentId, fn () => $this->tenant->runFor(TenantKey::platform(), fn (): array => $this->erasure->requests($studentId)))`.
   - Если `$agentCode` в `['lesson_summary', 'recommendations']` (`L36-38`) — перед `$this->profiles->assertProfileUpdatesAllowed(...)` проверить бюджет `requireBudget(Deadline::MIN_CALL_BUDGET_MS, 'profile.write_admission')`.

### Шаг 5. Обновить `modules/ai/AiCore/src/Application/Run/ConfirmRunAdmission.php`
1. В `ConfirmRunAdmission::prepare(AiTask $task, string $actorId, ConfirmAgentRun $confirmation): self` (`L20-25`):
   - Перед `$confirmation->assertAcceptanceAllowed($task, $actorId)` (которая может выполнять внешнее наблюдение согласия до wire-транзакции) проверить текущий `RunRequestObservations::current()?->requireBudget(Deadline::MIN_CALL_BUDGET_MS, 'ai.confirm.admission')` (а при наличии привязанного `Deadline` в контейнере без активного `RunRequestObservations` — также проверить `outboundBudgetMs(Deadline::MIN_CALL_BUDGET_MS) === null` → `WireException(ErrorCode::Timeout, outcome: Outcome::NotApplied)`).

### Шаг 6. Тесты: обновить `RunRequestWireTest.php` и создать `RunRequestBudgetTest.php`
1. В `modules/ai/AiCore/tests/Feature/Boundary/RunRequestWireTest.php`:
   - Убедиться, что все существующие тесты проходят без изменений семантики (включая `test_request_requires_principal_school_and_operation_on_every_replay` и `test_request_queues_a_content_run_and_exact_replay_does_not_create_another_task`).
   - Добавить тест, что при передаче короткого заголовка `Edufy-Deadline-Remaining-Ms` ниже порога резервации `ai.runs.request` возвращает `Timeout` с `outcome = 'not_applied'`, и `CommerceReservations::reserve` вызывается **0 раз**, `ai_tasks` = 0, `ai_run_intents` = 0.
2. Создать `modules/ai/AiCore/tests/Feature/Run/RunRequestBudgetTest.php`, проверяющий:
   - **Дедупликация внутри одного запроса:** повторный вызов `RunDataAdmission::observe()` и `EntitlementPort::isAgentEnabled()` внутри одного `RunRequestObservations::runWith(...)` обращается к `ConsentService::current`, `EntitlementPort::isAgentEnabled` и `ErasureReviewSource::requests` ровно **1 раз** на каждый ключ.
   - **Изоляция между запросами (КРИТИЧНАЯ ЛОВУШКА):** два последовательных запроса с разными `RunRequestObservations` (с отзывом согласия между 1-м и 2-м запросом) **ОБЯЗАТЕЛЬНО** выполняют свежий вызов `ConsentService::current()` во 2-м запросе и отклоняют 2-й запрос (`403` / `ValidationException`) — ноль межапросного кеширования!
   - **Отказ ДО `reserve()` при исчерпании дедлайна:** при `Deadline::fromRemainingMs(500)` (< `RESERVE_MIN_REMAINING_MS = 1500`) `StartAgentRun::run()` доходит до отсечки перед `RunIntentGate::admit()`, выбрасывает `WireException(ErrorCode::Timeout, outcome: Outcome::NotApplied)`, при этом mock `CommerceReservations::reserve()` гарантированно получает **0 вызовов**, а в БД нет ни `ai_run_intents`, ни `ai_tasks`.
   - **Short-circuit erasure:** если school-scope `ErasureReviewSource::requests()` вернул заявку, platform-scope вызов не выполняется (экономия 1 RTT).
   - **Восстановление в `finally`:** при исключении внутри `RunRequestObservations::runWith(...)` статический `RunRequestObservations::current()` гарантированно возвращается к `null`.

### Шаг 7. Записать `canonical_metadata_deltas` в `plan/core-ench/evidence/T35.json`
Добавить дельту для барьера `T41`:
```json
{
  "target_barrier": "T41",
  "kind": "ast_facts_and_manifests",
  "reason": "Added RunRequestObservations class and updated call edges in AiCore RunRequestsHandlers/StartAgentRun/RunDataAdmission",
  "commands": [
    "php tools/bin/workspace manifest --write",
    "php tools/bin/isolation ai --emit-ast-facts"
  ]
}
```

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без ослабления:**
  - Все существующие тесты в `modules/ai/AiCore/tests/Feature/Boundary/RunRequestWireTest.php` (включая `assertAuthorityOutsideTransactions`, replay без дублирования `AiTask`, отзыв прав на replay).
  - Все остальные тесты `AiCore` (`ConfirmAgentRun`, `AiAssessmentConfirmContourTest`, `ConsentWorkerRecoveryTest`).
- **Намеренно дополняются:**
  - `RunRequestWireTest.php`: добавляется сценарий отказа по исчерпанному `Edufy-Deadline-Remaining-Ms` с проверкой `outcome: not_applied` и `0` резерваций.
  - Новый файл `RunRequestBudgetTest.php`: доказывает per-request дедупликацию, отсутствие межапросного кеширования согласий, отсечку до `reserve()` и очистку контекста в `finally`.

---

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T35` и выполнить:

```bash
# 1. Целевые integration-тесты AiCore (из execution.json)
tools/bin/suite ai AiCore integration --filter='RunRequestWireTest|RunRequestBudgetTest' 2>&1 | tee storage/hybrid/modernization/T35/aicore-run-request.log

# 2. Регрессионный прогон application-тестов AiCore (ConfirmRunAdmission / StartAgentRun)
tools/bin/suite ai AiCore application --filter='Run|Confirm' 2>&1 | tee storage/hybrid/modernization/T35/aicore-application.log

# 3. Проверка соблюдения write_scope и квитанции
php tools/bin/plan-check --verify-diff T35 2>&1 | tee storage/hybrid/modernization/T35/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T35 2>&1 | tee storage/hybrid/modernization/T35/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit 0`, `0 skipped`, `0 failures`.
- В логе `aicore-run-request.log` явно выполнены оба тестовых класса: `RunRequestWireTest` и `RunRequestBudgetTest`.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Публичные сигнатуры `AgentRunner::run(AgentRunRequest)`, `RunDataAdmission::observe(...)`, `ConfirmRunAdmission::prepare(...)` и схема Wire-запроса/ответа `ai.runs.request` не меняются.
  - При вызове `StartAgentRun::run()` вне HTTP/Wire (когда `RunRequestObservations::current() === null`) всё работает идентично исходному поведению.
- **Безопасный откат:**
  - `git checkout` 5 модифицированных файлов + удаление `RunRequestObservations.php` и `RunRequestBudgetTest.php`. Миграции БД не затрагиваются.

---

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T35.json` (`reviewer_traps_verified[]`) подтвердить каждый пункт:
- [ ] `RunRequestObservations` живёт **строго в рамках одного запроса** (никакого Redis, Laravel Cache или долгоживущего static-кэша; подтверждено тестом отзыва согласия между двумя последовательными запросами!).
- [ ] При исчерпанном дедлайне перед `RunIntentGate::admit()` возвращается `ErrorCode::Timeout` с **`Outcome::NotApplied`** (не `Unknown`!), а `CommerceReservations::reserve()` вызывается **0 раз**.
- [ ] `RunRequestsHandlers::prepare()` не затирает `WireException(ErrorCode::Timeout, Outcome::NotApplied)` в ветке `catch`.
- [ ] `RunRequestObservations::runWith()` всегда восстанавливает предыдущий контекст в блоке `finally` даже при исключении.
- [ ] При положительном результате school-scope `ErasureReviewSource::requests()` второй вызов в platform-scope не выполняется.
- [ ] Ни один файл вне `write_scope` `T35` (включая `AiCoreServiceProvider.php` и `GEN`-файлы) не изменён.
