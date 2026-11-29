<?php

declare(strict_types=1);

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
    'issuer_signing' => [
        'require_signature' => true,
        'active_key_id' => env('CONTROLLM_ISSUER_KEY_ID', 'edufy-ratecard-v1'),
        'keys' => [
            // Секреты поставляются через FileSecrets (никогда не в git!)
            env('CONTROLLM_ISSUER_KEY_ID', 'edufy-ratecard-v1') => env('CONTROLLM_ISSUER_HMAC_SECRET', ''),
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
    'quota_debit_port' => \AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter::class,
];
