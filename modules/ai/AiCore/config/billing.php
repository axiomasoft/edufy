<?php

declare(strict_types=1);

// Preparation only. These are consumer credentials, not owner-side grants or cutover approval.
return [
    'enabled' => env('AI_BILLING_ENABLED', false),
    'url' => env('AI_BILLING_URL'),
    'credential' => [
        'caller' => 'ai',
        'owner' => 'commerce',
        'secret' => env('AI_BILLING_CREDENTIAL'),
        'operations' => [
            'commerce.credit_accounts.resolve',
            'commerce.entitlements.check',
            'commerce.ledger.read',
            'commerce.reservations.capture',
            'commerce.reservations.release',
            'commerce.reservations.renew',
            'commerce.reservations.reserve',
            'commerce.reservations.status',
        ],
    ],
];
