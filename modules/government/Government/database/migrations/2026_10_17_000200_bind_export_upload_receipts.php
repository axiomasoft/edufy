<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION gov_contingent_export_intent_guard() RETURNS trigger LANGUAGE plpgsql AS $body$
DECLARE
    mutable text[] := ARRAY['phase','outcome','lease_token','lease_until','updated_at'];
BEGIN
    IF OLD.request_key IS NOT NULL THEN
        IF TG_OP = 'DELETE' THEN
            RAISE EXCEPTION 'export intent retains pending and released custody';
        END IF;
        IF OLD.file_id IS NULL AND OLD.phase = 'upload' AND OLD.outcome = 'unknown' AND NEW.phase = 'bytes'
            AND NEW.file_id IS NOT NULL AND NEW.outcome = 'not_applied'
            AND OLD.lease_token IS NOT NULL AND NEW.lease_token = OLD.lease_token
            AND OLD.lease_until > clock_timestamp() THEN
            mutable := mutable || ARRAY['file_id'];
        END IF;
        IF (to_jsonb(NEW) - mutable) IS DISTINCT FROM (to_jsonb(OLD) - mutable) THEN
            RAISE EXCEPTION 'immutable export intent';
        END IF;
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$body$;
ALTER TABLE gov_contingent_exports DROP CONSTRAINT gov_export_intent;
ALTER TABLE gov_contingent_exports ADD CONSTRAINT gov_export_intent CHECK (request_key IS NULL OR
    (request_sha256 IS NOT NULL AND basis_ids IS NOT NULL AND operation_ids IS NOT NULL AND (file_id IS NOT NULL OR phase = 'upload')));
SQL);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            // Restoring prebound IDs must not discard either unbound creates or accepted/terminal upload custody.
            DB::statement('ALTER TABLE gov_contingent_exports ADD CONSTRAINT gov_export_receipt_rollback_safe CHECK (request_key IS NULL)');
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION gov_contingent_export_intent_guard() RETURNS trigger LANGUAGE plpgsql AS $body$
BEGIN
    IF OLD.request_key IS NOT NULL THEN
        IF TG_OP = 'DELETE' THEN
            RAISE EXCEPTION 'export intent retains pending and released custody';
        END IF;
        IF (to_jsonb(NEW) - ARRAY['phase','outcome','lease_token','lease_until','updated_at'])
            IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['phase','outcome','lease_token','lease_until','updated_at']) THEN
            RAISE EXCEPTION 'immutable export intent';
        END IF;
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$body$;
ALTER TABLE gov_contingent_exports DROP CONSTRAINT gov_export_intent;
ALTER TABLE gov_contingent_exports ADD CONSTRAINT gov_export_intent CHECK (request_key IS NULL OR
    (request_sha256 IS NOT NULL AND basis_ids IS NOT NULL AND operation_ids IS NOT NULL AND file_id IS NOT NULL));
ALTER TABLE gov_contingent_exports DROP CONSTRAINT gov_export_receipt_rollback_safe;
SQL);
        });
    }
};
