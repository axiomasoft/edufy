<?php

declare(strict_types=1);

use Commerz\Configuration\StockMode;
use Packman\Schema\Enums\SchemaScope;

return [
    'connection' => env('COMMERZ_DB_CONNECTION'),
    'table_prefix' => 'cmz_',
    'schema_scope' => SchemaScope::Central->value,
    'stock' => StockMode::Inventory->value,
    'customers' => null,
    'plugins' => [],
    'disabled_plugins' => [],
    'operations' => [
        'receipt_ttl_days' => (int) env('COMMERZ_RECEIPT_TTL_DAYS', 30),
    ],
];
