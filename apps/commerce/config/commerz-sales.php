<?php

declare(strict_types=1);

return [
    'carts' => [
        'max_lines' => (int) env('COMMERZ_SALES_MAX_CART_LINES', 250),
        'max_quantity' => (int) env('COMMERZ_SALES_MAX_LINE_QUANTITY', 100000),
    ],
    'checkout' => [
        'require_delivery' => false,
        'number_generator' => 'sequence',
        'multi_seller_split' => true,
    ],
    'orders' => [
        'payment_due_minutes' => (int) env('COMMERZ_SALES_PAYMENT_DUE_MINUTES', 4320),
        'expire_batch' => (int) env('COMMERZ_SALES_EXPIRE_BATCH', 100),
    ],
    'payments' => [
        'lease_seconds' => (int) env('COMMERZ_SALES_PAYMENT_LEASE_SECONDS', 120),
    ],
];
