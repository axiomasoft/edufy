<?php

declare(strict_types=1);

// Preparation only. These are consumer credentials, not owner-side grants or cutover approval.
return [
    'enabled' => env('CONTENT_BILLING_ENABLED', false),
    'url' => env('CONTENT_BILLING_URL'),
    'credential' => [
        'caller' => 'content',
        'owner' => 'commerce',
        'secret' => env('CONTENT_BILLING_CREDENTIAL'),
        'operations' => ['commerce.reservations.reserve', 'commerce.reservations.release'],
    ],
];
