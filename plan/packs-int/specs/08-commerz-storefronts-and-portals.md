# Спецификация 08 — Интеграция `Commerz` (интернет-магазины, школьные порталы, B2B-закупки и `Marketplace`)

Эта спецификация описывает подключение `axiomasoft/commerz` и его пакетов в сервис `apps/commerce` (`modules/commerce/Marketplace`, схема PostgreSQL `commerce`) для работы интернет-магазинов, **витрин внутри школьных порталов**, B2B/B2G-закупок, многопродавцового checkout и бесшовной интеграции с `Billing` (`Billium`/`Tariffler`), `Vaulter` и `mkt_author_ledger` **без нарушения границ модулей и Deptrac**.

---

## 1. Подключаемые пакеты, валидная конфигурация, схема БД и изоляция витрин (`Audit A2 #26, #27; B2 #26, #50`)

### 1.1 Состав пакетов `Commerz` в `apps/commerce`
Подключаются через `.private/commerz/packages/*` (с поддержкой `brick/math ^1.0` из `P0.4` и `MultiOrderPlacementCoordinator` + `cart_placements` + `cmz_order_groups` из `P4.4`):
- `axiomasoft/commerz` (`core`), `commerz-catalog`, `commerz-pricing`, `commerz-promotions`, `commerz-sales`, `commerz-stored-value`, `commerz-subscriptions`, `commerz-b2b`, `commerz-inventory`, `commerz-shipping`.

### 1.2 Валидные конфиги `commerz.php` и `commerz-sales.php` (`Audit B #35`)
1. **`apps/commerce/config/commerz.php`** (эталон: [examples/config/commerz.edufy.php](../examples/config/commerz.edufy.php)):
   - `table_prefix => 'cmz_'`, `schema_scope => SchemaScope::Central->value` (`'central'`).
   - **`stock => StockMode::Inventory->value` (`'inventory'`)** — у `Commerz\Configuration\StockMode` существуют ровно два значения: `'inventory'` и `'unlimited'`! Значений `'mixed'` и `'tracked'` **НЕ существует**.
   - Физические SKU (`SellableKind::Physical`, `requiresShipping = true` — школьный мерч, учебники, форма) контролируются через `commerz-inventory`; цифровые и сервисные `Sellables` (`edufy.tariff_plan`, `edufy.ai_pack`, `edufy.listing`, `edufy.tutor_pack`, `requiresShipping = false`) резолвятся своими `SellableProvider` с политикой неинвентарного резервирования.
   - `plugins => [EdufyMarketplaceCommerzPlugin::class]` регистрирует все `SellableProvider`, `PaymentGateway`, `OutboxConsumer` и `OrderSplitterPort`.
2. **`apps/commerce/config/commerz-sales.php`** (эталон: [examples/config/commerz-sales.edufy.php](../examples/config/commerz-sales.edufy.php)):
   - Строго соответствует закрытой схеме `Commerz\Sales\Configuration\SalesOptions`: `carts`, `checkout` (`require_delivery => false`, `number_generator => 'sequence'`, `multi_seller_split => true` из `P4.4`), `orders`, `payments`.

### 1.3 Единственная каноническая миграция, ORD-01 `cart_placements`, атрибутированная математика и ownership таблиц (`A2 #26, #27; B2 #26, #50`)
- **Единственное каноническое имя миграции Commerz:** `modules/commerce/Marketplace/database/migrations/2026_12_05_000100_install_commerz_schema_and_school_portals.php`.
- Выполняется при `packman.schema.auto_load_migrations = false` под `Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute')` в схеме `commerce`.
- **Сохранение ORD-01 между single и grouped checkout с реальным PG FK-принуждением (`P4.4`, `Audit A2 #26; A3 #15; A4 #12; B3 #33`):**
  - Вводится таблица **`cmz_cart_placements (cart_id UUID PRIMARY KEY, mode TEXT CHECK (mode IN ('single','group')), order_id UUID UNIQUE NULL, order_group_id UUID UNIQUE NULL, UNIQUE (cart_id, mode))`** с составными прямыми внешними ключами **`FOREIGN KEY (order_id, cart_id) REFERENCES cmz_orders(id, cart_id) DEFERRABLE INITIALLY DEFERRED`** и **`FOREIGN KEY (order_group_id, cart_id) REFERENCES cmz_order_groups(id, cart_id) DEFERRABLE INITIALLY DEFERRED`** (при наличии `UNIQUE (id, cart_id)` на `cmz_orders` и `cmz_order_groups` — исключает перекрёстную подмену `cart_id` между двумя корзинами!).
  - На **`cmz_orders`** добавляется генерируемая колонка `placement_mode text GENERATED ALWAYS AS (CASE WHEN order_group_id IS NULL THEN 'single' ELSE 'group' END) STORED` и составной внешний ключ **`FOREIGN KEY (cart_id, placement_mode) REFERENCES cmz_cart_placements(cart_id, mode) ON DELETE RESTRICT`**!
  - На **`cmz_order_groups`** добавляется генерируемая колонка `placement_mode text GENERATED ALWAYS AS ('group') STORED` и составной внешний ключ **`FOREIGN KEY (cart_id, placement_mode) REFERENCES cmz_cart_placements(cart_id, mode) ON DELETE RESTRICT`**!
  - Эти два FK математически гарантируют на уровне PostgreSQL (даже при прямом SQL в обход координатора!), что одна корзина НИКОГДА не может иметь одновременно одиночный заказ (`order_group_id IS NULL`) и группу заказов (`cmz_order_groups`)!
  - Для всех grouped orders `seller_ref NOT NULL` обязателен; составные внешние ключи `(order_group_id, cart_id)` на `cmz_orders` и `(order_group_id, seller_ref, order_id)` на `cmz_order_group_allocations` связывают группу (`cmz_order_groups`), корзину, продавца и заказ.
- **Line-attributed математика split и `Money::$amountMinor` (`P4.4`, `Audit A2 #27`):**
  - Сначала по каждому продавцу суммируются атрибутированные по строкам `QuotedLine::$adjustments` и `QuotedLine::$taxLines` (налог/скидка одной строки никогда не перетекают чужому продавцу!), и лишь затем распределяются общие order-level скидки/доставка и остаточная копейка; все денежные сравнения используют строго **`$money->amountMinor`** + код валюты (НИКОГДА несуществующее `$money->amount`!).
- **Host-таблицы модуля `Marketplace`:**
  - **`mkt_school_portals`** `(school_id UUID PRIMARY KEY, store_id UUID NOT NULL UNIQUE, channel_id UUID NOT NULL UNIQUE, slug VARCHAR(120) NOT NULL UNIQUE, status VARCHAR(24) CHECK IN ('provisioning','active','suspended','archived'), created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ)`
  - **`mkt_ai_credit_packs`** `(id UUID PRIMARY KEY, sku VARCHAR(64) NOT NULL UNIQUE, title TEXT NOT NULL, price_minor BIGINT NOT NULL CHECK (price_minor > 0), credits_minor BIGINT NOT NULL CHECK (credits_minor > 0), expires_after_days INT NULL CHECK (expires_after_days IS NULL OR expires_after_days > 0), target_segment VARCHAR(32) NOT NULL CHECK (target_segment IN ('school_topup','parent_family','tutor')), tax_class VARCHAR(64) NOT NULL, is_active BOOLEAN NOT NULL DEFAULT true, created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ)` — принадлежит `Marketplace`; **единое каноническое имя колонки — `title`** во всех DDL, сидерах, моделях и `SellableSnapshot::$name` (`B2 #50`)!
  - **`mkt_payment_group_allocations`** (строго order-level `UNIQUE(payment_group_ref, order_id)`), **`mkt_payment_refund_bindings`** (pre-PSP привязка возврата по `refund_reference`) и **`mkt_order_line_fulfillments`** (строго line-level `UNIQUE(order_id, order_line_id)`) (создаются в `P7.3`, см. §3.1–§3.2).
- Фактический каталог таблиц `cmz_*` и `mkt_*` регистрируется в `architecture/manifests/data-ownership.json` и `modules.json` (`Marketplace.owns_prefixes` дополняется `'cmz_'`) и сверяется с `db verify`. `down()` поддерживает чистый C10 `migrate:reset` на одноразовой БД.

### 1.4 Топология витрин и `SchoolChannelIsolationGuard` (`S15`)
Таблицы `cmz_*` не содержат колонки `tenant_id` (ADR D6). Изоляция в `commerce` обеспечивается тремя барьерами:
1. Три класса `cmz_stores` / `cmz_channels`: `edufy_main / b2c_web`, `edufy_b2b / b2b_procurement`, и выделенный `school_<school_id> / school_portal_<school_id>` при активном entitlement `platform.school_portal`.
2. `EdufyCommerceContextResolver`: никогда не принимает произвольный `channel_id` из запроса — проверяет `mkt_school_portals.school_id === TenantContext::key()->id` и активный тариф.
3. `SchoolChannelIsolationGuard`: привязывает `owner_school_id` в `cmz_entity_links` / `cmz_custom_field_index` на каждый школьный `Product`, `Category`, `PriceList`, `Promotion`, `Order`, `B2bQuote` и проверяет совпадение на каждом чтении/записи (`S15`).

---

## 2. Четыре `SellableProvider` Edufy и Deptrac-безопасный `PurchaseAdmissionPort` (`Audit B #12, #36; B2 #25, #28`)

Эталонный код: [examples/php/commerz_edufy_sellables_and_gateway.php](../examples/php/commerz_edufy_sellables_and_gateway.php).

### 2.1 Точные импорты и DTO `Commerz`
- Интерфейс: **`Commerz\Ports\Sellables\Contracts\SellableProvider`** (`KIND = 'sellable_provider'`, `key(): string`, `resolve(array $refs, CommerceContext $context): array`).
- Идентификаторы и деньги: `Commerz\Context\CommerceContext` (`$context->customer`), `Commerz\Identity\SellableRef`, `Commerz\Identity\SellerRef::of('seller', '...')`, ключ массива `(string) $ref`, `Commerz\Money\Money::ofMinor($minor, Currency::of('RUB'))`.
- Снимок: `Commerz\Ports\Sellables\Data\SellableSnapshot(ref:, sku:, name:, kind: SellableKind::*, requiresShipping:, purchasable:, unavailableReason:, basePrice:, taxClass:, attributes:, categories:, sellerRef:)`.

### 2.2 Deptrac-безопасное устранение конфликта `PurchaseGuard` (`debug_backtrace()`, `Audit B2 #25`)
Действующий `Marketplace\Domain\Market\Services\PurchaseGuard::forCreate()` проверяет наличие `PurchaseListing::class` в `debug_backtrace()`, из-за чего прямой вызов из `SellableProvider` или `Commerz` checkout всегда возвращает `false`.
- **Deptrac-безопасное решение (`B2 #25`):** общий контракт допуска размещается в нейтральном слое `Contracts` — **`Marketplace\Contracts\Purchase\PurchaseAdmissionPort`** (разрешён правилами `tools/deptrac/layers.yaml` для **ОБОИХ** слоёв — `Domain` и `Application`!). Реализация `Marketplace\Domain\Market\Services\PurchaseAdmissionService implements PurchaseAdmissionPort` работает поверх `StudentAgeReader`, `LivePurchaseConsentGate` и `SettingsPort` с сохранением fail-closed отказа при `level === 'config'`.
- Оба пути — legacy `PurchaseListing` И `Commerz` (`ListingSellableProvider` / `AiCreditPackSellableProvider` + пред-фиксационная проверка в checkout) — вызывают единый `Marketplace\Contracts\Purchase\PurchaseAdmissionPort`, перепроверяя согласие родителя (`LivePurchaseConsentGate`) непосредственно перед фиксацией заказа!
- **Граница фаз `P7.2` vs `P7.3` (`Audit B2 #28`):**
  - `P7.2` реализует и принимает 4 `SellableProvider`, `Marketplace\Contracts\Purchase\PurchaseAdmissionPort` (+ Deptrac-гейт, `S16`), `VaulterAssetResolver` (через выделенный `files.commerce_assets.issue_read_grant`, §3.3) и резолв каталога.
  - Интеграция B2B placement с `billium_b2b_invoice` и renewal orders (`EdufyRenewalOrderCreator`) через `Billing\Contracts\*` перенесена в **`P7.3`** (где создаются и регистрируются `BilliumPaymentGateway`, `BilliumB2bInvoiceGateway` и публичные порты `Billing\Contracts\*`!).

### 2.3 Реестр 4 провайдеров
| `SellableProvider::key()` | Формат `SellableRef` | `SellableKind` | `sellerRef` | Источник и эффект после оплаты |
|---|---|---|---|---|
| **`edufy.tariff_plan`** | `edufy.tariff_plan:<plan_version_id>` | `Digital` (`requiresShipping=false`) | `SellerRef::of('seller', 'edufy_platform')` | Каталог планов `Billing\Contracts\*`; после оплаты → `AssignPlan` + `GrantSchedule` + публикация `commerce.subscription.changed` |
| **`edufy.ai_pack`** | `edufy.ai_pack:<pack_id>` | `Digital` (`requiresShipping=false`) | `SellerRef::of('seller', 'edufy_platform')` | `mkt_ai_credit_packs` (колонка `title`, допуск через `PurchaseAdmissionPort::admit(PurchaseAdmissionRequest)`); после оплаты → `GrantLedger::issueGrant` (`priority = 200`, `expiresAt` от неизменяемого `paid_at` из `cmz_order_events`!) |
| **`edufy.listing`** | `edufy.listing:<mkt_listing_id>` | `Digital` / `Service` | `SellerRef::of('seller', 'tutor:<id>' \| 'school:<id>')` | `mkt_listings` (допуск через `Marketplace\Contracts\Purchase\PurchaseAdmissionPort`); после оплаты → `mkt_purchases` + `CommissionResolver` + `mkt_author_ledger` (`commission + net === gross`) |
| **`edufy.tutor_pack`** | `edufy.tutor_pack:<pack_id>` | `Service` | `SellerRef::of('seller', 'tutor:<id>' \| 'school:<id>')` | Пакеты занятий репетитора; после оплаты → грант `tutor.seconds@v1` в Tariffler (`E2E-07`) |

---

## 3. Мосты `Marketplace` (`Commerz`) ↔ `Billing` (`Billium`/`Tariffler`), пред-PSP блокировка возврата и единые порты (`Audit B2 #4, #26–#28, #34`)

**Железное правило границ модулей (`Audit B #45`):** `Marketplace` (`modules/commerce/Marketplace`) **НИКОГДА не импортирует `Billium\*` или `Tariffler\*` напрямую!** Все вызовы в платёжный контур и контур квот идут исключительно через **единый согласованный набор публичных контрактов модуля `Billing`**:
1. **`Billing\Contracts\Payments\BillingPaymentPort`** (`initiateAcquiringPayment`, `findPaymentByReference`, `initiateRefund`, `findRefundByReference`, выпуск B2B-счёта `issueB2bInvoice`)
2. **`Billing\Contracts\CommerceFulfillmentPort`** (унифицированные 1:1 с `P7.3` и эталоном методы: **`fulfillTariffPlanLine`**, **`fulfillAiCreditPackLine`**, **`fulfillTutorPackLine`**, **`finalizeFrozenRefund`**, `checkRenewalConsent`)
3. **`Billing\Contracts\RefundAuthorizationPort`** (пред-PSP атомарная блокировка строки + заморозка неизрасходованных кредитов `preAuthorizeAndFreezeRefund` / `releaseFreeze` и расчёт pro-rata потолка возврата!)

### 3.1 `BilliumPaymentGateway`, `BilliumB2bInvoiceGateway` и пред-PSP блокировка возврата (`E2E-14`, `Audit B2 #4`)
1. **`BilliumPaymentGateway implements Commerz\Sales\Gateways\Contracts\PaymentGateway`:**
   - Реализует все 5 обязательных методов: `key()` (`'billium_acquiring'`), `initiate(GatewayPaymentRequest): GatewayPaymentResult`, `find(string $reference): ?GatewayPaymentResult`, `refund(GatewayRefundRequest): GatewayRefundResult`, `findRefund(string $reference): ?GatewayRefundResult`.
   - Возвращает точный `GatewayPaymentResult(status:, externalId:, authorized:, captured:, actionUrl:, meta:)` строго вне SQL-транзакции (`PAY-02`).
2. **ПРЕД-PSP протокол возврата `E2E-14` ВНУТРИ `BilliumPaymentGateway::refund()` (`RefundPreAuthorizationCoordinator`, `Audit B2 #4; Audit B3 #4; Audit B4 #5; Audit B5 #4, #17`):**
   Событие `sales.refund_succeeded` возникает **ПОСЛЕ** перечисления денег в PSP, а Commerz `RefundJournal::open()` (`RefundJournal.php:131`, `RefundWorkflow.php:79-118`) генерирует `$request->reference = 'refund:{id}'` **внутренне ДО вызова `PaymentGateway::refund()`** (вне DB-транзакции)!
   Поэтому пред-PSP проверка Tariffler, заморозка гранта и запись `mkt_payment_refund_bindings` выполняются **ВНУТРИ `BilliumPaymentGateway::refund(GatewayRefundRequest $request)`** в строгом трёхфазном протоколе:
   - **Фаза 1 — ВНУТРИ `BilliumPaymentGateway::refund()`, ПОСЛЕ `RefundJournal::open()` и СТРОГО ДО вызова PSP (`Audit B4 #5; Audit B5 #4, #17`):**
     - Ищет существующую строку `mkt_payment_refund_bindings` по `$request->reference` (`refund:{id}`) для идемпотентного повтора.
     - Если строки ещё нет — вызывает **`PaymentOrderTargetResolver::resolveForRefund(string $refundReference, string $paymentReference): RefundOrderTarget`** (читает `cmz_refunds` по `reference = $refundReference` → `cmz_refunds.return_id` → **`cmz_return_lines.order_line_id`** → `mkt_order_line_fulfillments` для точного выбора строки и целевого Tariffler-гранта в частичных/многострочных заказах; fallback без `return_id` разрешён **ТОЛЬКО** для однострочного заказа, а многострочный заказ без `return_id` немедленно отклоняется fail-closed через `AmbiguousRefundTargetException` → `PaymentDeclined` с **0 вызовами PSP**!), затем вызывает **`RefundPreAuthorizationCoordinator::authorizeAndFreezeForGatewayRequest($request, $target)`**:
       - Атомарно блокирует запись в `mkt_order_line_fulfillments` и грант `trf_grants` через **`Billing\Contracts\RefundAuthorizationPort::preAuthorizeAndFreezeRefund()`**.
       - Проверяет отсутствие открытых удержаний (`trf_reservations.state IN ('held', 'dispatching', 'pending_reconciliation')` по этому гранту) — при наличии активного hold немедленно отклоняет возврат (`RefundBlockedByConsumedUsageException` → **`Commerz\Sales\Gateways\Exceptions\PaymentDeclined`**!) **до вызова PSP**!
       - Атомарно **замораживает** неизрасходованный остаток гранта (`unused_minor`, например `400` из `500`), физически запрещая параллельные списания этой части кредитов на время обращения к PSP!
       - Вычисляет предельно допустимую сумму возврата:
         - полностью неиспользованный пакет (`consumed_minor === 0`): `max_refundable_minor = line_total_minor` (100%);
         - частично использованный пакет (`0 < consumed_minor < initial_minor`, напр. потрачено 100 из 500): **`max_refundable_minor = floor(line_total_minor * unused_minor / initial_minor)`** (`400/500`, чистый BCMath без `float`!) с пересчитанной налоговой базой по исходной замороженной `TaxPolicyVersion` (`originalTaxPoint`)!
       - Если запрошенная сумма `> max_refundable_minor` → снимает заморозку и бросает `RefundBlockedByConsumedUsageException`, которую `BilliumPaymentGateway::refund()` транслирует в **`Commerz\Sales\Gateways\Exceptions\PaymentDeclined`** — `RefundWorkflow.php:114` перехватывает `PaymentDeclined` и чисто фиксирует **`RefundStatus::Failed`** (НИКОГДА `RefundStatus::Unknown`!) с **0 вызовами PSP**!
       - При успехе персистит строку в **`mkt_payment_refund_bindings (refund_reference VARCHAR(128) PK, payment_reference VARCHAR(128), order_id UUID NOT NULL, order_line_id UUID NOT NULL, return_id UUID NULL, seller_ref VARCHAR(191), freeze_token UUID UNIQUE, frozen_credits_minor BIGINT, max_refundable_minor BIGINT, state VARCHAR(32) CHECK IN ('frozen_pending_submit','submitted','settled','failed_released'), created_at TIMESTAMPTZ, updated_at TIMESTAMPTZ)`** в состоянии **`'frozen_pending_submit'`** ДО вызова PSP (`Audit B5 #4`)!
   - **Фаза 2 — Вызов PSP (`BillingPaymentPort::initiateRefund()`) и crash-safe восстановление `findRefund()` (`Audit B3 #4; Audit B4 #5; Audit B5 #4`):**
     - Проверив `$binding->paymentReference === $request->paymentReference`, `$binding->state !== 'failed_released'` и `$request->amount->amountMinor <= $binding->maxRefundableMinor` (при нарушении — `PaymentDeclined`!), `BilliumPaymentGateway::refund()` вызывает `BillingPaymentPort::initiateRefund(...)` под `freeze_token` (при `state === 'frozen_pending_submit'`, **НЕ** записывая `'submitted'` заранее!) и переводит binding в **`'submitted'`** **ТОЛЬКО ПОСЛЕ ответа PSP**!
     - Если PSP вернул терминальный `Failed` → `RefundAuthorizationPort::releaseFreeze()` возвращает кредиты в доступный остаток и переводит binding в **`'failed_released'`**.
     - Если PSP вернул `Pending` / `Unknown` (таймаут / потеря ответа) → **заморозка СОХРАНЯЕТСЯ** до подтверждённой сверки!
     - **`BilliumPaymentGateway::findRefund(string $reference)`** (`Audit B5 #4`):
       - Если провайдер вернул **`null`** (подтверждённое отсутствие возврата — например при падении процесса между записью `'frozen_pending_submit'` и отправкой в PSP!) и локальный binding находится в `'frozen_pending_submit'` ИЛИ `'submitted'` → **атомарно переводит binding в `'failed_released'` и вызывает `RefundAuthorizationPort::releaseFreeze()` ДО возврата `null`** в Commerz `RefundWorkflow` (который в `RefundWorkflow.php:170-179` терминально переводит возврат в `RefundStatus::Failed`)!
       - При обнаружении терминального `GatewayRefundStatus::Failed` также вызывает `RefundAuthorizationPort::releaseFreeze()` и переводит binding в `'failed_released'` (заморозка никогда не зависает!).
   - **Фаза 3 — Подтверждённый успех (`sales.refund_succeeded`) и точная семантика `GrantLedger::voidGrant()` (`Audit B3 #4`):**
     - `EdufyCommerceOutboxConsumer` вызывает `CommerceFulfillmentPort::finalizeFrozenRefund()` и переводит binding в `'settled'`, выпуская `Billium::CreditNote` и фискальный чек возврата 54-ФЗ (идемпотентно по `cmz:order:{order_id}:refund:{refund_id}`).
     - **Реальная сигнатура `GrantLedger::voidGrant()` (`GrantLedger.php:119,375`):** метод НЕ принимает `quantity` и закрывает 100% оставшегося `$free = QuotaStore::free($grant)` эффектом `kind = 'grant_void'`:
       - при возврате всего неизрасходованного остатка (например, `400/500`): один вызов `GrantLedger::voidGrant()` закрывает `400`;
       - при строгом частичном возврате подмножества `R < unused` (например, возврат `200` из `400` оставшихся): в **одной атомарной транзакции** выполняется `GrantLedger::voidGrant()` (закрывает `400`) + `GrantLedger::issueGrant(quantity: (string) ($unused - $R), replacedGrantId: $grantId, expiresAt: $origExpiresAt, priority: $origPriority)` — чистая дельта ровно `-200` с сохранением исходного срока и приоритета остатка!
   - **Обязательные тесты `P7.3`:** многострочный заказ с двумя возвратами разных строк через `cmz_refunds.return_id` → `cmz_return_lines.order_line_id` + отказ на многострочном заказе без `return_id` (`B5 #17`), краш после `'frozen_pending_submit'` → `findRefund()` с `null` освобождает freeze и переводит в `'failed_released'` (`B5 #4`), конкурентные `spend` и `refund` на одном гранте, потеря ответа PSP (`unknown` удерживает заморозку, а `findRefund()` при обнаруженном `Failed` её освобождает!), 0% использовано, 20% использовано (`400/500`), строгий частичный возврат (`200` из `400` → `voidGrant` + `issueGrant(replacedGrantId:)`), блокировка при активном hold, повторный refund!
3. **Групповая платёжная идентичность (`mkt_payment_group_allocations` — СТРОГО order-level!, `Audit B3 #14`):**
   - Для корзины с N продавцами `MultiOrderPlacementCoordinator` создаёт 1 `cmz_order_groups` (`order_group_id`) и N дочерних `cmz_orders`.
   - Единым владельцем внешнего платежа выступает `payment_group_ref` (`order_group:<group_id>`), а таблица `mkt_payment_group_allocations (payment_group_ref, order_group_id, order_id, seller_ref, allocated_minor, tax_minor, refunded_minor, external_payment_ref, state)` хранит **СТРОГО order-level** непересекающееся распределение (`UNIQUE (payment_group_ref, order_id)`, **БЕЗ `order_line_id`!**, `sum(allocated_minor) === total_minor`). Исполнение строк хранится отдельно в `mkt_order_line_fulfillments` (`UNIQUE (order_id, order_line_id)`).
4. **`BilliumB2bInvoiceGateway implements PaymentGateway`** (key `'billium_b2b_invoice'`, `P7.3`): вызывает `BillingPaymentPort::issueB2bInvoice(...)` (`Obligation` → `Invoice` → `LegalDocumentIssuer` → PDF в `Vaulter` с 402-ФЗ hold), возвращает `GatewayPaymentStatus::Pending` + ссылку на PDF; подтверждение выписки через `commerce.payments.reconcile` переводит заказ в `paid`.

### 3.2 `EdufyCommerceOutboxConsumer`, неизменяемый `paid_at` и единая таблица `mkt_order_line_fulfillments` (`Audit B2 #26, #27`)
`Commerz\Outbox\Data\IntegrationEvent` имеет поле **`$event->type`** (НЕ `$event->name`!), а payload событий не содержит массивов `lines` или `refunded_lines`:
1. **`$event->type === 'sales.payment_state_changed'` и `($event->payload['to'] ?? null) === 'paid'`:**
   - Загружает замороженный заказ (`cmz_orders`) и его строки (`cmz_order_lines`) по `$event->payload['order_id']`.
   - **Неизменяемый `paid_at` (`Audit B2 #27; B3 #15`):** читается СТРОГО из реальной таблицы Commerz **`cmz_order_events`** (`WHERE order_id = ? AND type = 'payment_state_changed' AND data->>'to' = 'paid' ORDER BY id ASC LIMIT 1` → `created_at`, 1:1 с `OrderJournal.php:36` и `OrderStatus.php:215`, с fallback на неизменяемый `$event->occurredAt` — **НОЛЬ `cmz_order_journal`** и НИКОГДА `cmz_orders.updated_at`!), чтобы при replay outbox срок гранта `expiresAt` и подпись `AdminProof` оставались побитово идентичными!
   - **Единая таблица и единый ключ исполнения строки (`B2 #26; B3 #14; B5 #12`):** **`mkt_order_line_fulfillments`** (`UNIQUE (order_id, order_line_id)` и `effect_key = 'cmz:order:{order_id}:line:{line_id}:fulfill'` UNIQUE) хранит `order_id`, `order_line_id`, `sellable_ref`, `downstream_ref NOT NULL` (`grant_uuid` / `assignment_id` / `purchase_id` / `shipment_dispatch_id`), `shipment_dispatch_id NULL`, `frozen_paid_at`, `line_total_minor`, `status CHECK (status IN ('fulfilled','awaiting_shipment'))` + `CHECK ((status = 'awaiting_shipment') = (shipment_dispatch_id IS NOT NULL))`.
   - **Все 5 веток исполнения + fail-closed на неизвестный тип (`Audit B5 #12`):**
     - `edufy.ai_pack:*` → `CommerceFulfillmentPort::fulfillAiCreditPackLine(...)` → `status = 'fulfilled'`, `downstream_ref = grantUuid` (целевой пул определяется строго из проверенной связки покупателя/школы и `target_segment`, не из клиентского metadata);
     - `edufy.tariff_plan:*` → `CommerceFulfillmentPort::fulfillTariffPlanLine(...)` → `status = 'fulfilled'`, `downstream_ref = assignmentId` + публикация `commerce.subscription.changed`;
     - **`edufy.listing:*`** (`B2 #27`) → `ListingFulfillmentService::fulfillListingLine(...)` → `status = 'fulfilled'`, `downstream_ref = purchaseId` (`mkt_purchases` + `CommissionResolver` + `mkt_author_ledger` с инвариантом `commission + net === gross`);
     - `edufy.tutor_pack:*` → `CommerceFulfillmentPort::fulfillTutorPackLine(...)` → `status = 'fulfilled'`, `downstream_ref = grantUuid` (грант `tutor.seconds@v1`);
     - **Физический мерч (`edufy.physical_merchandise:*` / physical `variant:*` с `kind = 'physical'` или `requires_shipping = true`, `Audit B5 #12`):** → `PhysicalShipmentFulfillmentPort::enqueueShipment(...)` → **`status = 'awaiting_shipment'`** с непустым **`shipment_dispatch_id`** (`downstream_ref = shipmentDispatchId`) — **НИКОГДА `'fulfilled'` с `null`-ссылкой**!
     - **Любой неизвестный тип sellable:** немедленный fail-closed отказ **`UnsupportedSellableFulfillmentTypeException`** (0 фиктивных записей `'fulfilled'`)!
   - Публикует в Edufy `carrier_outbox`: `commerce.order.paid` и (при наличии подписки) `commerce.subscription.changed`.
2. **`$event->type === 'sales.refund_succeeded'`:** финализирует пред-PSP заморозку через `CommerceFulfillmentPort::finalizeFrozenRefund(...)` с ключом `cmz:order:{$orderId}:refund:{$refundId}` (§3.1).
3. **Обязательный тест `P7.3`:** перехватывает реальные `IntegrationEvent` из `OrderStatus::announce()` и `RefundJournal::settled()` `Commerz`, проверяя все 5 типов строк (включая `edufy.listing`, физический мерч → `'awaiting_shipment'` с непустым `shipment_dispatch_id`, и fail-closed `UnsupportedSellableFulfillmentTypeException` на неизвестный sellable) и полную матрицу `E2E-14`.

### 3.3 `VaulterAssetResolver` (`files.commerce_assets.issue_read_grant`), `B2B`, `Subscriptions` и `PiiCipherPort` (`Audit B2 #34`)
- **`VaulterAssetResolver implements Commerz\Ports\Assets\Contracts\AssetResolverPort` (`B2 #34`):**
  - Существующая операция `files.references.visibility` проверяет `$request->caller->service === 'community'` (`ReferenceVisibilityHandler.php:45`) и **отклоняет вызовы от `commerce`**!
  - Для цифровых активов витрины и маркетплейса (`Commerz`) в `contracts/files/http/v1/operations.json` вводится отдельная owner-операция **`files.commerce_assets.issue_read_grant`** (допускает caller `commerce`, проверяет владение/покупку или публичность карточки в `school`/`platform` scope и возвращает короткоживущий расшифровывающий `stream_url`, `TTL <= 300s`). `VaulterAssetResolver` вызывает строго `files.commerce_assets.issue_read_grant` (а для закрывающих документов `Billing` используется `files.documents.issue_read_grant`).
- **`B2bHierarchySyncService`:** синхронизирует `Government` / `SchoolOrg` в `cmz_b2b_business_units` (глубина до 10) и `ApprovalFlows` → `EdufyB2bOrderPlacement` → `BilliumB2bInvoiceGateway` (интеграционная приёмка в `P7.3`).
- **`EdufyRenewalOrderCreator`:** формирует заказы продления через `Billium::Collection` (`ConsentBindingService` + `DunningCaseService`) с публикацией `commerce.subscription.changed` (`P7.3`).
- **`EdufyPiiCipherAdapter implements PiiCipherPort`:** AES-256-GCM + HMAC-SHA256 `blindIndex` (ключи из `FileSecrets`) для `Orders::erasePersonalData()` (152-ФЗ).
