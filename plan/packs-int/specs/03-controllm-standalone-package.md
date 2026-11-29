# Спецификация 03 — Самостоятельный пакет `ControLLM` (`/home/vostrikov/projects/packages/controllm`)

Эта спецификация описывает **отдельный многоразовый репозиторий и Packman `0.1.2`-пакет `axiomasoft/controllm`**, обеспечивающий **единый учёт трат токенов и модальностей ИИ, расчёт фактической себестоимости провайдеров (COGS) и детерминированную конвертацию в универсальные кредиты** для **Edufy** и **Agelto** (с полной обратной совместимостью с финансовым протоколом `Agelto`).

---

## 1. Граница ответственности `ControLLM` (Нулевое дублирование с `Tariffler` и `Billium`)

| Слой | Владелец | Что делает | Что НЕ делает |
|---|---|---|---|
| **Учёт ИИ-ресурсов, оценка, квитанции** | **`ControLLM`** | Подписанные Ed25519 иммутабельные rate-карты и политики конвертации; нормализаторы провайдеров (OpenAI, Gemini, Anthropic, AgentHub, AgyCli, Loqum, OCR/Embeddings); **двойная оценка на чистом BCMath** (`providerCost` **`NUMERIC(30,8)`** + `billableCreditsMinor` `NUMERIC(38,0)` + pre-flight cap `<= 10^15 micros` / `<= 10^28 credits minor`); совместный `OutputClampingCalculator` (output + reasoning + все оплачиваемые модальности с `$effectiveCombinedCap = min(requestedCombinedCap ?? hardMaxOutputTokens, hardMaxOutputTokens)`); durable intent-first леджер `cllm_metering_records` (**15 состояний**: `reserve_pending`, `reserve_denied`, `reserved`, `dispatching`, `settle_pending`, `overdraft_pending`, `release_pending`, `refund_pending`, `settled`, `settled_conservative`, `reconciled_overdraft`, `unknown`, `abandoned_unknown`, `platform_absorbed`, `released`) + раздельные ключи внешних эффектов (вкл. `external_refund_key` / `cllm_external_effect_intents` с `pending_credits_minor NUMERIC(38,0)`); row-locked `UnknownPolicyGuard` (`cllm_policy_accounts(account_key)`); аналитика COGS (`GROUP BY provider_currency`) и кредитов (`GROUP BY credit_scale`) | Не знает про тарифные планы, иерархии министерство→школа, делегирование квот, счета, акты, НДС, эквайринг |
| **Тарифы, иерархия и квоты** | **`Tariffler`** | Планы, делегирование, сублимиты, spillover-пулы, согласия overage, двухфазный `ReserveUsage` + `DispatchReservation::authorizeDispatch()`, `BillableFeed` | Не знает про токены и цены LLM — получает универсальные `credit` через **`ControLLM\Tariffler\AiCreditsMeterDefinition`** (`packages/tariffler`, регистрируется через Packman `$registrar->contributeSlot(MeterDefinition::class, 'controllm.ai_credits', AiCreditsMeterDefinition::class, priority: 0, key: 'ai.credits')` в `P4.6`) |
| **Деньги и документы** | **`Billium`** | AR-леджер, рейтинг overage (`unit = 'credit'`), счета/акты/УПД, 54-ФЗ, эквайринг | Не знает про токены и LLM-модели |
| **Бюджет смет Agelto** | **`Agelto`** | Выбор маршрута `AgentHub`/direct LLM, сметы, `EstimateWriter` | Подключает `ControLLM` через версионированные legacy-кодеки (`App\Dto\Llm\Requests\{PricingSnapshot,ProviderUsage,FinancialAmount}`), сохраняя 100% паритет с историческими JSON и `AgentHubReceiptPolicy` |

---

## 2. Структура репозитория и валидный `packman.json` (`Packman 0.1.2`)

Эталон валидного манифеста (проходит `packman/packages/devtools/resources/schemas/packman.schema.json`!): [examples/manifests/controllm-packman.json](../examples/manifests/controllm-packman.json).

> **Зависимость на `Tariffler` для `packages/tariffler` (`A2 #13`, `A2 #25`, `A3 #7`):** канонический путь bridge-пакета **`axiomasoft/controllm-tariffler`** — строго **`packages/tariffler`** (НЕ `packages/tariffler-bridge`!), consumers: `["commerce"]`, зависит строго от **`axiomasoft/controllm`**, `axiomasoft/controllm-contracts` и `axiomasoft/tariffler-quotas`, пинится **ТОЛЬКО в `P4.6`** (после объединения `work/E2.1` + `work/E4.2` в `P4.1`/`P4.2`). Поэтому в `private-packages.json` у `axiomasoft/controllm` consumers = **`["ai", "commerce"]`**! `packages/contracts` и `packages/core` от `Tariffler` **не зависят**!

```text
/home/vostrikov/projects/packages/controllm/
├── composer.json                              # Monorepo root (path repos на packages/* + ../packman/packages/* + объединённый ../tariffler/packages/*)
├── packman.json                               # schema_version: 1, profile: "modular-platform", валидные enum type (foundation|domain|integration|dev)
├── phpstan.neon                               # level: max + strict-rules
├── pint.json
├── phpunit.xml
├── packages/
│   ├── contracts/                             # axiomasoft/controllm-contracts (L1, profile: php-library, type: foundation, 0 Laravel/DB!)
│   │   ├── composer.json
│   │   └── src/
│   │       ├── Data/
│   │       │   ├── BillingMode.php            # enum: metered_api | subscription_quota | byok
│   │       │   ├── ConversionMode.php         # enum: reference_model_anchor | cost_multiplier | explicit_per_model_weights
│   │       │   ├── Modality.php               # enum: text | reasoning | audio_in | audio_out | image | embedding | ocr | cache_storage
│   │       │   ├── ModelSpec.php              # (provider, model, apiVersion, billingMode)
│   │       │   ├── NormalizedUsage.php        # 11 disjoint счётчиков (0..10^12) + unknown + usageConfirmed + usageDigest
│   │       │   ├── UpperBoundRequest.php      # Верхние границы ВСЕХ модальностей + provenModalities для pre-flight расчёта резерва
│   │       │   ├── ExactMonetaryAmount.php    # NUMERIC(30,8) decimal string + currency + scale (совместимо с Agelto FinancialAmount!)
│   │       │   ├── RateCardEntry.php          # Ставки (0..10^12) + supportsMaxOutputTokens + supportsMaxReasoningTokens + thinkingIncludedInOutput
│   │       │   ├── CreditPolicy.php           # Строгий discriminated union под 3 ConversionMode (+ опц. cost_multiplier_fallback)
│   │       │   ├── RateCardSnapshot.php       # Иммутабельный канонический JSON + digest + issuerKeyId + signature + validFrom/validUntil
│   │       │   ├── DualValuation.php          # (providerCostMicros, providerCostAmount30_8, providerCurrency, billableCreditsMinor, creditScale, reconciliationRequired)
│   │       │   ├── ClampingPlan.php           # (admitted, maxOutputTokens, maxReasoningTokens, estimatedCreditsMinor, reason)
│   │       │   ├── UsageReceipt.php           # Provider Receipt Contract v1.0 (отдельно от леджерного MeteringRecord!)
│   │       │   ├── VerifiedReceipt.php        # Проверенная квитанция: evidence_sha256 (raw bytes), usage_digest, confirmed_amount, usage(?NormalizedUsage), attempt_binding
│   │       │   └── AttributionContext.php     # Валидированный словарь: <= 32 не-null string записей, ключ <= 64B, значение <= 256B
│   │       ├── Codecs/
│   │       │   ├── AgeltoPricingSnapshotV1Codec.php  # 1:1 legacy JSON codec для App\Dto\Llm\Requests\PricingSnapshot (+ units, сырые байты, SHA-256)
│   │       │   └── AgeltoProviderUsageV1Codec.php    # 1:1 legacy 6-key codec + checked conversion в NormalizedUsage (<= 10^12)
│   │       ├── Contracts/
│   │       │   ├── UsageNormalizer.php        # #[Spi] normalize(array $rawPayload, ModelSpec $spec): UsageReceipt
│   │       │   ├── ReceiptPolicy.php          # #[Spi] assess(string $purpose, int $httpStatus, string $rawBody, AttemptBinding $binding): VerifiedReceipt
│   │       │   ├── IssuerSignatureVerifier.php# #[Spi] Ed25519SnapshotSigner / Ed25519SnapshotVerifier (строго Ed25519, ZERO HMAC!)
│   │       │   ├── QuotaDebitPort.php         # #[Spi] reserve / authorizeDispatch / capture / release / refund(QuotaRefundRequest): QuotaRefundResult / status / reconcileOverdraft
│   │       │   └── RateCardRepository.php     # #[Api] resolveActive / findByDigest
│   │       ├── Math/
│   │       │   ├── CanonicalJson.php          # RFC 8785 детерминированный JSON + SHA-256 (согласован с Agelto: {} vs [], UTF-8, big ints)
│   │       │   ├── DualValuationCalculator.php# Чистый BCMath (0 float, 0 unsafe (int) cast!, ceilMs, pre-flight bounds)
│   │       │   └── OutputClampingCalculator.php # Совместный расчёт (output + reasoning + все paid модальности)
│   │       └── Normalizers/
│   │           ├── OpenAiNormalizer.php
│   │           ├── GeminiNormalizer.php
│   │           ├── AnthropicNormalizer.php
│   │           ├── AgentHubReceiptNormalizer.php # 1:1 паритет с реальной Agelto AgentHubReceiptPolicy!
│   │           ├── AgyCliNormalizer.php          # Отдельный нормализатор CLI-вывода (cache_read_tokens / thinking_tokens)
│   │           ├── LoqumVoiceNormalizer.php      # Аудио STT/TTS (audioInputMs / audioOutputMs через точный ceilMs!)
│   │           └── OcrEmbeddingNormalizer.php    # OCR страницы + embeddings
│   ├── core/                                  # axiomasoft/controllm (L2, profile: laravel-package, type: domain)
│   │   ├── composer.json
│   │   ├── config/controllm.php
│   │   ├── database/migrations/
│   │   │   └── 2026_11_29_000001_create_controllm_tables.php
│   │   └── src/
│   │       ├── ControLLMServiceProvider.php   # Packman PluginRegistrar + strict opt-in auto_load_migrations === true
│   │       ├── ControLLMCorePlugin.php        # PluginManifest(id: 'controllm.core', databases: ['pgsql'])
│   │       ├── Configuration/ControLLMOptions.php
│   │       ├── Schema/ControLLMSchemaSets.php
│   │       ├── Catalog/RateCardManager.php    # Подписанные карты, запрет пересечения интервалов (EXCLUDE USING gist)
│   │       ├── Receipts/ReceiptStore.php      # Атомарное fsync-хранилище сырых конвертов (вне TX, pinned_receipt_sha256, verifySharedTopology)
│   │       ├── Ledger/ReservationCoordinator.php # Durable intent-first state machine (15 состояний + раздельные ключи эффектов вкл. refund)
│   │       ├── Ledger/UnknownPolicyGuard.php  # Row-locked SELECT FOR UPDATE на cllm_policy_accounts(account_key); HostPolicy (Agelto money vs Edufy credits)
│   │       └── Analytics/SpendAnalytics.php   # COGS строго GROUP BY provider_currency; Credits строго GROUP BY credit_scale
│   ├── tariffler/                             # axiomasoft/controllm-tariffler (L3, profile: laravel-package, type: integration; пинится в P4.6!)
│   │   ├── composer.json                      # requires axiomasoft/controllm + controllm-contracts + tariffler-quotas
│   │   └── src/
│   │       ├── ControLLMTarifflerServiceProvider.php
│   │       ├── ControLLMTarifflerPlugin.php   # requires: ['tariffler.quotas']; contributeSlot(MeterDefinition::class, 'controllm.ai_credits', AiCreditsMeterDefinition::class, priority: 0, key: 'ai.credits')
│   │       └── AiCreditsMeterDefinition.php   # implements Tariffler\Quotas\Contracts\MeterDefinition (version(): string => '1')
│   └── testkit/                               # axiomasoft/controllm-testkit (L4, profile: php-library, type: dev, dev_only: true)
```

---

## 3. Точная математика: чистый BCMath, 3 режима конвертации и совместный Clamping

Эталон реализации: [examples/php/controllm_rate_card_and_converter.php](../examples/php/controllm_rate_card_and_converter.php).
Схемы:
- RateCardSnapshot: [examples/contracts/controllm_rate_card.v1.schema.json](../examples/contracts/controllm_rate_card.v1.schema.json)
- NormalizedUsage (отдельный документ!): [examples/contracts/controllm_normalized_usage.v1.schema.json](../examples/contracts/controllm_normalized_usage.v1.schema.json)
- UsageReceipt (отдельный документ!): [examples/contracts/controllm_usage_receipt.v1.schema.json](../examples/contracts/controllm_usage_receipt.v1.schema.json)
- Agelto Legacy PricingSnapshot v1: [examples/contracts/controllm_pricing_snapshot_legacy_v1.schema.json](../examples/contracts/controllm_pricing_snapshot_legacy_v1.schema.json)

### 3.1 Нулевой `float`, выравнивание точности `NUMERIC(30,8)` и Pre-Flight Cap (`A2 #22`, `A2 #40`)
- Все счётчики модальностей в `NormalizedUsage` и `UpperBoundRequest` проверяются в диапазоне **`0..1_000_000_000_000` (`10^12`)**; все ставки в `RateCardEntry` и `explicit_weights` проверяются в диапазоне **`0..1_000_000_000_000` (`10^12`)**.
- **Никакого нативного сложения PHP `int`** (`$a + $b` может переполниться!) и **никакого небезопасного `(int) $bcString`** поверх `NUMERIC(38,0)`! Все промежуточные и итоговые значения (`providerCostMicros`, `billableCreditsMinor`, `upperBoundCreditsMinor`) хранятся и передаются как **строгие `numeric-string`** (`BCMath` scale `0` для minor/micros и scale `8` для **`NUMERIC(30,8)`** денежных сумм — 22 целых знака, до `10^21`, без расхождения между DTO, JSON Schema и БД!).
- **Pre-flight верхние границы ДО любого внешнего эффекта (`A2 #22`):** `DualValuationCalculator::assertPreFlightBounds()` отклоняет с `OverflowException` любую оценку/карту, для которой `maxEstimatedProviderCostMicros > 10^15` (`1000000000.00000000` — потолок Agelto) ИЛИ `maxEstimatedCreditsMinor > 10^28` (`NUMERIC(38,0)`), ещё ДО записи intent или сетевого вызова.
- **Потолочный перевод длительности аудио (`A2 #40`):** **НИКОГДА не использовать `bcmul($sec, '1000', 0)`** (он усекает `0.0001` s в `0` ms)! Все нормализаторы аудио обязаны вызывать `DualValuationCalculator::ceilMs(string $seconds): string`, сохраняющий всю дробную точность до потолочного округления (`'0.0001'` → `'1'` ms, `'0.0011'` → `'2'` ms, `'1.2345'` → `'1235'` ms).
- Приведение к PHP `int` допустимо только на адаптерной границе хоста, если внешний порт требует `int`, и строго через `CheckedInt::fromNumericString($str)` (бросает `OverflowException` при выходе за `PHP_INT_MAX`).

### 3.2 Точные формулы расчёта COGS (`providerCostMicros` и `providerCostAmount30_8`)
1. При `BillingMode::SubscriptionQuota` и `BillingMode::Byok`: расчётный `providerCostMicros = '0'`, `providerCostAmount30_8 = '0.00000000'`.
2. При `BillingMode::MeteredApi`:
   - `effectiveOutput = bcadd($outputTokens, $thinkingIncludedInOutput ? $reasoningTokens : '0', 0)`
   - `effectiveReasoning = $thinkingIncludedInOutput ? '0' : $reasoningTokens`
   - `tokenNumerator = uncachedInput * inputPerM + cachedInput * (cachedInputPerM ?? inputPerM) + cacheWrite * (cacheWritePerM ?? inputPerM) + effectiveOutput * outputPerM + effectiveReasoning * reasoningPerM + embeddingTokens * embeddingPerM`
   - `tokenMicros = ceil_div(tokenNumerator, '1000000')`
   - `audioMicros = ceil_div(audioInputMs * audioInPerMin, '60000') + ceil_div(audioOutputMs * audioOutPerMin, '60000')`
   - `unitMicros = imageUnits * perImage + ocrPages * perOcrPage + cacheStorageTokenHours * storagePerTokenHour + fixedCall + cacheCreate`
   - `providerCostMicros = tokenMicros + audioMicros + unitMicros`
   - `providerCostAmount30_8 = bcdiv(providerCostMicros, '1000000', 8)` *(100% совпадает с `App\Dto\Llm\Requests\PricingSnapshot::calculateActualCost()` на общем подмножестве входов!)*
3. **Поддержка подтверждённой провайдером суммы в `NUMERIC(30,8)` (суб-микро `0.00000001 USD`, нулевая стоимость и квитанции с `usage === null`, `A2 #20`):**
   - Если `VerifiedReceipt` содержит подтверждённую провайдером сумму `confirmed_amount` (`NUMERIC(30,8)`, например `'0.00000001'` или `'0.00000000'`):
     - В БД (`cllm_metering_records`) сохраняются **раздельно**: `confirmed_provider_cost_amount` (`NUMERIC(30,8)`), `estimated_provider_cost_amount` (`NUMERIC(30,8)`, если `usage !== null`), `usage_confirmed` (`bool`).
     - Допустимы **валидные нулевые исходы** (`confirmed_provider_cost_amount = '0.00000000'` даже при `billing_mode = 'metered_api'`, например подтверждённый `submit_rejected` / `CANCELLED` до биллинга).
     - **Явная семантика `usage === null` для ВСЕХ 3 политик конвертации (`A2 #20`):**
       - `reference_model_anchor`: конвертирует `confirmed_amount` напрямую в `billableCreditsMinor`.
       - `cost_multiplier`: конвертирует `confirmed_amount` напрямую в `billableCreditsMinor`.
       - `explicit_per_model_weights`: **НИКОГДА не выдумывает фиктивные счётчики токенов!** Если на карте задан опциональный `cost_multiplier_fallback`, конвертирует `confirmed_amount` через `cost_multiplier_fallback`; иначе выставляет **`reconciliation_required = true`** (`billableCreditsMinor = null`) и создаёт событие `reconciliation_required` для явной сверки!
     - Для перевода суб-микро `confirmed_amount` (`NUMERIC(30,8)`) в `billableCreditsMinor` без потери `0.00000001` используется эквивалентный целочисленный масштаб **`10^8` (`costNano100 = bcmul($amount30_8, '100000000', 0)`)** с делением на `100` внутри `ceil_div`:
       - `reference_model_anchor`: `ceil_div(costNano100 * marginBps * 10^creditScale, referenceCostMicrosPerCredit * 1_000_000)`
       - `cost_multiplier`: `ceil_div(costNano100 * (10_000 + markupBps) * 10^creditScale, creditPriceMicros * 1_000_000)`!

### 3.3 Три строго разграниченных режима `ConversionMode` (`oneOf` в JSON Schema, `A2 #5`!)

> **ЗАМОРОЖЕННАЯ СЕМАНТИКА `markupBps` (`A2 #5`):** во всех файлах программы (`P2.1`, `P2.2`, `Spec 03`, `controllm_rate_card.v1.schema.json`, `controllm_rate_card_and_converter.php`) `markupBps` — это **аддитивная наценка в базисных пунктах `0 .. 100_000`** с формулой **`ceilDiv(providerCostMicros * (10000 + markupBps) * 10^creditScale, 10000 * creditPriceMicros)`** (и эквивалентом в `10^-8` для суб-микро). При `markupBps = 0`: множитель `1.0000x`; при `markupBps = 1`: `1.0001x`; при `markupBps = 10000`: `2.0000x`!

| Режим `conversion_mode` | Обязательные параметры (`oneOf`) | Запрещённые параметры | Точная формула `billableCreditsMinor` (BCMath) | Поведение при `usage === null` (`confirmed_amount != null`) |
|---|---|---|---|---|
| **`reference_model_anchor`** *(дефолт Edufy)* | `reference_cost_micros_per_credit` (`1..10^12`), `margin_bps` (`10000..1000000`) | `credit_price_micros`, `markup_bps`, `explicit_weights` | `ceil_div(costNano100 * marginBps * 10^creditScale, referenceCostMicrosPerCredit * 1_000_000)` | Конвертирует `confirmed_amount` напрямую |
| **`cost_multiplier`** *(Agelto / direct markup)* | `credit_price_micros` (`1..10^12`), **`markup_bps` (`0..100000`)** | `reference_cost_micros_per_credit`, `margin_bps`, `explicit_weights` | `ceil_div(costNano100 * (10_000 + markupBps) * 10^creditScale, creditPriceMicros * 1_000_000)` | Конвертирует `confirmed_amount` напрямую |
| **`explicit_per_model_weights`** *(CLI-подписка `AgentHub`, фиксированные тарифы)* | `explicit_weights` — полный объект **всех 13 модальностей** (`input_per_million_minor`, `cached_input_per_million_minor`, `cache_write_per_million_minor`, `output_per_million_minor`, `reasoning_per_million_minor`, `embedding_per_million_minor`, `audio_input_per_minute_minor`, `audio_output_per_minute_minor`, `per_image_minor`, `per_ocr_page_minor`, `storage_per_token_hour_minor`, `fixed_call_minor`, `cache_create_minor`) + опционально `cost_multiplier_fallback` | `reference_cost_micros_per_credit`, `margin_bps`, `credit_price_micros`, `markup_bps` | `ceil_div(tokenWeightedMinorSum, 1_000_000) + ceil_div(audioInMs * audioInPerMinMinor, 60_000) + ceil_div(audioOutMs * audioOutPerMinMinor, 60_000) + imageUnits * perImageMinor + ocrPages * perOcrPageMinor + cacheStorageTokenHours * storagePerTokenHourMinor + fixedCallMinor + cacheCreateMinor` | Использует `cost_multiplier_fallback` (если задан) ИЛИ выставляет `reconciliation_required = true` (0 выдуманных токенов!) |

### 3.4 Совместный `OutputClampingCalculator` (Единая сигнатура, единые свойства `UpperBoundRequest` + эффективный совместный cap, `A2 #6`, `A3 #5`)
Единая каноническая сигнатура во всей программе (100% совпадает в `Spec 03`, `Spec 07`, `P2.2`, `P6.3` и `controllm_rate_card_and_converter.php`):
```php
public function clamp(
    RateCardSnapshot $card,
    CreditPolicy $policy,
    UpperBoundRequest $request,
    string $availableCreditsMinor, // numeric-string >= 0 (из commerce.reservations.budget_preview!)
): ClampingPlan
// Возвращает: ClampingPlan(admitted, maxOutputTokens, maxReasoningTokens, estimatedCreditsMinor, reason)
```
**Канонические свойства `UpperBoundRequest` (1:1 в `Spec 03`, `P2.2` и `controllm_rate_card_and_converter.php`):**
`inputTokensUpper`, `cachedInputTokensUpper`, `requestedMaxOutputTokens`, `requestedMaxReasoningTokens`, `requestedCombinedCap` (`?int`), `audioInputMsUpper`, `audioOutputMsUpper`, `imageUnitsUpper`, `cacheStorageTokenHoursUpper`, `safetyMarginBps` (`1..10_000`) *(плюс `cacheWriteTokensUpper`, `embeddingTokensUpper`, `ocrPagesUpper`, `inputTokenizerOverheadBps`, `hardStop`, `capabilities`, `provenModalities`)*.

**Инварианты доказанной верхней границы (`A2 #6`, `A3 #5`):**
1. **Проверка КАЖДОЙ оплачиваемой модальности под ОБОИМИ источниками цены (`$card->entry` И `$policy`) и двойная проверка capability (`A4 #5`):**
   - `explicit_per_model_weights` может тарифицировать `reasoning`, `image`, `audio`, `ocr` и т.д., даже когда провайдерская ставка = `0`!
   - При `$request->hardStop === true`:
     - если **ЛЮБАЯ** фиксированная оплачиваемая модальность (входная/мультимодальная) не имеет доказанной верхней границы в `$request->provenModalities`, калькулятор отказывает **fail-closed** исключением **`UnprovableUpperBoundException`**;
     - для оплачиваемого `output` (и совместного `reasoning` при `thinkingIncludedInOutput === true`) требуются **`true` на ОБОИХ объектах (`$entry->supportsMaxOutputTokens && $capabilities->supportsMaxOutputTokens`)**, а для раздельного `reasoning` (`!thinkingIncludedInOutput`) — **`$entry->supportsMaxReasoningTokens && $capabilities->supportsMaxReasoningTokens`**; если любой из флагов равен `false`, калькулятор возвращает fail-closed **`ClampingPlan(admitted: false, maxOutputTokens: 0, maxReasoningTokens: 0, estimatedCreditsMinor: '0', reason: 'unclampable_output_under_hard_stop' | 'unclampable_reasoning_under_hard_stop' | 'unclampable_joint_output_reasoning_under_hard_stop')`**!
2. **Эффективный совместный cap при `thinkingIncludedInOutput === true` (`A3 #5`):**
   - При `$entry->thinkingIncludedInOutput === true` эффективный совместный предел равен **`$effectiveCombinedCap = min($request->requestedCombinedCap ?? $capabilities->hardMaxOutputTokens, $capabilities->hardMaxOutputTokens)`**!
   - Калькулятор жёстко гарантирует:
     - `targetVisible <= min($request->requestedMaxOutputTokens, $effectiveCombinedCap)`,
     - `targetReasoning <= min($request->requestedMaxReasoningTokens, $effectiveCombinedCap)`,
     - **`targetVisible + targetReasoning <= $effectiveCombinedCap`** (например при `requestedCombinedCap = 100`, `requestedMaxOutputTokens = 100`, `requestedMaxReasoningTokens = 100`, `hardMaxOutputTokens = 1000` сумма обязана быть `<= 100`, а НЕ `200`!).
3. Входные текстовые токены (`inputTokensUpper`, `cachedInputTokensUpper`, `cacheWriteTokensUpper`) умножаются на `$request->inputTokenizerOverheadBps / 10000` (округление вверх `ceil_div`), а все прочие известные модальности (`audioInputMsUpper`, `audioOutputMsUpper`, `imageUnitsUpper`, `embeddingTokensUpper`, `ocrPagesUpper`, `cacheStorageTokenHoursUpper`, `fixedCall`, `cacheCreate`) включаются полностью в `baselineCreditsMinor` с проверкой `assertPreFlightBounds()`.
4. Если `bccomp($availableCreditsMinor, $baselineCreditsMinor, 0) < 0` → возвращается `ClampingPlan(admitted: false, ..., reason: 'insufficient_credits_for_input')` (LLM не вызывается!).
5. Из оставшегося бюджета `budgetCeiling = baseline + floor((available - baseline) * safetyMarginBps / 10000)` бинарным поиском находится максимальная **совместная пара `(maxOutputTokens, maxReasoningTokens)`**, для которой `DualValuationCalculator::evaluate($card, $policy, $worstCaseJointUsage)->billableCreditsMinor <= $budgetCeiling` и соблюдены pre-flight лимиты (`<= 10^15 micros`, `<= 10^28 credits minor`)!
6. **`budget_preview` до `reserve_v2` (для `E2E-11`):** перед вызовом `commerce.reservations.reserve_v2` клиент `AiCore` запрашивает read-only **`commerce.reservations.budget_preview`**, получает доступный `available_credits_minor` и `hard_stop`, выполняет `OutputClampingCalculator::clamp(...)`, и при `admitted === true` резервирует **уже зажатую доказанную верхнюю границу**!

---

## 4. Подписанные Rate-карты (СТРОГО Ed25519), `VerifiedReceipt`, Durable Intent-First State Machine и PG 19 DDL

Эталонный SQL: [examples/migrations/controllm_0001_rate_cards_and_metering.sql](../examples/migrations/controllm_0001_rate_cards_and_metering.sql).

### 4.1 Доверенный издатель `RateCardSnapshot` (СТРОГО Ed25519 ONLY, `B3 #13`) и запрет пересечения интервалов
1. **SHA-256 digest ≠ авторизация цены:** клиент не имеет права прислать самодельный `rate_card_snapshot_json` с валидным SHA-256!
2. **Единый алгоритм подписи — СТРОГО Ed25519 (`Ed25519SnapshotSigner` / `Ed25519SnapshotVerifier`, ZERO HMAC!):**
   - Каждая публикация `RateCardSnapshot` (в `cllm_rate_cards` / `cllm_credit_policies` и в Wire-полезной нагрузке `rate_card_snapshot_signed`) подписывается detached-подписью `sodium_crypto_sign_detached` над **замороженным каноническим UTF-8 транскриптом**:
     ```text
     controllm.rate_card_snapshot.v1\n{issuer_id}\n{issuer_key_id}\n{issued_at}\n{valid_until}\n{snapshot_sha256}\n{canonical_snapshot_json}
     ```
   - `snapshot_sha256 === hash('sha256', $canonicalSnapshotJson)`, подпись передаётся в `signature_base64` и проверяется через `sodium_crypto_sign_verify_detached()` по публичному Ed25519-ключу `(issuer_id, issuer_key_id)` из доверенного keyring.
3. **Проверка на `reserve` (в `Commerce` и `AiCore`):**
   - `Ed25519SnapshotVerifier::verify()` по доверенному keyring (или прямое чтение из доверенного локального каталога `cllm_rate_cards`/`cllm_credit_policies` по digest).
   - Проверка совпадения `provider`, `model`, `currency`, `credit_scale`, `billing_mode` и действия окна `valid_from <= clock_timestamp() < valid_until`.
4. **Проверка на `settle`:** расчёт факта **ОБЯЗАН** использовать точно те `rate_card_digest` и `credit_policy_digest`, которые были зафиксированы в записи при `reserve` (никакой подмены карты после отправки!).
5. **Запрет пересечения интервалов (`resolveActiveSnapshot`):** на `cllm_rate_cards` и `cllm_credit_policies` стоит PostgreSQL `EXCLUDE USING gist (slug WITH =, tstzrange(valid_from, valid_until, '[)') WITH &&)` — в каждый момент времени для `slug` существует не более одной активной версии!

### 4.2 Разделение `usage_receipt.v1` vs `cllm_metering_records`, `pinned_receipt_sha256` и `verifySharedTopology` (`A2 #19`, `A2 #21`, `A3 #11`)
1. **Чёткое разделение двух контрактов (`A2 #19`, `A3 #11`):**
   - **Provider Receipt Contract** (`controllm_usage_receipt.v1.schema.json`): `schema_version: "1.0"`, `outcome: "success" | "billed_error" | "unknown"`, `confirmed_amount: {amount, currency, scale} | null`, `usage_verified: bool`, `usage: NormalizedUsage | null` (**1:1 со схемой `controllm_normalized_usage.v1.schema.json`, включая `schema_version`, `usage_confirmed`, `usage_digest`!**), `attempt_binding: {physical_call_id (uuid), logical_request_id (uuid), request_epoch, reservation_id, dispatch_fence}`, `evidence_sha256`, `usage_digest`.
   - **Ledger Settlement Record** (`cllm_metering_records` SQL-таблица + `MeteringRecord` DTO): `call_id`, `physical_call_id`, `state` (**15 состояний**), `confirmed_provider_cost_amount` (`NUMERIC(30,8)`), `usage_confirmed`, `reserved_credits_minor`, `actual_credits_minor`, `settled_credits_minor`, `overdraft_credits_minor`, `refunded_credits_minor`, `absorbed_credits_minor`, раздельные ключи внешних эффектов (вкл. `external_refund_key`), колонки ревизии факта (`external_fact_id`, `external_usage_revision`, `external_usage_revision_digest`), `pinned_receipt_sha256`, `evidence_sha256`, `settled_at`, `reconciled_at`.
2. **Атомарная запись и закрепление `pinned_receipt_sha256` (`A2 #21`):**
   - Сырой ответ провайдера записывается в `ReceiptStore` **строго вне активной SQL-транзакции** (`fsync` temp → atomic `link()` → `fsync` dirs) в каноническом 8-ключевом конверте (`version: 1`, `physical_call_id`, `logical_request_id`, `request_epoch`, `send_authorization_token`, `purpose`, `status`, `body`, лимит `16 MiB`).
   - **`evidence_sha256`** = `hash('sha256', $rawEnvelopeBytes)` закрепляется в **`cllm_metering_records.pinned_receipt_sha256`**; при каждом последующем `ReceiptStore::inspect()` пересчитанный SHA-256 сверяется с `pinned_receipt_sha256` (подмена файла на диске немедленно отклоняется!).
   - **`usage_digest`** = `CanonicalJson::hash($normalizedUsage->toArray())` (хранится отдельно от `evidence_sha256`, `null` если `usage === null`).
   - **`call_id` (логический вызов леджера) и `physical_call_id` (попытка провайдера) разделены:** `attempt_binding.physical_call_id` сверяется строго с `cllm_metering_records.physical_call_id` (а НЕ с `call_id`!).
   - `ReceiptStore::verifySharedTopology()` проверяет общий single-host volume `app_storage:/var/www/html/storage` для реальных ролей контейнеров Agelto: **`['app', 'horizon', 'process-reconciler']`**!
3. **Запрет подстановки голой 64-hex строки:** передача произвольной строки `/^[a-f0-9]{64}$/` без `VerifiedReceipt`, привязанного к текущему `physical_call_id` + `dispatch_fence`, **отклоняется** на `settle` / overdraft / refund reconciliation (`S9`)!

### 4.3 Durable Intent-First State Machine (15 точных состояний + 9 операций Commerce v2 + SQL-триггер переходов, `A3 #1, #2, #13, #23; A5 #1–#5`)
Полное 1:1 соответствие с [examples/migrations/controllm_0001_rate_cards_and_metering.sql](../examples/migrations/controllm_0001_rate_cards_and_metering.sql) и `P2.3`.
Для **КАЖДОГО** внешнего эффекта (`reserve`, `dispatch`, `capture`, `overdraft`, `release`, `refund`) ДО сетевого I/O в БД фиксируются:
- собственный идемпотентный ключ (`external_reserve_key`, `external_dispatch_key`, `external_capture_key`, `external_overdraft_key`, `external_release_key`, `external_refund_key`),
- `pending_request_digest`, `pending_evidence_sha256`, **`pending_credits_minor NUMERIC(38,0)`** (строго для ВСЕХ кредитных сумм `reserve`/`capture`/`overdraft`/`refund` до `10^28` — **НИКОГДА не писать кредитные единицы в `pending_amount_numeric NUMERIC(30,8)`**, который опционален исключительно для USD-свидетельства провайдера!) + отдельная строка в **`cllm_external_effect_intents`**,
- все терминальные `CHECK`-ограничения на `cllm_metering_records` (`settled`, `settled_conservative`, `reconciled_overdraft`, `released`, `reserve_denied`, `refund_pending`, `platform_absorbed`) содержат явные предикаты **`IS NOT NULL` для КАЖДОГО операнда** (защита от 3-значной логики PostgreSQL `UNKNOWN`, `A3 #23`), причём **`settled`, `reconciled_overdraft` и `platform_absorbed` жёстко требуют `reconciled_at IS NOT NULL`** (`A5 #3`!),
- PostgreSQL `BEFORE UPDATE` триггер **`trg_cllm_metering_records_enforce_transitions` (`cllm_metering_records_enforce_transitions()`)** принуждает точную матрицу переходов на уровне БД (`A5 #4`, `A5 #5`): терминальные состояния (`settled`, `reconciled_overdraft`, `platform_absorbed`, `released`, `reserve_denied`) **иммутабельны**, `platform_absorbed` допустим **СТРОГО** из `unknown | abandoned_unknown` (прямой SQL `UPDATE` `reconciled_overdraft → platform_absorbed` отклоняется!), а прямой переход `settled_conservative → settled` допустим **СТРОГО** при `actual === reserved` с нулевым денежным эффектом!

| Шаг | Локальное состояние (`cllm_metering_records.state`) | Ключ внешнего эффекта & Вызов (`QuotaDebitPort` / 9 операций Commerce v2) | Правило восстановления при падении ДО/ПОСЛЕ внешнего ответа (5-ключевой `status_v2`, `A5 #2`) |
|---|---|---|---|
| **1a. Reserve Intent** | `INSERT ... state = 'reserve_pending'` (`call_id`, `physical_call_id`, `logical_request_id`, `request_epoch`, `operation_id`, `external_reserve_key`, `pending_request_digest`, `pending_credits_minor = reserved_credits_minor`) + `cllm_external_effect_intents(effect_kind='reserve')` — **COMMIT до сети!** | `external_reserve_key` → `commerce.reservations.reserve_v2` | При таймауте/падении до CAS `reserve_pending → reserved`: `recoverPendingIntents()` вызывает **`commerce.reservations.status_v2({external_reserve_key})`** (читает `reserve_effect`); если Commerce возвращает `not_found` (или при повторе до получения локального `reservation_id`), идемпотентно повторяет **`commerce.reservations.reserve_v2`** с тем же `external_reserve_key` (`A4 #4`) |
| **1b. Reserve Denied** | При синхронном дефинитивном отказе резерва (до создания холда): CAS **`reserve_pending → reserve_denied`** (`external_reserve_key = NULL`, `external_release_key = NULL`, `external_reservation_ref = NULL`, `settled_credits_minor = 0`, `overdraft_credits_minor = 0`) | Внешний холд не создан (`cllm_external_effect_intents.status = 'failed'`) | Терминальное иммутабельное состояние (отличается от `released`, который требует `external_reserve_key IS NOT NULL AND external_release_key IS NOT NULL`, `A3 #1`!) |
| **2. Reserved** | CAS `reserve_pending → reserved` (`external_reservation_ref`, `external_state_version`, `lease_expires_at`) | Нет (ждёт dispatch, `renew_v2` или pre-dispatch `release_v2`) | — |
| **3. Authorize Dispatch** | CAS `reserved → dispatching` (`external_dispatch_key`, `dispatch_fence: int`, `attempt_no`, `dispatched_at = clock_timestamp()`) + `cllm_external_effect_intents(effect_kind='dispatch')` — **COMMIT строго ДО egress к LLM!** | `external_dispatch_key` → `commerce.reservations.authorize_dispatch` → `Tariffler::DispatchReservation::prepareDispatch()` + `executePreparedDispatch()` | **Запрет повторной отправки (`B2 #2`):** `AiCore` проверяет `if ($result->replayed)` (НЕ запускает egress при `Edufy-Idempotent-Replay: true`!) и фиксирует одноразовый локальный CAS до вызова провайдера; после `dispatching` `release` **запрещён** (`S10`)! |
| **4a. Normal Settle** | CAS `dispatching → settle_pending` (`external_capture_key`, `pending_request_digest`, `pending_evidence_sha256`, `pending_credits_minor = actual`) + `cllm_external_effect_intents(effect_kind='capture')` → внешний `capture_v2(settlement_mode='confirmed', overdraft_follows=false)` → CAS `settle_pending → settled` (`evidence_sha256 = $verifiedReceiptDigest`, `actual <= reserved_credits_minor`, `settled = actual`, `overdraft = 0`, `refunded = 0`, `confirmed_provider_cost_amount`, `settled_at = clock_timestamp()`, **`reconciled_at = clock_timestamp()`**, очистка `pending_* = NULL`, `A4 #3`, `A5 #3`) | `external_capture_key` → `commerce.reservations.capture_v2` (`settlement_mode: 'confirmed'`, `overdraft_follows: false` → `state: 'settled'`) | Сбой в `settle_pending` восстанавливается по **`commerce.reservations.status_v2({external_capture_key})`** (`capture_effect`); повтор с тем же digest/evidence/credits идемпотентен, с конфликтующим — `409 SettlementConflictException` (включая пока `settle_pending`!) |
| **4b. Overdraft Settle (2 независимых эффекта, `A5 #2`!)** | 1) CAS `dispatching → settle_pending` (`external_capture_key`, `pending_evidence_sha256`, `pending_credits_minor = reserved_credits_minor`) → внешний `capture_v2(settlement_mode='confirmed', overdraft_follows=true, actual_credits_minor=reserved)` → `state: 'captured_for_overdraft'` → 2) CAS `settle_pending → overdraft_pending` (`external_overdraft_key`, `pending_evidence_sha256`, `pending_credits_minor = actual - reserved`) + `cllm_external_effect_intents(effect_kind='overdraft')` → внешний **`commerce.reservations.record_overdraft_v2`** → 3) CAS `overdraft_pending → reconciled_overdraft` (`evidence_sha256 = $verifiedReceiptDigest`, `actual_credits_minor = actual`, `settled_credits_minor = actual`, `overdraft_credits_minor = actual - reserved`, `confirmed_provider_cost_amount`, `settled_at = clock_timestamp()`, `reconciled_at = clock_timestamp()`, очистка `pending_* = NULL`, `A4 #3`, `A5 #3`!) + append-only `cllm_reconciliation_events(event_kind='overdraft_recorded')` | 1) `external_capture_key` → `commerce.reservations.capture_v2` (`settlement_mode: 'confirmed'`, **`overdraft_follows: true`** → `captured_for_overdraft`); 2) `external_overdraft_key` → **`commerce.reservations.record_overdraft_v2`** (`SettleUsage::prepareRecord()` + `executePreparedRecord()` → `reconciled_overdraft`) | **Независимое восстановление обоих эффектов (`A2 #4`, `A5 #2`):** `status_v2({external_capture_key})` проверяет `capture_effect`, а падение в `overdraft_pending` восстанавливает **ТОЛЬКО** шаг 2 по **`status_v2({external_overdraft_key})`** (`overdraft_effect`) / повтору `record_overdraft_v2`; требуется `VerifiedReceipt` с совпадением `physical_call_id` + `dispatch_fence` + `pinned_receipt_sha256` (`S9`)! |
| **4c. Timeout / Unproven Outcome** | CAS `dispatching → unknown` (при истечении окна reconciliation — `abandoned_unknown`) | Резерв у владельца остаётся в `pending_reconciliation` (холд НЕ освобождается!) | `UnknownPolicyGuard` учитывает запись в экспозиции |
| **4d. Conservative Settlement & Late Reconciliation (`<`, `===`, `>`, `A3 #2`, `A4 #1`, `A4 #3`, `A5 #1`, `A5 #2`, `A5 #5`)** | CAS `dispatching \| unknown → settle_pending → settled_conservative` (`settled = reserved_credits_minor`, `overdraft = 0`, сохраняются возвращённые Commerce **`external_fact_id`**, **`external_usage_revision = 1`**, **`external_usage_revision_digest`**) + событие `conservative_settlement`. При позднем `VerifiedReceipt`: (i) **`actual < reserved`** (напр. `60 < 100` → возврат `40`): Write 1 CAS **`settled_conservative → refund_pending`** (`external_refund_key`, `pending_evidence_sha256 = $digest`, `pinned_receipt_sha256 = $digest`, `actual_credits_minor = '60'`, `pending_credits_minor = '40'`, `cllm_external_effect_intents(effect_kind='refund')`) → внешний `EdufyCommerceDebitAdapter::refund()` → **`commerce.reservations.refund_v2`** (`fact_id`, `predecessor_revision`, `predecessor_digest`, `final_actual_credits_minor = '60'`, `refund_credits_minor = '40'`, split-phase Tariffler **`CorrectUsage::prepareCorrection()` + `executePreparedCorrection()`** возвращает `40` кредитов в исходный funding pool/grant!) → Write 2 CAS **`refund_pending → settled`** (`evidence_sha256 = $digest`, `settled_credits_minor = '60'`, `refunded_credits_minor = '40'`, `overdraft_credits_minor = '0'`, **`external_usage_revision = 2`**, **`external_usage_revision_digest = $rev2Digest`**, `confirmed_provider_cost_amount`, `settled_at = COALESCE(settled_at, clock_timestamp())`, `reconciled_at = clock_timestamp()`, очистка `pending_* = NULL`) + событие **`receipt_reconciliation`**; (ii) **`actual === reserved`** (напр. `100 === 100`, нулевой денежный эффект, `A5 #5`!): прямой атомарный локальный CAS **`settled_conservative → settled`** (`evidence_sha256 = $digest`, `pinned_receipt_sha256 = $digest`, `confirmed_provider_cost_amount`, `actual_credits_minor = reserved_credits_minor`, `settled_credits_minor = reserved_credits_minor`, `refunded_credits_minor = '0'`, `overdraft_credits_minor = '0'`, `settled_at = COALESCE(settled_at, clock_timestamp())`, `reconciled_at = clock_timestamp()`, **0 дополнительных вызовов Commerce!**) + событие **`receipt_reconciliation`**; (iii) **`actual > reserved`**: `settled_conservative → overdraft_pending` → **`commerce.reservations.record_overdraft_v2`** → `reconciled_overdraft` (`evidence_sha256 = $digest`, `reconciled_at = clock_timestamp()`, очистка `pending_* = NULL`) + событие **`receipt_reconciliation`**! | `external_capture_key` → `commerce.reservations.capture_v2` (`settlement_mode: 'conservative'`, `conservative_reason: 'unknown_outcome'`, БЕЗ `provider_receipt_proof`/`confirmed_breakdown`); при `actual < reserved` — `external_refund_key` → **`commerce.reservations.refund_v2`**; при `actual === reserved` — **0 вызовов Commerce**; при `actual > reserved` — `external_overdraft_key` → **`commerce.reservations.record_overdraft_v2`** | Сбой в `refund_pending` восстанавливается детерминированно по **`commerce.reservations.status_v2({external_refund_key})`** (`refund_effect`) / повтору `refund_v2`; сбой в `overdraft_pending` — по **`status_v2({external_overdraft_key})`** (`overdraft_effect`) / повтору `record_overdraft_v2` — НИКОГДА не переиспользуется `external_capture_key`! |
| **4e. Platform Absorbed (`A4 #21`, `A5 #4`)** | CAS **`unknown \| abandoned_unknown → platform_absorbed`** *(ТОЛЬКО из `unknown` или `abandoned_unknown` — переходы из `reconciled_overdraft` и любого терминального состояния **ЗАПРЕЩЕНЫ на уровне SQL-триггера `trg_cllm_metering_records_enforce_transitions`**! Любое коммерческое списание после `reconciled_overdraft` оформляется через credit note / корректировку в Billium!)* с жёстким SQL `CHECK`: **`settled_credits_minor = 0 AND overdraft_credits_minor = 0 AND refunded_credits_minor = 0 AND absorbed_credits_minor = reserved_credits_minor AND absorbed_credits_minor > 0 AND reconciled_at IS NOT NULL AND evidence_sha256 IS NOT NULL`** + аудит-событие `platform_absorbed` | Завершающее закрытие экспозиции; списание с клиента строго `0`, вся сумма резерва поглощается платформой | Терминальное иммутабельное состояние (любое последующее `UPDATE` отклоняется SQL-триггером!) |
| **4f. Release (strictly pre-dispatch!)** | CAS `reserved → release_pending` (`external_release_key`, `pending_request_digest`, `dispatched_at IS NULL`) + `cllm_external_effect_intents(effect_kind='release')` → внешний `release_v2` → CAS `release_pending → released` (`external_reserve_key IS NOT NULL AND external_release_key IS NOT NULL`; **ЗАПРЕЩЕНО** из `dispatching`/`unknown`, из `reserve_pending` и напрямую `reserved → released` — принуждается SQL-триггером!) | `external_release_key` → **`commerce.reservations.release_v2`** | Сбой в `release_pending` восстанавливается через `commerce.reservations.status_v2({reservation_id})` (или `{external_reserve_key}`) + идемпотентный повтор `commerce.reservations.release_v2` с тем же `external_release_key` |

### 4.4 Row-Locked `UnknownPolicyGuard` (`cllm_policy_accounts(account_key)`) и Аналитика (`SpendAnalytics`)
1. **Race-free блокировка (`A3 #1`):** перед проверкой и созданием нового `reserve_pending` `UnknownPolicyGuard` выполняет `SELECT * FROM cllm_policy_accounts WHERE account_key = ? FOR UPDATE` (с `SET LOCAL lock_timeout = '2s'`). Две конкурентные гонки **не могут** одновременно пропустить последний слот!
2. **Параметризация по политике хоста (`UnknownPolicy`):**
   - **Agelto policy (`agelto_money`):** `account_key = "account:{$accountId}:{$currency}"`, `scope_kind = 'account'`, `dimension_key = $currency`, `unit_kind = 'currency_micros'`; считает **distinct `logical_request_id`** в состояниях `('unknown', 'abandoned_unknown')`; проверяет `unknown_count_threshold` (`account_unknown_hold`) и денежный `hard_exposure_cap`, корректно обрабатывая `newExposure === '0.00000000'` и `alreadyReserved === true`.
   - **Edufy policy (`edufy_credits`):** `account_key = "tenant:{$tenantRef}:scale:{$creditScale}"`, `scope_kind = 'tenant'`, `dimension_key = "scale:{$creditScale}"`, `unit_kind = 'credit_minor'`; считает distinct `logical_request_id` в `('unknown', 'abandoned_unknown')`; проверяет `unknown_count_threshold` и `hard_exposure_cap` (`NUMERIC(38,0)`).
3. **Группировка в `SpendAnalytics`:**
   - Денежный COGS (`confirmed_provider_cost_amount`, `estimated_provider_cost_amount`) **всегда** агрегируется с `GROUP BY provider_currency` (никогда не складываются USD и RUB!).
   - Универсальные кредиты (`actual_credits_minor`, `settled_credits_minor`, `overdraft_credits_minor`) **всегда** агрегируются с `GROUP BY credit_scale`!

---

## 5. Полный контракт совместимости с `Agelto` (`App\Dto\Llm\Requests\*`, `A2 #2`, `A2 #20`, `A2 #21`)

1. **Точный namespace Agelto:** `App\Dto\Llm\Requests\{PricingSnapshot, ProviderUsage, FinancialAmount}`, `App\Services\Llm\Providers\AgentHubReceiptPolicy`, `App\Services\Llm\Execution\ReceiptStore`, `App\Repositories\Llm\Request\FinancialReservationRepository`.
2. **Версионированные Legacy Codecs (`packages/contracts/src/Codecs/`, `A2 #2`):**
   - **`AgeltoPricingSnapshotV1Codec`** (схема [controllm_pricing_snapshot_legacy_v1.schema.json](../examples/contracts/controllm_pricing_snapshot_legacy_v1.schema.json)):
     - Включает обязательное поле **`"units": "microcurrency_per_million_tokens"`** (дословно из `PricingSnapshot.php:62`!).
     - Точные диапазоны Agelto: **`0 .. 1_000_000_000_000`** для всех 10 обязательных и 1 опционального (`cached_input_per_million`) целых полей (включая `fixed_charge` и `cache_create_charge`!), `purpose ∈ {generate, cache_create, cache_refresh, cache_storage, file_upload, lookup}`, `valid_until` — непустая строка, разбираемая `strtotime()`, `upper_bound` — `^[0-9]{1,16}\.[0-9]{8}$` (`<= 10^15` micros).
     - При восстановлении legacy JSON **сохраняются исходные сырые байты и канонический SHA-256** без переформатирования!
   - **`AgeltoProviderUsageV1Codec`**: восстанавливает и сериализует строго 6 ключей `ProviderUsage::restore()` (`uncached_input`, `cached_input`, `output`, `thinking`, `cache_storage_token_hours`, `unknown`) и выполняет **явную проверяемую конвертацию** в `NormalizedUsage` (`0..10^12`) с явным отказом (`OverflowException`), если исторический `ProviderUsage` превышает новый верхний предел!
3. **Реальный формат `AgentHubReceiptNormalizer` (1:1 с `AgentHubReceiptPolicy.php`, `A2 #20`):**
   - Декодирует внешнее тело HTTP-ответа, извлекая **строку** `$body['receipt']` (вложенный JSON) и проверяет:
     - Не-`Generate` purpose → `Unknown` (`agenthub/1:charge_unproven`).
     - `isSubmitRejection()` (`400..499 \ {408, 409, 425, 429}` + непустой JSON `error.code`) → `BilledError`, `confirmed_amount = '0.00000000'`.
     - `$httpStatus === 200`, точный перечень терминальных статусов из `AsyncOperationAck::TERMINAL` (`['completed', 'failed', 'validation_failed', 'cancelled', 'unknown_outcome']`, регистронезависимая проверка `in_array(strtolower($status), ..., true)` + требование UPPERCASE `$status === strtoupper($status)` + `$status !== 'UNKNOWN_OUTCOME'`), `$receipt['cost_confirmed'] === true`, `$body['failover_policy'] === 'none'`.
     - `attempts` — список, уникальные строковые `attempt_id`, `account_id === $receipt['actual_account_id']`, `status !== 'UNKNOWN_OUTCOME'`, сумма `attempts[*].cost_usd` (scale 8) строго равна `$receipt['total_cost_usd']` (`NUMERIC(30,8)`).
     - `billing_mode ∈ {'subscription_quota', 'metered_api'}` (при `subscription_quota` сумма обязана быть `'0.00000000'`; при `metered_api` пустой `attempts` разрешён только для `FAILED`/`CANCELLED`).
     - **Паритет при неверном `result_sha256` (`AgentHubReceiptPolicy.php:72-74`):** исход `Success` тогда и только тогда, когда `status === 'COMPLETED'`, `$body['result']` — строка, и `hash('sha256', $body['result']) === $receipt['result_sha256']`; **при `cost_confirmed === true` и неверном `result_sha256` возвращается `BilledError` с сохранением подтверждённой стоимости `$cost`** (НЕ `Unknown`!).
     - Извлечение `usage` (если присутствует): целые `0..10^9` из `input_tokens`, **`cached_read_tokens`**, `output_tokens`, **`reasoning_tokens`** → `uncached = max(0, input - cached)`, `output = max(0, output - reasoning)`; если `usage` отсутствует при подтверждённой цене — `usage = null, usage_verified = false`, и конвертация выполняется по явным правилам §3.2/§3.3 для всех 3 политик!
4. **Отдельный `AgyCliNormalizer`:** обслуживает прямые CLI-вызовы (`usage.cache_read_tokens` / `usage.thinking_tokens` без `receipt`/`attempts`/`failover_policy`) и **не смешивается** с `AgentHubReceiptNormalizer`.
5. **Единый `CanonicalJson` (RFC 8785 / паритет с Agelto):** строгая сохранность пустого объекта `{}` vs пустого массива `[]`, unescaped UTF-8 Unicode (`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`), сортировка ключей ассоциативных массивов по байтовому порядку `SORT_STRING`, одинаковые SHA-256 хеши с `Agelto` на золотом наборе фикстур (включая `{}`/`[]`, кириллицу/эмодзи и 38-значные строковые числа).
