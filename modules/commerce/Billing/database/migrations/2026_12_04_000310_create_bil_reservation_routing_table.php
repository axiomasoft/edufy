<?php

declare(strict_types=1);

use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        DB::unprepared(<<<'SQL'
            CREATE TABLE commerce.bil_reservation_routing (
                reservation_id uuid PRIMARY KEY,
                canonical_version text NOT NULL CHECK (canonical_version IN ('v1', 'v2')),
                financial_owner text NOT NULL CHECK (financial_owner IN ('legacy', 'tariffler')),
                caller_service text NOT NULL CHECK (caller_service <> ''),
                account_id uuid NOT NULL REFERENCES commerce.bil_credit_accounts(id),
                external_reserve_key text NOT NULL,
                external_capture_key text, external_overdraft_key text, external_refund_key text,
                fact_id text, overdraft_fact_id text, usage_revision integer, usage_revision_digest char(64),
                actor_ref text, beneficiary_ref text, service_context text, feature_key text, rate_card_digest char(64),
                rate_card_json jsonb, created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                canonical_request_hash char(64) NOT NULL, dispatch_fence bigint NOT NULL DEFAULT 1,
                state_version bigint NOT NULL DEFAULT 1, attempt text, state text NOT NULL,
                lease_expires_at timestamptz NOT NULL, reserved_credits_minor numeric(38,0) NOT NULL,
                effects jsonb NOT NULL DEFAULT '{}',
                UNIQUE (caller_service, external_reserve_key), UNIQUE (caller_service, external_capture_key),
                UNIQUE (caller_service, external_overdraft_key), UNIQUE (caller_service, external_refund_key)
            );
            CREATE OR REPLACE FUNCTION commerce.bil_keep_reservation_owner() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.canonical_version, NEW.financial_owner, NEW.account_id, NEW.caller_service)
                    IS DISTINCT FROM (OLD.canonical_version, OLD.financial_owner, OLD.account_id, OLD.caller_service) THEN
                    RAISE EXCEPTION 'Reservation ownership is immutable';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER bil_reservation_owner_immutable BEFORE UPDATE ON commerce.bil_reservation_routing
                FOR EACH ROW EXECUTE FUNCTION commerce.bil_keep_reservation_owner();
            INSERT INTO commerce.bil_reservation_routing
                (reservation_id, canonical_version, financial_owner, caller_service, account_id, external_reserve_key,
                 canonical_request_hash, state_version, state, lease_expires_at, reserved_credits_minor)
            SELECT id, 'v1', 'legacy', caller, account_ref::uuid, operation_id::text, request_hash,
                   revision, state, lease_until, amount_minor
            FROM commerce.bil_reservations WHERE state IN ('reserved','expired')
            ON CONFLICT (reservation_id) DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        DB::statement('ALTER TABLE commerce.bil_reservation_routing ADD CONSTRAINT custody_rollback_requires_empty CHECK (false)');
        DB::statement('DROP TABLE commerce.bil_reservation_routing');
        DB::statement('DROP FUNCTION commerce.bil_keep_reservation_owner()');
    }
};
