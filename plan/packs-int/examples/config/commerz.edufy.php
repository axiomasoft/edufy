<?php

declare(strict_types=1);

use Commerz\Configuration\StockMode;
use Marketplace\Infrastructure\Commerz\EdufyCustomerDirectory;
use Marketplace\Infrastructure\Commerz\EdufyMarketplaceCommerzPlugin;
use Packman\Schema\Enums\SchemaScope;

/**
 * Эталон конфигурации Commerz Core в apps/commerce/config/commerz.php (P7.1).
 *
 * КРИТИЧНО (Audit B #35):
 * StockMode имеет ровно два значения: StockMode::Inventory ('inventory') и StockMode::Unlimited ('unlimited').
 * Значений 'mixed' и 'tracked' в Commerz НЕ существует!
 * В Edufy используется глобальный режим StockMode::Inventory->value ('inventory'):
 * - физический мерч/учебники (SellableKind::Physical, requiresShipping=true) контролируются через commerz-inventory;
 * - цифровые/сервисные Sellables (edufy.tariff_plan, edufy.ai_pack, edufy.listing, edufy.tutor_pack)
 *   обслуживаются через собственные SellableProvider и политику неинвентарных SKU без создания фиктивных складских остатков.
 *
 * Конфигурация Sales вынесена в отдельный файл apps/commerce/config/commerz-sales.php
 * (эталон: examples/config/commerz-sales.edufy.php, закрытая схема SalesOptions).
 * Порты, SellableProvider, PaymentGateway и OutboxConsumer регистрируются через EdufyMarketplaceCommerzPlugin
 * и MarketplaceServiceProvider.
 */
return [
    'connection' => env('COMMERZ_DB_CONNECTION', env('DB_CONNECTION', 'pgsql')),

    'table_prefix' => 'cmz_',

    'stock' => StockMode::Inventory->value,

    'customers' => EdufyCustomerDirectory::class,

    'plugins' => [
        EdufyMarketplaceCommerzPlugin::class,
    ],

    'disabled_plugins' => [],

    'operations' => [
        'receipt_ttl_days' => (int) env('COMMERZ_RECEIPT_TTL_DAYS', 30),
    ],

    // ADR D6: таблицы cmz_* не имеют колонки tenant_id; школьная изоляция обеспечивается
    // выделенными stores/channels + mkt_school_portals + SchoolChannelIsolationGuard.
    'schema_scope' => SchemaScope::Central->value,
];
