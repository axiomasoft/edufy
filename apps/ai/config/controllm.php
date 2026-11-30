<?php

declare(strict_types=1);

use AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter;

return [
    'schema' => 'ai',
    'quota_debit_port' => EdufyTarifflerQuotaDebitAdapter::class,
    'receipts_path' => storage_path('app/private/controllm-receipts'),
    'unknown_policy' => 'quarantine',
    'policy_scope' => 'tenant',
    'signature' => ['issuers' => [
        env('CONTROLLM_ISSUER_ID', 'edufy-ai-core') => [
            env('CONTROLLM_ISSUER_KEY_ID', 'rc-ed25519-2026-q4') => env('CONTROLLM_ED25519_PUBLIC_CREDENTIAL', ''),
        ],
    ]],
];
