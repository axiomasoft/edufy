# S03 — Спецификация многопродавцового `billium-rust`, pull-задач Host SPI, прямого импорта `39cf0ef4` и платного контура `AiCore`

> **Покрываемые решения:** `D18`, `D19`, `D20` ([`00-ARCHITECTURE-CONSENSUS.md`](../00-ARCHITECTURE-CONSENSUS.md))
> **Затрагиваемые репозитории:** `packages/billium-rust` (базовый SHA: `0b57c26a61f4`), `edufy` (`apps/commerce`, `modules/commerce/Billing`, `modules/commerce/Marketplace`, `apps/ai`, `modules/ai/AiCore`)
> **Связанные примеры:** [`billium-envelope.v2.schema.json`](../examples/schemas/billium-envelope.v2.schema.json) · [`0003_billium_multiseller_rls_and_hash_profiles.pg.sql`](../examples/migrations/0003_billium_multiseller_rls_and_hash_profiles.pg.sql) · [`0005_commerce_billium_projections_and_sagas.pg.sql`](../examples/migrations/0005_commerce_billium_projections_and_sagas.pg.sql) · [`billium_multiseller_session.rs`](../examples/rust/billium_multiseller_session.rs) · [`BilliumLaravelClients.php`](../examples/php/BilliumLaravelClients.php) · [`billium-overage-and-leaf-ledger.vectors.json`](../examples/golden-vectors/billium-overage-and-leaf-ledger.vectors.json)

---

## 1. Многопродавцовый `billium-server` и PG19 `FORCE RLS` (`D18`, `L3`, `L4`)

### 1.1. Конфигурация `HostConfig` и две плоскости ключей

В `crates/billium-server/src/lib.rs` заменяем одиночный `seller: String` и взаимоисключающий switch `remote-billium` / `observations` на:

```rust
#[derive(Deserialize)]
#[serde(tag = "mode", rename_all = "snake_case")]
pub enum SellerRoutingConfig {
    SingleSeller { seller: String, authority_epoch: i64 },
    DynamicInstallation {
        trusted_host_keys: HashMap<String, String>,  // kid -> hex Ed25519 pubkey (привязан к (installation, environment))
        admin_keys: HashMap<String, String>,         // ОТДЕЛЬНАЯ плоскость ключей для /billium/v1/admin/*!
        max_rps_per_seller: u32,
    },
}

#[derive(Clone, Copy, Default, Deserialize)]
#[serde(default, deny_unknown_fields)]
pub struct CapabilityFlags {
    pub incoming_observations: bool,
    pub outgoing_payments: bool,
    pub commercial: bool,
    pub receivables: bool,
    pub documents: bool,
    pub usage: bool,
    pub collection: bool,
    pub execution: bool,
}
```

**Правила валидации при старте и на каждый запрос:**
1. При старте проверяется допустимость комбинации флагов (например, `outgoing_payments == true` требует `execution == true` и включённого pull-канала Host Tasks).
2. **Никакого автосоздания продавцов!** Продавцы (`seller:school:<uuid>`, `seller:ministry:<uuid>`, `seller:platform:central`) создаются, приостанавливаются и повышают `authority_epoch` исключительно через админ-маршруты, подписанные ключом из `admin_keys`:
   - `POST /billium/v1/admin/sellers/register` (`registerSeller`)
   - `POST /billium/v1/admin/sellers/suspend` (`suspendSeller`)
   - `POST /billium/v1/admin/sellers/bump-epoch` (`bumpEpoch`)
3. **Защита от header-splicing и повтора ([`billium-envelope.v2.schema.json`](../examples/schemas/billium-envelope.v2.schema.json)):**
   - Каждый запрос подписывается Ed25519 поверх JCS-канонизированного `signing_input`, содержащего: `kid, ts, nonce, method, path, tenant, installation, environment, seller_ref, authority_epoch, command_key?, causation_ref?, body_sha256`.
   - Порядок проверок в auth-middleware (до первого бизнес-SQL):
     1. `kid ∈ trusted_host_keys[(installation, environment)]`, Ed25519-подпись валидна.
     2. `|now - ts| <= 60s`.
     3. `INSERT INTO billium_request_nonces(kid, nonce, expires_at)` без конфликта (иначе `409 nonce_replayed`).
     4. `seller_ref` из подписанного конверта **побайтово равен** `{sellerRef}` из URL-пути (иначе `400 seller_scope_mismatch`).
     5. В `billium_seller_registry` строка существует и имеет `status = 'active'` (при `importing` / `suspended` → `409 seller_not_active`).
     6. На всех пишущих транзакциях: `SELECT authority_epoch, status FROM billium_seller_registry ... FOR SHARE`; несовпадение `authority_epoch` → `409 stale_authority_epoch`. Операции `bumpEpoch` / `suspendSeller` / cutover берут `FOR UPDATE`, дожидаясь завершения текущих транзакций!
4. **Corroboration при включённых `incoming_observations + outgoing_payments`:**
   - Уникальный ключ в фактах оплат: `UNIQUE (tenant_id, installation_ref, environment, seller_ref, provider, external_payment_ref)`.
   - Если банковская выписка (`observations`) совпадает по внешнему ключу с уже учтённым исполнением (`execution`), сервер фиксирует **corroboration** (`corroborated_at`, `observation_ref`) и **никогда** не создаёт вторую квитанцию или второе разнесение!
5. **`capabilities(v2)`:** возвращает пересечение `CapabilityFlags` развёртывания с правами конкретного `seller_ref` из `billium_seller_registry` (включая реальные `enabledModules`, `supportedUnits: ["credit", ...]`, `usageIngressSchemas: ["usage.fact.v2"]`, `supportedSpecRevisions`).

### 1.2. Инварианты PG19 `FORCE RLS` и пула соединений

Полный DDL: [`0003_billium_multiseller_rls_and_hash_profiles.pg.sql`](../examples/migrations/0003_billium_multiseller_rls_and_hash_profiles.pg.sql).
1. **Роли БД:**
   - `billium_app` (`NOSUPERUSER NOBYPASSRLS`, не владеет таблицами) — веб-запросы, только через `FORCE ROW LEVEL SECURITY`.
   - `billium_migrator` — владелец таблиц, только миграции.
   - `billium_relay` — отдельная роль для кросс-продавцового outbox-релея, `billium_request_nonces` и `billium_seller_registry`. Веб-роль `billium_app` никогда не видит чужих продавцов!
2. **Empty-string-safe GUC-функция (`billium_guc(name text)`):**
   - Бросает `EXCEPTION` при `val IS NULL OR val = ''`! (В PostgreSQL после сброса custom GUC `current_setting(x, true)` возвращает `''`, что молча прячет ошибки).
   - Политика на **каждой** таблице с `seller_ref` (`USING` и `WITH CHECK`):
     `tenant_id = billium_guc('app.tenant_id') AND installation_ref = billium_guc('app.installation_ref') AND environment = billium_guc('app.environment') AND seller_ref = billium_guc('app.seller_ref')`.
3. **Только транзакционные GUC (`SET LOCAL`):** первым запросом после `BEGIN` выполняется `SELECT set_config('app.tenant_id', $1, true), set_config('app.installation_ref', $2, true), set_config('app.environment', $3, true), set_config('app.seller_ref', $4, true)`. Никакого `SET` на уровне сессии, никакого `DISCARD ALL` (сохраняем prepared-statement кэш `sqlx`!).
4. **`sqlx` `before_acquire`:** проверяет `idle` статус и что `current_setting('app.seller_ref', true)` равен `NULL` или `''`; при нарушении коннект немедленно уничтожается.
5. **Типовая изоляция в Rust (`billium_multiseller_session.rs`):** `AdoptedSession` имеет приватный конструктор только в auth-middleware; все репозитории принимают `&AdoptedSession` и открывают транзакцию строго через `store.begin_scoped(session)`; хендлеры не имеют доступа к сырому `PgPool`.
6. **Отсутствие кросс-продавцовых транзакций:** спонсирование школы министерством (`bookSponsoredSlot`) выполняется двумя отдельными командами в двух областях продавцов, связанными через `correlation_ref`.
7. **Беспробельный per-seller `journal_seq`:** выдаётся счётчиком `UPDATE billium_seller_counters SET last_journal_seq = last_journal_seq + 1 WHERE ... RETURNING last_journal_seq` внутри пишущей транзакции (PostgreSQL `SEQUENCE` имеет пропуски при откатах и непригоден для барьера полноты!). Каждый ответ команды и каждое событие несут `(seller_ref, journal_seq)`.

---

## 2. Pull-модель Host Tasks (устранение deadlock PHP-FPM) и расширение API (`L5`)

**Закон I1:** `billium-server` **НИКОГДА** не делает синхронный HTTP-вызов обратно в PHP во время обработки входящего запроса от PHP! Все операции Host SPI (рендеринг PDF, фискализация АТОЛ, отправка в YooKassa) исполняются как арендуемые задачи (`billium_host_tasks`) после коммита транзакции Rust.

### 2.1. Новые и недостающие HTTP-маршруты в `billium-api` (`P0.5`, `P0.6`)

| Маршрут (`POST /billium/v1/sellers/{sellerRef}/...`) | Операции | Назначение |
|---|---|---|
| `/receivable-commands` *(расширить)* | **`issueInvoiceForObligation`** (атомарный композит `recordObligation + createInvoice + issueInvoice` в 1 транзакции!) | Убирает окно «сиротского» обязательства без счёта; создаёт задачу `render_document` в `billium_host_tasks`. |
| `/execution-commands` *(расширить)* | **`leaseHostTasks(kinds, max, lease_ttl_sec)`**, **`heartbeatHostTask(task_id, lease_token)`**, **`completeHostTask(task_id, lease_token, result)`** | Pull-модель для выделенных PHP queue-воркеров (`edufy-billium-spi-worker`), 0 обратных вызовов в FPM! |
| `/receipts/find-command` *(новый)* | **`findCommandReceipt(commandKey)`** + **`listByCausation(causationRef)`** | Универсальный поиск квитанции любого класса команды при таймауте + обратный проход после восстановления БД Commerce. |
| `/usage-commands` & `/usage-queries` *(новые)* | `registerMetric`, `ingestUsageFacts` (`usage.fact.v2`), `correctUsageFact`, `closeUsageWindow`, `freezeWindowAggregate`, `readWindowSummary` | Покрытие всех 4 метрик Edufy (`ai_credits_overage`, `active_seats`, `tutor_consultation_sec`, `storage_gb_month`). |
| `/events/pull` *(новый)* | `pullDomainEvents(after_seq, limit)` | Поставка 5 доменных событий Commerce (`invoice.issued`, `credit_note.issued`, `payment.outcome`, `allocation.applied`, `discrepancy.recorded`) с беспробельным `journal_seq` — отдельно от `FinBridge`! |
| `/legal-document-queries` *(расширить)* | `listLegalDocuments(accountRef, filters, after_seq, limit)` | Бэкфилл и сверка для проекций `DocumentListHandlers`. |

### 2.2. Новая структура `acquire()` в `Edufy Commerce` (`P3.1`)

| Шаг | Где выполняется | Механика и защита от сбоев |
|---|---|---|
| **0** | Локальная транзакция Commerce | Создать строку саги `bil_acquisitions(acquisition_id, state='requested', seller_ref, authority_epoch, min_required_seq=0)` + запись outbox. |
| **1** | Rust (inline `< 3s`) | `issueInvoiceForObligation(command_key = H(acquisition_id, "invoice"), causation_ref = acquisition_id)` → `{receipt, journal_seq}`. Обновить `min_required_seq`. |
| **2** | Rust (inline `< 3s`) | `declareSettlementIntent(command_key = H(acquisition_id, "intent"), causation_ref = acquisition_id)` → `{receipt, journal_seq}`. |
| **3** | Rust (inline `< 3s`) | `admitPaymentExecution(command_key = H(acquisition_id, "admit"), causation_ref = acquisition_id)` → `{execution_id, journal_seq}`; ставит задачу `dispatch_payment` в `billium_host_tasks`. |
| **4** | Выделенный PHP queue-воркер (вне FPM!) | Забирает задачу через `leaseHostTasks(['dispatch_payment', 'render_document', 'fiscalize'], ...)`, вызывает YooKassa с `Idempotence-Key = execution_id`, завершает через `completeHostTask`. |

Таймаут на шагах 1–3 всегда переводит сагу в `unknown` (никогда `failed`!), реконсилер доводит вперёд по тем же `command_key` или компенсирует (`adjustObligation` → 0 до счёта, `issueCreditNote` после счёта, `reverseAllocation` после аллокации). В production межконтейнерный трафик использует настраиваемый mTLS/HTTPS (`SignedTransport`: plain HTTP разрешён строго на loopback).

### 2.3. Расширение `bridges/billium-laravel` (`P0.6`)

Разбить тонкий `LedgerClient` на 8 типизированных клиентов поверх общего `SignedBilliumTransport` (с поддержкой `EnvelopeV2`, `causation_ref` и `findCommandReceipt`):
`LedgerClient`, `ReceivablesClient`, `CommercialClient`, `UsageClient`, `DocumentsClient`, `ExecutionTaskClient`, `CollectionClient`, `EventFeedClient` (точные PHP-сигнатуры в [`BilliumLaravelClients.php`](../examples/php/BilliumLaravelClients.php)).

---

## 3. Прямой импорт `39cf0ef4`, Dual-Hash `2027-01` и барьер проекций (`D18`, `D19`)

### 3.1. Профили хешей и прямой импорт в `billium-import` (`P0.6`, `P3.4`)

- Таблица `billium_hash_profiles(profile_id PK, schema_hash, mode CHECK(mode IN ('active', 'verify_only')))`:
  - `2027-01` → `sha256:df22020ea1cd1761b84d9260ba733483ecce9bc6c6fa293f36b7fdf6b32e4147`, `mode = 'active'`.
  - `2027-01-legacy-39cf0ef4` → `sha256:1795bcd7665d30de73b9591f42dd016f163f29e57a017072ad3829e4516fb8de`, `mode = 'verify_only'`.
- Запросы на запись, пришедшие с `1795bcd7…`, получают `409 legacy_profile_verify_only`. Новые команды над старыми фактами (`reverseAllocation`) выпускают квитанции под `df22020e…` с полем `references: { legacy_digest, profile: "2027-01-legacy-39cf0ef4" }`. Переподписание старых квитанций **запрещено**.
- **Синтез `billium_opaque_receipt_lookup` из 152 таблиц `39cf0ef4`:**
  - `UNIQUE (tenant_id, installation_ref, environment, seller_ref, hash_profile, opaque_digest)`.
  - `billium-import` классифицирует все 30 отличий контрольных сумм миграций (`cosmetic` vs `semantic`) и портирует все семантические бэкфиллы.
  - **Теневой оракул (`P5.3`):** прогон миграций донора `a3910f44` на копии БД и сравнение с результатом `billium-import` (число строк 152→153, контентные хеши таблиц, 100% разрешение всех сохранённых токенов Edufy). Только если обнаружены невоспроизводимые токены (a) или непереносимый PHP-бэкфилл (b) — донор `a3910f44` активируется как production-шаг строго для затронутых продавцов.

### 3.2. Барьер согласованности проекций в `PaymentReconcileHandlers` (`P3.2`)

Таблицы в схеме `commerce` ([`0005_commerce_billium_projections_and_sagas.pg.sql`](../examples/migrations/0005_commerce_billium_projections_and_sagas.pg.sql)):
- `bil_projection_cursors(seller_ref PK, applied_seq BIGINT NOT NULL, updated_at)`
- `bil_document_projections(..., source_seq BIGINT NOT NULL)` — upsert только при `EXCLUDED.source_seq > current.source_seq`
- `bil_payment_reconcile_projections(..., source_seq BIGINT NOT NULL)`
- `bil_acquisitions(..., min_required_seq BIGINT NOT NULL)`

**Закон принятия решений в `PaymentReconcileHandlers` (0 SQL-джойнов к `billium_*`, 0 HTTP внутри Wire-транзакции!):**
1. **Позитивное подтверждение (`succeeded`):** разрешено из локальной проекции, ТОЛЬКО если строка существует **и** `bil_projection_cursors.applied_seq >= saga.min_required_seq` **и** нет открытого `discrepancy.recorded` по платежу.
2. **Негативный вердикт (`failed` / не оплачено):** **НИКОГДА** не выводится из отсутствия строки в проекции! Требуется живой HTTP-запрос `paymentStatus` **ДО** открытия Wire-транзакции БД (`as_of_seq >= admit_seq` и терминальный статус `failed/canceled`), после чего `BEGIN` → `SELECT saga FOR UPDATE` → апсерт результата в проекцию с `source_seq = as_of_seq` → фиксация решения. Если статус не терминальный или проекция отстала → возврат `pending_projection` + ретрай.
3. **Обнаружение пропуска `journal_seq`:** если воркер проекции получил событие с `seq > applied_seq + 1`, он останавливает применение для этого продавца и дочитывает пробел через `POST /events/pull`.

---

## 4. Платный AI, `RunPaymentGuard` и листовой регистр стоимости (`D20`, `L6`)

Полный DDL: [`0004_aicore_human_handoffs_and_paid_guards.pg.sql`](../examples/migrations/0004_aicore_human_handoffs_and_paid_guards.pg.sql). Векторы расчёта: [`billium-overage-and-leaf-ledger.vectors.json`](../examples/golden-vectors/billium-overage-and-leaf-ledger.vectors.json).

**8 обязательных инвариантов платного контура (`P3.3`):**
1. **`settlement_basis ∈ {'metered', 'conservative_timeout'}`** в `ai_run_intents`: `RunPaymentGuard::captured()` требует `settlement_basis === 'metered'` + `state === 'captured'` + `settlement_action === 'capture'` + `settlement_outcome === 'confirmed'`. Метод `settleConservatively()` **физически не может** записывать `settlement_outcome = 'confirmed'` (пишет `provisional_timeout`, открывает обязательный true-up и автоматически возвращает средства при отсутствии листовых фактов за окно `T`).
2. **CAS на захвате (гонка normal vs conservative settle):** `UPDATE ai_run_intents SET state='captured', settlement_basis=:basis ... WHERE id=:id AND state='authorized'`. При 0 затронутых строк вызывающий уходит в true-up дельту; превышение потолка авторизации поглощается, клиент не доплачивается сверх `authorize_dispatch`.
3. **Явный `pricing_decision ∈ {'free', 'paid'}`:** записывается при допуске. `RunPaymentGuard` проверяет `pricing_decision === 'free'`, **НИКОГДА** `credits_cost <= 0` (чтобы неизвестная стоимость не проскочила как бесплатная!).
4. **Запрет повторного использования оплаты:** `UNIQUE ai_publications(intent_id)`; `RunIntentBinding` покрывает `(task_id, task_revision, prompt_hash, route)`. Кнопка «Сгенерировать заново» создаёт новый `intent_id`.
5. **Закрытие TOCTOU при публикации:** публикация проверяет и фиксирует версию `intent` в одной транзакции через `SELECT ... FROM ai_run_intents WHERE id = :id FOR SHARE`.
6. **Порядок стадий (не списывать за заблокированный методикой ответ!):** `generate → Socratic/Policy Gate → capture (idempotency_key = run_id) → publish`. При отказе гарда резерв освобождается; себестоимость провайдера остаётся в `ControLLM` как `unbilled_provider_cost`.
7. **Фиксация протокола (`v1` vs `v2`):** поле `protocol_version` фиксируется на `ai_run_intents` при допуске; координаторы v1 и v2 отклоняют намерения чужой версии.
8. **Листовой регистр `ControLLM` и релей перерасхода `Tariffler`:**
   - Уникальность листового факта: `UNIQUE (tenant_scope, provider, provider_leaf_id)` (`source` — атрибут, чтобы дубль через webhook и Loqum relay не дал 12 вместо 9!).
   - Заглушка `unknown` замещается (supersede) при приходе точного факта, никогда не складывается с ним.
   - Поправка (`-1`), пришедшая раньше оригинала (`3`), удерживается как `orphan_pending` и не суммируется до прихода оригинала.
   - Разделение себестоимости и биллинга: денежная себестоимость `ControLLM` **никогда** не отправляется в `usage.fact.v2`; каждая единица финансируется строго один раз через `cllm_funding_allocations(leaf_id PK, funding_kind CHECK(funding_kind IN ('capture','usage_fact')), funding_ref)`.
   - **Целочисленная арифметика и однократное округление:** `money_minor = credits_minor * price_per_block_minor / block_size_minor` считается строго в `bcmath`/целых и округляется **ровно 1 раз** при заморозке окна (напр. `12_345` minor → `1.2345 credit` → `123` копейки при `10_000 RUB/block`, с переносом остатка).
   - **Платный голос (`Loqum`):** жёстко заблокирован на сервере в двух местах — допуск `AiCore` и `Commerce::authorizeDispatch` по SKU!
