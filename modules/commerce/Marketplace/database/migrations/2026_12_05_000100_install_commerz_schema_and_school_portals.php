<?php

declare(strict_types=1);

use Commerz\Schema\CommerzSchemaSets;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    private const array COMMERZ_TABLES = [
        'cmz_schema_state',
        'cmz_operation_receipts',
        'cmz_outbox_messages',
        'cmz_stores',
        'cmz_channels',
        'cmz_attributes',
        'cmz_attribute_choices',
        'cmz_options',
        'cmz_option_values',
        'cmz_product_types',
        'cmz_product_type_attributes',
        'cmz_product_type_options',
        'cmz_products',
        'cmz_product_options',
        'cmz_variants',
        'cmz_variant_option_values',
        'cmz_attribute_index',
        'cmz_categories',
        'cmz_category_products',
        'cmz_listings',
        'cmz_stock_locations',
        'cmz_stock_items',
        'cmz_stock_item_links',
        'cmz_stock_sources',
        'cmz_stock_levels',
        'cmz_stock_movements',
        'cmz_stock_reservations',
        'cmz_stock_reservation_lines',
        'cmz_stock_transfers',
        'cmz_stock_transfer_lines',
        'cmz_price_lists',
        'cmz_price_list_channels',
        'cmz_prices',
        'cmz_tax_classes',
        'cmz_tax_zones',
        'cmz_tax_zone_members',
        'cmz_tax_rates',
        'cmz_promotions',
        'cmz_promotion_channels',
        'cmz_promotion_rules',
        'cmz_promotion_customer_usages',
        'cmz_coupon_batches',
        'cmz_coupons',
        'cmz_promotion_redemptions',
        'cmz_promotion_usages',
        'cmz_shipping_zones',
        'cmz_shipping_zone_members',
        'cmz_shipping_methods',
        'cmz_shipping_method_channels',
        'cmz_shipping_rates',
        'cmz_shipping_bookings',
        'cmz_carts',
        'cmz_cart_lines',
        'cmz_orders',
        'cmz_order_lines',
        'cmz_order_events',
        'cmz_fulfillments',
        'cmz_fulfillment_lines',
        'cmz_returns',
        'cmz_return_lines',
        'cmz_payments',
        'cmz_refunds',
        'cmz_payment_events',
        'cmz_entity_links',
        'cmz_custom_field_index',
        'cmz_webhook_subscriptions',
        'cmz_webhook_deliveries',
        'cmz_webhook_inbound_events',
        'cmz_brands',
        'cmz_product_relations',
        'cmz_asset_attachments',
        'cmz_url_routes',
        'cmz_collections',
        'cmz_collection_products',
        'cmz_storefront_products',
        'cmz_markets',
        'cmz_market_countries',
        'cmz_staged_prices',
        'cmz_price_history',
        'cmz_campaigns',
        'cmz_coupon_holds',
        'cmz_stored_value_accounts',
        'cmz_stored_value_holds',
        'cmz_stored_value_ledger',
        'cmz_shipping_pickup_points',
        'cmz_shipping_booking_parcels',
        'cmz_fulfillment_orders',
        'cmz_fulfillment_order_lines',
        'cmz_payment_collections',
        'cmz_payment_sessions',
        'cmz_payment_captures',
        'cmz_order_changes',
        'cmz_order_change_actions',
        'cmz_exchanges',
        'cmz_exchange_inbound_lines',
        'cmz_exchange_outbound_lines',
        'cmz_claims',
        'cmz_claim_lines',
        'cmz_subscription_contracts',
        'cmz_subscription_contract_lines',
        'cmz_subscription_billing_cycles',
        'cmz_subscription_renewal_orders',
        'cmz_subscription_processed_events',
        'cmz_b2b_business_units',
        'cmz_b2b_associates',
        'cmz_b2b_payment_terms',
        'cmz_b2b_credit_accounts',
        'cmz_b2b_credit_holds',
        'cmz_b2b_approval_rules',
        'cmz_b2b_approval_flows',
        'cmz_b2b_quote_requests',
        'cmz_b2b_staged_quotes',
        'cmz_b2b_negotiated_quotes',
        'cmz_cart_placements',
        'cmz_order_groups',
        'cmz_order_group_allocations',
        'cmz_checkout_offers',
    ];

    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        $db = DB::connection($this->getConnection());
        if (config('packman.schema.auto_load_migrations') !== false
            || config('commerz.table_prefix') !== 'cmz_'
            || config('commerz.schema_scope') !== 'central'
            || $db !== DB::connection()
            || $db->getDriverName() !== 'pgsql'
            || $db->scalar('SELECT current_schema()') !== 'commerce') {
            throw new LogicException('Commerz installation requires the commerce migrator connection and host-managed schema.');
        }

        $db->transaction(function () use ($db): void {
            // Laravel migrate:fresh drops the tables and their triggers but can leave this routine behind.
            $db->unprepared('DROP FUNCTION IF EXISTS commerce.cmz_checkout_sync_allocation()');
            foreach ($this->packageMigrations() as $file) {
                (require $file)->up();
            }

            $db->unprepared(<<<'SQL'
                CREATE TABLE commerce.mkt_school_portals (
                    school_id uuid PRIMARY KEY,
                    store_id uuid NOT NULL UNIQUE REFERENCES commerce.cmz_stores(id),
                    channel_id uuid NOT NULL UNIQUE REFERENCES commerce.cmz_channels(id),
                    slug varchar(120) NOT NULL UNIQUE,
                    status varchar(24) NOT NULL CHECK (status IN ('provisioning','active','suspended','archived')),
                    created_at timestamptz NOT NULL,
                    updated_at timestamptz NOT NULL
                );
                CREATE TABLE commerce.mkt_ai_credit_packs (
                    id uuid PRIMARY KEY,
                    sku varchar(128) NOT NULL UNIQUE,
                    title varchar(255) NOT NULL,
                    credits_minor bigint NOT NULL CHECK (credits_minor > 0),
                    price_minor bigint NOT NULL CHECK (price_minor > 0),
                    tax_class varchar(64) NOT NULL,
                    target_segment varchar(32) NOT NULL CHECK (target_segment IN ('school_topup','parent_family','tutor')),
                    expires_after_days int CHECK (expires_after_days > 0),
                    is_active boolean NOT NULL DEFAULT true,
                    created_at timestamptz NOT NULL,
                    updated_at timestamptz NOT NULL
                );
                CREATE TABLE commerce.mkt_tutor_packs (
                    id uuid PRIMARY KEY,
                    sku varchar(128) NOT NULL UNIQUE,
                    title varchar(255) NOT NULL,
                    tutor_profile_id uuid NOT NULL,
                    seconds_total bigint NOT NULL CHECK (seconds_total > 0),
                    price_minor bigint NOT NULL CHECK (price_minor > 0),
                    step_quantity int NOT NULL CHECK (step_quantity >= 1),
                    tax_class varchar(64) NOT NULL,
                    is_active boolean NOT NULL DEFAULT true,
                    created_at timestamptz NOT NULL,
                    updated_at timestamptz NOT NULL
                );
                SQL);
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        $runId = getenv('TEST_RUN_ID');
        $error = 'Commerz teardown requires the current run-owned disposable clean-install database.';
        if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($runId)
            || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $runId) !== 1) {
            throw new LogicException($error);
        }

        $db = DB::connection($this->getConnection());
        $identity = $db->selectOne(<<<'SQL'
            SELECT current_database() AS database_name, shobj_description(oid, 'pg_database') AS marker
            FROM pg_database WHERE datname = current_database()
            SQL);
        if ($identity?->database_name !== 'edufy_clean_'.$runId || $identity->marker !== 'edufy-test-run:'.$runId) {
            throw new LogicException($error);
        }

        $db->transaction(function () use ($db): void {
            $db->unprepared('DROP TABLE commerce.mkt_tutor_packs, commerce.mkt_ai_credit_packs, commerce.mkt_school_portals');
            // ORD-01 has reciprocal foreign keys. A single DROP removes those dependencies without CASCADE.
            $tables = array_map(static fn (string $table): string => 'commerce.'.$table, array_reverse(self::COMMERZ_TABLES));
            $db->unprepared('DROP TABLE '.implode(', ', $tables));
            $db->unprepared('DROP FUNCTION commerce.cmz_checkout_sync_allocation(), commerce.cmz_stored_value_ledger_immutable_fn(), commerce.cmz_products_sync_search_text_fn()');
            $db->unprepared('DROP SEQUENCE commerce.cmz_order_number_seq');
        });
    }

    public function getConnection(): ?string
    {
        return config('commerz.connection');
    }

    /** @return list<string> */
    private function packageMigrations(): array
    {
        $paths = CommerzSchemaSets::migrationPaths(app());
        $files = [];
        foreach ($paths as $path) {
            foreach (glob($path.'/*.php') as $file) {
                $name = basename($file);
                if (isset($files[$name])) {
                    throw new LogicException('Duplicate Commerz migration '.$name);
                }
                $files[$name] = $file;
            }
        }
        if (count($paths) !== 10 || count($files) !== 64) {
            throw new LogicException('Unexpected P7.1 Commerz migration inventory.');
        }
        ksort($files);

        return array_values($files);
    }
};
