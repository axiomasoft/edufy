# Спецификация 06 — Интеграция `Billium` (`standalone-billium`) в `commerce/Billing`

Эта спецификация задаёт точное подключение `axiomasoft/billium-contracts` и `axiomasoft/billium-core` (ревизия спецификации `2027-01`, включая upstream-поддержку не-`public` схемы из `P4.3 PR-0`) в сервис `apps/commerce` (`modules/commerce/Billing`, схема PostgreSQL `commerce`).

---

## 1. Композиция, закрытая схема конфигурации, owner-схема БД и права (`Audit B #1–#4, #59; A2 #1; B2 #8–#11, #48`)

### 1.1 Строгое разделение `config/billium.php` и `config/edufy-billing-host.php`
`Billium\Core\Configuration\BilliumOptions::fromArray()` использует **закрытую схему** (`rejectUnknownKeys` на каждом уровне вложенности):
1. **`apps/commerce/config/billium.php`** (эталон: [examples/config/billium.edufy.php](../examples/config/billium.edufy.php)) содержит **ТОЛЬКО** допустимые `BilliumOptions::TOP_KEYS`:
   - 17 штатных ключей (`connection`, `installation_ref`, `runner`, `financial_session`, `idempotency`, `outbox`, `feed`, `inbox`, `runtime_role`, `ledger`, `modules`, `usage`, `rating`, `schedule`, `documents`, `collection`, `execution`) + 1 ключ `schema => 'commerce'`, добавляемый в `P4.3 PR-0`.
   - **Единые канонические Laravel-подключения (`B2 #8`):** `connection => 'commerce'` (роль `commerce_runtime`) и `outbox.maintenance_connection => 'commerce_maintenance'` (роль `commerce_maintenance`). Оба подключения явно регистрируются в `apps/commerce/config/database.php` с раздельными учётными данными и проверяются при production boot!
   - Композиция указывается строго внутри `modules.composition => 'standalone-billium'` (НИКОГДА на корневом уровне!).
   - В `modules.enabled` перечислены все 8 модулей: `['platform', 'ledger', 'usage', 'rating', 'schedule', 'documents', 'execution', 'collection']`; в каждом из 5 опциональных разделов (`usage`, `rating`, `schedule`, `documents`, `collection`) выставлено `['enabled' => true]`.
   - `execution` содержит только 3 валидных ключа: `release_evidence_ref`, `retention_policy_ref`, `outgoing_enabled`.
   - **Первый гейт `P5.1`:** загрузка реального production `BilliumCoreServiceProvider` с `apps/commerce/config/billium.php` и успешный `BilliumOptions::fromArray(config('billium'))` без неизвестных ключей.
2. **`apps/commerce/config/edufy-billing-host.php`** (эталон: [examples/config/edufy-billing-host.php](../examples/config/edufy-billing-host.php), `B2 #48`) содержит все настройки хоста Edufy:
   - `environment`: строго `'test'` или `'live'` (`APP_ENV === 'production' ? 'live' : 'test'`; значение `'sandbox'` **запрещено** — БД Billium проверяет `CHECK (environment IN ('test','live'))`!).
   - `default_seller_ref => 'seller:edufy_platform'`, **`expected_spec_revision => '2027-01'`**.
   - Конфигурация независимого источника claims **`financial_session_authority`** (§2.2) и матрица RLS **`rls`** (§2.3).
   - Датированная налоговая политика РФ `tax` (§3.1) и сроки хранения по 402-ФЗ ст. 29 (§3.3).
   - Карта привязок SPI-классов (`bindings`) строго синхронизирована 1:1 с multi-namespace классами в `examples/php/billium_host_adapters.php` и **разделена по этапам поставки (`Audit B3 #29`)**:
     - `P5.1`: `Billing\Infrastructure\Billium\Runtime\{EdufyCallerContext, EdufyFinancialSessionAdmission, FinancialSessionAuthorityClient, EdufyFinancialAuthorityEvidence, EdufyBilliumEventPublisher}` (именно и только эти 5 SPI проверяются container-resolution гейтом в `P5.1` вместе с подключениями `commerce` и `commerce_maintenance`!);
     - `P5.2`: `Billing\Infrastructure\Billium\Tax\{EdufyRatingTaxSnapshotAdapter, EdufyDocumentTaxSnapshotAdapter}` и `Billing\Infrastructure\Billium\Documents\{EdufyDocumentRenderer, VaulterDocumentStorage, EdufyEdoDocumentDelivery}`;
     - `P5.3`: `Billing\Infrastructure\Billium\Payments\{YooKassaPaymentDriver, BankTransferPaymentDriver, YooKassaAbsenceVerifier}` и `Billing\Infrastructure\Billium\Fiscal\AtolFiscalDriver`;
     - `P5.4`: `Billing\Infrastructure\Billium\Cutover\{BilliumQualifiedMoneyAdapter, CreditUnitCapabilityCheck}`.
     Ни один SPI-класс не передаётся в `config/billium.php`.
3. **Почему `standalone-billium`:** активны все 8 модулей (`platform`..`collection`), HTTP `billium-server` отключён (все вызовы идут через внутренний `WireKernel` и `apps/admin` BFF), а `Commerz` работает клиентом `Billium::Execution` через `Billing\Contracts\Payments\BillingPaymentPort` — **единый** платёжный и фискальный контур 54-ФЗ для всего Edufy.

### 1.2 Схема `commerce`, `PR-0` (`LockSet` + `OnlineDdl`), общая декларация ACL в `tools/bin/db` (`Audit A2 #1; B2 #10`)
По аудиту в upstream Billium 143+ файла (29 миграций, runtime-запросы, `RuntimeGrants::OBJECT`, а также **`Billium\Core\Internal\Runner\LockSet.php:133,137`** [`public."..."`] и **`Billium\Core\Database\OnlineDdl.php:48,60,indexStatus()`** [`DROP INDEX CONCURRENTLY IF EXISTS public.…` и `nspname = 'public'`]) содержат жёсткую схему `public`.
- **Обязательное предусловие (`P4.3 PR-0`):** upstream-поддержка валидированной схемы `billium.schema` во всех 29 миграциях, runtime SQL, `LockSet`, `OnlineDdl`, `RuntimeGrants::OBJECT` и проверках установки. Гейт `P5.1` обязан подтвердить **ноль объектов `billium_*` в схеме `public`**, живую работу `LockSet` и восстановление невалидного concurrent index в схеме `commerce`!
- **Единственное каноническое имя миграции-обёртки (`Audit B #59`):**
  - `modules/commerce/Billing/database/migrations/2026_12_01_000100_install_billium_schema.php` (использовать **это и только это** имя во всех спецификациях, карточках и манифестах!).
  - При `packman.schema.auto_load_migrations = false` миграция проверяет `Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute')` и исполняет схемы `BilliumSchemaSetProvider` + `ExecutionSchemaSetProvider` в схеме `commerce`.
- **Единая общая декларация ACL для `grantsOn()` И `matrix()` в `tools/bin/db` (`Audit B2 #10`):**
  - Изменения одного `grantsOn()` недостаточно: проверка `matrix()` (`tools/bin/db:1679`) по умолчанию считает отсутствие полного CRUD (`SELECT,INSERT,UPDATE,DELETE`) на любой таблице своей схемы, кроме `migrations`, ошибкой, тогда как `RuntimeGrants` полностью отзывает доступ `commerce_runtime` к `billium_feed_bootstrap_pin_auth` и ограничивает таблицы ledger/journal/outbox колоночными правами и `SECURITY DEFINER`-процедурами!
  - В `tools/bin/db` вводится **единая общая декларация точных Billium ACL** (`billiumAclDeclarations()`), которую читают **ОБЕ функции — `grantsOn()` (для выдачи/отзыва) И `matrix()` (для верификации C7)**:
    - покрывает полный `REVOKE ALL` на `commerce.billium_feed_bootstrap_pin_auth` для `commerce_runtime`;
    - покрывает точечные табличные, колоночные (`GRANT SELECT/INSERT/UPDATE(cols)`) и процедурные (`EXECUTE` на `SECURITY DEFINER`) привилегии из `RuntimeGrants` / `LedgerPrivileges`;
    - оставляет `commerce_maintenance` права на maintenance/pruning;
    - сохраняет ровно **51 роль** в `tools/bin/db roles`, не затрагивая `identity_k1` (K1) и `files_k2` (K2).
  - **Обязательный тест:** прогнать `php tools/bin/db grants commerce` **дважды подряд**, затем проверить `php tools/bin/db matrix` (0 промахов) и под реальным соединением `commerce_runtime` доказать, что прямой `SELECT/INSERT/UPDATE/DELETE` на `commerce.billium_feed_bootstrap_pin_auth` и прямой `UPDATE`/`DELETE` на `commerce.billium_ledger_*` / `commerce.billium_document_legal` отвергаются PostgreSQL (`permission denied`), тогда как легитимные `SECURITY DEFINER` процедуры и разрешённые чтения работают!

### 1.3 Единый run-bound предохранитель деструктивного teardown для гейта C10 (`migrate:reset`, `Audit B #4; B2 #11; B3 #7`)
Миграции внутри пакета Billium по умолчанию forward-only (`down()` бросает `LogicException`), тогда как `tools/tests/db-clean-install.sh` C10 требует, чтобы `db maintenance commerce migrate:reset --force --no-interaction` полностью очистил схему `commerce` (0 таблиц, функций, последовательностей, триггеров кроме `migrations`), а повторный `db migrate commerce` воспроизвёл байтово идентичный дайджест схемы.
- В `2026_12_01_000100_install_billium_schema.php::down()` действует **ЕДИНСТВЕННЫЙ унифицированный четырёхфакторный run-bound предохранитель ДО первого DDL** (одного `APP_ENV=testing` и одного regex `^edufy_clean_` НЕДОСТАТОЧНО — чужая БД `edufy_clean_other` не должна допускаться во время запуска `mine`!):
  1. `Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute')`;
  2. `getenv('EDUFY_DB_DISPOSABLE') === '1'`;
  3. `$runId = getenv('TEST_RUN_ID')` непустой, соответствует `^[a-z][a-z0-9_]{0,31}$`, **И** текущее имя БД PostgreSQL (`SELECT current_database()`) **строго равно `'edufy_clean_' . $runId`** (`tools/tests/db-clean-install.sh:15,17`);
  4. Комментарий БД PostgreSQL (`SELECT shobj_description(oid, 'pg_database') FROM pg_database WHERE datname = current_database()`) **строго равен `'edufy-test-run:' . $runId`** (`tools/tests/db-clean-install.sh:36`).
  При нарушении ЛЮБОГО из четырёх условий `down()` немедленно бросает `LogicException('Billium schema teardown is forbidden outside the current run-owned disposable clean-install database')`.
- На подтверждённой одноразовой БД `down()` детерминированно удаляет хост-политики RLS, триггеры, функции/`SECURITY DEFINER` процедуры (`commerce.billium_%`), таблицы (`CASCADE`), последовательности и типы `commerce.billium_*` (не затрагивая `bil_*`, `trf_*`, `cmz_*`, `mkt_*`).
- Все реально установленные объекты `commerce.billium_*` сверяются с `architecture/manifests/data-ownership.json` (таблицы + функции) и `architecture/manifests/modules.json` (`Billing.owns_prefixes` дополняется `'billium_'`) по фактическому `pg_catalog`.

---

## 2. Runtime SPI хоста, `DatabaseOperationRunner`, независимый `FinancialAdmissionToken` и матрица RLS (`Audit B #18, #19; B2 #3, #9`)

Эталонный код: [examples/php/billium_host_adapters.php](../examples/php/billium_host_adapters.php).

### 2.1 `EdufyCallerContext` и обработка всех состояний `TenantRuntime::current()` (`Audit B #18`)
`Billing\Infrastructure\Billium\Runtime\EdufyCallerContext implements Billium\Core\Contracts\Runtime\CallerContext` обязан явно обрабатывать все состояния `Tenant\Data\Context\ContextState` до выбора `sellerRef`:
- **`ContextState::Active` (tenant-контекст школы/министерства):** `sellerRef` разрешается из `TenantKey` (`seller:school:<school_id>` для школьного портала/маркетплейса или `seller:edufy_platform` для платформенного биллинга школы по назначению операции).
- **`ContextState::Central` (платформенный/админский/worker контекст):** допустимо только для явно авторизованных центральных операций (`seller:edufy_platform`, B2G министерства, `BillableRelay`, `CollectionRecoveryWorker`); `sellerRef` передаётся явно через команду, без молчаливого фолбэка на чужую школу.
- **`ContextState::Missing` (контекст не инициализирован):** **жёсткий fail-closed отказ** (`ScopeRequired` / `RuntimeException('Tenant context missing for Billium financial operation')`) — ни одна финансовая операция не выполняется без установленного контекста!

### 2.2 Независимый источник `FinancialAdmissionToken` (`Audit B #18`)
`OwnerAdmission::require(...)` проверяет лишь capability сервиса в манифесте и **недостаточен** для финансового допуска процесса. `Billium\Core\Data\Runtime\FinancialAdmissionToken` требует:
`(installationRef, ownerSessionRef, deploymentGeneration, attachmentGeneration, authorityEpoch, permittedModes, processRef, expiresAt, nonce)`.
- **`Billing\Infrastructure\Billium\Runtime\EdufyFinancialSessionAdmission implements Billium\Core\Contracts\Runtime\FinancialSessionAdmission`:**
  - Запрещено выводить `deploymentGeneration`, `attachmentGeneration`, `authorityEpoch` или подпись токена из таблиц финансовой БД `commerce`!
  - Независимый источник claims (`FinancialSessionAuthorityClient`, секция `edufy-billing-host.financial_session_authority`): подписанный пакет claims из `FileSecrets` / KMS / Platform Control Plane (вне бэкапа БД `commerce`), ротируемый при каждом деплое и отзыве сессии.
  - `permittedModes` ограничены исключительно `FinancialMode::Active` и/или `FinancialMode::Recovery` (`$mode->financial() === true`).
  - Токен имеет короткий TTL (`<= 300s`), уникальный `nonce`, проверяется по HMAC/Ed25519 подписи и отзывается инкрементом `authorityEpoch` или `deploymentGeneration`.
  - **Обязательный негативный тест:** восстановленная резервная копия БД `commerce` (в другом окружении / с устаревшим `deploymentGeneration` или без внешнего signing key) **не может** получить валидный `FinancialAdmissionToken` и физически заблокирована от отправки платежа провайдеру!

### 2.3 Граница транзакции `DatabaseOperationRunner::run()` и матрица хост-политик RLS (`Audit B #19; B2 #3, #9`)
**КРИТИЧЕСКОЕ ПРАВИЛО (`Audit B2 #3`):**
`Billium\Core\Internal\Runner\DatabaseOperationRunner::run()` **ТРЕБУЕТ `$this->connection->transactionLevel() === 0`** (`DatabaseOperationRunner.php:57`) и **УЖЕ САМ вызывает `RlsSessionContext::apply($this->connection, $caller, ...)`** (выставляя transaction-local GUC `billium.installation_ref`, `billium.seller_ref`, `billium.environment`) внутри открытой им root-транзакции (`DatabaseOperationRunner.php:89`)!
- **ЗАПРЕЩЕНО** оборачивать вызов `DatabaseOperationRunner::run()` (или корневых Billium-команд) во внешнюю хостовую SQL-транзакцию `DB::transaction(...)` или хостовый TX-wrapper — это гарантированно бросает `LogicException("OperationRunner is root-only")`!
- **Как исполняются многошаговые потоки (`Obligation → createInvoice → issueInvoice`):**
  1. **Вариант А (атомарно в одном root commit):** использовать поддерживаемый typed participant Billium с активным `Billium\Core\Contracts\Runner\TransactionContext` внутри одного `OperationRunner::run()` (при `transactionLevel() === 0` на входе!).
  2. **Вариант Б (последовательные корневые команды):** выполнять каждый шаг (`createObligation`, `createInvoice`, `issueInvoice`) как отдельную идемпотентную root-команду с детерминированным `commandKey` при `transactionLevel() === 0` — `DatabaseOperationRunner` самостоятельно открывает TX и применяет `RlsSessionContext::apply()` для каждой команды.
- **Только для хостовых read-only запросов (вне `OperationRunner`):** если хостовый read-запрос читает `commerce.billium_*` под `commerce_runtime` напрямую, он выполняется в короткой read-only транзакции с явным вызовом `RlsSessionContext::apply($db, $caller)` внутри `BEGIN` (никогда в autocommit!).
- **Полная 4-групповая матрица хост-политик PostgreSQL RLS по реальному DDL 29 миграций Billium (151 таблица, `Audit B3 #6`):**
  Хост `Billing` включает `ENABLE ROW LEVEL SECURITY` + `FORCE ROW LEVEL SECURITY` (действует на `commerce_runtime`), классифицируя **каждую из 151 таблицы `commerce.billium_*` строго по реальной DDL-интроспекции `information_schema.columns` и `pg_constraint` FK** (КРИТИЧНО: **`billium_document_legal` и ВСЕ 10 `billium_document_*` НЕ имеют колонки `installation_ref`** → строго Группа B!):
  | Группа (кол-во таблиц в DDL) | Точный состав по 29 миграциям Billium | Предикат RLS-политики (fail-closed при пустом GUC!) |
  |---|---|---|
  | **Группа A (`installation_ref` + `seller_ref` + `environment`, 58 таблиц)** | `billium_invoice`, `billium_invoice_line`, `billium_obligation`, `billium_adjustment`, `billium_allocation`, `billium_allocation_receipt`, `billium_credit_note`, `billium_customer_credit`, `billium_payment`, `billium_payment_revision`, `billium_observed_payment*`, `billium_collection_authorization`, `billium_fiscal_*`, root `billium_execution_*`, `billium_import_*`, `billium_settlement_*`, `billium_discrepancy_event`, `billium_ledger_discrepancy`, `billium_feed_command_lease`, `billium_feed_observation_root_scope`, `billium_observation_*` | `installation_ref = NULLIF(current_setting('billium.installation_ref', true), '') AND seller_ref = NULLIF(current_setting('billium.seller_ref', true), '') AND environment = NULLIF(current_setting('billium.environment', true), '')` |
  | **Группа B (`seller_ref` + `environment` ТОЛЬКО — БЕЗ `installation_ref`, 49 таблиц)** | **ВСЕ 10 `billium_document_*`** (включая **`billium_document_legal`**, `billium_document_finalization`, `billium_document_finalization_event`, `billium_document_correction`, `billium_document_credit_note_line`, `billium_document_number_journal`, `billium_document_profile`, `billium_document_render_blob`, `billium_document_render_request`, `billium_document_series`), все 10 root `billium_usage_*`, `billium_rating_{price_publication,price_version,rated_basis,run,tax_snapshot}`, 14 `billium_collection_*` (без `installation_ref`), `billium_schedule_{component,period,quote,revision}`, `billium_idempotency_receipt`, `billium_outbox_event`, `billium_inbox_message`, `billium_feed_partition`, `billium_feed_bootstrap_session`, `billium_refund_reconcile_progress` | `seller_ref = NULLIF(current_setting('billium.seller_ref', true), '') AND environment = NULLIF(current_setting('billium.environment', true), '')` |
  | **Группа C (`installation_ref` ТОЛЬКО, 5 таблиц)** | `billium_installation_state`, `billium_financial_session`, `billium_module_state`, `billium_module_transitions`, `billium_feed_observation_command` | `installation_ref = NULLIF(current_setting('billium.installation_ref', true), '')` |
  | **Группа D (оставшиеся 39 таблиц: D1 `seller_ref`-only / D2 child FK-join / D3 control-plane)** | **D1 (`seller_ref` без `installation_ref`/`environment`, 11 таблиц):** `billium_rating_{booking,commitment_term,correction,event,source_frontier}`, `billium_schedule_{billing_correction,billing_occurrence,billing_schedule,correction_head,occurrence_amendment,occurrence_outbox}`.<br>**D2 (22 дочерние FK-таблицы без прямых scope-колонок):** `billium_rating_rated_line`, `billium_rating_price_tier`, `billium_rating_correction_booking`, `billium_schedule_billing_schedule_revision`, `billium_collection_dispatch_permit`, `billium_collection_no_effect`, `billium_execution_recon_{binding,page,item}`, `billium_usage_aggregate_{member,distinct_member,reproducibility_event}`, `billium_financial_session_event`, `billium_outbox_delivery`, `billium_outbox_command_delivery`, `billium_inbox_conflict`, `billium_observed_revision_owner_proof`, `billium_feed_bootstrap_{item,lease,pin_auth}`, `billium_feed_observation_scope_link`, `billium_intent_binding`.<br>**D3 (6 control-plane таблиц):** `billium_authority_route`, `billium_event_contract`, `billium_feed_subscription`, `billium_money_commit_log`, `billium_outbox_command`, `billium_outbox_watermark` | **D1:** `seller_ref = NULLIF(current_setting('billium.seller_ref', true), '')`<br>**D2:** `EXISTS (SELECT 1 FROM <parent> p WHERE p.<pk> = <child>.<fk> ...)` (наследует RLS-политику родителя)<br>**D3:** ограниченная системная политика (`NULLIF(current_setting('billium.installation_ref', true), '') IS NOT NULL` + строгий `RuntimeGrants` ACL, без кросс-продавцовых данных) |
- **Обязательные тесты `P5.1`:** (а) **СНАЧАЛА** реальный тест установки ВСЕХ RLS-политик по DDL 151 таблицы на живом PG 19 (0 ошибок SQL, 0 таблиц без политики в `pg_policies`, явная проверка, что `billium_document_legal` в Группе B и не ссылается на `installation_ref`!) **ДО** любых проверок изоляции продавцов; (б) прогон реальной цепочки `Obligation → createInvoice → issueInvoice` через `DatabaseOperationRunner` при `transactionLevel() === 0` (без внешнего TX-wrapper!); (в) отрицательные проверки RLS для ВСЕХ 4 групп таблиц (A, B включая `billium_document_legal` и `billium_usage_*`, C, и D2 child FK-join `billium_rating_rated_line`) под `commerce_runtime`; (г) один долгоживущий worker последовательно обрабатывает `seller:A` и `seller:B` без утечки GUC (подтверждается `ConnectionHygiene::resetAll()`).

### 2.4 `EdufyFinancialAuthorityEvidence` и `EdufyBilliumEventPublisher`
- `Billing\Infrastructure\Billium\Runtime\EdufyFinancialAuthorityEvidence implements Billium\Core\Contracts\Runtime\FinancialAuthorityEvidence`: верифицирует `process()` (для CLI/worker команд: `BillableRelay`, `CollectionRecoveryWorker`) и `transition()` (для операторских действий: выпуск счёта/акта/кредит-ноты, ручной возврат, подтверждение банковской выписки через `identity.global_grants.evaluate` / `school.actor_context.resolve`). Все внешние Wire-проверки выполняются **до** входа в финансовую транзакцию (P-3).
- `Billing\Infrastructure\Billium\Runtime\EdufyBilliumEventPublisher implements Billium\Core\Contracts\Runtime\EventPublisher`: транслирует публичные события Billium (`invoice.issued.v1`, `credit_note.issued.v1`, `payment.outcome.v1`, `allocation.applied.v1`, `discrepancy.recorded.v1`) в Edufy `carrier_outbox` (`billing.invoice.issued`, `billing.payment.outcome`, `billing.discrepancy.recorded`) идемпотентно по `event_id`.
- `billium:outbox:relay` и `billium:outbox:relay --commands` регистрируются в `apps/commerce` worker/scheduler с `ConnectionHygiene::resetAll()`.

---

## 3. Налоги РФ (2026+ НДС 22%), `DocumentTaxArithmetic`, PDF-документы и `Vaulter` (`Audit A2 #30, #31; B2 #12–#15`)

### 3.1 Датированная налоговая политика РФ 2026+, попозиционная категория операции и `DocumentTaxArithmetic` (`B2 #14, #15`)
Единый класс не может одновременно реализовать `Billium\Rating\Contracts\TaxSnapshotPort` и `Billium\Documents\Contracts\DocumentTaxSnapshotPort`, так как оба интерфейса объявляют метод `resolve()` с несовместимыми типами параметров и возвращаемых DTO (а у `Rating` дополнительно есть `resolveCorrection()`).
- **Архитектура (эталон в [billium_host_adapters.php](../examples/php/billium_host_adapters.php)):**
  - Единый чистый калькулятор `RussianTaxPolicyCalculator::resolveRule(string $sellerRef, DateTimeImmutable $taxPoint, string $operationCategory = 'general_service')` (вне SQL-транзакции!) читает датированную таблицу налоговой политики и профиль продавца `bil_legal_entities`.
  - **Попозиционная категория операции (`B2 #15`):** льгота пп. 14 п. 2 ст. 149 НК РФ (`edu_art_149_2_14`) НЕ распространяется автоматически на все продажи продавца с лицензией — она применяется **строго к строкам категории `licensed_education`** при наличии верифицированной `edu_license_number`! Продажа мерча (`physical_goods`), цифровых ИИ-кредитов (`digital_credits`) или необразовательных услуг тем же продавцом рассчитывается по его необразовательному режиму (`nonEducationalVatStatus`: `standard` 22%/20%, `usn_vat_5`, `usn_vat_7` или `usn_art_145_exempt`).
  - **Адаптер №1 (`Audit B3 #9`):** `Billing\Infrastructure\Billium\Tax\EdufyRatingTaxSnapshotAdapter implements Billium\Rating\Contracts\TaxSnapshotPort`:
    - `resolve(TaxResolutionRequest $request): TaxSnapshot` — разрешает категорию операции строго из замороженного **`$request->componentRef`** через `RatingComponentTaxCategoryRepository` (**НИКОГДА** не обращается к несуществующему `$request->productTaxClass`!).
    - `resolveCorrection(TaxCorrectionRequest $request): TaxCorrectionPolicySnapshot` — загружает и верифицирует исходный налоговый снимок строго по **`$request->originalTaxSnapshotRef` + `$request->originalTaxSnapshotDigest`** через `OriginalTaxSnapshotRepository` (проверяя `hash_equals` дайджеста и восстанавливая замороженную категорию операции + ставку исходного `originalTaxPoint`; **НИКОГДА** `$request->productTaxClass`!).
  - **Адаптер №2 (`Audit B2 #14; B3 #9`):** `Billing\Infrastructure\Billium\Tax\EdufyDocumentTaxSnapshotAdapter implements Billium\Documents\Contracts\DocumentTaxSnapshotPort`:
    1. Разрешает `taxPoint` **СТРОГО из замороженного базиса/финализации** (`DocumentTaxBasisRepository::findFrozenBasis($request)` — НИКОГДА от `now()`!), чтобы повторный выпуск/просмотр документа 2025 года в 2026 году давал ровно ставку 20% без изменения суммы!
    2. Для каждой строки `DocumentLineBasis` разрешает попозиционную `operationCategory` и вызывает `RussianTaxPolicyCalculator::resolveRule($request->sellerRef, $taxPoint, $operationCategory)`.
    3. **НИКОГДА не мутирует `$request->convention`** (`Billium\Documents\Internal\Reducers\FinalizationStateReducer.php:139` отклоняет любой снимок, где `$snapshot->convention !== $draftConvention`!):
       - если `$request->convention === TaxConvention::NoneDeclared`: возвращает `TaxConvention::NoneDeclared` с `taxMinor = 0` и непустым `noTaxReason` **ТОЛЬКО** если все строки документа освобождены от НДС (`rateBps === 0`); если хотя бы одна строка облагается НДС — бросает явное исключение **`InvalidDocumentDraftConventionException`**!
       - для `TaxConvention::Inclusive` / `TaxConvention::Exclusive` сохраняет `$request->convention` неизменным с `noTaxReason = null`.
    4. Делегирует всю налоговую математику (`TaxConvention`, `DiscountTaxOrder::DiscountBeforeTax` / `TaxBeforeDiscount`, `roundingMode` и largest-remainder распределение) штатному **`Billium\Documents\Contracts\DocumentTaxArithmetic::calculate()`** (`BcDocumentTaxArithmetic`, 0 `float`!).
- **Актуальное налоговое законодательство РФ (с 2026-01-01):**
  - **Стандартная ставка НДС с 2026-01-01 — 22% (`2200 bps`, `'0.2200'`, `RU_VAT_22`)!** Исторические операции и корректировки с `taxPoint < 2026-01-01` рассчитываются по `20%` (`2000 bps`, `RU_VAT_20`).
  - **УСН (`usn_6` / `usn_15`) НЕ означает автоматического освобождения от НДС!** На каждом продавце в `bil_legal_entities` хранятся `tax_regime`, `vat_payer_status` (`standard` | `usn_vat_5` | `usn_vat_7` | `exempt`), `non_educational_vat_status`, `exemption_basis` (`edu_art_149_2_14` | `usn_art_145_exempt` | `npd_422_fz` | `null`), `edu_license_number`.
  - Обязательные тесты `P5.2`: `Inclusive` и `Exclusive`, скидка до/после налога, смешанный документ (лицензированный курс 0% + мерч 22% одного продавца), возврат (`CreditNote`) и повтор документа 2025 года через границу 2025/2026 (20% сохраняется!).

### 3.2 `DocumentProfile` и `DocumentSeries` для 4 сегментов
Регистрируются сидером `Billing\Database\Seeders\BilliumDocumentProfilesSeeder` (с учётом пути выпуска закрывающих документов `act` / `upd` из `P4.3`, без создания второй AR-проводки):
1. **`ru_b2g_ministry`** (`invoice`, `act`, `upd`, `credit_note`, `correction`): обязательные казначейские реквизиты (`bik` [`01*` и московский `004525988`], `eks`, `treasuryAccount`, `treasuryPersonalAccount`, `oktmo`, опционально `kbk`, `ikz`, `contractNumber`, `contractDate`). Серии: `СЧ-Г-{YYYY}-{NNNNNN}`, `АКТ-Г-{YYYY}-{NNNNNN}`, `УПД-Г-{YYYY}-{NNNNNN}` (`yearly`).
2. **`ru_b2b_school`**: `seller.*`, `buyer.{legalName,taxId,kpp,bik,bankAccount,legalAddress}`. Серии: `СЧ-{YYYY}-{NNNNNN}`, `АКТ-{YYYY}-{NNNNNN}`, `УПД-{YYYY}-{NNNNNN}`.
3. **`ru_b2b_ip_tutor`**: `seller.*`, `buyer.{legalName,taxId}`.
4. **`ru_b2c_individual`**: `seller.{legalName,taxId}`, `buyer.{legalName,email}` (+ фискальный чек 54-ФЗ через `FiscalOrchestrator`).

### 3.3 `EdufyDocumentRenderer`, `VaulterDocumentStorage` и 402-ФЗ ст. 29 (`Audit A2 #30, #31; B2 #12, #13, #15`)
- **`EdufyDocumentRenderer implements Billium\Documents\Contracts\DocumentRenderer`:** детерминированный PDF (`CreationDate` зафиксирован по дате выпуска) с QR-кодом ГОСТ Р 56042-2014 и расшифровкой overage по `WindowManifest`.
- **Хранение замороженной метаинформации ДО `DocumentStorage::store()` (`Audit B #6`):**
  - В реальном DTO `Billium\Documents\Data\StoreRenderBlob` присутствуют ТОЛЬКО `(sellerRef, environment, uploadKey, contentType, bytes, outputDigest, retentionPinnedUntil)`.
  - Перед запуском рендеринга/загрузки сервис `Billing` сохраняет неизменяемую запись `bil_document_render_bindings` по ключу `(seller_ref, environment, upload_key)` со стабильным UUID `operation_id`, `staged_upload_id` (nullable, заполняется для файлов `> 15 MiB` и переиспользуется при retry), `school_scope_id`, `billing_account_ref`, `legal_document_ref`, `document_number`, `document_type`, `issued_at`, `reporting_year`, `extended_hold_until`.
- **402-ФЗ ст. 29 (`StatutoryRetentionCalculator`, `A2 #30; B2 #15`):**
  - Серверный маппинг вида документа: `invoice | act | upd | credit_note | correction` → категория хранения **`accounting_primary`**.
  - Жёсткий конфигурационный пол: `effectiveYears = max(5, $configuredYears)` — конфиг меньше `5` никогда не уменьшает обязательный минимум!
  - **Исключительная верхняя граница (exclusive upper bound):** **`(reportingYear + effectiveYears + 1)-01-01T00:00:00Z`** (полночь 1 января следующего года, чтобы условие `clock_timestamp() < hold_until` покрывало всю последнюю секунду `23:59:59.999999` 31 декабря!). Берётся максимум с `$command->retentionPinnedUntil` и `$meta->extendedHoldUntil`.
  - Обязательный тест: документ от `2026-01-15` (`reportingYear = 2026`) даже при ошибочном конфиге `3` года получает `hold_until >= 2032-01-01T00:00:00Z`!
- **`VaulterDocumentStorage implements Billium\Documents\Contracts\DocumentStorage`** (строго вне SQL-транзакции — `LogicException` pre-TX guard, `S13a`):
  - **Точный закрытый payload `files.documents.store_immutable` (`A2 #31; B2 #12`):**
    `drive_profile: 'billing_legal_docs'`, `folder_path`, `filename`, `content_type`, `document_category` (`invoice|act|upd|credit_note|correction`), `reporting_year` (`int`), `legal_hold: {reason: 'statutory_accounting_402fz', requested_until: iso8601}`, `properties` (`map<string, string>` — ТОЛЬКО строковые значения, включая `upload_key` и `(string) reporting_year` — БЕЗ top-level `upload_key` и БЕЗ `byte_size`!), плюс `oneOf`:
    - `<= 15 MiB` (`15_728_640` байт): `{content_base64, expected_sha256}`;
    - `> 15 MiB`: staged upload строго через выделенную Vaulter-операцию **`files.documents.uploads.init`** (`POST /internal/v1/document-uploads/init`, создающую реальную запись в `v_upload_sessions` до **500 MiB** — **НИКОГДА** не вызывать legacy `files.uploads.create` поверх `att_uploads` с лимитом 32 MiB, `Audit B3 #8`!): загрузка чанков на `upload_chunk_url` → завершение через `complete_url` (`status = 'assembled'`) → сохранение `staged_upload_id` (`v_upload_sessions.upload_id`) в `bil_document_render_bindings` (для переиспользования при retry) → передача `{staged_upload_id, expected_sha256}` в `files.documents.store_immutable`.
  - **Составной `blobRef` и точное чтение старой ревизии (`B2 #13`):**
    - `store()` сохраняет в `StoredBlob::$blobRef` каноническую составную ссылку **`"vaulter:{$nodeId}:{$revisionId}:{$blobRef}"`** (сохраняя точные `node_id`, `revision_id` и `blob_ref`!).
    - `issueReadGrant(ReadBlobGrantRequest $request): TemporaryBlobGrant` разбирает составную ссылку, передаёт в `files.documents.issue_read_grant` точные `node_id`, `revision_id`, `blob_ref`, `actor_id` (UUID), `ttl_seconds` (`<= 120`, `1..300`), `purpose` и audience-bound `actorCredential`, и читает единый канонический ключ ответа **`data.result.stream_url`** (никаких `temporary_url` / `url` / `grant_url`!). Обязательный тест: чтение старой ревизии после публикации новой ревизии того же узла возвращает именно старую ревизию!
  - `deleteOrphan()` для `billing_legal_docs` возвращает `false` при активном statutory hold.
  - Тест с реальными DTO Billium (`StoreRenderBlob`, `StoredBlob`, `ReadBlobGrantRequest`, `TemporaryBlobGrant`) выполняется в **`P5.2` (в `commerce`, где установлен Billium)**, а контрактная валидация JSON Schema — в `P3.4` (`files`)!
- **ЭДО-шов (`EdufyEdoDocumentDelivery`):** драйвер `manual_pdf` (работает сразу через `issueReadGrant` + `Notifications`) + контракт под `diadoc` / `sbis` (XML ФНС 5.03), с идемпотентной идентичностью попытки доставки и корректной обработкой повторных/запоздалых callback.

---

## 4. Платёжные драйверы, 54-ФЗ фискализация и `AbsenceCertificate` (`Audit B #22; B2 #16`)

### 4.1 Точный SPI `PaymentDriver` (`Billium\Execution\Contracts\PaymentDriver`)
Все реализации (`YooKassaPaymentDriver`, `BankTransferPaymentDriver`, `FakePaymentDriver` под `FakeProviderGuard`) реализуют **все 9 методов контракта**:
- `contractVersion(): string`
- `execute(DriverRequest): ProviderLookupResult` (Tx0)
- `authorize(DriverRequest): ProviderLookupResult` (Tx0)
- `capture(DriverRequest): ProviderLookupResult` (Tx0)
- `voidAuthorization(DriverRequest): ProviderLookupResult` (Tx0)
- `refund(DriverRequest): ProviderLookupResult` (Tx0)
- `lookup(LookupRequest): ProviderLookupResult` (Tx0)
- `inventory(MerchantRevision, ResolvedCredentials, DateTimeImmutable $from, ?string $cursor): InventoryPage` (Tx0)
- `normalize(ProviderEvidence, CapabilitySnapshot): MaterialSnapshot` (чистый метод без I/O)

### 4.2 `ProviderAbsenceVerifier` и канонический JSON HMAC (`Audit B #22; B2 #16`)
- Интерфейс: `Billium\Execution\Contracts\ProviderAbsenceVerifier::verify(AbsenceCertificate $certificate, FrozenBinding $binding): void` (вызывается при Tx0).
- **Разделение ролей:** получение реестра (`inventory`), аутентификация/подпись доказательства (`AbsenceCertificateIssuer`) и проверка сертификата (`YooKassaAbsenceVerifier::verify()`) разделены:
  - HTTP `404` или таймаут **никогда** не порождают `AbsenceCertificate`.
  - Наблюдённый статус `canceled` от API **не доказывает** отсутствие эффекта в исходном namespace и полноту inventory — он обрабатывается отдельно как терминальный `ProviderFact(failed/cancelled)` через `EvidenceReducer`, а не как сертификат отсутствия.
  - **Криптографическое покрытие полного `FrozenBinding` и микросекундная точность UTC (`B2 #16; B3 #34`):** подпись `signatureDigest` (`hmac-sha256:...`) вычисляется строго поверх версионированного канонического JSON (`edufy.absence_cert.v1`, НИКАКОЙ `|`-конкатенации!), покрывающего **ВСЕ** поля `FrozenBinding` (`scope.{installationRef,sellerRef,environment,intentOwnerNamespace}`, `executionProfile`, `businessIntentRef`, `rootOperationRef`, `merchantRevisionRef`, `merchantAccountRef`, `driverId`, `driverContractVersion`, `capabilityDigest`, `semanticDigest`, `canonicalizationVersion`, `collectionAuthorizationRef`, `sourceContext`, `origin`, `sourceOrderRef`) **И** все поля `AbsenceCertificate` (`certificateRef`, `providerReference`, `providerNamespace`, `providerCompletenessWatermark`, `coverageFrom`, `coverageThrough`, `closedDispatchManifestDigest`, `retirementProofDigest`, `egressFenceRef`, `qualificationEvidenceRef`, `issuerRef`, `expiresAt`). Все временные метки (`coverageFrom`, `coverageThrough`, `expiresAt`) сериализуются в UTC с **полной микросекундной точностью `'Y-m-d\TH:i:s.u\Z'`** (НИКОГДА `DATE_ATOM`!), чтобы `.100000Z` и `.900000Z` давали строго различные подписи!
  - **Обязательные негативные тесты:** (а) подмена `merchantRevisionRef` / `merchantAccountRef` / `scope.installationRef` при неизменной остальной части сертификата гарантированно отклоняется по несовпадению HMAC; (б) сертификат, подписанный с `.100000Z`, отвергается при подмене на `.900000Z` той же секунды!
- **Банковский перевод (`BankTransferPaymentDriver`):** `execute()` переводит намерение в `pending` с привязкой к `invoice_number`; подтверждение оплаты приходит через `commerce.payments.reconcile` (ручное подтверждение с `FinancialAuthorityEvidence` или импорт выписки `1CClientBankExchange`, идемпотентно по `bank_statement_doc_id` + `payer_inn` + `amount_minor`).

### 4.3 Точный SPI `FiscalDriver` (`Billium\Execution\Contracts\Fiscal\FiscalDriver`, 54-ФЗ)
Точный namespace: **`Billium\Execution\Contracts\Fiscal\FiscalDriver`** (`driverId()`, `contractVersion()`, `capabilities()`, `registerReceipt()`, `findReceipt()`, `verifyCallback()` — сетевые методы строго при Tx0, `verifyCallback()` чистый):
- **B2C + карта/СБП (`yookassa`):** `FiscalRoute::PspPassthrough` либо `FiscalRoute::FiscalDriver` (`AtolFiscalDriver` с поддержкой `Sale`, `Refund`, `CorrectionSale`, `CorrectionRefund` и независимым `unknown`-recovery).
- **B2B/B2G + `bank_transfer`:** `FiscalRoute::None` (п. 9 ст. 2 54-ФЗ).

---

## 5. `Usage` / `Rating` / `Schedule` / `Collection` и честная замена `Unavailable*` (`Audit B #23; B2 #17`)

1. **Метрики и цены (`spec 2027-01`):**
   - `ai_credits_overage`: `unit = 'credit'` (scale 4, `1 credit = 10_000 minor units` — **без повторного умножения на 10 000** на границе rating!), `reducer = 'additive_sum@1'`, `SourceFinalityContract` требует подписанный `WindowManifest` от `Tariffler`.
   - `storage_gb_month`: `unit = 'byte'`, `reducer = 'gauge_time_weighted@1'`.
   - `active_seats`: `unit = 'seat'`, `reducer = 'gauge_max@1'`.
   - `tutor_consultation_sec`: `unit = 'second'`, `reducer = 'additive_sum@1'`.
   - `PriceVersion`s: `per_unit@2` (рациональный шаг `1/10000` для `scale = 4`), `tiered_graduated@1`, `fixed@1` (`Schedule` `advance` для базы, `arrears` для overage).
2. **Честная квалификация, живой каталог и долговечный журнал сверки (`Audit B #23; B2 #17`):**
   - У `Billium\Contracts\Data\Envelopes\Capabilities` **нет** верхнеуровневого поля `supportedUnits` — список единиц проверяется через `Codec::forRevision($capabilities->specRevision)->supportedUnits()`.
   - **`Billing\Infrastructure\Billium\Cutover\BilliumQualifiedMoneyAdapter implements BilliumCutoverQualificationPort`** (эталон в [billium_host_adapters.php](../examples/php/billium_host_adapters.php), `Audit B3 #10`) реализует **оба** метода порта:
     - `qualifyAdapterParityAndUnits()`: **СТРОГО** принимает только денежную валюту **`currency === 'RUB'`** и **`precisionScale === 2`** (отклоняя `'XCR'` / `'credit'` через `UnsupportedMonetaryCurrencyException`! Проверка не-денежной единицы `credit` scale 4 вынесена в отдельный `CreditUnitCapabilityCheck::verifyCreditUnitScale4()` поверх `Codec::forRevision('2027-01')->supportedUnits()`!), проверяет все 8 включённых модулей и **живую готовность каталога `PriceVersion` и `Execution`-контура** (`BilliumRuntimeReadinessProbe::assertCatalogAndExecutionReady`), персистит решение в **`bil_monetary_qualifications (account_id, backfill_seq, reservation_id, usage_event_id, request_digest, decision)`**, обеспечивает **строгую монотонность `backfillSeq`** по `account_id` (отклоняя откат или повторный seq для другого события!) и возвращает **`replayed: true`** на идемпотентном повторе с совпадающим `request_digest`!
     - `reconcileExternalMoneyOutcome()`: **НЕ** возвращает слепо входной `$providerOutcome`; проверяет реальное финансовое/провайдерное свидетельство через `ExternalMoneyEvidenceReader` и ведёт долговечный журнал `bil_external_money_reconciliations` по `UNIQUE (account_id, reservation_id, operation_id)` + `input_digest`, возвращая **`replayed: true`** при идемпотентном повторе и бросая конфликт при несовпадении digest!
   - Привязывается в production `BillingServiceProvider` (убирая `UnavailableBilliumCutoverQualification`).
   - Тест `BilliumCutoverConformanceTest` расширяется интеграционным тестом **против реального production DI-контейнера `apps/commerce`** (а не только synthetic `SyntheticP12BilliumCutoverWitnesses`!).
   - Заменяются также `EdufyCreditAccountAuthority`, `TarifflerBilliumUsageSettlement` (Фаза 6) и `BilliumMarketplaceMoneyAdapter` (Фаза 7).
   - Флаг `commerce.business` в `architecture/manifests/capabilities.json` открывается **только после доказательства готовности всех операций**, которые этим флагом допускаются, с последующим `php tools/bin/workspace manifest --write`.
