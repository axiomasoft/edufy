<?php

declare(strict_types=1);

// Preparation only: consumer credentials do not activate owner grants or approve cutover.
return [
    'enabled' => env('SCHOOL_BILLING_ENABLED', false),
    'url' => env('SCHOOL_BILLING_URL'),
    'credential' => [
        'caller' => 'school',
        'owner' => 'commerce',
        'secret' => env('SCHOOL_BILLING_CREDENTIAL'),
        'operations' => ['commerce.credit_accounts.resolve', 'commerce.ledger.read'],
    ],
];
