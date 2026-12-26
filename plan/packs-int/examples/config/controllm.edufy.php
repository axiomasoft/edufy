<?php

declare(strict_types=1);
use AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter;

/**
 * Эталон конфигурации ControLLM в apps/ai/config/controllm.php
 * (в Agelto используется аналогичная конфигурация с host_policy = 'agelto_money'
 *  и AgeltoBudgetPeriodDebitAdapter).
 */
return [
    'connection' => env('DB_CONNECTION', 'pgsql'),
    'table_prefix' => 'cllm_',
    'lock_timeout_ms' => 2000,
    'credit_scale' => 4, // 1.0000 credit = 10_000 minor units (совпадает с Edufy CreditUnits::SCALE и Tariffler)
    'default_currency' => 'USD',
    'default_conversion_mode' => 'reference_model_anchor',
    'signature' => [
        'algorithm' => 'ed25519',
        'require_non_empty_keyring' => true,
        'issuers' => [
            // Публичные ключи Ed25519 (base64, 32 байта) поставляются через FileSecrets (никогда не в git!)
            'edufy-rate-card-authority' => [
                'rc-ed25519-2026-q4' => env('CONTROLLM_ED25519_PUBKEY_2026_Q4', ''),
            ],
        ],
    ],
    'clamping' => [
        'input_tokenizer_overhead_bps' => 10500, // +5% запас СВЕРХУ на погрешность локального токенизатора
        'output_safety_margin_bps' => 9500,      // 95% оставшегося бюджета доступно под совместный output + reasoning
        'reject_unclampable_under_hard_stop' => true,
        'reject_unbounded_reasoning_under_hard_stop' => true,
    ],
    'unknown_policy' => [
        'host_policy' => 'edufy_credits', // 'edufy_credits' (numeric(38,0) per tenant+scale) | 'agelto_money' (numeric(24,8) per account+currency)
        'unknown_count_threshold' => (int) env('CONTROLLM_UNKNOWN_THRESHOLD', 5),
        'hard_exposure_cap_credits_minor' => (string) env('CONTROLLM_HARD_EXPOSURE_CAP_CREDITS_MINOR', '50000000'), // numeric-string: 5000.0000 credits
        'lock_timeout_ms' => 2000,
    ],
    'receipt_store' => [
        'disk' => env('CONTROLLM_RECEIPT_DISK', 'local'),
        'max_bytes' => 16_777_216,
    ],
    /**
     * Commerce-backed debit adapter (`EdufyTarifflerQuotaDebitAdapter` / `EdufyCommerceDebitAdapter`),
     * исполняющий внешние эффекты резерва через канонические **9** Wire v2 операций Commerce:
     * 1. `commerce.reservations.budget_preview` (read-only проверка доступного баланса и `hard_stop` до clamping),
     * 2. `commerce.reservations.reserve_v2` (идемпотентный резерв по `external_reserve_key`,
     *    `ReserveUsage::prepareReserve()` + `executePreparedReserve()`),
     * 3. `commerce.reservations.authorize_dispatch` (`DispatchReservation::prepareDispatch()` + `executePreparedDispatch()`),
     * 4. `commerce.reservations.renew_v2` (`DispatchReservation::prepareRenew()` + `executePreparedDispatch()`),
     * 5. `commerce.reservations.capture_v2` (`settlement_mode: 'confirmed'` с `overdraft_follows: false -> settled`
     *    или `overdraft_follows: true -> captured_for_overdraft`; либо `settlement_mode: 'conservative' -> settled_conservative`,
     *    возвращающий `fact_id`, `usage_revision`, `usage_revision_digest` через `SettleUsage::prepareSettle()` + `executePreparedSettle()`),
     * 6. `commerce.reservations.record_overdraft_v2` (независимый шаг 2 при `actual > reserved` по `overdraft_key: external_overdraft_key`,
     *    `overdraft_credits_minor: actual - reserved`, `actual_total_credits_minor: actual` -> `reconciled_overdraft`
     *    через `SettleUsage::prepareRecord()` + `executePreparedRecord()`),
     * 7. `commerce.reservations.refund_v2` (возврат дельты при поздней сверке `settled_conservative -> refund_pending -> settled`
     *    при `actual < reserved` через split-phase `Tariffler\Quotas\Usage\CorrectUsage::prepareCorrection()` + `executePreparedCorrection()`),
     * 8. `commerce.reservations.release_v2` (pre-dispatch освобождение по `external_release_key`
     *    через `DispatchReservation::prepareRelease()` + `executePreparedDispatch()`),
     * 9. `commerce.reservations.status_v2` (recovery-lookup по ЛЮБОМУ из 5 взаимоисключающих селекторов:
     *    `reservation_id | external_reserve_key | external_capture_key | external_overdraft_key | external_refund_key`,
     *    возвращающий поэффектную карту `reserve_effect`, `capture_effect`, `overdraft_effect`, `refund_effect`).
     */
    'quota_debit_port' => EdufyTarifflerQuotaDebitAdapter::class,
];
