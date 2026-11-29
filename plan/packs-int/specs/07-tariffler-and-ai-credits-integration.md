# Спецификация 07 — Интеграция `Tariffler` + `ControLLM` (многоуровневые тарифы, делегирование и движок ИИ-кредитов)

Эта спецификация связывает `Tariffler` (`core` + `sponsorship` + `quotas` из объединённого SHA после `P4.1`/`P4.2`), `ControLLM` (`contracts` + `core` + `axiomasoft/controllm-tariffler` из `packages/tariffler` в `P4.6`), `AiCore` (`apps/ai`), `Billing` (`apps/commerce`) и `Billium` в единую непротиворечивую систему тарифов, квот и биллинга ИИ.

---

## 1. Все 5 семейств тарифов Edufy в `Tariffler` (`space_id = '01920000-0000-7000-8000-000000000001'`, slug `'edufy_prod'`)

Все планы, фичи и метры публикуются декларативным версионируемым сидером `Billing\Database\Seeders\TarifflerCatalogSeeder` (идемпотентно через `PublishPlanVersion`).
**КРИТИЧНО (`Audit B2 #20`):** колонка `trf_spaces.id` и все внешние ссылки `space_id` в `Tariffler` имеют тип PostgreSQL **`UUID`**. Поэтому `config('tariffler.space_id')` по умолчанию задаёт канонический UUID **`'01920000-0000-7000-8000-000000000001'`** (засеваемый для логического пространства `edufy_prod`) — строковый slug `'edufy_prod'` НИКОГДА не передаётся в SQL lookup или `AdminProof`!

### 1.1 Каталог фич и метров (`trf_features`, `trf_meters` — `Audit A2 #25, #35; B #25, #38`)
**Единый владелец `MeterDefinition` для ИИ-кредитов:** `ControLLM\Tariffler\AiCreditsMeterDefinition` (`id() === 'controllm.ai_credits'`, **`version(): string` возвращающий `'1'`** — НЕ `int`!) поставляется пакетом **`axiomasoft/controllm-tariffler`** (путь `packages/tariffler`, `P4.6`, потребитель `["commerce"]`) и регистрируется через реальный 5-аргументный Packman slot API **`$registrar->contributeSlot(MeterDefinition::class, 'controllm.ai_credits', AiCreditsMeterDefinition::class, priority: 0, key: 'ai.credits')`** (БЕЗ дублирования в модуле `Billing`!). Единицы моста точно выровнены с `ControLLM`: `audio_input_ms`, `audio_output_ms`, `image_units`, `cache_storage_token_hours`, а масштаб читается из `$creditPolicy->creditScale`. `MeteredUsageCoordinator` явно вызывает `AiCreditsMeterDefinition::estimate()`/`measure()` перед `ReserveUsage`/`SettleUsage`.

| `feature_key` | `FeatureKind` | `MeterDefinition` / `FeatureEvaluator` | Назначение |
|---|---|---|---|
| `platform.journal` | `boolean` | `tariffler.builtin@1` | Электронный журнал и расписание |
| `platform.school_portal` | `boolean` | `tariffler.builtin@1` | Публичный портал и витрина школы (`Showcase` + `Commerz`) |
| `platform.school_crm` | `boolean` | `tariffler.builtin@1` | Школьная CRM и `crm_school_vault` |
| `community.messenger` | `boolean` | `edufy.messenger_policy@1` (`evaluated_attributes: max_roster, voice_enabled, polls_enabled`) | Чат `Chatom` + лимиты |
| `community.social` | `boolean` | `edufy.social_policy@1` (`evaluated_attributes: clubs_enabled, showcase_promote_enabled`) | Соцсеть `SocKit` |
| `vaulter.ai.documents` | `boolean` | `tariffler.builtin@1` | Документный ИИ-ассистент `vaulter-ai` в `Files` |
| `vaulter.ai.sheets` | `boolean` | `tariffler.builtin@1` | Табличный ИИ-ассистент `vaulter-ai` + `vaulter-sheets` |
| `vaulter.collab.realtime` | `boolean` | `tariffler.builtin@1` | Совместное редактирование `vaulter-collaboration` (`yjs`) |
| `vaulter.editor_pro.review` | `boolean` | `tariffler.builtin@1` | Редлайнинг/комментарии и DOCX-обмен `vaulter-editor-pro` |
| `vaulter.sheets.realtime` | `boolean` | `tariffler.builtin@1` | Совместные таблицы `vaulter-sheets` (`univer-sheets` realtime) |
| `tutoring.school_homework_assist` | `boolean` | `tariffler.builtin@1` | Школьный репетитор / помощь по школьным заданиям |
| `tutoring.private_tutor_access` | `boolean` | `tariffler.builtin@1` | Частный репетитор и доп. домашние треки |
| `tutoring.live_sessions` | `metered` (`PoolMode::FiniteGrants`) | **`tutor.seconds@v1`** (`unit: 'second'`, `scale: 0`, `MeterAggregation::Additive`, публикуется в `TarifflerCatalogSeeder` `P6.1`!) | Пакеты часов/секунд занятий с репетитором (`edufy.tutor_pack`, `E2E-07`) |
| `seats.schools` | `metered` (`PoolMode::Seats`) | `tariffler.seats@1` | Кол-во подведомственных школ (Министерство/Регион) |
| `seats.teachers` | `metered` (`PoolMode::Seats`) | `tariffler.seats@1` | Кол-во активных учителей |
| `seats.students` | `metered` (`PoolMode::Seats`) | `tariffler.seats@1` | Кол-во активных учеников |
| `seats.children` | `metered` (`PoolMode::Seats`) | `tariffler.seats@1` | Кол-во детей в семейном тарифе родителя |
| `storage.vault_bytes` | `metered` (`PoolMode::Capacity` + `StorageGauge`) | `tariffler.storage_bytes@1` | Жёсткий лимит хранилища (`Capacity`) + биллинг байт-месяцев |
| `ai.credits` | `metered` (`PoolMode::FiniteGrants`) | **`controllm.ai_credits@1`** (`unit: 'credit'`, `scale: 4`, из `ControLLM\Tariffler`) | Единая квота ИИ-кредитов (текст, reasoning, VLM, голос Loqum, OCR, embeddings, Vaulter-AI); `evaluated_attributes: allowed_models, rate_card_slug, overage_ux_mode` |

### 1.2 Матрица 5 семейств тарифов (`trf_plans.family_key`)
| Семейство (`family_key`) | Субъект (`AssignPlan`) | `FundingMode` | `service_context` | Как работают квоты и перерасход |
|---|---|---|---|---|
| **`b2g_ministry`** | `Ref('edufy','ministry',$id)` или `region` | `Direct` | `school_lesson` | Годовой `GrantSchedule` → 12 ежемесячных грантов в пул министерства (`pool:ministry:<id>:ai_credits` → UUID через `bil_tariffler_pool_refs`). Делегируется школам через `trf_coverages` (`delegable = true`): общий пул + каскадные сублимиты школ (`P4.2 PR-4`) или физические транши `GrantLedger::transferGrant`. Overage по умолчанию `cap = 0` (`overage_ux_mode = 'request_ministry_quota'`), либо с явным лимитом госконтракта (`trf_consents`). |
| **`b2b_public_school`** | `Ref('edufy','school',$id)` | `Delegated` (`ministry_delegated`) или `Delegated` + secondary top-up (**`delegated_plus_topup`**; `self_pay` для госшкол ЗАПРЕЩЁН!) | `school_lesson` | Базовые фичи и включённые кредиты — от Министерства (`rank = 1`, `role = 'primary_included'`). При `billing_mode = delegated_plus_topup` подключается вторичный пул `pool:school:<id>:ai_topup` (`trf_pool_binding_pools`, `rank = 2`, `role = 'secondary_topup'`, `P4.2 PR-3` с `CHECK ((role = 'primary_included') = (rank = 1))` + `DEFERRABLE` trigger наличия ровно одного `primary_included`), пополняемый покупками `edufy.ai_pack`, и опциональный `overage_basis_ref = school` (`overage_ux_mode = 'prompt_topup' | 'postpaid'`). Внутри школы задаются дневные/месячные сублимиты (`PR-4 + PR-5`). |
| **`b2b_private_school`** | `Ref('edufy','school',$id)` | **`SelfPay`** (отсекает любую делегацию министерства) | `school_lesson` | Школа полностью оплачивает базовый тариф и собственный пул `pool:school:<id>:ai_credits` (подписка + top-up + ограниченный постоплатный overage в `Billium`). |
| **`b2c_parent`** | `Ref('edufy','parent',$userId)` | `SelfPay` | **`home_homework`** | Линейки «Школьный репетитор» и «Частный репетитор + Про». Делегация `Parent -> Child` (`service_context = 'home_homework'`) с семейным пулом `pool:parent:<id>:ai_credits` (`priority`: сначала сгораемые месячные гранты `100`, затем несгораемые пакеты `200`) и дневным сублимитом на ребёнка. Строго изолировано от `school_lesson` (`S22`)! |
| **`b2c_tutor`** | `Ref('edufy','tutor',$userId)` | `SelfPay` | `tutor_workspace` | ИИ-инструменты репетитора + тарифный уровень на `Marketplace`. |

### 1.3 Единый канонический порядок физических блокировок D6 vs порядок списания (`Audit A2 #23; B #61`)
Чтобы полностью исключить дедлоки при конкурентных `reserve`, `dispatch`, `settle`, `sweep`, `correct` и `refund` (`S14`: 20 параллельных PG-соединений с барьером одновременного старта), **порядок потребления (spillover `rank`) и единый глобальный порядок физических SQL-блокировок D6 строго разделены**:
- **Порядок списания (логический):** `rank = 1 (primary_included)` → `rank = 2 (secondary_topup)` → `postpaid_overage`; освобождение неиспользованного остатка строго по сохранённым неизменяемым частям (`trf_reservation_parts`) в обратном порядке (`overage → secondary_topup → primary_included`).
- **Единый глобальный порядок физических SQL-блокировок D6 (идентичен в `00-MASTER-PLAN`, `Spec 05`, `Spec 07`, `P4.1`, `P4.2`):**
  1. **Advisory space/command lock** (`pg_advisory_xact_lock`)
  2. **`sorted(trf_reservations.id ASC)`** *(если операция работает с существующей резервацией: `dispatch`, `settle`, `release`, `sweep`, `correct`)*
  3. **`sorted(trf_pools.id / trf_pool_balances.pool_id ASC)`** *(все участвующие в spillover-цепочке пулы блокируются сразу в лексикографическом порядке UUID!)*
  4. **`sorted(trf_grants.id ASC)`**
  5. **`sorted(trf_pool_bindings.id / trf_binding_windows.id ASC)`**
  6. **`sorted(ancestor_sublimit_id ASC)`**
  7. **`sorted(trf_consent_windows.id ASC)`**
  8. **Outbox append**

---

## 2. `EdufyAuthorityVerifier`, маппинг UUID пулов и полная схема отзыва (`Audit A2 #7; B2 #18–#20`)

Эталонный код: [examples/php/tariffler_edufy_authority_and_spillover.php](../examples/php/tariffler_edufy_authority_and_spillover.php).

1. **Управляемые миграции Tariffler (`Audit B #24`):**
   - Все 3 upstream-провайдера (`TarifflerServiceProvider`, `SponsorshipServiceProvider`, `QuotasServiceProvider`) до `P6.1` уважают `packman.schema.auto_load_migrations === false`; гейт `S21` проверяет реальный список `app('migrator')->paths()`.
2. **`EdufyAuthorityVerifier implements Tariffler\Core\Contracts\AuthorityVerifier` (`A2 #7, B2 #18`):**
   - Точная сигнатура: `verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof`, выполняется **СТРОГО ДО открытия SQL-транзакции** (Фаза 0 `prepare()`, P-3 guard!).
   - **`school_lesson` (`Audit A3 #3; Audit A4 #2; Audit B3 #11; Audit B4 #7, #8`):**
     1. **`verifySchoolRole()`:** ВСЕГДА извлекает явный не-null UUID `$schoolId` (из `beneficiary` типа `school` либо из `query->seller` типа `school`, проброшенного из `account_ref = "school:<uuid>"`; **НИКОГДА `school_id = null`**, даже при `beneficiary.type === 'student'`, иначе `ActorContextHandlers.php:76` возвращает `role: null`!) и вызывает реальный **`school.actor_context.resolve`** (`payload: {actor_id, school_id: $schoolId, permissions: ['app.ai.lesson.use'], purpose}`, `scope: {type: 'school', owner: 'school', id: $schoolId, purpose: 'actor_context.resolve'}` — **НИКОГДА `'ai.use'`**, т. к. `MembershipPermissionReader.php:21` отсекает всё вне `'app.'`!). Проверяет все три условия: совпадение `$result['actor_id'] === $actorId`, подтверждённое членство (`student === true` или `staff === true && staff_verified === true`) в `$schoolId` И `$permissions['app.ai.lesson.use'] === true && is_string($role) && trim($role) !== ''` (при `role: null` → fail-closed `Deny`!).
     2. Для `beneficiary.type === 'student'` вызывает **`school.enrollment.verify`** (`payload: {school_id, student_ids}` → `data.result.students[].enrolled === true`), доказывая связь `actor -> school -> student` и живое зачисление.
     3. Вызывает **`school.billing_profile.read`** (**НЕ `school.structure.read`!**), читая реальное поле **`billing_classification_status === 'classified'`** (НЕ `classification_status`!), **`billing_profile_revision >= 1`** и явный `billing_mode ∈ {'self_pay', 'ministry_delegated', 'delegated_plus_topup'}` — **НОЛЬ разрешающего fallback на `'self_pay'`**! (Исторические школы со статусом `'pending_classification'` блокируются fail-closed до явной классификации!)
     4. **`verifyMinistryDelegation()`:** если `billing_mode !== 'self_pay'`, вызывает `government.jurisdictions.read` со строгим школьным scope **`scope: ['type' => 'school', 'owner' => 'government', 'id' => $schoolId, 'purpose' => 'jurisdictions.read']`** (1:1 с `ReferenceWireHandlers.php:49`!) по закрытой схеме `contracts/government/http/v1/jurisdictions.read.response.schema.json:19-35`: проверяет непустой **`authority_id`** (совпадающий с ожидаемым министерством/ведомством при наличии) и монотонный **`revision >= 0`** (**БЕЗ** несуществующих `ministry_id`/`active`!).
   - **`home_homework`:** вызывает реальный **`identity.guardianship.read`** (`payload: {parent_id?, student_ids}` → `data.result.links[{parent_id, student_id}]`), доказывая подтверждённую связь конкретного родителя-плательщика и ученика-бенефициара!
   - **`tutor_workspace`:** вызывает реальный **`identity.principal.resolve`** (`payload: {account_ids: [actorId]}` → `data.result.accounts[]`), требуя **`exists === true && status === 'active' && writable === true && age.minor === false`**, плюс активный верифицированный профиль репетитора в `mkt_author_profiles`!
   - Любой неизвестный `serviceContext` или неполное доказательство → fail-closed `EvidenceOutcome::Deny` / `Unavailable`.
3. **Полная матрица событий отзыва + spend-time freshness check (`Audit B2 #19`):**
   - Немедленный отзыв обеспечивается сочетанием **4 outbox-подписок** + **монотонных ревизий** + **spend-time freshness check `AuthorityHeads` (`max_staleness_seconds <= 60`, fail-closed при остановленном relay!)**:
     1. `gov.school.jurisdiction_changed` (владелец: `government`, монотонный `revision` по школе) → `ApplyAuthorityChange` отзывает делегацию старого министерства (тест out-of-order `rev 5 → rev 4`).
     2. `school.billing_profile.changed` (владелец: `school`, монотонный `billing_profile_revision >= 1`) → переключает `billing_mode` / `ownership_kind`.
     3. **`contingent.school_enrollment.closed`** (владелец: `school`, существующий канонический контракт `contracts/school/events/contingent.school_enrollment.closed/v1.schema.json`, payload `{student_id, enrollment_id, left_at, exit_basis}` — **НЕ вымышленный `school.enrollment.ended`!**) → немедленно отзывает школьную делегацию ученика (`school_lesson`); в тесте с остановленным outbox relay `EdufyAuthorityVerifier` всё равно отклоняет `reserve_v2`/`authorize_dispatch` через spend-time проверку `school.enrollment.verify` + `AuthorityHeads` freshness!
     4. `identity.guardianship.revoked` (владелец: `identity`, монотонный `link_revision`) → немедленно отзывает семейную делегацию `Parent -> Child` (`home_homework`).
4. **Стабильный маппинг бизнес-ссылок в UUID Tariffler (`Audit B #27; B2 #20, #26`):**
   - Хост `Billing` ведёт `bil_tariffler_pool_refs (space_id UUID, business_ref UNIQUE, pool_uuid UUID NOT NULL)` (с каноническим UUID `space_id = '01920000-0000-7000-8000-000000000001'`), а квитанции исполнения строк Commerz хранятся в единой таблице **`mkt_order_line_fulfillments`** (`effect_key = 'cmz:order:{order_id}:line:{line_id}:fulfill'`, см. Spec 08).
5. **Защита PII (`S23`):** `ExplainAccess` для `ministry_official` возвращает агрегированные суммы и сублимиты по школам без `student_id`, ФИО и текстов запросов.

---

## 3. Split-Phase `prepare()`/`executePrepared()`, `ControLLM` в `AiCore`, N-1 Wire v2 и защита replay (`Audit B2 #1, #2, #6, #21, #24, #41`)

### 3.1 Split-Phase `CommerceWireReserveHandler` поверх lifecycle-хуков `WireKernel` (`UsageStore::outsideTransaction()` fix, `Audit B2 #1; Audit B3 #3; Audit B4 #4; Audit A5 #1, #20; Audit B5 #5`)
Публичные use cases `Tariffler` (`ReserveUsage`, `DispatchReservation`, `SettleUsage`, `CorrectUsage`) вызывают `UsageStore::outsideTransaction()` и сами запускают `AuthorityVerifier`. Поэтому прямой вызов их стандартного `handle()`/`reserve()`/`settle()`/`record()`/`correct()` внутри транзакции `PostgresIdempotencyRegistry::runCommand()` бросает `Usage commands require an independent commit`, а вложенный вызов `registry->runCommand()` внутри уже запущенного `WireKernel` отклоняется `PostgresIdempotencyRegistry.php:36`!
**Канонический split-phase протокол (`P4.2 PR-7` upstream SPI для ВСЕХ 4 квотных команд + `CommerceWireReserveHandler` на реальных хуках `WireKernel` / `HandlerRegistry::bind(...)`, `Audit B4 #4; A5 #1, #20; B5 #5`):**
- **Все 4 пары prepared-методов Tariffler (`P4.2 PR-7`):**
  1. `ReserveUsage::prepareReserve(CommandIdentity $identity, AccessQuery $query, string $meter, string $maximum): PreparedReserveCommand` (Tx0) → `executePreparedReserve(PostgresConnection $db, PreparedReserveCommand $prepared): ReservationReceipt` (внутри Wire TX — возвращает реальный `Tariffler\Quotas\Data\ReservationReceipt`, НИКОГДА голый `CommandReceipt`!);
  2. `DispatchReservation::prepareDispatch(...)` (Tx0) → `executePreparedDispatch(PostgresConnection $db, ...): ReservationReceipt`;
  3. `SettleUsage::prepareSettle(CommandIdentity, AccessQuery, string $reservation, UsageFact): PreparedSettleCommand` → `executePreparedSettle(PostgresConnection $db, ...): AllocationResult` **И** `SettleUsage::prepareRecord(CommandIdentity, AccessQuery, PreapprovedBasis, UsageFact): PreparedRecordCommand` → `executePreparedRecord(PostgresConnection $db, ...): AllocationResult` (используется в `commerce.reservations.record_overdraft_v2`!);
  4. **`CorrectUsage::prepareCorrection(CommandIdentity $identity, AccessQuery $query, UsageFact $replacement, Ref $reason): PreparedCorrectionCommand`** (выполняет `authorizeRevision()` в Tx0!) → **`executePreparedCorrection(PostgresConnection $db, PreparedCorrectionCommand $prepared): AllocationResult`** (выполняет `lockFact` + `correctLocked()` внутри единственной TX `WireKernel` БЕЗ `outsideTransaction()`, используется в `commerce.reservations.refund_v2`!).
1. **Фаза 0 — `CommerceWireReserveHandler::prepare(OperationRequest $request, string $hash, string $binding): void` (`WireKernel::handle()` L84, `transactionLevel() === 0`, ДО `registry->runCommand()`):**
   - При наличии сохранённого результата (`$registry->find(...) !== null`) пропускает внешнее I/O (сохраняя быстрый replay-путь `WireKernel::dispatch()`!).
   - Валидирует Ed25519-подпись `RateCardSnapshot` (§3.3), входные границы и каноническую строку `$maximum` через `Tariffler\Quotas\Funding\MinorUnits::validate()`.
   - Вызывает **`$reservePort->prepareReserve(CommandIdentity $identity, AccessQuery $query, string $meter, string $maximum): PreparedReserveCommand`** — исполняет `EdufyAuthorityVerifier::verify(...)` строго при `transactionLevel() === 0` (P-3 соблюдён!), замораживает полные входы `(identity, query, meter, maximum)` + `AuthorityProof` и кэширует `PreparedReservePlan` в **`WeakMap<OperationRequest, PreparedReservePlan>`**!
2. **Фаза 1 — `CommerceWireReserveHandler::handle(OperationRequest $request): HandlerResult` (внутри ЕДИНСТВЕННОЙ транзакции `WireKernel` `registry->runCommand()`, ZERO nested `runCommand()`!):**
   - В `packages/wire/src/Server/WireKernel.php` (`P6.2`) добавляется явный passthrough `catch (RetryableTransactionException $e) { throw $e; }` **ДО** общего `catch (Throwable)` в `WireKernel::dispatch()` (`WireKernel.php:133`), чтобы ретраибельные PostgreSQL SQLSTATE (`40001` `serialization_failure` / `40P01` `deadlock_detected` / `55P03` `lock_not_available`) не превращались преждевременно в `503 Unavailable` внутри `dispatch()`, а чисто откатывали транзакцию в `PostgresIdempotencyRegistry::runCommand()`.
   - Декоратор `packages/wire/src/Server/RetryableAtomicIdempotencyRegistry.php` (с точной 0-аргументной сигнатурой callback `AtomicIdempotencyRegistry::runCommand(string $caller, string $operationId, callable $operation): WireResponse`) оборачивает `PostgresIdempotencyRegistry` **на границе `WireKernel`** циклом до 3 попыток с jittered backoff, перехватывая **КАК `RetryableTransactionException`, ТАК И сырые `\PDOException` / Laravel `QueryException` с SQLSTATE из `['40001', '40P01', '55P03']`** — благодаря чему ретраятся даже дедлоки, возникшие ДО входа в handler (на `pg_advisory_xact_lock` в `PostgresIdempotencyRegistry.php:46` или на `COMMIT`!, `Audit B5 #5`), **сохраняя штатный путь `StoredOutcome` replay** и переиспользуя замороженный план из `WeakMap` (без повторных внешних Wire-запросов при retry!); при исчерпании попыток `RetryableTransactionException` перехватывается внешним `catch (Throwable)` в `WireKernel::handle()` (L93) и безопасно отдаёт `503 Unavailable` с `outcome: unknown`!
   - Внутри единой транзакции `runCommand()` обработчик `CommerceWireReserveHandler::handle()` извлекает `PreparedReservePlan` из `WeakMap` и вызывает **`$reservePort->executePreparedReserve(PostgresConnection $db, PreparedReserveCommand $prepared): ReservationReceipt`**, передавая реальный `Tariffler\Quotas\Data\ReservationReceipt` в `$toHandlerResult`, переводя `QueryException`/`\PDOException` (`40001|40P01|55P03`) в `RetryableTransactionException`, и:
     - исполняется через `CommandJournal::runInTransaction()` **БЕЗ** вызова `UsageStore::outsideTransaction()` и **БЕЗ** вложенного `runCommand()`;
     - захватывает физические блокировки строго в глобальном порядке D6 (§1.3);
     - **повторно проверяет замороженные полномочия против `AuthorityHeads::check()` под блокировкой**;
     - атомарно фиксирует `bil_wire_commands` + `bil_reservation_routing` + состояние резервации Tariffler в одном commit!

### 3.2 Подключение `ControLLM` и реальных драйверов в `apps/ai` (`Audit B #31`)
- В `apps/ai/composer.json` и `modules/ai/AiCore/composer.json` добавляются `axiomasoft/controllm-contracts` и `axiomasoft/controllm`. Миграция `cllm_*` (`NUMERIC(30,8)` для сумм, `NUMERIC(38,0)` для minor credits) запускается в схеме `ai` под `OwnerAdmission::require('ai.migrations.execute')` (`AiCore.owns_prefixes` дополняется `'cllm_'`).
- Замена заглушек: `UnavailableMultiDeploymentRouting` → `ControLlmMultiDeploymentRouter`, `UnavailableProviderMonetaryCost` → `ControLlmMonetaryCostReader`.
- **Обе реальные точки выбора драйверов в `AiCore`:**
  1. **`LlmDriverManager`** (`modules/ai/AiCore/src/Infrastructure/Llm/LlmDriverManager.php`): ветки `'openai'`, `'gemini'`, `'anthropic'`, `'agenthub'` + принудительный `FakeProviderGuard::assertAllowed('fake_llm')` на `'fake'` (`S20`).
  2. **`VoiceDriverManager`** (`modules/ai/AiCore/src/Infrastructure/Voice/VoiceDriverManager.php`): голосовой адаптер **`'loqum'`** (`LoqumVoiceSessionDriver` + нормализатор `audio_input_ms`/`audio_output_ms` с `ceilMs()`, без `bcmul(..., 0)`!) + `InteractiveConsentGate::assertVoiceProcessing()` + `FakeProviderGuard::assertAllowed('fake_voice')`.

### 3.3 Строго N-1 совместимый Wire-контракт: нетронутый v1 + выделенный v2 (`Audit B2 #2, #6, #21, #24, #41`)
Эталон: [examples/contracts/commerce_reservations_v2.json](../examples/contracts/commerce_reservations_v2.json) и [examples/contracts/commerce_admin_and_entitlements_operations.json](../examples/contracts/commerce_admin_and_entitlements_operations.json).
1. **Нулевые поломки N-1 (`Audit B2 #6`):**
   - Существующие v1-операции **`commerce.reservations.{reserve,capture,release,renew,status}`** и их закрытые схемы (`additionalProperties: false` в `result`) остаются **100% НЕИЗМЕННЫМИ**! Немодифицированные v1-клиенты (`AiCore` v1, `ContentStudio`) и `tools/bin/contracts compat` (`superset(new, old)`) гарантированно проходят с `breaking = 0`!
   - Для нового протокола `ControLLM` + `Tariffler` вводятся **9 выделенных v2-операций** с полным набором закрытых request + response схем (`Audit A4 #1, #4; Audit A5 #1, #2, #21`):
     - **`commerce.reservations.budget_preview`** (`POST /internal/v1/reservations/budget-preview`, query)
     - **`commerce.reservations.reserve_v2`** (`POST /internal/v1/reservations/reserve-v2`, command; опциональный `external_reserve_key` сохраняется в `bil_reservation_routing` с fallback на `operation_id`)
     - **`commerce.reservations.authorize_dispatch`** (`POST /internal/v1/reservations/authorize-dispatch`, command)
     - **`commerce.reservations.capture_v2`** (`POST /internal/v1/reservations/capture-v2`, command, 30d idempotency; `oneOf` по `settlement_mode`: **`"confirmed"`** [требует `provider_receipt_proof` + `confirmed_breakdown`, поддерживает `overdraft_follows: bool` и `external_capture_key`: при `overdraft_follows: false` возвращает `state: "settled"`, при `overdraft_follows: true` и `actual_credits_minor === reserved_credits_minor` списывает зарезервированную часть и возвращает **`state: "captured_for_overdraft"`** под следующий независимый эффект `record_overdraft_v2`!] И **`"conservative"`** [при `unknown_outcome` / `timeout_conservative_capture` — БЕЗ `provider_receipt_proof`/`confirmed_breakdown`, требует `conservative_reason`, `overdraft_allowed: false` и `actual_credits_minor === reserved_credits_minor`, возвращает **`state: "settled_conservative"`**, `fact_id`, `usage_revision: 1`, `usage_revision_digest`!])
     - **`commerce.reservations.record_overdraft_v2`** (`POST /internal/v1/reservations/record-overdraft-v2`, command, 30d idempotency, owner `commerce`, consumer `ai` — **9-я операция v2**, `Audit A5 #2`! Принимает `reservation_id`, `overdraft_key`, `state_version`, `fence`, `attempt`, `overdraft_credits_minor` [`actual - reserved`], `actual_total_credits_minor`, `provider_receipt_proof`, `confirmed_breakdown`, `reason`; исполняется атомарно поверх split-phase **`Tariffler\Quotas\Usage\SettleUsage::prepareRecord()` (Tx0) + `SettleUsage::executePreparedRecord()` (внутри Wire TX)** и возвращает `state: "reconciled_overdraft"`, `overdraft_credits_minor`, `actual_total_credits_minor`, `settled_credits_minor`, `allocation_id`, `overdraft_fact_id`, `usage_revision`, `usage_revision_digest`, `effect_key`, `replayed`!)
     - **`commerce.reservations.refund_v2`** (`POST /internal/v1/reservations/refund-v2`, command, 30d idempotency, owner `commerce`, consumer `ai` — `Audit A4 #1; Audit A5 #1`! Принимает `reservation_id`, `refund_key`, `fact_id`, `predecessor_revision >= 1`, `predecessor_digest`, `final_actual_credits_minor`, `refund_credits_minor`, `provider_receipt_proof`, `confirmed_breakdown`, `reason`; исполняется атомарно поверх split-phase **`Tariffler\Quotas\Usage\CorrectUsage::prepareCorrection()` (Tx0) + `CorrectUsage::executePreparedCorrection()` (внутри Wire TX, БЕЗ `outsideTransaction()`)** с `UsageFact(revision: predecessor_revision + 1, factId: $factId, quantity: $finalActualCreditsMinor, predecessorDigest: $predecessorDigest, final: true)`, возвращая `40` кредитов в кейсе `100 → 60` обратно в исходный funding pool/grant плательщика и возвращая `state: "settled"`, `refunded_credits_minor`, `settled_credits_minor`, `usage_revision`, `usage_revision_digest`, `effect_key`, `replayed`!)
     - **`commerce.reservations.release_v2`** (`POST /internal/v1/reservations/release-v2`, command)
     - **`commerce.reservations.renew_v2`** (`POST /internal/v1/reservations/renew-v2`, command)
     - **`commerce.reservations.status_v2`** (`POST /internal/v1/reservations/status-v2`, query; `payload` принимает `oneOf` из **5 взаимоисключающих ключей**: **`{reservation_id}`** | **`{external_reserve_key}`** | **`{external_capture_key}`** | **`{external_overdraft_key}`** | **`{external_refund_key}`** и возвращает поэффектную карту `effects.{reserve_effect,capture_effect,overdraft_effect,refund_effect}`, позволяя recovery повторять строго недостающий эффект!, `Audit A4 #4; Audit A5 #2`)
   - Числовые суммы кредитов v2 передаются как канонические `numeric-string` строго по regex `Tariffler\Quotas\Funding\MinorUnits`: **`^(?:0|[1-9][0-9]{0,37})$`** (запрещая ведущие нули вроде `"060"` на wire-границе и сохраняя точность `numeric(38,0)` без приведения к PHP `int`, `S8; Audit A5 #21`).
   - Все примеры в `commerce_reservations_v2.json` (включая все 3 режима `capture_v2`, `record_overdraft_v2`, `refund_v2` `100 → 60` и все 5 ключей `status_v2`) содержат валидные hex UUID и реальный криптографически проверяемый Ed25519-вектор + открытый тестовый ключ (`B2 #24; A4 #1, #4; A5 #1, #2, #21`).
2. **Единая таблица маршрутизации `bil_reservation_routing` + backfill N-1 (`Audit B2 #21; A5 #2`):**
   - Единственная таблица во всех документах и миграциях: **`bil_reservation_routing`** с колонкой **`financial_owner`** (`'legacy' | 'tariffler'`), а также `canonical_version` (`'v1' | 'v2'`), `caller_service`, `canonical_request_hash` (покрывает все v2-поля включая `beneficiary_ref`, `service_context`, `rate_card_digest`, `upper_bounds`), индексированные ключи эффектов (`external_reserve_key`, `external_capture_key`, `external_overdraft_key`, `external_refund_key`), `actor_ref`, `beneficiary_ref`, `service_context`, `feature_key`, `rate_card_digest`, `dispatch_fence`, `state_version`, `attempt`.
   - **Идемпотентный backfill при деплое:** миграция/backfill заполняет строки `bil_reservation_routing (financial_owner = 'legacy', canonical_version = 'v1')` для всех уже открытых до деплоя N-1 `bil_reservations` (плюс проверка caller/account), чтобы резервация, открытая на N-1, безопасно завершалась `capture`/`release` на релизе N!
3. **`budget_preview` и единая сигнатура `OutputClampingCalculator::clamp()` (`Audit A2 #6`):**
   - До `reserve_v2` `ExecuteRunExecution` вызывает `commerce.reservations.budget_preview`, получая `max_allowed_credits_minor`, `hard_stop`, `overage_ux_mode` и `allowed_models`.
   - Единая сигнатура: **`OutputClampingCalculator::clamp(RateCardSnapshot $card, CreditPolicy $policy, UpperBoundRequest $request, string $availableCreditsMinor): ClampingPlan`** (`ClampingPlan(admitted, maxOutputTokens, maxReasoningTokens, estimatedCreditsMinor, reason)`). Проверяет доказанную верхнюю границу КАЖДОЙ оплачиваемой модальности (под обоими — ценой провайдера И активным `CreditPolicy`), применяет совместный лимит `targetVisible + targetReasoning <= providerCombinedOutputCap` при `thinkingIncludedInOutput === true`, и отказывает fail-closed (`UnprovableUpperBoundException`) при недоказуемой границе.
4. **Двухэтапная авторизация `authorize_dispatch` и ЗАЩИТА ОТ REPLAY (`Audit B2 #2`):**
   - **КРИТИЧЕСКИЙ ИНВАРИАНТ `WireKernel`:** при повторной доставке команды с тем же `operation_id` `WireKernel` (`WireKernel.php:112-121`) возвращает сохранённое тело первого успешного ответа (`dispatch_authorized: true`) с HTTP-заголовком **`Edufy-Idempotent-Replay: true`** (`WireResult::$replayed === true`), НЕ вызывая Tariffler повторно!
   - Поэтому **ЗАПРЕЩЕНО** полагаться на то, что повтор `authorize_dispatch` вернёт `dispatch_authorized === false`!
   - **Обязательный двухбарьерный протокол в `AiCore` перед любым платным egress:**
     1. Вызвать `commerce.reservations.authorize_dispatch(reservation_id, state_version, fence, attempt)`.
     2. Проверить **`if ($result->replayed === true)`**: **НИКОГДА не отправлять внешний LLM/Voice-вызов!** Немедленно перевести попытку в `reconciliation` / `lookup` (запрос реального результата провайдера или `status_v2`), так как первый воркер мог уже совершить egress и потерять ответ.
     3. Только при `$result->ok() && $result->replayed === false && $result->data['result']['dispatch_authorized'] === true` выполнить **локальный атомарный one-shot CAS-переход** в `cllm_metering_records` (`reserved → dispatching` с фиксацией `attempt`, `fence`, `external_dispatch_key`) — если CAS затронул `0` строк (конкурентный воркер), egress отменяется!
     4. Обязательный тест через **настоящий `WireKernel`** с потерей первого HTTP-ответа и двумя конкурирующими воркерами!
5. **Доверенный издатель `RateCardSnapshot` (СТРОГО Ed25519 ONLY!) и единая схема балансов двух кошельков (`Audit B2 #24, #41; B3 #13`):**
   - Алгоритм подписи `RateCardSnapshot` заморожен во всём стеке **СТРОГО на Ed25519 ONLY** (`Ed25519SnapshotSigner` / `Ed25519SnapshotVerifier` — **НОЛЬ HMAC**!).
   - Канонический signing transcript (UTF-8 байты для `sodium_crypto_sign_detached()` / `sodium_crypto_sign_verify_detached()`):
     `controllm.rate_card_snapshot.v1\n{issuer_id}\n{issuer_key_id}\n{issued_at}\n{valid_until}\n{snapshot_sha256}\n{canonical_snapshot_json}`
   - В `commerce.reservations.reserve_v2` передаётся закрытый объект `rate_card_snapshot_signed` (`{issuer_id, issuer_key_id, issued_at, valid_until, snapshot_sha256, canonical_snapshot_json, signature_base64}`): `Commerce` проверяет `snapshot_sha256 === hash('sha256', $canonicalSnapshotJson)`, Ed25519-подпись `signature_base64` по открытому ключу `issuer_key_id` из `FileSecrets`, соответствие декодированного `canonical_snapshot_json` схеме `controllm_rate_card.v1.schema.json` (целочисленная `version`, `issuer_key_id`, `entry`, `credit_policy`, `bound_evidence`), `credit_policy_digest`, `valid_from <= now <= valid_until` и `allowed_models`!
   - Единый объект баланса кошелька в `commerce.entitlements.check_many` (`P6.1`, `P9.2`, `commerce_admin_and_entitlements_operations.json`):
     - `unit: "credit"`, `scale: 4`,
     - `available_credits_minor` (`numeric-string`, доступный нерезервированный остаток = `included_remaining_minor + topup_remaining_minor`),
     - `reserved_credits_minor` (`numeric-string`, сумма активных удержаний в состояниях `held|dispatching|pending_reconciliation`),
     - `included_remaining_minor` (`numeric-string`),
     - `topup_remaining_minor` (`numeric-string`),
     - `overage_ux_mode` (`hard_stop` | `prompt_topup` | `postpaid` | `request_ministry_quota`).

---

## 4. Overage Relay (`SourceWindowClose` → `Billium`), алерты v2 и обратимый 8-волновой cutover (`Audit B2 #22, #23`)

### 4.1 Единый подписанный протокол закрытия окна `ai.usage.window_closed` v1 (`Audit B2 #22`)
Пустая выборка фактов при задержке сети не доказывает нулевую активность. Во всех спецификациях и карточках (`Spec 07`, `P6.4`) действует **ЕДИНАЯ схема `contracts/ai/events/ai.usage.window_closed/v1.schema.json`**:
- Поля payload:
  - `window_id` (строковый ID окна),
  - `source_generation` (`int >= 1`),
  - `producer_seq_watermark` (`int >= 0`, последний выданный порядковый номер факта в окне; `0` для пустого окна),
  - `facts_count` (`int >= 0`),
  - `facts_merkle_digest` (обязателен при `facts_count > 0`, `null` при `facts_count === 0`),
  - `empty_window_proof_digest` (обязателен при `facts_count === 0`, `null` при `facts_count > 0`),
  - `signature` (**СТРОГО Ed25519 ONLY** — detached-подпись `sodium_crypto_sign_detached()` поверх канонического JSON закрытия окна; **HMAC запрещён**, `Audit B3 #32`),
  - `key_id` (идентификатор Ed25519-ключа издателя `AiCore`; событие `ai.usage.window_closed` обязательно объявлено в `apps/ai/service.json` `provides.events`!),
  - `closed_at` (ISO-8601 UTC).
- **Правила верификации в `Billing` (`SourceWindowCloseConsumer` → `RecordSourceInput` → `SealWindow`):**
  1. Проверка подписи по доверенному `key_id` (поддельное или неподписанное закрытие отклоняется).
  2. Если `ai.usage.window_closed` пришло **раньше** последнего факта (`received_facts_count < facts_count` или `max_received_seq < producer_seq_watermark`), закрытие сохраняется в состоянии `awaiting_facts` и `SealWindow` ждёт прибытия недостающих фактов и совпадения `facts_merkle_digest`!
  3. Для пустого окна (`facts_count === 0`) проверяется валидность `empty_window_proof_digest` и `producer_seq_watermark === 0`.
  4. Повторная доставка `ai.usage.window_closed` по тому же `(window_id, source_generation)` с тем же дайджестом строго идемпотентна; с конфликтующим дайджестом → quarantine/error!
  5. `SealWindow` выпускает неизменяемый `tariffler.window-manifest.v1` → `BillableRelay` передаёт `UsageFactV2(unit='credit')` + `SourceCompleteness` в `Billium::Usage` → `Rating` → `Ledger` → `Documents` с уникальным ключом `(seller_ref, billing_account_ref, window_id, source_generation)`.

### 4.2 События `billing.balance.low` v2 / `billing.burn.threshold` v2 и единый словарь `overage_ux_mode` (`Audit B #34`)
Так как v1-схемы `billing.balance.low` и `billing.burn.threshold` имеют `additionalProperties: false`:
- Вводятся **версионированные схемы `v2`** (`contracts/commerce/events/billing.balance.low/v2.schema.json` и `billing.burn.threshold/v2.schema.json`), сохраняя `v1` без поломок!
- Во ВСЕХ контрактах закреплён **единый enum `overage_ux_mode`**: `hard_stop` | `prompt_topup` | `postpaid` | `request_ministry_quota`.
- Потребители событий — только реально существующие сервисы из 14 (`notifications`, `school` — модуль `Analytics` внутри `apps/school`; несуществующий сервис `analytics` исключён).

### 4.3 Безопасный 8-волновой cutover с `bil_credit_accounts` и полный ledger rollback (`Audit B #32; B2 #23`)
- **Дефолт в `apps/commerce/config/tariffler.php`:** `cutover.default_mode = 'legacy'` (НИКОГДА `'tariffler'`!).
- **Единица маршрутизации:** канонический `bil_credit_accounts.id` (все 4 сегмента: `school`, `family`/`parent`, `tutor`, `ministry`).
- **Атомарный перенос баланса (`migrate`):**
  1. `SELECT ... FROM bil_credit_accounts WHERE id = ? FOR UPDATE` блокирует канонический счёт от гонки с новым `reserve`.
  2. Проверяется отсутствие активных И истёкших неразрешённых удержаний: `bil_reservations WHERE account_ref = ? AND state IN ('reserved', 'expired')` должен дать `0`.
  3. Точная конвертация `decimal(14,4)` → minor units: `bcmul((string) $account->balance, '10000', 0)` (без `float` и `(int)`!).
  4. Выдаётся несгораемый грант `GrantLedger::issueGrant(..., priority: 100, expiresAt: null)` с сохранением `grant_uuid` в `trf_cutover_journal` и корректирующей проводкой в `bil_credit_entries` (соблюдение `Inv50`).
  5. Уже начатые in-flight резервации завершаются своим зафиксированным `financial_owner` из `bil_reservation_routing`.
- **Полный атомарный откат (`rollback`, `Audit B2 #23; B3 #12`):**
  1. В одной транзакции (в порядке D6) фиксируется отметка снимка `$cutbackSnapshotAt`, атомарно блокируются канонический счёт `bil_credit_accounts` **И** все участвующие пулы `trf_pools`/`trf_pool_balances` + гранты `trf_grants` аккаунта; проверяется `0` открытых резерваций Tariffler (`held|dispatching|pending_reconciliation`).
  2. Вычисляется **полная сверка всего ledger Tariffler (`trf_movements`) ДО собственных void-записей отката** (в BCMath minor units, `Audit B3 #12; Audit B4 #9`):
     `transferable_legacy_balance = initial_migrated + purchases_granted - settled_debits - expired_grants (kind='grant_expire') - voided_grants_before_cutback (kind='grant_void' WHERE NOT (source_ref->>'namespace' = 'edufy' AND source_ref->>'type' = 'cutback') AND posted_at < $cutbackSnapshotAt) + credit_refunds + transfers_in - transfers_out`
     (реальные колонки `trf_movements`: `posted_at timestamptz` и `source_ref jsonb` из `Ref('edufy', 'cutback', $rollbackReceiptId)` — НЕ `created_at` и НЕ текстовое сравнение `'edufy:cutback'`! Купленный и полностью возвращённый деньгами пакет, закрытый через `grant_void`, вносит в переносимый баланс ровно **`0`**! Результат строго сверяется с суммой фактических активных остатков переносимых грантов; расхождение → немедленный fail-closed abort!).
  3. **Атомарно замораживаются/аннулируются переносимые гранты Tariffler** (`voidGrant` с `source = new Ref('edufy', 'cutback', $rollbackReceiptId)` → `source_ref->>'namespace' = 'edufy' AND source_ref->>'type' = 'cutback'` и one-shot receipt), гарантируя физическую невозможность конкурентного списания в Tariffler!
  4. Переводится точный остаток `bcdiv($transferableLegacyBalance, '10000', 4)` обратно в `bil_credit_accounts` и переключается `writer_owner` в `'legacy'` с сохранением одноразовой квитанции отката (`rollback_receipt_id UNIQUE`)!
