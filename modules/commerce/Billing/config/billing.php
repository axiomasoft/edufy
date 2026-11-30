<?php

declare(strict_types=1);

return [
    // Storefront prices keyed by published Tariffler version UUID, with integer price_minor and optional currency and tax_class.
    'tariff_prices' => [],
    'payment' => [
        'driver' => env('BILLING_PAYMENT_DRIVER'),
    ],
    'webhook' => [
        'max_attempts' => 5,
        'backoff_base_seconds' => 1,
        'backoff_cap_seconds' => 300,
    ],
];
