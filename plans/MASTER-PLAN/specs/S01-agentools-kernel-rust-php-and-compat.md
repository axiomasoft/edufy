# S01 — Спецификация ядра `AgenTools` (Rust + PHP), `Decider`, конформности `v1` и совместимости `2026-09`

> **Покрываемые решения:** `D01`, `D02`, `D03`, `D04`, `D07` ([`00-ARCHITECTURE-CONSENSUS.md`](../00-ARCHITECTURE-CONSENSUS.md))
> **Владелец репозитория:** `/home/vostrikov/projects/packages/agentools` (базовый SHA: `f76c1ae2f761`)
> **Связанные примеры:** [`Cargo.agentools.workspace.toml`](../examples/rust/Cargo.agentools.workspace.toml) · [`agentools_decider_contracts.rs`](../examples/rust/agentools_decider_contracts.rs) · [`AgentoolsKernelContracts.php`](../examples/php/AgentoolsKernelContracts.php) · [`canon-2026-09-vs-v1.vectors.json`](../examples/golden-vectors/canon-2026-09-vs-v1.vectors.json) · [`plugin-manifest.v1.schema.json`](../examples/schemas/plugin-manifest.v1.schema.json)

---

## 1. Структура репозитория `packages/agentools` (Целевое разбиение по слоям)

Никаких FFI/C ABI или обязательных фоновых демонов для PHP. Две независимые чистые реализации единого протокола `v1`:

```text
packages/agentools/
├── rust/                                   # Новый Cargo workspace (Edition 2024, MSRV 1.99+)
│   ├── Cargo.toml                          # Workspace manifest (см. examples/rust/Cargo.agentools.workspace.toml)
│   └── crates/
│       ├── agentools-core/                 # [P0.1] 100% pure, NO I/O, NO clocks, NO SQL, NO async runtime!
│       │   └── src/
│       │       ├── lib.rs
│       │       ├── ids.rs                  # OperationId, RunId, InvocationId, AttemptId, ProposalId, DeliveryId, Epoch
│       │       ├── jcs.rs                  # RFC 8785 JCS + strict duplicate-key & lone-surrogate parser + 2026-09 legacy verifier
│       │       ├── hash.rs                 # Domain-tagged CanonicalHasher ("agentools/hash;alg=sha256;canon=rfc8785-v1")
│       │       ├── tool.rs                 # ToolDescriptor (TLP-1..19), SideEffect, Annotations, descriptor_digest
│       │       ├── lifecycle.rs            # ActionStatus (10 closed states), EventEnvelope, fold() (ALC-1..38)
│       │       ├── decider.rs              # Pure Decider: decide(RunState, RunEvent, PolicySnapshot, now_ms) -> Result<Decision, DecisionError>
│       │       ├── hitl.rs                 # #[cfg(feature = "hitl")] Proposal sub-machine (CNF-1..35), O7 reconciliation
│       │       ├── bot_spec.rs             # BotSpec & CompiledBotSpec (Draft 2020-12 portable regex subset)
│       │       └── plugin.rs               # PluginManifest, PluginRegistry (conflict/cycle checks, no I/O)
│       ├── agentools-conformance/          # [P0.1] NDJSON stdio adapter binary для conformance/bin/run (protocol 1.1)
│       ├── agentools-store-sqlite/         # [P0.2] 4-table SQLite store (PRAGMA foreign_keys=ON, WAL, synchronous=FULL)
│       ├── agentools-runtime/              # [P1.1] Host orchestrator loop, ModelPort (thin C4 HTTP+SSE), HistorySource, BudgetPort
│       ├── agentools-bot/                  # [P1.1] Starter preset + CLI (`agentools-bot run|replay|inspect`) + ScriptedModel
│       └── agentools-voice-loqum/          # [P1.1] Optional HTTP/SSE client implementing VoicePluginPort (voice/1)
├── php/                                    # Существующий agentools/sdk (PHP >=8.4, 0 Laravel deps!)
│   ├── conformance/adapter.php             # [P0.1] FIX L1: строгое === вместо json_decode == json_decode!
│   └── src/
│       ├── Schema/Canonicalizer.php        # RFC 8785 + frozen Legacy202609Canonicalizer + HashProfileVerifier
│       ├── Decider/                        # [P0.1] Зеркало Rust Decider (RunState, AttemptState, RunEvent, Intent, DecisionError)
│       ├── Ports/                          # [P0.2] HistorySource, ModelPort, VoicePluginPort, PluginManifest, PluginRegistry
│       └── Bot/                            # [P1.2] BotSpec, CompiledBotSpec, SqliteBotStore (4 tables, synchronous=FULL)
└── packages/
    ├── agentools-core/                     # Обновление CanonicalHasher (новый доменный тег + dual-profile verifier)
    └── agentools-bot/                      # [P1.2] Новый тонкий пакет стартового бота PHP (CLI + ScriptedModel + ThinHttpModelPort)
```

**Жёсткие запреты графа зависимостей:**
- `agentools-core` (Rust): ТОЛЬКО `serde`, `serde_json`, `sha2`, `hex`, `thiserror` (никаких `tokio`, `reqwest`, `sqlx`, `rusqlite`, `chrono::Utc::now`, `uuid::Uuid::new_v4`, `rmcp`).
- `agentools/sdk` (PHP): `0` зависимостей от `illuminate/*`, `laravel/*`, `axiomasoft/chatom`, `loqum`, `billium`.
- В `packages/agentools`: `0` продуктовых идентификаторов (`edufy`, `flexcrm`, `aifina`, `school_id`, `deal_uuid`) в библиотечном коде (допустимы только в тестах-фикстурах под нейтральными именами).

---

## 2. Алгебра чистого `Decider` (`D01`, `D07`, `ALC-1..38`)

`Decider` объединяет общую машину исполнения хода (`RunState`) и машину внешних эффектов (`AttemptState`). Подмашина HITL (`ProposalState`) подключается опционально (`#[cfg(feature = "hitl")]` в Rust / отдельный namespace `AgenTools\Decider\Hitl` в PHP), чтобы профиль `LOCAL` (`aiFina`) компилировался с минимальным размером.

### 2.1. Типы и сигнатура чистой функции

```rust
pub fn decide(
    state: &RunState,
    event: &RunEvent,
    policy: &PolicySnapshot,
    now_ms: i64,
) -> Result<Decision, DecisionError>
```

**Железные законы (по итогам Раунда 1 Opus 5.5):**
1. **`DecisionError` — ТОЛЬКО детерминированный отказ** (`{ code: ErrorCode, phase: &'static str }`). Поле `uncertain: bool` **ЗАПРЕЩЕНО**! Неопределённость внешнего мира выражается исключительно состоянием `AttemptState::Unknown { cause }` и событием `RunEvent::EffectOutcomeUnknown`.
2. **Никакой генерации UUID и часов внутри `Decider`:** все идентификаторы либо приходят в `RunEvent`, либо выводятся детерминированно:
   - `AttemptId = "att_" + hex(sha256("agentools/id;attempt;" || turn_id || ":" || step || ":" || attempt_no))[0..26]`
   - `DeliveryId = "dlv_" + hex(sha256("agentools/id;publish;" || turn_id))[0..26]`
   - `epoch: u64` выдаётся хранилищем атомарно (`UPDATE agt_turns SET epoch = epoch + 1 WHERE lease_until < now()`).
3. **Монотонная версия:** каждое принятое решение возвращает `expected_version: state.version` и `next_state.version = state.version + 1`. Хранилище коммитит условно по `WHERE id = :id AND version = :expected_version AND epoch = :epoch`.
4. **Аудит политики:** `Decision` фиксирует `policy_hash`; повторный прогон тех же `(state, event, policy, now_ms)` обязан выдавать побайтово идентичный `JCS(next_state)`.

### 2.2. Закрытые перечисления состояний и событий

| Сущность | Закрытый набор состояний / значений |
|---|---|
| `RunPhase` | `Queued`, `Running { step: u32 }`, `Suspended(SuspendReason)`, `Publishing`, `Terminal(TerminalOutcome)` *(поглощающее!)* |
| `SuspendReason` | `Approval { proposal_id }`, `Budget`, `Reconciliation { attempt_id }` |
| `TerminalOutcome` | `Completed { delivery_id, result_hash }`, `Failed { code }`, `Cancelled { reason }` |
| `AttemptKind` | `Model`, `Tool`, `Publish` *(публикация проходит тот же outbound fence!)* |
| `IdempotencyClass` | `ReadOnly`, `Keyed`, `NonIdempotent` |
| `AttemptState` | `Fenced { attempt_id, epoch, kind, idem_class, idem_key, request_hash }`, `Settled(AttemptOutcome)`, `Unknown { cause }`, `Reconciled(ReconcileOutcome)` |
| `RunEvent` | `TurnAdmitted`, `LeaseAcquired { epoch }`, `ContextCompiled { context_hash }`, `BudgetReserved`, `BudgetDenied`, `EffectSettled`, `EffectOutcomeUnknown`, `QueryResolved`, `GuardEvaluated { guard, passed }`, `ApprovalDecided`, `CancelRequested`, `Tick { now_ms }` |
| `Intent` | `Dispatch { attempt_id }`, `Query { attempt_id }`, `ReserveBudget`, `RequestApproval { proposal_id }`, `Publish { delivery_id, content_ref }`, `ScheduleWake { at_ms }`, `EmitStatus { code }` |
| `ProposalState` *(HITL)* | `Open`, `Decided { decision_id, winner, actor, grant_version }`, `Executing { attempt_id }`, `Applied { receipt_hash }`, `Rejected`, `Expired`, `Superseded` |

### 2.3. Правила фенсинга и восстановления из `Unknown`

1. **Устаревшая эпоха:** любое событие с `event.epoch < state.epoch` немедленно возвращает `Err(DecisionError { code: StaleEpoch, phase })`.
2. **Смена аренды (единое правило восстановления после крэша):** при `LeaseAcquired { epoch: e_new }` (`e_new > state.epoch`) **каждый** активный `AttemptState::Fenced { epoch }` с `epoch < e_new` автоматически переходит в `AttemptState::Unknown { cause: LeaseLost }`.
3. **Матрица восстановления из `Unknown`:**
   - `ReadOnly` → разрешён новый `Attempt` с `attempt_no + 1` (внимание: вызов LLM — `ReadOnly` для домена, но платный → `Unknown` потребляет резерв бюджета и требует нового допуска при смене маршрута!).
   - `Keyed` → повторный `Dispatch` строго с тем же `idem_key` и тем же `request_hash`.
   - `NonIdempotent` → `Intent::Query { attempt_id }` если у владельца есть поиск квитанции (`O7` по `decision_id`), иначе переход в `RunPhase::Suspended(Reconciliation { attempt_id })`. **Запрещено** переводить `Unknown` в `Failed { retryable: true }`!
4. **Инвариант единственной публикации:** `Intent::Publish` выдаётся не более 1 раза на ход, только после `GuardEvaluated { passed: true }` по **всем** обязательным гардам из `CompiledBotSpec.guards` (`policy`, `socratic`, `billing`, `source_visibility`).
5. **Отображение на Action Lifecycle `spec/v1` (`ALC-1..38`):** `agentools-core::lifecycle` сохраняет 100% нормативную 10-состоянийную таблицу `ALC-T1..ALC-T38` (`created`, `running`, `awaiting_confirmation`, `applying`, `reconciliation_required`, `completed`, `rejected`, `expired`, `failed`, `cancelled`) для полного прохождения всех 213 векторов конформности `spec/v1`.

---

## 3. Совместимость `2026-09` → `v1` и защита канонизатора (`D04`, `L1`, `L2`)

### 3.1. Исправление критического бага в `php/conformance/adapter.php:65`

Заменить строки 63–71 на строгое побайтовое сравнение без подмены:
```php
$computed = $canonicalizer->canonicalize($pair['input']);
$goldenBody = str_ends_with($golden, "\n") ? substr($golden, 0, -1) : $golden;
if (str_ends_with($goldenBody, "\r")) {
    $goldenBody = substr($goldenBody, 0, -1);
}
$canonical = $computed; // НИКОГДА не подменять на $goldenBody!
```

### 3.2. Жёсткие правила канонизации (`RFC 8785` vs `jcs-2026-09-escaped`)

1. **Два строго определённых профиля:**
   - `rfc8785-v1` (активный, единственный разрешённый для новых записей): UTF-16 code unit сортировка ключей (до экранирования!), ECMAScript числа (`1.0` → `1`, `-0` → `0`, `1.0e+21` → `1e+21`), `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_UNESCAPED_SLASHES`, отказ при глубине `> 512`, отказ на целых вне `±(2^53 - 1)` (деньги — только строками!), парсер-валидатор до декодирования запрещает дубликаты ключей и одиночные суррогаты (`U+D800..U+DFFF`).
   - `legacy-2026-09-escaped` (замороженный read-only профиль): точная копия `c35c2762:php/src/Schema/Canonicalizer.php` (без `JSON_UNESCAPED_LINE_TERMINATORS`, т.е. `\u2028` / `\u2029` экранированы).
2. **Новый доменный тег в `CanonicalHasher`:**
   - Все новые записи хешируют конверт с явным полем:
     `"hash_domain": "agentools/hash;alg=sha256;canon=rfc8785-v1"` (вместо старого неоднозначного `'revision' => 'platform/v1'`).
   - Тем самым v1-хеш математически не может совпасть с legacy-хешем `platform/v1`!
3. **Запрет `NULL` в `canon_profile` (защита от downgrade-атаки):**
   - Миграция заполняет все исторические строки (`seq <= cutover_seq`) значением `canon_profile = 'legacy-2026-09-untagged'`, после чего ставит `NOT NULL` и `CHECK (canon_profile <> 'legacy-2026-09-untagged' OR seq <= cutover_seq)`.
   - Строки с явным `canon_profile = 'rfc8785-v1'` проверяются **только** по `rfc8785-v1` (без пробинга!).
   - Строки с `legacy-2026-09-untagged`:
     1. Если сохранены сырые канонические байты — сверяем SHA-256 по сырым байтам.
     2. Иначе проверяем вход на коллапс-риск PHP `assoc=true` (пустой контейнер `{}` / `[]` или объектоподобный массив `{"0": ...}`). При наличии любого коллапс-риска → **немедленный `RECONCILIATION_REQUIRED`** (никогда не принимать пробой!).
     3. Если вход чист от коллапс-риска, пробуем `rfc8785-v1`, затем `legacy-2026-09-escaped`. Совпавший профиль однократно записывается в append-only таблицу `agt_hash_verifications(record_ref PK, verified_profile, verified_at)`. Повторная проверка обязана совпасть с закреплённым профилем. Исходная квитанция никогда не мутируется и не переподписывается!
4. **Переносимые JSON Schema (Draft 2020-12):**
   - `format` строго annotation-only.
   - Все `pattern` в схемах ограничены переносимым подмножеством (совместимо одновременно с Rust `regex` и PHP PCRE: никаких lookahead/lookbehind `(?=`, `(?!`, `(?<=`, обратных ссылок `\1`, atomic groups `(?>`). Проверяется линтером `tools/lint_portable_schemas.py` за `< 1 с`.
5. **Дифференциальная проверка:**
   - В Фазах 00–04: 20-векторный обязательный золотой срез ([`canon-2026-09-vs-v1.vectors.json`](../examples/golden-vectors/canon-2026-09-vs-v1.vectors.json)) в быстрых unit-тестах Rust, PHP и Python (`< 2 с`).
   - В Фазе 05 (`P5.1`): полный прогон 213 векторов + 51 мутанта (`Rust + PHP + Dart`) + I-JSON differential fuzzer (10 000 случайных JSON-деревьев PHP↔Rust).

---

## 4. Контракт расширений (`D03`, `PluginRegistry`)

Каждое расширение (`history.chatom`, `voice.loqum`, `retrieval.knowkit`, `budget.commerce`) поставляет JSON-манифест по [`plugin-manifest.v1.schema.json`](../examples/schemas/plugin-manifest.v1.schema.json).

**Инварианты `PluginRegistry::validate_and_seal()` (выполняется при старте хоста до приёма первого хода):**
1. Запрет дублей `id` и запрет двух провайдеров одного обязательного контракта (`history/1`) без явного выбора в `BotSpec`.
2. Проверка ацикличности графа `requires`.
3. Сверка мажорной версии контракта (`voice/1` отвергает `voice/2` до `open`).
4. Поведение при отсутствии (`on_missing`):
   - `voice.loqum` (`voice_unavailable`) → деградация в текст с явным флагом `voice_enabled=false`, 0 блокировок текстового бота.
   - `history.chatom` (`history_unavailable`) → жёсткая остановка публикации, запрет создания скрытой локальной ленты.
5. Манифест объявляет **возможности**, но никогда не выдаёт **полномочия** — права на вызов проверяет хост на каждом шаге.
