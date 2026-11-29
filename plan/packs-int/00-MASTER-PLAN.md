# Мастер-план интеграции пакетов Axioma + `ControLLM` в Edufy (`00-MASTER-PLAN`)

---

## 1. Общая архитектура симбиоза и карта 14 сервисов

Edufy — apps-per-service монорепозиторий (**ADR-006/007/008**): **12 owner-сервисов** (у каждого своя PostgreSQL-схема в единой БД, 51 роль, SQL-шлюзы K1/K2) + **2 schema-less BFF** (`admin`, `student`). **`apps/public` является owner-сервисом** модуля `Showcase` со схемой `public_portal` и потребителем K1, а не schema-less BFF.

Единым каркасом всех пакетов Axioma выступает **`axiomasoft/packman` `v0.1.2`** (подпакет `packages/core`). **`axiomasoft/corex` в Edufy НЕ устанавливается**.

```mermaid
flowchart TB
    subgraph Edge["Edge / BFF и Public Owner"]
        Admin["apps/admin (BFF: App\\->src/, AdminBffServiceProvider, Packman/Filament Panels)"]
        Student["apps/student (BFF: edufy/wire in require, 4 Relay Ports + WS Proxy)"]
        Public["apps/public (Owner: Showcase, schema: public_portal, K1)"]
    end

    subgraph IdentityOrg["Identity, SchoolOrg, Government & Platform"]
        Identity["apps/identity (schema: identity, K1, single-audience principals.exchange)"]
        School["apps/school (schema: school, K2 consumer)"]
        Gov["apps/government (schema: government, K2 consumer)"]
        Platform["apps/platform (schema: platform, subject_erasure.authorize)"]
    end

    subgraph CommerceCell["apps/commerce (schema: commerce)"]
        Billing["Billing (Billium standalone-billium + Tariffler Core/Sponsorship/Quotas)"]
        Market["Marketplace (Commerz Core/Sales + School Storefronts)"]
        Market -->|"Billing\\Contracts\\* ports (Deptrac-safe)"| Billing
    end

    subgraph AICell["apps/ai (schema: ai)"]
        AiCore["AiCore (ControLLM Converter/Clamping/Ledger + LLM/Loqum Drivers)"]
    end

    subgraph FilesCell["apps/files (schema: files, K2)"]
        Files["Files (Vaulter 31 active base + 43 satellite tables = 74 active v_*)"]
        Sidecars["Node >=26.13.1 + libatomic1: Hocuspocus v4 (yjs) | Sheets Runtime | Sheets Realtime (:3101 univer-sheets) | DOCX CLI in worker"]
        Files --> Sidecars
    end

    subgraph CommunityCell["apps/community (schema: community) + Notifications + Moderation"]
        Comm["Messenger (Chatom) + Social (SocKit) + Reverb WS"]
        Notif["apps/notifications (EventRoutingRegistry + ntf_realtime_delivery_intents sweeper)"]
        Mod["apps/moderation (schema: moderation, moderation.queue.*)"]
    end

    Admin --> CommerceCell
    Admin --> FilesCell
    Admin --> CommunityCell
    Admin --> Mod
    Admin --> AICell
    Student --> AICell
    Student --> CommerceCell
    Student --> CommunityCell
    Public --> School
    Public --> CommerceCell
    Public --> FilesCell

    AiCore -->|"Wire v2 reserve_v2 / authorize_dispatch / capture_v2"| Billing
    Files -->|"Vaulter-AI LlmPort -> ai.runs.request + events.read"| AiCore
    Files -->|"Vaulter gating -> commerce.entitlements.check_many"| Billing
    Billing -->|"Wire files.documents.store_immutable (Tx0)"| Files
    Market -->|"Wire files.commerce_assets.issue_read_grant (Tx0)"| Files
    Billing -->|"Outbox events (v2 burn/balance/subscription)"| Notif
    Notif -->|"Sweeper -> community.realtime.publish_alert"| Comm
    Comm -->|"Wire commerce.entitlements.check_many"| Billing
    Comm -->|"Wire files.references.visibility (school scope + cred)"| Files
    Comm -->|"Wire platform.subject_erasure.authorize"| Platform
```

### Базовый стек окружения (Target Runtime Baseline)

| Компонент | Целевая версия / Требование | Обоснование |
|---|---|---|
| **PHP** | **`8.6` (`^8.6` в Edufy/Billium/ControLLM; `>=8.4 <8.7` в общих пакетах)** + `ext-bcmath`, `ext-sodium`, `ext-pdo_pgsql`, `ext-zip`, `ext-xmlreader`, `ext-intl` | `billium` и `agelto` на PHP 8.6; `ext-sodium` обязателен для XChaCha20-Poly1305 DEK в `vaulter`; `zip`/`xmlreader` для `vaulter-editor-pro` и `vaulter-sheets` |
| **PostgreSQL** | **`19` (`postgres:19-alpine`)**: Docker volume mount **`/var/lib/postgresql`**, фактический `data_directory` **`/var/lib/postgresql/19/docker`** *(mount и `data_directory` проверяются раздельно!)* | `billium` требует PG 19; `vaulter` `WaitForLsn` требует PG 19+; `vaulter-{ai,editor-pro,sheets}` используют `DEFAULT uuidv7()` (PG 18+) |
| **Node.js (sidecars & worker CLI)** | **`>= 26.13.1`** (`node:26.13.1-bookworm-slim`) + **`libatomic1`** | Строгое требование `engines.node` во всех 5 репозиториях `vaulter*`: `@vaulter/collaboration-hub`, `@vaulter/sheets-runtime` (`:3100`), `@vaulter/sheets-realtime` (публичный WSS `SHEETS_REALTIME_PUBLIC_URL`, внутренний `:3101`), и `@vaulter/editor-pro-docx` CLI внутри `files` worker |
| **Laravel & Math** | **Laravel `^13.8`** (`dont-discover: ["*"]`), **`brick/math ^1.0`**, **`laravel/reverb`** | Совместимость `edufy` + `billium` (`brick/math 1.0.0`) + `commerz` (`^0.14.2\|\|^0.15\|\|^0.16\|\|^0.17\|\|^1.0`); `reverb` разблокирует `community-realtime` |
| **Antivirus** | **ClamAV `>= 1.5.5`** (`ClamAvContentScanner`) | Fail-closed сканирование до записи в `att_files`/K2 и до выдачи `stream_url` |
| **Packman Spine** | **`axiomasoft/packman` `0.1.2`** (`packages/core`, `packages/plugins`, `packages/schema`, `packages/panels`, `packages/devtools`) | Единый каркас всех пакетов Axioma (`packman.schema.auto_load_migrations = false`, проверяется по `Migrator::paths()`) |

---

## 2. Зафиксированные исходные ревизии всех 15 репозиториев (`14` предсуществующих + `1` новый `controllm`)

| Репозиторий | Путь на диске | Базовая ветка | Зафиксированный базовый SHA | Подпакеты / Роль |
|---|---|---|---|---|
| **edufy** | `/home/vostrikov/projects/edufy` | `main` | `EDUFY_BASE_SHA` *(фиксируется динамически на preflight как `git rev-parse HEAD` закоммиченного baseline плана; исторический pre-plan code snapshot: `6503d7ba675645364dd5475f927e4c42a0a94125`, молчаливый fallback на него ЗАПРЕЩЁН!)* | Целевой монорепозиторий (12 owner + 2 BFF) |
| **agelto** | `/home/vostrikov/projects/agelto/agelto` | `main` | `ef8eefcfcfd06a993d5c62691c966c0be7baf667` | Эталонный потребитель `ControLLM` (**read-only** для паритета: `final_sha == base_sha`, `dirty == false`) |
| **packman** | `/home/vostrikov/projects/packages/packman` | `improve/ci-reliability-speed` | `1732671cdb252f50a0338f83bdc413c1fb407354` | **`packages/core`** (`axiomasoft/packman`), `packages/plugins`, `packages/schema` *(вкл. consumer `admin`!)*, `packages/panels`, `packages/devtools` |
| **tenant** | `/home/vostrikov/projects/packages/tenant` | `improve/public-ci-and-isolation` | `1eb4480d0121f4a23539a2f7ed1a67e105ae85de` | `packages/core`, `packages/laravel` (`laravel-scoped`, БЕЗ `tenant-postgres`!) |
| **controllm** *(NEW — создаётся в P2.1)* | `/home/vostrikov/projects/packages/controllm` | `main` (P2.1) | `null` *(создаётся в P2.1–P2.4; bridge в P4.6; в preflight `status = "created_in_P2.1"`, `created_sha` из `P2.1`, `final_sha` в `P9.4`)* | `packages/contracts` *(consumers: `ai`, `commerce`, `files`)*, `packages/core` (**`axiomasoft/controllm`**, consumers: `ai`, `commerce`), `packages/laravel`, **`packages/tariffler`** *(consumer: `commerce`, пин в P4.6!)* |
| **vaulter** | `/home/vostrikov/projects/packages/vaulter` | `main` | `20db86fb9ddd7aa5c764ac9e6d83339406020fdf` | `packages/{core,media,drive,documents}` (31 активная `v_*`, Webhooks выключен) + `NodeDeletionGuard` (P3.1) |
| **vaulter-ai** | `/home/vostrikov/projects/packages/vaulter-ai` | `main` | `b1d90d2799b8e75ca94776724f5c20d3a07a98fe` | `packages/{core,documents,sheets,collaboration}` + `LlmPort`/`HostPolicy`/`ResumableOfficeExecutor` (P3.1, P3.5) |
| **vaulter-collaboration** | `/home/vostrikov/projects/packages/vaulter-collaboration` | `main` | `7ceaa0ff6729d3ab4ba2f3deba7ae4d99a04f711` | `packages/collaboration` + `@vaulter/collaboration-hub` (фикс **8 файлов** BIGINT в P3.1!) |
| **vaulter-editor-pro** | `/home/vostrikov/projects/packages/vaulter-editor-pro` | `main` | `070d9f6c46803e92bcca0467c53a57821df782ac` | `packages/{review,exchange}` + `@vaulter/editor-pro-docx` CLI в `files` worker (DOCX-only, P3.1, P3.5) |
| **vaulter-sheets** | `/home/vostrikov/projects/packages/vaulter-sheets` | `main` | `5cf7cf4fc0a50d8631270803ba6e9812b10bb0cc` | `packages/sheets` + `@vaulter/sheets-runtime` (`:3100`) + **`@vaulter/sheets-realtime` (публичный WSS / внутренний `:3101`)** (фикс **8 файлов** BIGINT/`0`-sentinel в P3.1!) |
| **tariffler** *(+ linked worktree `tariffler-E3.1`)* | `/home/vostrikov/projects/packages/tariffler` *(worktree: `tariffler-E3.1`)* | `main` (`work/E2.1`, `work/E4.4`) + worktree **`work/E4.2`** | `main`: `6e427f3f00ab9c4f1f0ba4af5c19aafc5b6f7499` · живой `work/E2.1`: `f6e7950ac73d3a6ab9ea54fb67f35de59e6da3bd` *(исторический seed `c3e708361aa1d06379781479d4985f1f4de5bccc`)* · `work/E4.4`: `0d1a50f78659c34402924534c5c89315d7b1b74d` · worktree `work/E4.2`: **`fe81c18720a7f2e4c3b6c3749b2927007911cae3`** | Единый git-репозиторий (считается 1 раз; `tariffler_worktree_e31_base_sha` пишется в метаданные preflight); в P0.4 две compat-ветки (`-e2`, `-e3`); в P4.1 слияние в `main` + 7 PR (вкл. prepared SPI для `Reserve`/`Dispatch`/`Settle`/`Record`/`Correct`) в P4.2! |
| **billium** | `/home/vostrikov/projects/packages/billium` | `main` | `4eec4883148da97310d3c8186dc9558a10386b9a` | `packages/{contracts,core}` (`PR-0 schema` + `LockSet` + `OnlineDdl`, `2027-01 credit`, `act`/`upd`, `billium_document_delivery` [151→152 таблиц], `BIGINT` FK в P4.3) |
| **commerz** | `/home/vostrikov/projects/packages/commerz` | `main` | `0113fa6b307cde9fb79cdc6142d4dfe2bff552a9` | `packages/{core,sales}` (`brick/math ^1.0` в P0.4; `cart_placements` первым INSERT с deferred composite FK `(order_id, cart_id)` / `(order_group_id, cart_id)` + line-attributed split в P4.4) |
| **chatom** | `/home/vostrikov/projects/packages/chatom` | `main` | `90f17f453c8a420912117b4c62c0064376e88137` | `packages/{core,forum,...}` (версия `axiomasoft/chatom` = **`1.0.0`** для совместимости с `^1.0` в `forum`/`poll`/`voice-message`, P8.1) |
| **sockit** | `/home/vostrikov/projects/packages/sockit` | `main` | `cdfc50ddf2e0547fda5e6396334698cb5532c9ec` | `packages/{core,posts,groups}` (`readMany` scalar key, `OutboxResourceGuard`, SQL `NULL` erase, PG schema в P4.5) |

---

## 3. Сквозной финансово-квотный протокол и единый порядок блокировок (D6)

1. **Durable Intent First с отдельными ключами на КАЖДЫЙ внешний эффект и SQL-триггером переходов:** `cllm_metering_records` и `cllm_external_effect_intents` хранят раздельные ключи и поля (`external_reserve_key`, `external_dispatch_key`, `external_capture_key`, `external_overdraft_key`, `external_release_key`, `external_refund_key`, `external_fact_id`, `external_usage_revision`, `external_usage_revision_digest`, `pending_credits_minor NUMERIC(38,0)` для всех кредитных эффектов, `pending_amount_numeric NUMERIC(30,8)` строго для USD-денег) **ДО** каждого внешнего I/O. Переходы (защищённые PG `BEFORE UPDATE` триггером `cllm_metering_records_enforce_transitions()`): `reserve_pending → (reserved | reserve_denied)`, `reserved → dispatching → settle_pending → (settled | settled_conservative | overdraft_pending → reconciled_overdraft)`, `settled_conservative → (settled [при actual === reserved, 0 Commerce calls!] | refund_pending → settled [actual < reserved] | overdraft_pending → reconciled_overdraft [actual > reserved])`, `(unknown | abandoned_unknown) → platform_absorbed` (СТРОГО НЕ из `reconciled_overdraft`!) и `reserved → release_pending → released`. Все терминальные записи (`settled`, `reconciled_overdraft`, `platform_absorbed`) неизменяемы и обязаны иметь `evidence_sha256 IS NOT NULL` и `reconciled_at IS NOT NULL`!
2. **N-1 совместимость Wire + защита от replay `authorize_dispatch` + `record_overdraft_v2` + `refund_v2`:**
   - Существующие v1-операции `commerce.reservations.{reserve,capture,release,renew,status}` остаются **100% неизменными** (закрытые N-1 ответы не ломают `AiCore` v1, `ContentStudio` и `contracts compat`!).
   - Новые операции: **`commerce.reservations.{budget_preview,reserve_v2,authorize_dispatch,capture_v2,record_overdraft_v2,refund_v2,release_v2,renew_v2,status_v2}`** (**все 9** в [commerce_reservations_v2.json](examples/contracts/commerce_reservations_v2.json): `capture_v2` поддерживает `confirmed` [`overdraft_follows: false → settled` | `true → captured_for_overdraft`] и `conservative` → `settled_conservative`; `record_overdraft_v2` списывает овердрафт `actual - reserved` через `SettleUsage::prepareRecord()`/`executePreparedRecord()`; `refund_v2` возвращает переплату `100 → 60` через `CorrectUsage::prepareCorrection()`/`executePreparedCorrection()`; `status_v2` ищет по любому из **5 ключей** `reservation_id | external_{reserve,capture,overdraft,refund}_key`; все кредитные поля используют канонический `MinorUnits` regex `^(?:0|[1-9][0-9]{0,37})$`!).
   - При ответе на `authorize_dispatch` `AiCore` **ОБЯЗАН проверять `WireResult::$replayed === false`** (при `replayed === true` повторный платный egress ЗАПРЕЩЁН → перевод в reconciliation!) и фиксировать локальный одноразовый CAS-переход попытки ДО вызова провайдера.
3. **Разделённый TX-протокол `Tariffler` в хуках `WireKernel` (для ВСЕХ 4 команд: `Reserve`, `Dispatch`, `Settle`/`Record`, `Correct`):** `P4.2 PR-7` добавляет двухфазный SPI (`prepareReserve`/`prepareDispatch`/`prepareSettle`/`prepareRecord`/`prepareCorrection` на Tx0, сохраняющий полный `CommandIdentity`/`AccessQuery`/`meter`/`maximum`/`UsageFact` в `WeakMap`) → `executePrepared*` (исполняется в `handle()` внутри ОДНОЙ транзакции `PostgresIdempotencyRegistry::runCommand()`, возвращая реальные `ReservationReceipt` / `AllocationResult`), а `P6.2` добавляет в `WireKernel::dispatch()` passthrough для `RetryableTransactionException` и классификацию raw `PDOException`/`QueryException` SQLSTATE `40001`/`40P01`/`55P03` в `RetryableAtomicIdempotencyRegistry` (ловя deadlock даже на advisory-lock шаге реестра!).
4. **Единый тотальный порядок физических блокировок D6 (идентичен во всех документах плана!):**
   `1) advisory space/command lock` → `2) sorted(trf_reservations.id ASC)` *(при работе с существующей резервацией)* → `3) sorted(trf_pools.id / trf_pool_balances.pool_id ASC)` → `4) sorted(trf_grants.id ASC)` → `5) sorted(trf_pool_bindings.id / trf_binding_windows.id ASC)` → `6) sorted(ancestor_sublimit_id ASC)` → `7) sorted(trf_consent_windows.id ASC)` → `8) outbox append`.
   *(Логический ранг списания spillover `rank = 1, 2, ...` строго отделён от физического порядка `FOR UPDATE`!)*

```mermaid
sequenceDiagram
    autonumber
    participant Client as Student/Admin/Vaulter-AI
    participant AiCore as AiCore + ControLLM
    participant Comm as Commerce (Billing + Tariffler)
    participant LLM as LLM / Loqum Provider
    participant Billium as Billium (DatabaseOperationRunner Tx0)
    participant Files as Files (Vaulter CAS + Drive)

    Client->>AiCore: ai.runs.request (with service_context & actor)
    AiCore->>AiCore: Verify signed RateCardSnapshot + pre-flight bound cap (<=10^15 micros)
    AiCore->>Comm: [Tx0] commerce.reservations.budget_preview
    AiCore->>AiCore: Joint BCMath clamp (output + reasoning + multimodal, fail-closed)
    AiCore->>AiCore: Persist durable INTENT (state=reserve_pending, external_reserve_key)
    AiCore->>Comm: [Tx0] commerce.reservations.reserve_v2 (signed snapshot, amount.{minor_units,unit})
    Comm->>Comm: [Tx0] prepare() -> AuthorityVerifier -> [TX] D6 locks -> executePrepared() (state=held)
    Comm-->>AiCore: {reservation_id, lease_expires_at, state, state_version, fence (int)}
    AiCore->>AiCore: CAS reserve_pending -> reserved

    AiCore->>Comm: [Tx0] commerce.reservations.authorize_dispatch (reservation_id, state_version, fence, attempt)
    Comm-->>AiCore: {dispatch_authorized: true, state_version, fence, lease_expires_at} (+ Edufy-Idempotent-Replay header)
    AiCore->>AiCore: Assert WireResult::$replayed === false & persist one-shot attempt CAS BEFORE egress
    AiCore->>LLM: Execute LLM / Loqum call
    LLM-->>AiCore: Raw response + receipt bytes
    AiCore->>AiCore: ReceiptStore atomic fsync (pinned_receipt_sha256) + VerifiedReceipt
    AiCore->>AiCore: Persist settle_pending (external_capture_key, pending_evidence_sha256)
    AiCore->>Comm: [Tx0] commerce.reservations.capture_v2 (reservation_id, amount, verified_receipt)
    Comm-->>AiCore: {reservation_id, state: "settled", overdraft_minor}
    Note over AiCore,Comm: При overdraft_minor > 0 — отдельный durable шаг overdraft_pending (external_overdraft_key)

    Note over AiCore,Billium: Закрытие биллингового окна (ai.usage.window_closed v1)
    AiCore->>Comm: Emit ai.usage.window_closed (window_id, source_generation, producer_seq_watermark, merkle/empty proof, sig)
    Comm->>Billium: [Tx0] DatabaseOperationRunner::run() (sets RlsSessionContext::apply internally!) -> Rate (22% VAT via DocumentTaxArithmetic) -> Invoice + Act/UPD
    Billium->>Files: [Tx0] files.documents.store_immutable (document_category, reporting_year, 402-FZ midnight next-year hold)
    Files-->>Billium: {node_id, revision_id, blob_ref, output_digest, retention_until}
```

---

## 4. Унифицированная матрица 5 клиентских сегментов, субъектов и плательщиков

> [!IMPORTANT]
> **`TenantKey::TYPES`** остаётся строго **`['school', 'ministry', 'club', 'person', 'platform']`**.
> - Для региона/министерства/сети используется **`Selection::tenant(new IsolationIdentity('ministry', $ministryUuid), $profile, [$hierarchyExt])`** (или `Selection::single(...)` для платформенного обзора) — `Selection::central()` не принимает extensions!
> - Доменный ref (`toDomainTenantRef()`: `'school:<uuid>'` | `'platform:installation'`) строго отделён от DB host key Vaulter (`toVaulterHostUuid()`: канонический 36-символьный UUID, для `platform` — выделенный `config('files.vaulter.edufy_platform_tenant_uuid')` в `apps/files/config/files.php`, не в `config/vaulter.php`).
> - В 15-ячеечной матрице `SchoolOrg` пары **`public_* + self_pay` ЗАПРЕЩЕНЫ** (`CHECK` + enum): госучреждения с доп. бюджетом используют **`delegated_plus_topup`**. Исторические школы стартуют в `pending_classification` (расход бюджета министерства заблокирован до классификации).

| Клиентский сегмент | `TenantKey` | Канонический `account_ref` | Плательщик (Payer Legal Entity) | `serviceContext` | Spillover / Квоты AI |
|---|---|---|---|---|---|
| **1. Регион / Министерство образования** | `ministry:<uuid>` (+ `regionId` в `edufy:hierarchy`) | `acct:ministry:<uuid>` | Юрлицо Министерства (казначейский БИК `01*` / `0045*`, ЕКС `40102*`, казначейский `03100*`/`0321*`) | `school_lesson` (делегируется вниз) | Верхний пул `pool:ministry:<uuid>` + ancestor sublimits на подчинённые школы |
| **2. Гос. / муниципальная школа** | `school:<uuid>` | `acct:school:<uuid>` | Министерство (база) / Школа (top-up / overage только при `delegated_plus_topup` / `delegated_with_overage`) | `school_lesson` | Primary (`rank=1`): `pool:school:<uuid>` → Spillover (`rank=2`): `pool:school_topup:<uuid>` → Overage |
| **3. Частная школа** | `school:<uuid>` (`private_*`) | `acct:school:<uuid>` | Собственное юрлицо школы (`self_pay`) | `school_lesson` | Primary: `pool:school:<uuid>` → Overage по договору |
| **4. Родитель / Семья** | `person:<parent_uuid>` | `acct:family:<parent_uuid>` | Физлицо (54-ФЗ фискализация, `active_individual`) | `home_homework` | Primary: `pool:family:<parent_uuid>` → hard stop / `prompt_topup` |
| **5. Частный репетитор** | `person:<tutor_uuid>` | `acct:tutor:<tutor_uuid>` | **Верифицированный профиль автора Marketplace И верифицированное юрлицо/ИП/НПД** | `tutor_workspace` | Primary: `pool:tutor:<tutor_uuid>` + `tutor.seconds@v1`; продажи через `Commerz` (`seller:tutor:<uuid>`) |
| **Платформа Edufy** | `platform` (`id = null`) | `acct:platform:installation` | `seller:edufy_platform` (`platform:installation`) | `platform_admin` | Базовые тарифы, AI-пакеты, комиссионный сплит |

---

## 5. Карта владения схемами БД (12 owner-схем + 2 BFF, 51 роль, K1/K2)

| Сервис (`apps/<id>`) | Kind | PG-схема | Новые / изменяемые таблицы и пакеты (все в `data-ownership.json`, 0 объектов в `public`!) |
|---|---|---|---|
| `commerce` | `owner` | `commerce` | **Billium** (29 базовых миграций [151 таблица] + `P4.3` `billium_document_delivery` = **152 таблицы** в `billium.schema='commerce'`, 0 `public.billium_*`, 8-групповая DDL-матрица RLS с `ENABLE ROW LEVEL SECURITY` и `enforce_for_table_owner=false`, вкл. D2a `source_scope::jsonb`, D2b `billium_authority_route`/`billium_intent_binding` по `billium.routing_scope_key`, D3 parent-FK `EXISTS(...)`, единая декларация ACL в `db grants` и `db matrix`, 4-факторный C10 teardown), **Tariffler** (`trf_*`), **Commerz** (`cmz_*` + `cmz_cart_placements` первым INSERT с deferred composite FK `(order_id, cart_id)`/`(order_group_id, cart_id)` + `cmz_order_groups` + `cmz_order_group_allocations`), `bil_legal_entities`, `bil_legal_entity_bank_accounts`, `bil_document_render_bindings`, `bil_monetary_qualifications`, `bil_monetary_qualification_heads`, `bil_tariffler_pool_refs`, `bil_tariffler_grant_receipts`, `bil_reservation_routing`, `mkt_ai_credit_packs` (`title`), `mkt_order_line_fulfillments`, `mkt_payment_group_allocations`, `mkt_payment_refund_bindings`, `mkt_crm_enrollment_orders` |
| `files` | `owner` | `files` | `att_*` + **K2 `files.commit_binding_v1`** + **Vaulter Core/Media/Drive/Documents (31 активная `v_*`, Webhooks выключен, `tenancy.rls=true`)** + **Vaulter Satellites (43 `v_*`: `vaulter-ai` 20 + `vaulter-collaboration` 6 + `vaulter-editor-pro` 6 + `vaulter-sheets` 11)** + `v_ai_run_delegations` (encrypted run-bound delegation, TTL `<= 900s`) + `att_legal_holds` + `att_document_stream_grants` = **74 активные `v_*` таблицы** (+ служебная `v_ai_run_delegations`) |
| `ai` | `owner` | `ai` | `AiCore` (агенты `vaulter_document_assistant` и `student_tutor_turn`, `HttpActorPrincipal::accountIdForRun()` через `validate_run_delegation`, 6 ControLLM/events + 15 Student Workspace ops = 21 новых provides) + **ControLLM** (`cllm_rate_cards`, `cllm_credit_policies`, `cllm_policy_accounts`, `cllm_metering_records` с триггером переходов, `cllm_external_effect_intents`, `cllm_reconciliation_events` + `ai_source_window_watermarks`) |
| `school` | `owner` | `school` | `org_schools` (`ownership_kind`, `billing_mode`, `billing_classification_status`, `billing_profile_revision`, `billing_profile_classified_at`), роли `SchoolOrg` (`app.ai.lesson.use`, `app.vaulter.ai.use`, `app.admin.*`) + `school.migrations.execute` |
| `community` | `owner` | `community` | `Chatom` (`1.0.0`), `msg_bridge_events` (`event_id VARCHAR(36)`), `SocKit` (`soc_*` в `community`), `msg_realtime_publish_intents` |
| `public` | `owner` | `public_portal` | **`Showcase`** (K1): `shw_school_storefronts`, `shw_enrollment_order_sagas` |
| `notifications` | `owner` | `notifications` | `ntf_realtime_delivery_intents` (post-commit sweeper с leases/retries) |
| `identity`, `government`, `moderation`, `content`, `platform` | `owner` | одноимённые | `identity`: K1 + `principals.validate` v1 **неизменен (0 N-1 breaks)** + `principals.exchange` (`scope.purpose`) + **`principals.delegate_async_run` (`kind: query`, 0 plaintext в `idt_wire_commands`!)**, **`principals.validate_run_delegation` (`kind: query`, recipient-side `run_id`)**, `principals.revoke_delegation`; `government`: `gov.school.jurisdiction_changed`; `moderation`: `moderation.queue.{list,resolve}`; `platform`: `platform.subject_erasure.authorize` (`['default','forum','all_spaces']`) |
| `admin`, `student` | `bff` | **`null` (нет БД)** | Zero DB access; оба имеют `edufy/wire` в `require` (`apps/admin`: `App\ → src/`, `App\Providers\AdminBffServiceProvider`) |

---

## 6. Сводная матрица Wire- и Event-контрактов (полное покрытие owner ↔ BFF)

> [!IMPORTANT]
> При каждом изменении контрактов запускается `php tools/bin/contracts compat --base-dir=<N-1-dir>` с переменной `EDUFY_BASE_SHA` и проверкой:
> `jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)'`.

### 6.1 HTTP Wire-операции (`contracts/<owner>/http/v1/operations.json`)

| Owner | Операция | Назначение / Статус | Потребители | Фаза |
|---|---|---|---|---|
| `school` | `school.billing_profile.read` *(NEW)* | Авторизованная проекция `ownership_kind`, `billing_mode`, `billing_classification_status`, `billing_profile_revision`, `ministry_id` | `commerce`, `admin`, `public` | P1.2 |
| `files` | `files.documents.{uploads.init,store_immutable,issue_read_grant,apply_legal_hold,verify_integrity}`, `files.drive.nodes.list`, `files.crm_vault.ensure_folder` *(7 vault ops, NEW)* | Инициализация `v_upload_sessions` (до 500 MiB) + неизменяемый vault + 402-ФЗ hold + encrypted `stream_url` + админ-листинг + CRM-папка `drive_profile: 'crm_school_vault'` | `commerce`, `admin`, `student`, `school`, `public` | P3.4 |
| `files` | `files.commerce_assets.issue_read_grant` *(NEW)* | Выдача `stream_url` на купленный цифровой актив Commerz (вместо community-only `files.references.visibility`!) | `commerce` | P3.4 |
| `commerce` | `commerce.reservations.{reserve,capture,release,renew,status}` *(v1 UNCHANGED)* | 100% N-1 совместимость для `AiCore` v1 и `ContentStudio` | `ai`, `content` | сущ. |
| `commerce` | `commerce.reservations.{budget_preview,reserve_v2,authorize_dispatch,capture_v2,record_overdraft_v2,refund_v2,release_v2,renew_v2,status_v2}` *(NEW — 9 ops)* | Новая модель с `state_version`, `fence: int`, Ed25519-подписанным `RateCardSnapshot`, `capture_v2` (`confirmed`+`overdraft_follows`\|`conservative`), **`record_overdraft_v2`**, возвратом `refund_v2` (`100 → 60` через `CorrectUsage::prepareCorrection()`/`executePreparedCorrection()`), 5-ключевым `status_v2` и каноническим regex `MinorUnits` | `ai` | P6.3 |
| `commerce` | `commerce.entitlements.check_many`, `commerce.documents.list`, `commerce.payments.reconcile`, `commerce.overage_consents.manage`, `commerce.credit_policies.manage`, `commerce.tariffs.manage` *(NEW)* | Пакетные права (`evaluated_attributes` + единый dual-wallet `available_credits_minor`/`reserved_credits_minor`/`included_remaining_minor`/`topup_remaining_minor`) и админ-операции | `community`, `student`, `files`, `admin` | P6.1 |
| `commerce` | `commerce.storefront.{catalog,cart,checkout,orders}` *(NEW)* | Каталоги школьных витрин, корзина, grouped multi-seller checkout и заказы | `public`, `student`, `admin` | P7.1, P7.3 |
| `identity` | `identity.principals.validate` *(v1 UNCHANGED — 0 N-1 breaks!)*, **`identity.principals.delegate_async_run` (`kind: query`)**, **`identity.principals.validate_run_delegation` (`kind: query`)**, `identity.principals.revoke_delegation` *(NEW, см. [ai_runs_v1_extensions.json](examples/contracts/ai_runs_v1_extensions.json))* | Ограниченное по времени (`<= 900s`) и запуску (`run_id`) делегирование для фонового воркера `Files` (`ResumeOfficeRun`), без plaintext в `idt_wire_commands` и с recipient-side проверкой `run_id` в `AiCore` | `ai`, `files` | P6.3 |
| `ai` | `ai.runs.request` *(аддитивный `service_context` + агенты `vaulter_document_assistant`, `student_tutor_turn`)*, `ai.runs.events.read` *(пагинация `next_cursor`, `run_id`, `task_id`)*, `ai.controllm.rate_cards.{list,upsert}`, `ai.controllm.reconciliations.{list,resolve}`, `ai.controllm.spend.read` *(6 ops P6.3)* + **`ai.learning_sessions.*` (8), `ai.turns.*` (3), `ai.voice.*` (4)** *(15 ops P9.2 = 21 в `ai-service.target.json`!)* | Запуск AI с контекстом + пагинированное чтение событий run + управление RateCards/reconciliations/расходами + Student Workspace owner-операции | `student`, `files`, `admin` | P6.3, P9.2 |
| `platform` | `platform.subject_erasure.authorize` *(NEW)* | Авторизация стирания первичных сообщений субъекта по всем spaces с учётом legal holds (вместо `transcript_cleanup`!) | `community` | P8.1 |
| `community` | `community.realtime.authorize_channel` *(DefaultChannelNamer)*, `community.realtime.publish_alert` *(NEW)* | Владелец signing secret для Reverb WS и приёмник системных алертов с pre-ACK intent | `student`, `admin`, `notifications` | P8.2 |
| `moderation` | `moderation.queue.list`, `moderation.queue.resolve` *(NEW/EXTENDED)* | Листинг и решение очереди модерации в Admin BFF строго через владельца `moderation` | `admin` | P9.1 |

### 6.2 Интеграционные события (`contracts/<owner>/events/`)

| Producer | Событие | Версия | Потребители | Фаза |
|---|---|---|---|---|
| `school` | `school.billing_profile.changed` | `v1` | `commerce` (монотонный `billing_profile_revision`) | P1.2 |
| `school` | `contingent.school_enrollment.closed` *(сущ. контракт School!)* | `v1` | `commerce` (отзыв школьной делегации + spend-time freshness) | P6.1 |
| `government` | `gov.school.jurisdiction_changed` *(сущ.)* | `v1` | `commerce` (монотонный `revision`) | P6.1 |
| `identity` | `identity.guardianship.revoked` | `v1` | `commerce` (отзыв семейной делегации) | P6.1 |
| `ai` | `ai.usage.window_closed` | `v1` | `commerce` (`window_id`, `source_generation`, `producer_seq_watermark`, `facts_count`, merkle/empty proof, **строго Ed25519** `signature`, `key_id`) | P6.4 |
| `commerce` | `billing.burn.threshold`, `billing.balance.low` | **`v2`** | `notifications` (единый `overage_ux_mode`: `hard_stop\|prompt_topup\|postpaid\|request_ministry_quota`) | P6.4 |
| `commerce` | `commerce.subscription.changed` | `v1` | `notifications`, `community`, `files` | P7.3 |
| `public` | `showcase.enrollment.activated` | `v1` | `commerce` (`Marketplace` → `mkt_crm_enrollment_orders`, `UNIQUE(enrollment_request_id)`) | P9.3 |

---

## 7. Граф 10 фаз и 42 подзадач (без циклов и скрытых зависимостей)

```mermaid
flowchart LR
    P0["Phase 0: Runtime, PG19, Node 26.13.1, Packman & PHP 8.6 (P0.1->P0.2->P0.3->P0.4)"]
    P1["Phase 1: Tenant, SchoolOrg, Legal Entities & Actors (P1.1-P1.4)"]
    P2["Phase 2: Standalone ControLLM + Agelto Compat (P2.1-P2.4)"]
    P3A["Phase 3a: Vaulter 5-Repo Upstream + CAS/Drive/Wire (P3.1-P3.4)"]
    P3B["Phase 3b: Vaulter Satellites Fixture-Verified (P3.5)"]
    P4A["Phase 4a: Upstream Tariffler/Billium/Commerz/SocKit (P4.1-P4.5)"]
    P4B["Phase 4b: ControLLM-Tariffler Bridge (P4.6)"]
    P5["Phase 5: Billium Integration + Live Billium->Files DTO Smoke (P5.1-P5.4)"]
    P6["Phase 6: Tariffler + AI Credits + Wire v2 (P6.1-P6.4)"]
    P7["Phase 7: Commerz Storefronts, Pre-PSP Refund & Split Checkout (P7.1-P7.3)"]
    P8["Phase 8: Chatom + Reverb + SocKit + Gating (P8.1-P8.4)"]
    P9["Phase 9: Admin/Student/Public BFFs, CRM + Live E2E-24 & 6-Block Release Gate (P9.1-P9.4)"]

    P0 --> P1
    P0 --> P2
    P0 --> P4A
    P1 --> P3A
    P3A --> P3B
    P2 --> P3B
    P2 --> P4B
    P4A --> P4B
    P1 --> P5
    P3A --> P5
    P4A --> P5
    P4B --> P6
    P5 --> P6
    P1 --> P6
    P5 --> P7
    P6 --> P7
    P3A --> P7
    P4A --> P8
    P6 --> P8
    P3A --> P8
    P3B --> P9
    P6 --> P9
    P7 --> P9
    P8 --> P9
```

- **Чёткое разделение contract-fixture vs live E2E по DAG:**
  - `P3.4` проверяет 8 операций Files (6 vault + `uploads.init` + `commerce_assets.issue_read_grant`) на точном JSON-контракте; живой Billium DTO-клиент тестируется в **`P5.2`** (в сервисе `commerce`, где установлен `Billium`).
  - `P3.5` проверяет все 4 спутника `vaulter*`, `S25` (UUID + CSV formula injection), `S26` (per-tenant gating) и `E2E-21..23` + contract-fixture `E2E-24` с фиксированными ответами `WireClient` (base `ai.runs.request` без `service_context` против живой схемы `contracts/ai/`, расширенные схемы против [ai_runs_v1_extensions.json](examples/contracts/ai_runs_v1_extensions.json)); живой межсервисный `E2E-24` (Vaulter-AI → живой `AiCore` + живой `Commerce` с `emitServiceContext = true` и `delegate_async_run`) выполняется в **`P9.3` и `P9.4`**.
  - `P7.2` реализует `SellableProvider`, `PurchaseAdmissionPort` и Vaulter-активы; B2B placement через `billium_b2b_invoice` и renewal тестируются в **`P7.3`** после реализации `BilliumPaymentGateway` и `Billing\Contracts\*`.

---

## 8. Финальные критерии готовности программы (`P9.4`)

Программа завершена только при `exit 0` всех **6 блоков** `tools/tests/packs-int-acceptance.sh` (обязательная переменная `EDUFY_BASE_SHA` без fallback, настраиваемый `OUT_DIR`, раздельные `stdout`/`stderr`/exit-коды в динамическом `summary.json`, оба run-owned имени БД `db_clean_install_database` и `db_proofs_database`, верификация точных директорий `batch.json` + SHA-256 `receipt.json` для `examples/manifests/batch-p94-{e2e,stress}.json`, **24 E2E** + **26 S** с ненулевым числом тестов, `all(...)`-проверка всех **15 репозиториев** [14 предсуществующих incl. read-only `agelto` + новый `controllm`], **3 сквозных свидетельства Astra**) и получении **обеих независимых подписей** (`Gemini 4 Neon` + `GPT-6.2-Astra`) на неизменяемый кандидатный коммит `CANDIDATE_SHA` (fast-forward без amend!).
