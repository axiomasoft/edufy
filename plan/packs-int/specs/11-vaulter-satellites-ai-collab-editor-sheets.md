# Спецификация 11 — Спутники Vaulter: `vaulter-ai`, `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets`

Эта спецификация описывает полную интеграцию всех четырёх спутниковых репозиториев семейства `vaulter*` в сервис `apps/files` (owner-схема PostgreSQL `files`) поверх ядра `axiomasoft/vaulter` из [Спецификации 04](./04-vaulter-and-crm-document-vault.md).

Спутники превращают `crm_school_vault` и `school_materials` в полноценную защищённую офисную платформу Edufy:
- **`vaulter-editor-pro`** (`070d9f6`) — согласование школьных договоров и методичек поверх `vaulter/rich-text` (redlining, анкерные комментарии, ревизионные пины `RevisionPruneProtection`, импорт/экспорт **только `DOCX`** через локальный CLI `@vaulter/editor-pro-docx` внутри exchange-воркера `files`).
- **`vaulter-collaboration`** (`7ceaa0f`) — совместное редактирование в реальном времени (Hocuspocus v4 + Yjs + мгновенный отзыв прав через `RedisControlTransport`).
- **`vaulter-sheets`** (`5cf7cf4`) — табличные книги, сметы и журналы (Univer OSS 1.5.2, разреженная PG-проекция ячеек, `CSV`/`XLSX` exchange с защитой от CSV formula injection, realtime WS-сайдкар `@vaulter/sheets-realtime` на порту `3101` по протоколу `univer-sheets`).
- **`vaulter-ai`** (`b1d90d2`) — AI-ассистент для структурированных документов (`vaulter/rich-text` и `vaulter/spreadsheet`), полностью проксированный через `ControLLM` (`apps/ai`: `ai.runs.request` + `ai.runs.events.read`), возобновляемый через `EdufyResumableOfficeExecutor` (`'edufy-controllm'`) и тарифицируемый через `Tariffler` (`apps/commerce`: `commerce.entitlements.check_many`).

Эталон конфигураций: [examples/config/vaulter-satellites.edufy.php](../examples/config/vaulter-satellites.edufy.php).
Эталон PHP-адаптеров: [examples/php/vaulter_ai_controllm_and_gating.php](../examples/php/vaulter_ai_controllm_and_gating.php).
Эталон расширений AI/Identity Wire-контрактов: [examples/contracts/ai_runs_v1_extensions.json](../examples/contracts/ai_runs_v1_extensions.json).

---

## 1. Архитектура, матрица 4 рантаймов, очереди и требования к окружению

### 1.1 Системные требования (PG 19, PHP 8.6, Node.js >= 26.13.1, очереди `files`)
- **PostgreSQL 18+/19:** обязательна нативная функция `uuidv7()` (`DEFAULT uuidv7()`) и нативный тип `uuid` для всех `HostKeyColumns` (`vaulter.ids.strategy = 'uuid7'`, `vaulter.ids.host_keys = 'uuid'`).
- **PHP 8.6 (`>=8.4 <8.7`):** все 5 репозиториев `vaulter*` выравниваются до `>=8.4 <8.7` в фазе `P0.4` (см. [Спецификацию 05](./05-upstream-package-customizations.md)).
- **Node.js `>=26.13.1` + системная библиотека `libatomic1`:** обязательна во всех 3 отдельных Node-сайдкарах И **внутри образа exchange-воркера `apps/files`** (для `@vaulter/editor-pro-docx`, см. §1.2!).
- **Очереди `apps/files/service.json` и `apps/files/config/queue.php` (Audit A2 #37, #38):**
  - В `apps/files/service.json` `processes.worker.queues` задаётся полный список **`["files", "sheets-exchange", "vaulter-exchange", "office-agent"]`**.
  - В `apps/files/config/queue.php` регистрируются соответствующие Redis-соединения `sheets-exchange`, `vaulter-exchange` и `office-agent`, на которые ссылаются `vaulter-sheets.exchange.queue_connection`, `vaulter-editor-pro-exchange.queue_connection` и `vaulter-ai-laravel-ai.queue`.
  - **Поэтапная раскатка `apps/files/service.json` `consumes.http` (Audit A2 #35; Audit A3 #18; Audit B3 #20; Audit A4 #14, #20; Audit B4 #11):**
    - В **`P3.5`** в `apps/files/service.json` `consumes.http` добавляется **ТОЛЬКО уже существующая операция `ai.runs.request`** (чтобы `php tools/bin/contracts check` оставался 100% GREEN в Фазе 3 — НЕ добавлять операции Фазы 6 до их публикации владельцами!).
    - В **`P6.1`** (при публикации `commerce.entitlements.check_many` сервисом `commerce`) добавляется `"commerce.entitlements.check_many"` (`consumes_staged_for_p61` в `files-service.target.json`).
    - В **`P6.3`** (при публикации `ai.runs.events.read` сервисом `ai` и `identity.principals.{delegate_async_run,revoke_delegation}` сервисом `identity`) добавляются `"ai.runs.events.read"`, `"identity.principals.delegate_async_run"` и `"identity.principals.revoke_delegation"` (`consumes_staged_for_p63` в `files-service.target.json`), одновременно с переключением `EdufyControLlmPort::$emitServiceContext = true`!

### 1.2 Полная матрица Composer-, NPM-пакетов и 4 рантаймов (`3` отдельных сайдкара + `1` встроенный CLI в воркере `files`) (Audit A2 #37)

| Репозиторий и базовый SHA | PHP-пакеты (в `apps/files`) | Модель запуска Node-рантайма (`Node >= 26.13.1` + `libatomic1`) | NPM-клиенты (BFF / фронтенд) | Режим активации |
|---|---|---|---|---|
| **`vaulter`** (`20db86fb`) | `axiomasoft/vaulter-core`, `vaulter-media`, `vaulter-drive`, `vaulter-documents` (опц. `vaulter-webhooks` выкл.) | — | `@vaulter/vue` (`vue ^3.5.42`, `@tiptap/* ^3.34.0`) | `Activation::Auto` |
| **`vaulter-ai`** (`b1d90d27`) | `axiomasoft/vaulter-ai-core`, `vaulter-ai-documents`, `vaulter-ai-sheets`, `vaulter-ai-collaboration`, `axiomasoft/controllm-contracts` (`LlmPort` → `EdufyControLlmPort`, `ResumableOfficeExecutor` → `EdufyResumableOfficeExecutor`) | — (воркер очереди `office-agent`; опц. Centrifugo `>= 6.9` при >200 SSE-стримов) | `@vaulter/ai-vue` (`yjs ^13.6.33`, `@tiptap/* ^3.34.0`) | Провайдеры + `AiDocumentsModule` / `AiSheetsModule` |
| **`vaulter-collaboration`** (`7ceaa0ff`) | `axiomasoft/vaulter-collaboration` (`firebase/php-jwt ^7.0`, `open-telemetry/sdk ^1.16.1`) | **1) Отдельный Docker-сайдкар `@vaulter/collaboration-hub`** (Hocuspocus v4 `^4.9.0`, `yjs ^13.6.33`, `ioredis ^5.11.1`, `pg 8.16.3`, протокол **`yjs`**) | `@vaulter/vue-collaboration` (`@hocuspocus/provider ^4.9.0`) | **`Activation::OptIn`** (`vaulter.modules.collaboration = true`) |
| **`vaulter-editor-pro`** (`070d9f6c`) | `axiomasoft/vaulter-editor-pro-review`, `axiomasoft/vaulter-editor-pro-exchange` (`ext-{libxml,mbstring,xmlreader,zip}`, `symfony/process`) | **2) Встроенный CLI `@vaulter/editor-pro-docx` ВНУТРИ образа exchange-воркера `apps/files`** (`Node >= 26.13.1` + `libatomic1` + собранный `/opt/vaulter-runtimes/editor-pro-docx/dist/cli.js`), так как `NodeDocxExchangeRuntime.php:232` запускает локальный `Symfony\Component\Process\Process`! *(Отдельный контейнер без IPC несовместим с upstream!)* | `@vaulter/editor-pro-vue` (`prosemirror-changeset ^2.4.4`, `@tiptap/y-tiptap ^3.0.10`) | `Activation::Auto` (`vaulter.review`, `vaulter.exchange`; работают с `vaulter/rich-text`!) |
| **`vaulter-sheets`** (`5cf7cf4f`) | `axiomasoft/vaulter-sheets` (`ext-{libxml,mbstring,xmlreader,zip,zlib}`, `symfony/process`) | **3) Отдельный Docker-сайдкар `@vaulter/sheets-runtime`** (HTTP, **`PORT=3100`** из `packages/runtime/Dockerfile:26` — `http://vaulter-sheets-runtime:3100`, Univer OSS `1.5.2`)<br>**4) Отдельный Docker-сайдкар `@vaulter/sheets-realtime`** (WS, **`PORT=3101`** из `packages/realtime/Dockerfile:27`, `ws ^8.23.0`, протокол **`univer-sheets`** через `WorkbookRoomDriver`; `vaulter-sheets.realtime.url` строго публичный браузерный WSS URL `SHEETS_REALTIME_PUBLIC_URL=wss://sheets-realtime.edufy.local`, а внутренний control/health URL вынесен в `SHEETS_REALTIME_INTERNAL_URL=http://vaulter-sheets-realtime:3101`!) | `@vaulter/sheets-vue` (локаль `ruRU`), `@vaulter/sheets-tiptap` | `vaulter.sheets`: `Auto`; `vaulter.sheets-realtime`: **`Activation::OptIn`** |

### 1.3 Общая диаграмма компонентов
```mermaid
flowchart LR
    UI["Frontend (Vue 3.5 + @vaulter/* + ruRU)"]
    BFF["Admin / Student BFF"]
    FILES["apps/files HTTP + Worker (queues: files, sheets-exchange, vaulter-exchange, office-agent)"]
    DOCX["Embedded @vaulter/editor-pro-docx CLI inside files worker (Node >=26.13.1 + libatomic1, Process)"]
    PG["PostgreSQL 19 (schema: files, 74 active v_* tables / 76 known)"]
    REDIS["Redis (ControlTransport + Drain Cache + Queues)"]
    HUB["@vaulter/collaboration-hub (Node >=26.13.1, Hocuspocus v4, protocol: yjs)"]
    SHRT["@vaulter/sheets-runtime (Node >=26.13.1, Univer OSS 1.5.2 HTTP :3100)"]
    SHWS["@vaulter/sheets-realtime (Node >=26.13.1, internal :3101 / public WSS, protocol: univer-sheets)"]
    AI["apps/ai (AiCore + ControLLM)"]
    COMM["apps/commerce (Tariffler + Billium)"]

    UI -->|"HTTPS"| BFF
    BFF -->|"Internal Wire"| FILES
    UI -->|"WSS + HS256 JWT (<=300s, yjs)"| HUB
    UI -->|"WSS + Strict Room Token (univer-sheets:3101)"| SHWS

    FILES -->|"Single PG Connection (files schema)"| PG
    FILES -->|"vaulter:collab:control"| REDIS
    REDIS -->|"Live Revocation"| HUB
    HUB -->|"HMAC Webhook / Append"| FILES
    FILES -->|"Local Symfony Process (DOCX only)"| DOCX
    FILES -->|"HTTP + Token File"| SHRT
    SHWS -->|"Callback / Mutation"| FILES

    FILES -->|"LlmPort -> WireClient (ai.runs.request + ai.runs.events.read)"| AI
    FILES -->|"HostPolicy / Middleware / 2 Collab Drivers -> commerce.entitlements.check_many"| COMM
    AI -->|"Tariffler Reserve / Dispatch / Settle"| COMM
```

---

## 2. Детальная спецификация 4 спутников и обязательные upstream-исправления

### 2.1 `vaulter-ai` (`b1d90d2`)
1. **Единое подключение БД (`AiDocumentsSchema::assertSameConnectionAsCore()`):**
   - `Vaulter\Ai\Documents\DocumentsAiServiceProvider::boot()` (строка 97) **безусловно** вызывает `$this->app->make(AiDocumentsSchema::class)->assertSameConnectionAsCore()`, который бросает `RuntimeException` при расхождении имён подключений `DocumentsDatabase` и `OfficeDatabase`.
   - **Инвариант конфигурации:** `config('vaulter-ai.database.connection') === config('vaulter.database.connection')` (`VAULTER_AI_DB_CONNECTION === VAULTER_DB_CONNECTION === 'pgsql'`).
2. **Обязательный upstream-фикс `auto_load_migrations` (S21):**
   - Оба провайдера `vaulter-ai` (`OfficeServiceProvider.php:138` и `DocumentsAiServiceProvider.php:91`) проверяют `config('packman.schema.auto_load_migrations', true) === true` (см. Спецификацию 05 §1.5), чтобы все 20 таблиц `v_ai_*` ставились исключительно через owner-миграцию `apps/files` в схеме `files`. Дополнительно синхронизируется `docs/database/sql/ai-documents.sql:7,42,55`.
3. **Защита ОБЕИХ HTTP-границ `vaulter-ai` (Audit A2 #38):**
   - В `apps/files/config/vaulter-ai.php` middleware per-tenant проверки (`RequireTenantVaulterFeatureMiddleware`) применяется **и к `middleware` (HTTP API), и к `workspace_middleware` (workspace web)**!
4. **Интеграция `LlmPort` + `HostPolicy` + `FilesRunDelegationCredentialProvider` + `OfficeRunDispatcher` + `ResumableOfficeExecutor` с `ControLLM`, `Identity` и `Tariffler` (Audit A2 #34–#36; B2 #35; A3 #19, #21, #24; B3 #19; Audit A4 #13–#18; B4 #11–#12; Audit A5 #10–#18, #24; B5 #7–#8):**
   - В модуле `Files` объявляются два реальных consumer port-интерфейса для `tools/bin/contracts check` (Audit A5 #18 — НИКОГДА не указывать конкретные адаптеры или `StudentBff`/`AdminBff` в `operations.json` `ports[]`!):
     - **`Files\Application\Ports\Ai\AiRunClientPort`** (`requestRun`, `readRunEvents`) — реализуется `EdufyControLlmPort`;
     - **`Files\Application\Ports\Identity\RunDelegationPort`** (`delegateAsyncRun`, `revokeDelegation`) — реализуется `FilesRunDelegationCredentialProvider`.
   - В `FilesServiceProvider::register()` **до** провайдеров `vaulter-ai-laravel-ai` / `vaulter-ai-agentools` регистрируются:
     - `$this->app->scopedIf(\Vaulter\Ai\Core\Contracts\LlmPort::class, \Files\Infrastructure\Vaulter\Ai\EdufyControLlmPort::class);` (а также биндинг `\Files\Application\Ports\Ai\AiRunClientPort::class` → `EdufyControLlmPort`);
     - `$this->app->scoped(\Vaulter\Ai\Core\Contracts\HostPolicy::class, \Files\Infrastructure\Vaulter\Ai\TarifflerVaulterAiHostPolicy::class);`
     - `$this->app->scoped(\Files\Infrastructure\Vaulter\Ai\ActorCredentialProvider::class, \Files\Infrastructure\Vaulter\Ai\FilesRunDelegationCredentialProvider::class);` (а также биндинг `\Files\Application\Ports\Identity\RunDelegationPort::class` → `FilesRunDelegationCredentialProvider`).
   - В `FilesServiceProvider::boot()` в `Vaulter\Ai\Core\Registry\OfficeRegistry` регистрируется возобновляемый исполнитель:
     - `$registry->registerLazyExecutor('edufy-controllm', static fn (): OfficeExecutor => $app->make(EdufyResumableOfficeExecutor::class));`
     — это гарантирует, что `ResumeOfficeRun::handle()` (`ResumeOfficeRun.php:44-51`) в любом воркере очереди `office-agent` находит зарегистрированный `ResumableOfficeExecutor` под ключом `'edufy-controllm'`.
   - **Долгоживущая ограниченная run-делегация и реальный `OfficeRunDispatcher::dispatch()` (Audit A4 #14, B4 #11, A5 #10, #11, #12, #17, B5 #7–#8):**
     - На HTTP-границе `OfficeRunDispatcher::dispatch()` (и `EdufyResumableOfficeExecutor::dispatch()`) РЕАЛЬНО вызывает `FilesRunDelegationCredentialProvider::mintForHttpDispatch()` через **`kind: query` `identity.principals.delegate_async_run`** (`audience: 'ai'`, `school_id`, `run_id`, `permissions: ['app.vaulter.ai.use']`, `operations: ['ai.runs.request', 'ai.runs.read', 'ai.runs.events.read']`, `ttl_seconds: 900`, `credential_type: 'async_run_delegation'` — 0 plaintext секретов в `idt_wire_commands`!), выделяет `turn_seq` через `allocateOrGetTurnSeq()` и ставит `ResumeOfficeRun($context->tenantId, $run->runId)` в очередь `office-agent` через `OfficeRunQueueDispatcher::enqueueResume()` (**НИКОГДА не обходя делегацию и очередь синхронным вызовом `executeRun()`!**).
     - **Клиентский жёсткий потолок TTL `<= 900s` (Audit A5 #10):** `mintForHttpDispatch()` обрезает `$effectiveExpiresAt = min($returnedExpiresAt, $mintedAt->modify('+900 seconds'))` и сохраняет зашифрованную запись `RunDelegationRecord` (с `mintedAt` и `expiresAt`) в **`files.v_ai_run_delegations`** (PK `(tenant_id, run_id)` — **НИКОГДА в `v_ai_runs.input`!**); `forRun()` дополнительно отклоняет credential при `$now >= $record->expiresAt || $now >= $record->mintedAt->modify('+900 seconds')`!
     - Queued-воркер `ResumeOfficeRun` (`executeRun()` / `EdufyControLlmPort`) получает credential ИСКЛЮЧИТЕЛЬНО через **`ActorCredentialProvider::forRun($tenantId, $runId, $schoolId, $actorId, $audience, $operation)`** для `ai.runs.request` (с `input.run_id`) и `ai.runs.events.read` (с `payload.run_id`); `AiCore` валидирует run-делегацию через выделенную операцию **`identity.principals.validate_run_delegation`** (`kind: query`, `ActorPrincipal::accountIdForRun`, оставляя `identity.principals.validate` v1 на 100% неизменной — 0 N-1 breaking changes! **НОЛЬ вызовов live-session `identity.principals.exchange` из очереди!**).
     - При терминальном `finishRun()` (и при подтверждённом отзыве entitlement `outcome === 'deny'`) строка немедленно удаляется из `files.v_ai_run_delegations` и выполняется best-effort вызов **`identity.principals.revoke_delegation`** (при временном сбое Commerce/AI делегация СОХРАНЯЕТСЯ!).
   - **`EdufyResumableOfficeExecutor::executeRun(CallContext $context, string $runId): OfficeRun` (Audit A3 #21; Audit A4 #15, #16, #18; Audit A5 #14, #24):**
     1. Читает `$run = $this->runs->find($context, $runId)`, проверяет non-terminal состояние и `executor === 'edufy-controllm'`.
     2. Захватывает durable lease через **`$lease = $this->runs->claimLease($context, $runId, $leaseSeconds)`** (если `null` — возвращает `$this->runs->find($context, $runId) ?? $run`).
     3. Внутри `try` загружает `$profile = $this->policy->profile($context)` и сверяет `profile`/`profileRevision`: при временном сбое Commerce (`OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable')`) блок `catch` вызывает `releaseLease(..., 'reconcile')` и пробрасывает исключение **БЕЗ терминального `rejected` и БЕЗ отзыва делегации** (Audit A5 #14)! При подтверждённом отзыве entitlement (`outcome === 'deny'` → `$profile->commands === [] && $profile->maxTokens === 0 && $profile->maxCostMicros === 0`) **НЕМЕДЛЕННО ДО возобновления commit-шагов и ДО вызова `LlmPort::stream()` (Audit A4 #16):** отзывает делегацию (`revokeRunDelegation`), фиксирует шаг `entitlement_revoked`, вызывает `$finished = $this->runs->finishRun($context, $runId, $lease, 'rejected')` (при `false` бросает `vaulter_ai.lease_lost_on_revocation`) и завершает с **0 AI egress**!
     4. Требует явный персистированный `turn_seq` из `$run->input['turn_seq']` или **`VaulterAiTurnAttemptStore::allocateOrGetTurnSeq($tenantId, $runId, $sourceEventId)`** ДО стрима и ДО записи шагов (**НИКОГДА не вычисляет `count($priorSteps) + 1`!** Audit A4 #15).
     5. Отслеживает срок/продление lease (`RunLeaseRenewer` + проверка дедлайна до коммита, в ходе стрима и до финиша), возобновляет прерванные commit-шаги и потребляет поток `LlmPort::stream()` — проверяя `$profile->exceedsUsageBudget(...)` немедленно после получения `usage` **ДО** диспетчеризации любого `toolInputComplete` в `Office` и отказывая fail-closed, если `toolInputComplete` пришёл без предварительного верифицированного `usage` (Audit A5 #24)! При временной `OfficeException` или `ErrorCode::TemporarilyUnavailable` освобождает lease в `'reconcile'` и пробрасывает исключение (сохраняя run retryable и делегацию!).
     6. Вычисляет терминальное состояние через `RunStateReducer::reduce($this->runs->listSteps($context, $runId), executionFailed: ...)` и **проверяет булев возврат `$persisted = $this->runs->finishRun($context, $runId, $lease, $nextState)`** — при `$persisted === false` бросает **`OfficeException::temporarilyUnavailable('vaulter_ai.lease_lost_on_finish')`** (Audit A4 #18); на терминальном статусе отзывает run-делегацию.
     7. Возвращает перечитанный `$this->runs->find($context, $runId) ?? $run`.
   - **`EdufyControLlmPort::stream()` (Audit A3 #19, #24; B3 #19; Audit A4 #13–#15, #17; B4 #11–#12; Audit A5 #10, #13–#16, #24):**
     - НЕ хранит API-ключи LLM-провайдеров в `apps/files` (`secret_store.connections = []`).
     - **Поэтапный флаг `private bool $emitServiceContext = false`:** в `P3.5` по умолчанию `false` (базовый payload `ai.runs.request` валидируется против живой закрытой `contracts/ai/http/v1/runs.request.request.schema.json` с 0 ошибками); в `P6.3` после расширения схемы владельцем `ai` DI переключает флаг на `true`.
     - **Аутентификация актора (`forRun`) и `run_id`:** получает run-bound `actorCredential` через `ActorCredentialProvider::forRun($tenantId, $runId, $schoolId, $actorId, 'ai', $operation)` и передаёт `run_id` в **ОБОИХ** вызовах: `ai.runs.request` (`input.run_id`) и `ai.runs.events.read` (`payload.run_id`)!
     - **Полный бюджетный digest (`computeFullInputDigest`) и durable `lastConsumedEventSeq`:** включает `tenant_id`, `school_id`, `actor_id`, `service_context`, `emit_service_context`, `profile`, `revision`, `executor`, **`max_tokens`, `max_cost_micros`, `input_cost_micros_per_million`, `output_cost_micros_per_million`**, `messages` и полные определения/схемы `tools`. `VaulterAiTurnAttemptStore::advanceConsumedEventSeq()` персистирует `lastConsumedEventSeq` / `lastUsageEventSeq`, поэтому при возобновлении после потери lease поллинг стартует с `after_seq = $lastConsumedSeq` и пропускает `seq <= $lastConsumedSeq` (0 дублей usage/tool calls, Audit A5 #15!).
     - **Строгая пагинация `next_cursor`, `task_id`, `usage` ДО `toolInputComplete` и реальный `'office_prepare'` (Audit A4 #17, A5 #13, #16, #24):** на КАЖДОЙ странице проверяет `$body['task_id'] === $taskId` (`ai.task_id_mismatch`), отклоняет `ContractViolation` / отсутствующий или немассивный ключ `events` напрямую с `OfficeException::temporarilyUnavailable('ai.malformed_events_payload')`, отклоняет пустую строку `next_cursor === ''` (и Opis-схемой `oneOf` `minLength: 1` | `null`, и рантаймом `ai.invalid_next_cursor`), буферизует `tool_call` до прихода верифицированного `usage` и отдаёт `['type' => 'usage', ...]` **СТРОГО ДО** `['type' => 'toolInputComplete', ...]` (1:1 с `LlmPort.php:28`, при превышении бюджета очищая буфер и отдавая `ErrorCode::LimitExceeded` без tool calls!), а при `status === 'completed'` с `next_cursor === null` при отсутствии `usage` бросает `OfficeException::temporarilyUnavailable('ai.missing_verified_usage_event')` — НИКОГДА не испуская `finish` без usage! В фикстурах используется реальное имя инструмента **`'office_prepare'`** (`OfficeOperation::Prepare->toolName()`).
   - **`TarifflerVaulterAiHostPolicy` (Audit A5 #14):**
     - Вызывает `WireClient::call(operationId: 'commerce.entitlements.check_many', payload: ['actor_ref' => ..., 'beneficiary_ref' => ..., 'service_contexts' => ['school_lesson'], 'feature_keys' => [$featureKey], 'include_wallets' => false], ...)` (с `actor_ref`, нормализованным к `^user:<uuid>$`) и читает `data.result.features[$featureKey]['outcome']`.
     - При временном сбое Wire (`! $result->ok() || $result->pending()`) **бросает `OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable')`** (сохраняя run retryable и НЕ отзывая делегацию!); all-denied `HostProfile` возвращается **ТОЛЬКО** при подтверждённом владельцем `outcome === 'deny'`!
     - Заполняет `HostProfile` **обоими ценами из подписанного `ControLLM` `RateCardSnapshot`**: **`inputCostMicrosPerMillion`** и **`outputCostMicrosPerMillion`** (плюс `maxTokens`, `maxCostMicros`), чтобы денежная проверка `HostProfile::exceedsUsageBudget()` (`HostProfile.php:30-35`) реально срабатывала при ещё не исчерпанном лимите токенов!
     - В `allowedCommands(CallContext $context, ResourceEntry $resource)` проверяет доверенный **`$resource->resourceType`** (`ResourceType::Text` | `ResourceType::Sheet`, НЕ незаполняемое `metadata['document_type']`!) и `writeMode !== 'read_only'`.
5. **Поддерживаемые типы документов (строгое ограничение):**
   - `vaulter-ai` работает **ТОЛЬКО** со структурированными ресурсами Vaulter:
     - `ResourceType::Text` (`vaulter/rich-text`: `TextReader`, `text.replace_exact@1`, `text.insert_block@1`, `text.delete_block@1`, при активном `vaulter.collaboration` — `LiveTextCommandOwner` через `'journal'`).
     - `ResourceType::Sheet` (`vaulter/spreadsheet`: `SheetReader`, `sheet.fill_formula@1` через `SheetCommandOwner`).
   - **Бинарные PDF, сканы, счета `billing_legal_docs` и произвольные файлы НЕ поддерживаются `vaulter-ai`** и жёстко отклоняются (`return []`).
6. **Механизм пробуждения чата (`ChatEventWakeup`):**
   - По умолчанию `OfficeServiceProvider::chatWakeup()` использует **PostgreSQL `LISTEN/NOTIFY`** (`pg_notify` + выделенное non-persistent PDO-подключение к writer, несовместимое с PgBouncer transaction pooling — требуется прямое session-pinned соединение к PG 19 writer).
   - При нагрузке >200 одновременных SSE-сессий включается опциональный **Centrifugo `>= 6.9`** (`uni_http_stream`, конфиг `vaulter-ai.chat.centrifugo.{url,api_key,token_secret}`, где `token_secret >= 32` байт).

### 2.2 `vaulter-collaboration` (`7ceaa0f`)
1. **Активация и топология безопасности:**
   - Модуль `vaulter.collaboration` имеет `Activation::OptIn` и включается только при `vaulter.modules.collaboration = true`.
   - Сайдкар `@vaulter/collaboration-hub` (Hocuspocus v4, протокол **`yjs`**) аутентифицирует браузерные WebSocket-подключения по **HS256 JWT** с `token_ttl <= 300` сек (`clock_skew <= 15` сек).
   - **Инвариант ключей:** набор `vaulter-collaboration.hub.jwt_keys` (`kid:secret`, каждый `>= 32` байт, хранится только в `apps/files` — никогда не передаётся в hub!) ДОЛЖЕН быть **криптографически отличен** от `hub.webhook_secret` (HMAC для обратных вызовов hub ↔ `apps/files`), что проверяется встроенным инвариантом `SecretsInvariant`.
   - **Мгновенный отзыв прав:** `control.transport = 'redis'` (`RedisControlTransport`) публикует события `drive.access.effective_permissions_changed` в канал `vaulter:collab:control`, немедленно разрывая активные сессии отозванных редакторов; `drain.cache_store = 'redis'` (никогда `'array'`/`'null'`).
2. **ОБЯЗАТЕЛЬНЫЙ upstream-фикс 8 файлов для `tenant_id bigint` / `(int)` casts (Audit A2 #41!):**
   Без этого PR при `vaulter.ids.host_keys = 'uuid'` строгий режим комнат молча деградирует до `'standard'`, а запись в `v_collaboration_client_ids`/`v_collaboration_commands` падает с ошибкой типов PostgreSQL или `InvalidArgumentException`. Точный список всех **8** файлов:
   1. `packages/collaboration/src/Schema/StrictRoomSchema.php:86,102` — заменить `$table->bigInteger('tenant_id')` на `HostKeyColumns::add($table, 'tenant_id', nullable: false, index: false)` в `clientIds()` и `commands()`.
   2. **`packages/collaboration/src/Schema/CollaborationSchema.php:42-51`** — добавить `KeyColumnExpectation(..., 'tenant_id', 'HK')` для `v_collaboration_client_ids` и `v_collaboration_commands` в `keyColumns()`.
   3. `packages/collaboration/src/CollaborationHub.php:233,250` — убрать `(int) $call->tenant` в `bindBrowser()` и `appendFenced()`.
   4. `packages/collaboration/src/Persistence/CommandJournal.php:100,445` — убрать `(int) $scope->tenant` в `register()` и `scope()`.
   5. `packages/collaboration/src/RoomOwnership.php:55,158,163,178,189,214` — заменить проверку `(string)(int)$document->tenantId === $document->tenantId` (L55, ложно понижающую UUID-тенантов до `'standard'`!) и сигнатуры `int $tenant` / `LogTables::int($row->tenant_id)` на `int|string` host-key валидацию.
   6. `packages/collaboration/src/Persistence/CommandActor.php:29` — снять запрет на нецелочисленный `$tenant` (`(string)(int)$tenant !== $tenant`), принимая валидный `HostKey` (`uuid`/`ulid`/`string`/`bigint`).
   7. `packages/collaboration/src/Http/Controllers/Collaboration/HubCommandController.php:79` — убрать `(int) $doc->tenantId` в `acquire()`.
   8. `docs/database/sql/collaboration-agent.sql:19,33` — заменить `tenant_id bigint NOT NULL` на актуальный тип документации.
   - **Кросс-репозиторная очистка в `vaulter-editor-pro`:** удалить временный костыль в `vaulter-editor-pro/packages/exchange/src/Operations/ExchangeOperations.php:966-968` (обнуляющий нецелочисленный `$rawTenant`), чтобы DOCX-импорт/экспорт сохранял реальный UUID тенанта в `CommandJournal`!

### 2.3 `vaulter-editor-pro` (`070d9f6`)
1. **Границы функциональности (строго `DOCX` поверх `vaulter/rich-text`, БЕЗ PDF, БЕЗ ЭП и БЕЗ выдуманного типа `vaulter/editor-pro`!):**
   - `Vaulter\EditorPro\Exchange\Enums\ExchangeFormat` содержит **единственный case `ExchangeFormat::Docx = 'docx'`**.
   - **Типа документа `vaulter/editor-pro` НЕ существует!** И `vaulter-editor-pro-review`, и `vaulter-editor-pro-exchange` работают с документами типа **`vaulter/rich-text`** под runtime-гейтом `vaulter.editor_pro.review`.
   - **PDF-рендеринг юридических документов (счета, акты, УПД) и электронная подпись НЕ входят в `vaulter-editor-pro`** и остаются целиком в `EdufyDocumentRenderer` (модуль `Billing`).
   - `vaulter-editor-pro-exchange` запускает встроенный в образ exchange-воркера `apps/files` Node `>=26.13.1` + `libatomic1` CLI `/opt/vaulter-runtimes/editor-pro-docx/dist/cli.js` через локальный `Symfony\Component\Process\Process` (`NodeDocxExchangeRuntime.php:232`) на очереди **`vaulter-exchange`**, с жёсткой защитой от ZIP-бомб (`max_entries=2000`, `max_entry_bytes=50MiB`, `max_total_bytes=150MiB`, `max_ratio=100`, `max_rels_bytes=256KiB`).
2. **Согласование CRM-договоров и защита ревизий (`vaulter-editor-pro-review`):**
   - `RevisionPinRepository` (`packages/review/src/Repositories/RevisionPinRepository.php`) реализует `RevisionPruneProtection`: защищает закреплённые ревизии (`v_document_revision_pins`) от `PruneRevisionsCommand`, а бессрочные пины синхронизируются с `keep_forever`.
   - `v_document_comment_anchors` + `v_document_comment_states` + `v_document_suggestions` обеспечивают redlining договоров с родителями/подрядчиками (включая `vaulter-documents.tiptap.block_ids = true` и автоматическое перепривязывание анкеров `SnapshotAnchorReconciler` / `RestoreAnchorTransitionSink`).
   - PHP-схемы `ExchangeSchema` и `ReviewSchema` уже используют `HostKeyColumns::add($table, 'tenant_id', ...)` и полностью совместимы с `VAULTER_HOST_KEYS=uuid` (требуется только убрать workaround в `ExchangeOperations.php:966-968`).

### 2.4 `vaulter-sheets` (`5cf7cf4`)
1. **Архитектура runtime (`port 3100`), realtime (публичный WSS + internal `:3101`, `univer-sheets`), локали и проекций (Audit A2 #37, #38; Audit A3 #22):**
   - Модуль `vaulter.sheets` (`Activation::Auto`) добавляет тип документа `vaulter/spreadsheet`, HTTP-сайдкар **`@vaulter/sheets-runtime`** (Univer OSS `1.5.2`, Node `>=26.13.1` + `libatomic1`, **`PORT=3100`** по `packages/runtime/Dockerfile:26` → `vaulter-sheets.runtime_url = env('SHEETS_RUNTIME_URL', 'http://vaulter-sheets-runtime:3100')`, аутентификация по `SHEETS_RUNTIME_TOKEN_FILE`) и разреженную PG-проекцию ячеек (`v_sheets_projection_{builds,heads,sheets,tables,columns,rows,cells}`), обновляемую outbox-потребителем `PublishCellProjection`.
   - Модуль `vaulter.sheets-realtime` (`Activation::OptIn` через `vaulter.modules.sheets-realtime = true`) подключает **отдельный Docker-сайдкар `@vaulter/sheets-realtime`** (`Node >= 26.13.1` + `libatomic1`, **`PORT=3101`** из `packages/realtime/Dockerfile:27`, протокол **`univer-sheets`** через `WorkbookRoomDriver`). **`vaulter-sheets.realtime.url` возвращается напрямую браузеру из `WorkbookRoomDriver::endpoint()`**, поэтому ОБЯЗАН указывать строго на публично доступный браузеру WSS URL **`env('SHEETS_REALTIME_PUBLIC_URL', 'wss://sheets-realtime.edufy.local')`** (никогда внутренний Docker hostname `ws://vaulter-sheets-realtime:3101`!), а внутренний HTTP-адрес для server-side healthcheck/control вынесен отдельно в **`SHEETS_REALTIME_INTERNAL_URL=http://vaulter-sheets-realtime:3101`**. `WorkbookRoomDriver` регистрируется в слоте `CollaborationProtocolDriver` и декорируется **ОТДЕЛЬНО** от `yjs` с фича-ключом **`vaulter.sheets.realtime`**!
   - На клиенте `@vaulter/sheets-vue` инициализируется с локалью **`ruRU`**; встраивание табличных фрагментов в текстовые документы идёт через `@vaulter/sheets-tiptap`.
2. **Обмен `CSV`/`XLSX` (`list<string>` конфиг!) и обязательная защита от CSV Formula Injection:**
   - В `apps/files/config/vaulter-sheets.php` ключ `exchange.formats` ОБЯЗАТЕЛЬНО парсится в PHP **`list<string>`** (`array_values(array_filter(array_map(..., explode(',', (string) env('SHEETS_EXCHANGE_FORMATS', 'csv,xlsx'))), ...))`, НИКОГДА сырая строка!), с настроенным соединением `exchange.queue_connection = 'sheets-exchange'` (очередь `sheets-exchange`, лимит `32 MiB`, `max_active_per_actor = 8`).
   - **Обязательная защита от CSV Formula Injection (CWE-1236, часть теста `S25`):** при экспорте в CSV любое строковое значение ячейки, начинающееся (в т.ч. после пробелов/управляющих символов) с `=`, `+`, `-`, `@`, `\t` (`0x09`) или `\r` (`0x0D`), нейтрализуется префиксным экранированием (`'` внутри кавычек в соответствии с OWASP CSV Injection Defense), а при импорте CSV формулы, начинающиеся с DDE/внешних команд (`=cmd|`, `=WEBSERVICE`, `=IMPORTXML`), жёстко отклоняются до попадания в Univer workbook.
3. **ОБЯЗАТЕЛЬНЫЙ upstream-фикс `BIGINT`, `?? 0` у writer'ов И `'0'`/`0` sentinels у queued reader'ов (Audit A2 #41!):**
   1. `packages/sheets/src/Schema/SheetsSchema.php:27-72` — переписывать `tenant_id bigint` и `subject_id bigint` через `Vaulter\Schema\HostKeyColumns::sqlType($db->getDriverName())` в `create()` и объявить их `'HK'` в `keyColumns()`.
   2. `packages/sheets/database/sql/sheets_commands.sql`, `sheets_exchange_admissions.sql`, `sheets_exchange_jobs.sql` — синхронизировать SQL-шаблоны `tenant_id` и `subject_id`.
   3. `packages/sheets/src/Actions/CommitWorkbookCommand.php:331,334` — убрать `?? 0` (fail-closed при отсутствующем tenant/actor).
   4. `packages/sheets/src/Realtime/AppendWorkbookMutation.php:258,260` — убрать `?? 0`.
   5. `packages/sheets/src/Exchange/ExchangeActorScope.php:25,28` — убрать `?? 0`.
   6. **`packages/sheets/src/Jobs/RunWorkbookCommand.php:60-63`** — убрать `'0'` / `0` sentinels (`$context->operation->tenant->id ?? '0'` и `(string) ($actor->id ?? 0) !== $subjectId`) при восстановлении фоновой команды!
   7. **`packages/sheets/src/Jobs/RunWorkbookExchange.php:78-81`** — убрать `'0'` / `0` sentinels (`($context->operation->tenant->id ?? '0') !== $tenantId` и `(string) ($actor->id ?? 0) !== $subjectId`) при восстановлении фонового exchange-задания!

---

## 3. Единый каталог фича-ключей и 4-слойное Per-Tenant гейтирование (`Tariffler`) поверх process-global `VaulterPluginActivationGate`

**Ключевой архитектурный факт (`vaulter/packages/core/src/Modules/VaulterPluginActivationGate.php`):**
`VaulterPluginActivationGate::isEnabled(string $pluginId)` читает замороженную на уровне PHP-процесса карту `Kernel::isActive($moduleId)` из `config('vaulter.modules.*')`, а `Profile::documentTypes()` задаётся статически на уровне профиля. Следовательно, **per-tenant тарификация ОБЯЗАНА выполняться в рантайме** через `commerce.entitlements.check_many` (`service_contexts: [...]`, чтение `data.result.features[$key]['outcome'] === 'allow'`) с **единым замороженным списком 5 ключей фич** (`vaulter.ai.documents`, `vaulter.ai.sheets`, `vaulter.collab.realtime`, `vaulter.editor_pro.review`, `vaulter.sheets.realtime` — эталон в [vaulter_ai_controllm_and_gating.php](../examples/php/vaulter_ai_controllm_and_gating.php)):

| Слой перехвата | Что гейтит | Канонические фича-ключи `Tariffler` | Поведение при отказе / недоступности `apps/commerce` |
|---|---|---|---|
| **1. HTTP Middleware + Action Gates (`RequireTenantVaulterFeatureMiddleware`)** | Маршруты review & DOCX exchange поверх `vaulter/rich-text`, маршруты `vaulter-sheets`, а также **ОБЕ** HTTP-границы `vaulter-ai` (`middleware` API и `workspace_middleware` web!) | **`vaulter.editor_pro.review`**, **`vaulter.ai.documents`**, **`vaulter.ai.sheets`** | **Fail-closed `403 Forbidden`**; чтение уже существующих документов школы остаётся разрешённым (read-only downgrade при истечении подписки) |
| **2. `TarifflerVaulterAiHostPolicy` (`Vaulter\Ai\Core\Contracts\HostPolicy`)** | Все промпты и мутирующие команды Vaulter-AI (`text.replace_exact@1`, `text.insert_block@1`, `text.delete_block@1`, `sheet.fill_formula@1` внутри инструмента `office_prepare`) по доверенному `$resource->resourceType` + лимиты `maxTokens`, `maxCostMicros` и цены `inputCostMicrosPerMillion` / `outputCostMicrosPerMillion` из подписанного `RateCardSnapshot` | **`vaulter.ai.documents`**, **`vaulter.ai.sheets`** | **Подтверждённый `outcome === 'deny'`:** `HostProfile(commands: [], maxTokens: 0, maxCostMicros: 0)` → `rejected` + отзыв делегации; **временный сбой `apps/commerce` (`!ok \|\| pending`):** `OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable')` → `releaseLease('reconcile')` с сохранением run и делегации (Audit A5 #14)! |
| **3. ДВА раздельных декоратора `TariffGatedCollaborationProtocolDriver` (`CollaborationProtocolDriver`)** | Выдача WS-сессий:<br>• протокол **`yjs`** (`HocuspocusCollaborationDriver`)<br>• протокол **`univer-sheets`** (`WorkbookRoomDriver`)<br>Обязательно нормализует `$grant->principal->id` в канонический `'user:' . strtolower($uuid)` (`^user:<uuid>$`) до вызова `commerce.entitlements.check_many` (Audit A3 #20)! | • `yjs` → **`vaulter.collab.realtime`**<br>• `univer-sheets` → **`vaulter.sheets.realtime`** | **Fail-closed:** отклоняет выдачу WS-токена (также проверяет `notAfter <= time() + 300`); пользователь откатывается на одиночное REST-редактирование |
| **4. `EdufyControLlmPort` (`LlmPort`) + `EdufyResumableOfficeExecutor` (`ResumableOfficeExecutor`)** | Фактическое списание AI-кредитов за каждый ход ассистента через `apps/ai` (`ai.runs.request` + `ai.runs.events.read`) → `apps/commerce` (`Tariffler`) с возобновлением runs в любом воркере `office-agent` | `ai.credits` (rate card `ru-school-standard-2026` / `vaulter_document_assistant`) | `ReserveUsage` → `authorizeDispatch` → async run events → `SettleUsage`; при исчерпании квоты возвращает `ErrorCode::LimitExceeded`, НИКОГДА не завершает turn при `pending` |

---

## 4. Сквозная последовательность: CRM-документ/таблица + Collaboration + Vaulter-AI → ControLLM/Tariffler

```mermaid
sequenceDiagram
    autonumber
    actor Editor as Сотрудник школы (Vue UI)
    participant Files as apps/files (Vaulter + AI + Collab)
    participant Comm as apps/commerce (Tariffler)
    participant Hub as @vaulter/collaboration-hub (yjs)
    participant Ai as apps/ai (AiCore + ControLLM)
    participant PG as PG 19 (schema: files)

    Editor->>Files: Запрос WS-сессии для CRM-договора (vaulter/rich-text)
    Files->>Comm: WireClient::call(operationId: "commerce.entitlements.check_many", service_contexts: ["school_lesson"], feature_keys: ["vaulter.collab.realtime"])
    Comm-->>Files: data.result.features["vaulter.collab.realtime"].outcome = "allow"
    Files->>PG: Запись комнаты (tenant_id uuid, strict profile) + PermissionVersions::current(driveId)
    Files-->>Editor: CollaborationSession (HS256 JWT, TTL<=300s)
    Editor->>Hub: WSS connect + Yjs sync (режим durable)

    Editor->>Files: Промпт в Vaulter-AI ("Согласуй п. 4.2 договора", live school_source credential)
    Files->>Comm: TarifflerVaulterAiHostPolicy -> check_many(["vaulter.ai.documents"])
    Comm-->>Files: outcome = "allow", evaluated_attributes (rate_card_slug, max_tokens, max_cost_micros)
    Files->>PG: OfficeRunDispatcher -> mint run delegation (kind: query identity.principals.delegate_async_run, TTL<=900s) -> v_ai_run_delegations + allocateOrGetTurnSeq() + enqueue ResumeOfficeRun
    Files->>PG: TextReader читает v_ai_text_blocks (tenant_id uuid)
    Files->>Ai: Queued worker -> forRun() -> WireClient::call(operationId: "ai.runs.request", payload.request + input.run_id)
    Ai->>Comm: Tariffler ReserveUsage + authorizeDispatch
    Comm-->>Ai: ReservationReceipt (dispatchAuthorized=true, fence)
    Ai-->>Files: 202 data.result.{task_id, status: "queued", reused: false}
    Files->>Ai: Paginate WireClient::call(operationId: "ai.runs.events.read", task_id, run_id, after_seq=lastConsumedSeq, cursor) до next_cursor=null
    Ai-->>Files: events (tool_call: office_prepare[text.replace_exact@1], verified usage) + status: "completed", next_cursor: null (usage отдаётся ДО toolInputComplete!)
    Ai->>Comm: Tariffler SettleUsage (фактический usage из ControLLM)
    Files->>PG: Сохранение v_ai_proposals (ApprovalMode::Human) + finishRun() (bool check) + revoke_delegation
    Files-->>Editor: Proposal diff (SSE через PG LISTEN/NOTIFY или Centrifugo)
    Editor->>Files: Подтверждение правки (Approve Proposal)
    Files->>PG: LiveTextCommandOwner -> v_collaboration_commands (tenant_id uuid)
    Files->>Hub: Append fenced Yjs update (HMAC webhook_secret)
    Hub-->>Editor: Live Yjs обновление в редакторе
```

---

## 5. Потабличная инвентаризация `data-ownership.json` и `TenantSqlCarrierPolicies` (все 43 таблицы спутников) (Audit A2 #39, #45)

Все 43 таблицы спутников размещаются в owner-схеме `files`, принадлежат роли `files_owner` (`db verify` V1/V2/V3/V6), имеют `owner_service = 'files'` в `architecture/manifests/data-ownership.json` и регистрируются в `Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies` **строго поимённо (без масок `v_*`)**:

| Спутник | Класс правила `TenantSqlCarrierRule` | Кол-во | Точный список таблиц (с префиксом `v_`) | Изоляция тенанта (сверено по реальному DDL!) |
|---|---|---:|---|---|
| **`vaulter-ai` Core** (16) | `VaulterAiStringTenantCarrierRule` | **8** | `v_ai_read_tokens`, `v_ai_search_pages`, `v_ai_proposals`, `v_ai_owner_routes`, `v_ai_runs`, `v_ai_chat_sessions`, `v_ai_channel_sessions`, `v_ai_provider_secrets` | Прямая колонка `tenant_id varchar(255) COLLATE "C"` (хранит канонический 36-char UUID тенанта в строковом виде; проверяется `tenant_id = :active_tenant_uuid_str`) |
| **`vaulter-ai` Core** | `VaulterIndirectParentFkCarrierRule` | **8** | `v_ai_search_items` (FK `snapshot_id` → `v_ai_search_pages`), `v_ai_proposal_payloads` (FK `proposal_id` → `v_ai_proposals`), **`v_ai_dispatches` (FK `proposal_id` → `v_ai_owner_routes(proposal_id)` — колонки `tenant_id` в `OfficeCoreSchema.php:539` НЕТ!)**, `v_ai_run_inputs` (FK `run_id` → `v_ai_runs`), `v_ai_run_steps` (FK `run_id` → `v_ai_runs`), `v_ai_chat_messages` (FK `session_id` → `v_ai_chat_sessions`), `v_ai_chat_events` (FK `session_id` → `v_ai_chat_sessions`), `v_ai_tool_calls` (FK `run_id` → `v_ai_runs`) | Косвенная изоляция через FK на родительскую `v_ai_*` таблицу с `tenant_id` |
| **`vaulter-ai` Documents** (4) | `VaulterDirectTenantUuidCarrierRule` | **3** | `v_ai_text_commands`, `v_ai_text_projection_heads`, `v_ai_text_blocks` | Прямая колонка `tenant_id uuid` (`HostKeyColumns`, `AiDocumentsSchema.php:70,139,165`) |
| **`vaulter-ai` Documents** | `VaulterIndirectParentFkCarrierRule` | **1** | `v_ai_text_command_evidence` (FK `receipt_id` → `v_ai_text_commands`) | Косвенная изоляция через FK на `v_ai_text_commands` |
| **`vaulter-collaboration`** (6) | `VaulterDirectTenantUuidCarrierRule` | **2** | `v_collaboration_client_ids`, `v_collaboration_commands` | Прямая колонка `tenant_id uuid` (**ПОСЛЕ 8-файлового upstream-фикса `StrictRoomSchema.php:86,102` + `CollaborationSchema.php`!**) |
| **`vaulter-collaboration`** | `VaulterIndirectParentFkCarrierRule` | **3** | `v_collaboration_heads`, `v_collaboration_updates`, `v_collaboration_receipts` (все FK `document_id` → `v_documents`) | Косвенная изоляция через FK на `v_documents` (`tenant_id uuid`) |
| **`vaulter-collaboration`** | `VaulterCollabScopeKeyCarrierRule` | **1** | `v_collaboration_permission_versions` (PK `scope_key varchar(191)`: `drive:<uuid>` или `global`) | **`SELECT`:** `PermissionVersions::current($driveId)` (`PermissionVersions.php:39-47`) читает `['drive:'.$driveId, 'global']` вместе при штатной выдаче комнаты — разрешается узкий `SELECT` строки `'global'` **ТОЛЬКО в паре с проверенным `drive:<uuid>` активного тенанта**! **`INSERT`/`UPDATE`/`DELETE` строки `'global'`:** строго привилегированные (`platform`/system/relay), запрещены из пользовательских tenant-запросов! |
| **`vaulter-editor-pro`** (6) | `VaulterDirectTenantUuidCarrierRule` | **6** | **Exchange (2):** `v_document_exchange_jobs`, `v_document_sections`<br>**Review (4):** `v_document_revision_pins`, `v_document_comment_anchors`, `v_document_suggestions`, `v_document_comment_states` | Прямая колонка `tenant_id uuid` (`HostKeyColumns` в `ExchangeSchema` и `ReviewSchema`) + FK на `v_documents` / `v_document_revisions` / `v_node_comments` |
| **`vaulter-sheets`** (11) | `VaulterDirectTenantUuidCarrierRule` | **3** | `v_sheets_commands`, `v_sheets_exchange_jobs`, `v_sheets_exchange_admissions` | Прямая колонка `tenant_id uuid` и `subject_id uuid` (**ПОСЛЕ upstream-фикса `SheetsSchema.php:27-72` + 3 SQL + 3 writers + 2 queued readers!**) |
| **`vaulter-sheets`** | `VaulterIndirectParentFkCarrierRule` | **8** | `v_sheets_projection_builds` (FK `document_id`), `v_sheets_projection_heads` (PK/FK `document_id`), `v_sheets_projection_sheets` (FK `build_id`), `v_sheets_projection_tables` (FK `build_id, sheet_id`), `v_sheets_projection_columns` (FK `build_id, table_id`), `v_sheets_projection_rows` (FK `build_id, table_id`), `v_sheets_projection_cells` (FK `build_id, sheet_id`), `v_sheets_realtime_links` (FK `v_collaboration_updates` + `v_sheets_commands`) | Косвенная изоляция через FK на `v_documents` / `v_sheets_projection_builds` / `v_sheets_commands` |

*(Итоговый контроль полноты таблиц в схеме `files`: `8 + 8 + 3 + 1 + 2 + 3 + 1 + 6 + 3 + 8 = 43` upstream-таблицы спутников + `31` активная базовая таблица ядра Vaulter из Спецификации 04 = **74 активных upstream-таблицы `v_*`** в профиле по умолчанию [+ 2 опциональные таблицы Webhooks = **76 известных upstream-таблиц `v_*`** во всех 5 репозиториях]; дополнительно в `P3.5` в схеме `files` создаётся и регистрируется в `data-ownership.json` и `TenantSqlCarrierPolicies` хостовая зашифрованная таблица делегаций **`files.v_ai_run_delegations`** с прямой изоляцией `tenant_id` и PK `(tenant_id, run_id)` — учётные данные делегаций НИКОГДА не хранятся в `v_ai_runs.input`!)*

---

## 6. Критерии приёмки, разделение гейтов `P3.5` vs `P9.3`/`P9.4` и обязательные тесты (Audit A2 #33; Audit B2 #36)

1. **Bootstrap & Schema Gate (`PG 19`, `VAULTER_HOST_KEYS=uuid`, `auto_load_migrations=false`):**
   - `php tools/bin/db verify` проходит с 0 ошибками V1/V2/V3/V6 на всех **74 активных таблицах `v_*`** в схеме `files` (отсутствие необъявленных таблиц подтверждается в профиле без Webhooks!).
   - `information_schema.columns` подтверждает тип `uuid` для `v_collaboration_client_ids.tenant_id`, `v_collaboration_commands.tenant_id`, `v_sheets_commands.{tenant_id,subject_id}`, `v_sheets_exchange_jobs.{tenant_id,subject_id}`, `v_sheets_exchange_admissions.{tenant_id,subject_id}` и отсутствие `tenant_id` у `v_ai_dispatches`.
   - `AiDocumentsSchema::assertSameConnectionAsCore()` проходит; негативный тест с отличающимся `VAULTER_AI_DB_CONNECTION` падает при загрузке провайдера.
   - `apps/files/config/vaulter-sheets.php` возвращает PHP `list<string>` для `exchange.formats`; `apps/files/config/queue.php` резолвит `sheets-exchange`, `vaulter-exchange`, `office-agent`; `vaulter-ai.middleware` И `vaulter-ai.workspace_middleware` оба защищены `RequireTenantVaulterFeatureMiddleware`.
2. **Collaboration (`yjs`) & Sheets Realtime (`univer-sheets`, port `3101`) Security:**
   - UUID-тенант получает `strict` профиль комнаты в `RoomOwnership::selectProfile()` (без деградации в `standard`); `PermissionVersions::current($driveId)` успешно читает пару `['drive:<id>', 'global']`, тогда как попытка tenant-записи в `'global'` отклоняется SQL-гардом!
   - Отзыв прав в `v_node_grants` публикует сообщение через `RedisControlTransport` и отключает активный клиент Hocuspocus < 1 сек; попытка выдать токен с TTL > 300s отклоняется.
   - Оба декоратора `CollaborationProtocolDriver` (`yjs` → `vaulter.collab.realtime` и `univer-sheets` → `vaulter.sheets.realtime`) протестированы раздельно (включая живой WS-контейнер `@vaulter/sheets-realtime` на порту `3101`!).
3. **Editor Pro DOCX (встроенный CLI в воркере `files`) & Review:**
   - Круговой цикл `vaulter/rich-text` ↔ `.docx` с комментариями и предложениями (redlining) через встроенный `/opt/vaulter-runtimes/editor-pro-docx/dist/cli.js` (`Node >= 26.13.1` + `libatomic1`, локальный `Process` в воркере очереди `vaulter-exchange`), проверка ZIP-bomb лимита, runtime-гейта `vaulter.editor_pro.review` и сохранения `tenant_id` (без обнуления в `ExchangeOperations`).
   - Попытка удалить закреплённую ревизию (`RevisionPinRepository`) через `PruneRevisionsCommand` блокируется.
4. **Sheets (`S25` — обе части: UUID host-keys + CSV Formula Injection!):**
   - Пересчёт формул через `@vaulter/sheets-runtime` (Univer OSS 1.5.2), публикация `v_sheets_projection_cells`, экспорт/импорт `CSV` и `XLSX`, плюс тест восстановления фоновых `RunWorkbookCommand`/`RunWorkbookExchange` (вкл. fail-closed отказ при отсутствующем контексте на старой записи вместо `'0'`/`0`!).
   - Негативный тест CSV injection: ячейка `=CMD|' /C calc'!A0`, `+1+1`, `-2+3`, `@SUM(A1)` при экспорте в CSV нейтрализуется, при импорте опасные формулы отклоняются.
5. **Vaulter-AI + Per-Tenant Tariffler Gating (`S26`) — Чёткое разделение `P3.5` vs `P6.1`/`P6.3` vs `P9.3`/`P9.4` (Audit A3 #18–#22, #24; B3 #19, #20; Audit A4 #13–#18; B4 #11–#12; Audit A5 #10–#18, #24; B5 #7–#8):**
   - **В `P3.5` (зелёный `php tools/bin/contracts check` + двухэтапная валидация схем и SPI-тесты с fixture `WireClient`):**
     - `apps/files/service.json` `consumes.http` включает **ТОЛЬКО уже существующую `ai.runs.request`** (не добавляет `commerce.entitlements.check_many`, `ai.runs.events.read` и `identity.principals.{delegate_async_run,revoke_delegation}` до `P6.1`/`P6.3`!), благодаря чему `php tools/bin/contracts check` проходит на 100% GREEN в Фазе 3!
     - **Двухэтапная валидация схем и интерфейсов:** (a) базовый `EdufyControLlmPort(emitServiceContext: false)` проходит **живую** `contracts/ai/http/v1/runs.request.request.schema.json` с 0 ошибками; (b) расширенный `EdufyControLlmPort(emitServiceContext: true)`, `ai.runs.events.read` (с `run_id`, `task_id`, `next_cursor` по `oneOf` без `""` и `'office_prepare'`), `identity.principals.{validate_run_delegation,delegate_async_run (kind=query),revoke_delegation}` (без изменения `identity.principals.validate` v1 — 0 N-1 breaking changes!) проходят закреплённый **`plan/packs-int/examples/contracts/ai_runs_v1_extensions.json`**, а `commerce.entitlements.check_many` — `commerce_admin_and_entitlements_operations.json`; `Files\Application\Ports\{Ai\AiRunClientPort,Identity\RunDelegationPort}` проверены как реальные интерфейсы (`ports: []` для moduleless BFF `student`/`admin`).
     - `OfficeRunDispatcher::dispatch()` + `FilesRunDelegationCredentialProvider` / `RunDelegationStore` проверены на реальный выпуск делегации (`kind: query` `identity.principals.delegate_async_run`) + постановку `ResumeOfficeRun` в очередь (0 синхронных `executeRun()`!), клиентскую обрезку TTL `<= 900s` (Identity `+3600s` → `forRun()` на `+901s` отклоняет!), хранение в `files.v_ai_run_delegations` (НЕ в `v_ai_runs.input`!), 0 вызовов `identity.principals.exchange` из очереди и отзыв на терминальном `finishRun()` или подтверждённом отзыве entitlement.
     - `EdufyControLlmPort` проверен на `computeFullInputDigest()` со всеми бюджетными полями `HostProfile`, строгую проверку `task_id` (`ai.task_id_mismatch`), отклонение `next_cursor: ""` (`ai.invalid_next_cursor`) и отсутствующего `events` (`ai.malformed_events_payload`), durable `lastConsumedEventSeq` дедупликацию после потери lease (`after_seq = lastConsumedEventSeq`, 0 дублей usage/tool calls!), выдачу `usage` СТРОГО ДО `toolInputComplete` (`'office_prepare'`) с блокировкой `Office` при низком потолке токенов (0 вызовов `Office`!), и `ai.missing_verified_usage_event` при `completed` без `usage`.
     - `EdufyResumableOfficeExecutor` (`'edufy-controllm'`) проверен на: (a) сохранение run в `'reconcile'` и сохранение делегации при временном сбое Commerce (`commerce.entitlements_unavailable`) или ретраибельной ошибке поллинга AI, (b) немедленный fail-closed при подтверждённом отзыве entitlement (`outcome === 'deny'` → `revokeRunDelegation` + `finishRun(..., 'rejected')` с **0 AI egress и 0 commit resumption**), (c) явный персистированный `turn_seq` через `allocateOrGetTurnSeq()`, (d) проверку `finishRun() === true` (`false` → `vaulter_ai.lease_lost_on_finish`), (e) кросс-воркерное возобновление `ResumeOfficeRun::handle()`.
     - `TariffGatedCollaborationProtocolDriver` нормализует сырой UUID `$grant->principal->id` в канонический `'user:' . strtolower($uuid)` (`^user:<uuid>$`) перед `commerce.entitlements.check_many`; `vaulter-sheets.realtime.url` возвращает браузерный WSS URL (`SHEETS_REALTIME_PUBLIC_URL`), а `vaulter-sheets.runtime_url` указывает на порт `3100`.
     - В одном процессе `apps/files` Тенант А (с правами `vaulter.ai.documents`, `vaulter.ai.sheets`, `vaulter.collab.realtime`, `vaulter.editor_pro.review`, `vaulter.sheets.realtime`) проходит, а Тенант Б (без прав) получает fail-closed отказ на всех 4 рубежах (вкл. API + workspace web + оба WS-протокола); при `ResourceEntry(writeMode: 'read_only')` или бинарном PDF `allowedCommands()` возвращает `[]`.
   - **В `P6.1` и `P6.3` (активация owner-контрактов и `consumes.http`):**
     - `P6.1` добавляет `"commerce.entitlements.check_many"` в `apps/files/service.json` `consumes.http` одновременно с публикацией контракта в `apps/commerce` и включает live binding.
     - `P6.3` добавляет `"ai.runs.events.read"`, `"identity.principals.delegate_async_run"` и `"identity.principals.revoke_delegation"` в `apps/files/service.json` `consumes.http` одновременно с публикацией контрактов в `apps/ai` (вкл. `identity.principals.validate_run_delegation` в `apps/ai` `consumes.http`) и `apps/identity`, расширяет `contracts/ai/http/v1/runs.request.request.schema.json` опциональным `service_context` и переключает `EdufyControLlmPort::$emitServiceContext = true`!
   - **В `P9.3` и `P9.4` (живой кросс-сервисный `E2E-24` после деплоя `P6.1` и `P6.3`):**
     - Полный живой прогон Vaulter-AI (`apps/files`) → живой `Identity` (`delegate_async_run` [`kind: query`]/`validate_run_delegation`/`revoke_delegation`) → живой `AiCore` (`apps/ai`: `ai.runs.request` + `ai.runs.events.read` + `ControLLM`) → живой `Commerce` (`apps/commerce`: `commerce.entitlements.check_many` + `Tariffler` reserve/dispatch/settle) на двух реальных тенантах в одном процессе!
