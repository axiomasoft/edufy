# S02 — Спецификация стартового бота (`4 таблицы`), моста `Chatom` / `Messenger` и федерации `FlexCRM ↔ aiFina F01`

> **Покрываемые решения:** `D05`, `D06`, `D08`, `D09`, `D10`, `D11`, `D13` ([`00-ARCHITECTURE-CONSENSUS.md`](../00-ARCHITECTURE-CONSENSUS.md))
> **Затрагиваемые репозитории:** `packages/agentools`, `packages/chatom`, `edufy` (`apps/community`, `modules/community/Messenger`), `aifina`, `flexcrm`
> **Связанные примеры:** [`bot-spec.v1.schema.json`](../examples/schemas/bot-spec.v1.schema.json) · [`0001_agentools_bot_4tables.sqlite.sql`](../examples/migrations/0001_agentools_bot_4tables.sqlite.sql) · [`0002_agentools_bot_4tables.pg.sql`](../examples/migrations/0002_agentools_bot_4tables.pg.sql) · [`f01-deal-settlement.v1.schema.json`](../examples/schemas/f01-deal-settlement.v1.schema.json) · [`aifina-federation.lock.json`](../examples/schemas/aifina-federation.lock.json) · [`f01-dual-pin-and-parity.vectors.json`](../examples/golden-vectors/f01-dual-pin-and-parity.vectors.json)

---

## 1. Стартовый бот и 4-табличное хранилище (`D08`, `D11`, `D13`)

### 1.1. `BotSpec` → `CompiledBotSpec` и `ModelPort`

- Декларация бота описывается строго по [`bot-spec.v1.schema.json`](../examples/schemas/bot-spec.v1.schema.json) (`fractions@3`). Секреты, учётные ключи и исполняемый код в декларацию не входят.
- `BotCompiler::compile(spec, tool_registry, model_registry, history_port, voice_port?) -> Result<CompiledBotSpec, BootError>`: проверяет наличие всех объявленных инструментов, модели, обязательной истории и допустимость лимитов **до приёма первого сообщения**.
- **`ModelPort` (C4 thin HTTP + SSE по умолчанию, `ScriptedModel` для демо):**
  - Вход: `ModelCallRequest { attempt_id, content_version, route, data_region, messages, tools, limits: { ttfb_ms, total_ms, max_output_tokens, max_cost_minor }, request_hash }`.
  - Выход: `ModelCallOutcome::Completed { parts, finish_reason, provider_ref, usage: Known(UsageStats) | Unknown } | RefusedBeforeSend { code } | UncertainAfterSend { cause }`.
  - **Жёсткое правило:** ровно **1 физический HTTP-запрос** на `attempt_id`. Автоматические скрытые ретраи внутри SDK/HTTP-клиента запрещены. Разрыв SSE, неполный JSON, таймаут после первого байта → `UncertainAfterSend` (никаких скрытых повторов или подмены модели!).

### 1.2. Минимальная 4-табличная схема (SQLite + PostgreSQL)

Полный DDL: [`0001_agentools_bot_4tables.sqlite.sql`](../examples/migrations/0001_agentools_bot_4tables.sqlite.sql) и [`0002_agentools_bot_4tables.pg.sql`](../examples/migrations/0002_agentools_bot_4tables.pg.sql).

| Таблица | Назначение | Ключевые `UNIQUE` и частичные индексы | При внешней истории (`Chatom`) |
|---|---|---|---|
| `agt_conversations` | Локальный диалог и ревизия бота | `UNIQUE(tenant_id, bot_id, external_ref)` | **Не создаётся / не пишется** |
| `agt_messages` | Локальные сообщения с позициями | `UNIQUE(conversation_id, seq)`, `UNIQUE(conversation_id, source_key)`, `UNIQUE(turn_id) WHERE role = 'assistant'` | **Не создаётся / не пишется** |
| `agt_turns` | Авторитетное состояние хода + аренда | `UNIQUE(bot_id, conversation_key, trigger_key)`, `UNIQUE(delivery_id)`, `UNIQUE(bot_id, conversation_key) WHERE state IN ('running', 'publishing')` | Пишется хостом (`conversation_key = chatom_channel_ref`) |
| `agt_attempts` | Outbound-fence всех внешних вызовов (`model`, `tool`, `publish`) | `UNIQUE(turn_id, step, attempt_no)`, `UNIQUE(turn_id, step) WHERE state IN ('fenced', 'unknown')`, `UNIQUE(idem_key) WHERE kind = 'publish'` | Пишется хостом |

**Обязательные инварианты SQLite и Crash-Recovery (`R1–R5`):**
- Фабрика соединений SQLite на **каждом** коннекте выполняет:
  ```sql
  PRAGMA foreign_keys = ON;
  PRAGMA journal_mode = WAL;
  PRAGMA synchronous = FULL;   -- ОБЯЗАТЕЛЬНО! WAL+NORMAL теряет fence-строку при сбое питания!
  PRAGMA busy_timeout = 5000;
  ```
  Запрещено размещать SQLite WAL на сетевых ФС (NFS/SMB).
- Записи в SQLite всегда открываются через `BEGIN IMMEDIATE`; ретрай на `SQLITE_BUSY` допустим **только** на `BEGIN IMMEDIATE`, никогда посреди транзакции.
- **R1 (Приём):** локально — вставка пользовательского `agt_messages` и `agt_turns` в одной транзакции; с Chatom — вставка `agt_turns` по `trigger_key = chatom_message_uuid`, ack outbox только после commit.
- **R2 (Outbound Fence):** строка `agt_attempts(state='fenced')` фиксируется на диск (`synchronous=FULL` / `synchronous_commit=on`) строго **до** первого байта в сеть, условно по `(turns.version, turns.epoch)`.
- **R3 (Settle):** исход попытки + инкремент `turns.version` в одной транзакции, условно по `epoch`. Результат устаревшей эпохи отбрасывается.
- **R4 (Публикация):** локально — вставка `agt_messages(role='assistant')`, `agt_attempts(kind='publish', state='succeeded')` и `agt_turns(state='completed')` в одной транзакции. С Chatom — fence `agt_attempts(kind='publish', idem_key=delivery_id)` до вызова `OutgoingDelivery`, который гарантирует `UNIQUE(client_message_id = delivery_id)` на стороне Chatom!
- **R5 (Детерминизм контекста):** контекст компилируется строго по `seq <= history_cursor`, замороженному при приёме хода.

---

## 2. Мост `Chatom` и единственный маршрут в `Edufy Messenger` (`D09`, `D10`)

### 2.1. Разделение пакетов и отказ от хрупких оверлеев

1. **`packages/agentools`** объявляет чистый контракт `AgenTools\Ports\HistorySource` + абстрактный `HistorySourceContractTest` (0 зависимостей от Chatom!).
2. **`packages/chatom/integrations/agentools-chatom`** (`agentools/chatom`, уже содержит `TranscriptPlugin`, `IncomingConsumer`, `OutgoingDelivery`, `ValidateTranscript`, `AuthorizeDelivery`, кодеки `agentools.{response,ai-citation,artifact-ref,action-ref}`) получает три переносимых класса:
   - `ChatomHistorySource implements AgenTools\Ports\HistorySource` — читает историю строго через ту же проекцию видимости, что и `ValidateTranscript` / `ViewerMessageReader` (исключает попадание скрытых/модерируемых сообщений в контекст модели!), с явными портами `VisibilityPolicy` и `TenantMapping`.
   - `TextResponsePublisher` — публикует проверенный ответ с `client_message_id = delivery_id`, `response_version`, `supersedes`, `citations`, `artifacts`.
   - `AgentRouteGuard` — структурная таблица `agent_routes(bot_id, channel_id PRIMARY KEY, route CHECK(route IN ('outbox','capture')))`.
   - CI Chatom прогоняет `HistorySourceContractTest` из `agentools`.
3. **`edufy` (`modules/community/Messenger` + `apps/community`):**
   - Хрупкий оверлейный патчер `tools/profiles/chatom-transcript/overlays/` (где уже разошлись 3 из 8 SHA-256) **выводится из рабочего пути**!
   - `agentools/chatom` добавляется в `architecture/manifests/private-packages.json` (секция `chatom`, `subdir: integrations/agentools-chatom`) и регистрируется в `apps/community/service.json` → регенерация `apps/community/composer.json` и `bootstrap/providers.php` через `tools/bin/new-service`.
   - Edufy-специфичные реализации (`TranscriptOwnerVisibility`, `SchoolTranscriptTenantMapping`, `TranscriptCommerceBudget`, `TranscriptSourceInvalidator`) остаются в `modules/community/Messenger/integrations/transcript/src/`.
   - **Канонизация тенанта:** единый канонический формат во всех ключах уникальности и БД — **`school:<uuid>`**; устаревший `school-<uuid>` принимается исключительно граничным парсером `SchoolTranscriptTenantMapping::parseCanonical()` и никогда не сохраняется в ключи!

### 2.2. Инварианты единственного триггера и SSE-курсора (`D09`, `D10`)

1. **Структурное взаимоисключение триггеров:**
   - Таблица `agent_routes(bot_id, channel_id PK, route ∈ {'outbox', 'capture'})`: невладеющий маршрут немедленно делает no-op.
   - **Критично (Opus Раунд 1):** ОБА пути (`IncomingConsumer` и `CaptureAgentInvocations`) выводят `trigger_key` строго из **`chatom_message_uuid`** (никогда из `outbox_event_id`!) — гарантирует дедупликацию через `UNIQUE(bot_id, conversation_key, trigger_key)` даже во время rolling deploy!
   - Сообщения, созданные ботами (включая других ботов), пропускаются; дополнительно действует `max_bot_hops = 0` в Edufy.
   - Редактирование сообщения не запускает новый ход, если явно не указана новая команда «Сгенерировать заново» с собственным `trigger_key`.
2. **Повторная проверка видимости перед публикацией:** перед выдачей ответа хост перепроверяет видимость триггер-сообщения и актуальные права; если триггер скрыт/удалён → `RunPhase::Terminal(Cancelled { reason: 'trigger_hidden' })`.
3. **SSE-курсор и запрет ранней выдачи (`D10`):**
   - До прохождения всех гардов (`policy`, `socratic`, `billing`, `source_visibility`) в браузер и на второе устройство передаются **только** служебные события `turn.status` (`queued | thinking | checking | blocked | completed`) — `0` фрагментов текста!
   - SSE-курсор идёт по **per-channel event log** (`channel_events(channel_id, event_seq, kind ∈ {'message.created','message.hidden','turn.status'}, payload_ref)`), а НЕ по `message.seq` — это позволяет стримить ретроактивные скрытия (`message.hidden`).
   - Пропуски `event_seq` (из-за скрытых для текущего зрителя событий) **легальны** и не вызывают перезагрузку; периодические события `cursor` (heartbeat) двигают `Last-Event-ID` клиента вперёд. Запрещено использовать `offset` или счётчик видимых сообщений в качестве курсора.

---

## 3. Федерация `FlexCRM ↔ aiFina F01` (`D05`, `D06`)

### 3.1. Изменения на стороне `aiFina` (`P0.7`)

1. В `crates/aifina-api/src/mcp/catalog/federation_6_tools.rs` и `mod.rs`:
   - Добавить явную `outputSchema` из [`f01-deal-settlement.v1.schema.json`](../examples/schemas/f01-deal-settlement.v1.schema.json) к дескриптору `aifina_federation_get_deal_settlement_status` (`F01`).
   - Выровнять `_meta["dev.agentools/action"]` (поддержка канонических полей `side_effect`, `idempotent_commit`, `confirmation`, с сохранением обратной совместимости парсинга если требуется тестами aiFina).
   - Задокументировать в `contracts/seams/sibling_pinned_mcp_tools.jcs.json` правило расчёта `com.axioma/schemaPin`: удалить только ключ `"com.axioma/schemaPin"` внутри `_meta` (остальные ключи `_meta` и сам объект `_meta` сохраняются!), канонизировать весь объект дескриптора по RFC 8785, взять `sha256:`.
2. В `crates/aifina-api/src/mcp/federation.rs::scrub`:
   - Возвращать **одновременно**:
     ```json
     {
       "structuredContent": { ...scrubbed object... },
       "content": [{ "type": "text", "text": "<RFC8785 JCS of structuredContent>" }],
       "isError": false
     }
     ```
3. В `crates/aifina-api/tests/federation_delivery.rs`: добавить тест паритета всех 3 путей диспетчеризации `aiFina` (`rmcp`, `POST /mcp/v1`, `mcp_loopback.rs`) — идентичный результат `F01` на одной фикстуре.

### 3.2. Изменения на стороне `FlexCRM` (`P0.8`)

1. **Якорь доверия в собственном репозитории:** закоммитить `apps/ai/config/federation/aifina.lock.json` (образец в [`aifina-federation.lock.json`](../examples/schemas/aifina-federation.lock.json)) с зафиксированными `fullDescriptorSha256` (авторитетный!), `outputSchemaSha256`, `textEncoding: "rfc8785"`, и переходным `surface3FieldSha256` (с датой вывода `sunset_at`). Изменение схемы aiFina принимается только через PR в FlexCRM.
2. **Явная таблица имён без regex-подстановок:**
   - Зарегистрировать `aifina_federation_get_deal_settlement_status` ↔ `aifina.federation.get_deal_settlement_status` (`dealUuid`).
   - **Удалить** `aifina_get_counterparty_balance` (`counterparty_ref`) из `CanonicalToolRegistry::canonicalAifinaProxyTools()` (разный бизнес-смысл; недопустимый риск подмены сделки контрагентом!).
3. **8-шаговая проверка ответа в `WireOperationMcpExecutor::executeAifinaProxy()` (Opus Раунд 1):**
   0. Строгий разбор внешнего JSON-RPC (отказ на дублях ключей, сохранение `{}` ≠ `[]`, `JSON_BIGINT_AS_STRING`, запрет одиночных суррогатов).
   1. Ошибка JSON-RPC, HTTP `403`, или `result.isError === true` → fail-closed (никогда не возвращать нулевой долг!).
   2. Проверить: `structuredContent` — JSON-объект; `content` содержит ровно 1 элемент с `type === "text"`.
   3. `T = content[0].text`; `V = strict_parse(T)` (те же строгие правила + отказ на хвосте + отказ на целых > `2^53`, суммы — строки).
   4. **ОБЯЗАТЕЛЬНО:** `JCS_RFC8785(V) === JCS_RFC8785(structuredContent)` (побайтово!).
   5. **ОБЯЗАТЕЛЬНО (для нашего производителя с `textEncoding: "rfc8785"`):** `T === JCS_RFC8785(V)`.
   6. Валидировать `structuredContent` по закреплённой `outputSchema` из `aifina.lock.json`.
   7. Проверить, что `dealUuid` и `orgId` принадлежат текущей компании/книге вызывающего пользователя.
   8. Передать в LLM строго `JCS_RFC8785(structuredContent)` (никогда обе копии!).
