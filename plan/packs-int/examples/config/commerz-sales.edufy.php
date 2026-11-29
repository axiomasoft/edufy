<?php

declare(strict_types=1);

/**
 * Эталон конфигурации Commerz Sales в apps/commerce/config/commerz-sales.php (P4.4 + P7.1).
 *
 * КРИТИЧНО (Audit A §5, Audit B #35):
 * Commerz\Sales\Configuration\SalesOptions применяет закрытую схему (TOP_KEYS: carts, checkout, orders, payments).
 * Ключ `checkout.multi_seller_split` добавляется в SalesOptions::CHECKOUT_KEYS в upstream-задаче P4.4
 * вместе с MultiOrderPlacementCoordinator и таблицей cmz_order_groups.
 */
return [
    'carts' => [
        'max_lines' => (int) env('COMMERZ_SALES_MAX_CART_LINES', 250),
        'max_quantity' => (int) env('COMMERZ_SALES_MAX_LINE_QUANTITY', 100000),
    ],

    'checkout' => [
        // Для цифровых корзин доставка не обязательна; для физических строк (requiresShipping=true)
        // проверяется на уровне OrderPlacement/MultiOrderPlacementCoordinator.
        'require_delivery' => false,
        'number_generator' => 'sequence',
        // Добавлено в P4.4: включает разбиение корзины по sellerRef в cmz_order_groups + N дочерних cmz_orders.
        'multi_seller_split' => true,
    ],

    'orders' => [
        // 72 часа на оплату (включая B2B/B2G выставленные счета до подтверждения выписки).
        'payment_due_minutes' => (int) env('COMMERZ_SALES_PAYMENT_DUE_MINUTES', 4320),
        'expire_batch' => (int) env('COMMERZ_SALES_EXPIRE_BATCH', 100),
    ],

    'payments' => [
        'lease_seconds' => (int) env('COMMERZ_SALES_PAYMENT_LEASE_SECONDS', 120),
    ],
];
