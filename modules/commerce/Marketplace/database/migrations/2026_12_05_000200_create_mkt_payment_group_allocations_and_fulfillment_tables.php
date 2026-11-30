<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('commerz.connection');
    }

    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            CREATE TABLE commerce.mkt_payment_group_allocations (
                payment_group_ref varchar(128) NOT NULL,
                order_group_id uuid REFERENCES commerce.cmz_order_groups(id),
                order_id uuid NOT NULL REFERENCES commerce.cmz_orders(id),
                seller_ref varchar(191) NOT NULL,
                allocated_minor bigint NOT NULL CHECK (allocated_minor >= 0),
                tax_minor bigint NOT NULL,
                refunded_minor bigint NOT NULL DEFAULT 0 CHECK (refunded_minor BETWEEN 0 AND allocated_minor),
                external_payment_ref varchar(191),
                state varchar(32) NOT NULL,
                UNIQUE (payment_group_ref, order_id)
            );
            CREATE TABLE commerce.mkt_order_line_fulfillments (
                order_id uuid NOT NULL REFERENCES commerce.cmz_orders(id),
                order_line_id uuid NOT NULL REFERENCES commerce.cmz_order_lines(id),
                effect_key varchar(191) UNIQUE NOT NULL,
                sellable_ref varchar(191) NOT NULL,
                downstream_ref varchar(191) NOT NULL CHECK (btrim(downstream_ref) <> ''),
                shipment_dispatch_id varchar(191) CHECK (btrim(shipment_dispatch_id) <> ''),
                frozen_paid_at timestamptz NOT NULL,
                line_total_minor bigint NOT NULL,
                status varchar(32) NOT NULL CHECK (status IN ('fulfilled','awaiting_shipment')),
                UNIQUE (order_id, order_line_id),
                CHECK ((status = 'awaiting_shipment') = (shipment_dispatch_id IS NOT NULL)),
                CHECK (effect_key = 'cmz:order:' || order_id || ':line:' || order_line_id || ':fulfill')
            );
            CREATE TABLE commerce.mkt_payment_refund_bindings (
                refund_reference varchar(128) PRIMARY KEY,
                payment_reference varchar(128) NOT NULL,
                order_id uuid NOT NULL,
                order_line_id uuid NOT NULL,
                return_id uuid REFERENCES commerce.cmz_returns(id),
                seller_ref varchar(191) NOT NULL,
                freeze_token uuid NOT NULL UNIQUE,
                frozen_credits_minor bigint NOT NULL,
                max_refundable_minor bigint NOT NULL,
                requested_minor bigint NOT NULL,
                tax_minor bigint NOT NULL,
                state varchar(32) NOT NULL CHECK (state IN ('frozen_pending_submit','submitted','settled','failed_released')),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (order_id, order_line_id) REFERENCES commerce.mkt_order_line_fulfillments (order_id, order_line_id)
            );
            SQL);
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

        $db->unprepared('DROP TABLE commerce.mkt_payment_refund_bindings, commerce.mkt_order_line_fulfillments, commerce.mkt_payment_group_allocations');
    }
};
