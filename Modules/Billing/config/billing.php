<?php

declare(strict_types=1);

return [
    'payment' => [
        'driver' => env('BILLING_PAYMENT_DRIVER'),
    ],
    'webhook' => [
        'max_attempts' => 5,
        'backoff_base_seconds' => 1,
        'backoff_cap_seconds' => 300,
    ],
];
