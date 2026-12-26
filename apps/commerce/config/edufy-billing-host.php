<?php

declare(strict_types=1);

use Billing\Infrastructure\BilliumRust\BilliumQualifiedMoneyAdapter;
use Billing\Infrastructure\BilliumRust\EdufyCreditAccountAuthority;

return [

    'environment' => env('APP_ENV', 'local') === 'production' ? 'live' : 'test',

    'default_seller_ref' => env('EDUFY_BILLING_DEFAULT_SELLER_REF', 'seller:edufy_platform'),

    'expected_spec_revision' => env('EDUFY_BILLING_EXPECTED_SPEC_REVISION', '2027-01'),

    'controllm' => [
        'issuers' => [
            env('CONTROLLM_ISSUER_ID', 'edufy-ai-core') => [
                env('CONTROLLM_ISSUER_KEY_ID', 'rc-ed25519-2026-q4') => env('CONTROLLM_ED25519_PUBLIC_CREDENTIAL', ''),
            ],
        ],
        'receipt_public_credential' => env('CONTROLLM_RECEIPT_PUBLIC_CREDENTIAL'),
    ],

    'tax' => [
        'jurisdiction' => 'RU',
        'resolver_name' => 'edufy.ru_tax_policy',
        'resolver_version' => '2026.2',
        // Seller evidence is dated and copied into an immutable document profile on registration.
        'verified_seller_evidence' => [],
        'standard_vat_schedule' => [
            ['effective_from' => '2026-01-01', 'rate_bps' => 2200, 'rate_decimal' => '0.2200', 'tax_code' => 'RU_VAT_22'],
            ['effective_from' => '2019-01-01', 'rate_bps' => 2000, 'rate_decimal' => '0.2000', 'tax_code' => 'RU_VAT_20'],
        ],
        'usn_reduced_rates' => [
            'usn_vat_5' => ['rate_bps' => 500, 'rate_decimal' => '0.0500', 'tax_code' => 'RU_USN_VAT_5'],
            'usn_vat_7' => ['rate_bps' => 700, 'rate_decimal' => '0.0700', 'tax_code' => 'RU_USN_VAT_7'],
        ],
        'exemptions' => [
            'edu_art_149_2_14' => [
                'tax_code' => 'RU_EXEMPT_EDU_ART_149_2_14',
                'no_tax_reason' => 'Без НДС (пп. 14 п. 2 ст. 149 НК РФ, лицензированная образовательная услуга)',
                'requires_edu_license' => true,
                'allowed_operation_categories' => ['licensed_education'],
            ],
            'usn_art_145_exempt' => [
                'tax_code' => 'RU_EXEMPT_USN_ART_145_EXEMPT',
                'no_tax_reason' => 'Без НДС (освобождение по ст. 145 НК РФ при соблюдении порога доходов УСН)',
                'requires_edu_license' => false,
                'allowed_operation_categories' => ['*'],
            ],
            'npd_422_fz' => [
                'tax_code' => 'RU_EXEMPT_NPD_422_FZ',
                'no_tax_reason' => 'Без НДС (плательщик НПД по 422-ФЗ)',
                'requires_edu_license' => false,
                'allowed_operation_categories' => ['*'],
            ],
        ],
    ],

    'documents' => [
        'vaulter_profile' => 'billing-legal-docs',
        'vaulter_inline_max_bytes' => 15_728_640,
        'read_grant_max_ttl_seconds' => 120,
        'min_statutory_years_floor' => 5,
        'statutory_retention_years_after_reporting_year' => [
            'invoice' => 5,
            'act' => 5,
            'upd' => 5,
            'credit_note' => 5,
            'correction' => 5,
        ],
        'edo_driver' => env('EDUFY_EDO_DRIVER', 'manual_pdf'),
    ],

    'execution' => [
        'checkout_merchant_revision' => env('EDUFY_CHECKOUT_MERCHANT_REVISION'),
        'directory' => env('EDUFY_BILLIUM_EXECUTION_SECRETS_DIR', '/run/secrets'),
        'absence_issuer' => env('EDUFY_BILLIUM_ABSENCE_ISSUER', 'edufy.yookassa.inventory'),
        'callback_namespace' => env('EDUFY_BILLIUM_CALLBACK_NAMESPACE'),
        'callback_seller' => env('EDUFY_BILLIUM_CALLBACK_SELLER'),
        'yookassa_ips' => ['185.71.76.0/27', '185.71.77.0/27', '77.75.153.0/25', '77.75.156.11',
            '77.75.156.35', '77.75.154.128/25', '2a02:5180::/32'],
    ],

    'rating' => [
        'credit_block_rub' => env('EDUFY_PRICE_10000_CREDITS_RUB'),
        'seat_rub' => env('EDUFY_PRICE_SEAT_RUB'),
        'discounted_seat_rub' => env('EDUFY_PRICE_DISCOUNTED_SEAT_RUB'),
        'base_rub' => env('EDUFY_PRICE_BASE_SUBSCRIPTION_RUB'),
        'agreements' => [],
    ],

    'bindings' => [
        'cutover_qualification' => BilliumQualifiedMoneyAdapter::class,
        'credit_account_authority' => EdufyCreditAccountAuthority::class,
    ],
];
