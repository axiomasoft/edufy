<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gov_contingent_exports', function (Blueprint $table): void {
            $table->char('request_key', 64)->nullable();
            $table->char('request_sha256', 64)->nullable();
            $table->jsonb('basis_ids')->nullable();
            $table->jsonb('operation_ids')->nullable();
            $table->string('phase', 16)->default('legacy');
            $table->string('outcome', 16)->default('not_applied');
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_until')->nullable();
            $table->unique(['school_id', 'request_key']);
        });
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
    IF TG_OP = 'DELETE' THEN
        RETURN OLD;
    END IF;
    RETURN NEW;
END;
$body$;
CREATE TRIGGER gov_contingent_export_intent_guard BEFORE UPDATE OR DELETE ON gov_contingent_exports
    FOR EACH ROW EXECUTE FUNCTION gov_contingent_export_intent_guard();
CREATE TRIGGER k1_canonical_reference_export BEFORE INSERT OR UPDATE ON gov_contingent_exports
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('requested_by');
ALTER TABLE gov_contingent_exports ADD CONSTRAINT gov_export_phase CHECK (phase IN ('legacy','upload','bytes','scan','attach','ready'));
ALTER TABLE gov_contingent_exports ADD CONSTRAINT gov_export_intent CHECK (request_key IS NULL OR
    (request_sha256 IS NOT NULL AND basis_ids IS NOT NULL AND operation_ids IS NOT NULL AND file_id IS NOT NULL));
SQL);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            // A validated constraint takes the DDL lock and refuses both pending and used custody, across all schools.
            DB::statement('ALTER TABLE gov_contingent_exports ADD CONSTRAINT gov_export_custody_rollback_safe CHECK (request_key IS NULL)');
            DB::unprepared(<<<'SQL'
DROP TRIGGER k1_canonical_reference_export ON gov_contingent_exports;
DROP TRIGGER gov_contingent_export_intent_guard ON gov_contingent_exports;
DROP FUNCTION gov_contingent_export_intent_guard();
ALTER TABLE gov_contingent_exports DROP CONSTRAINT gov_export_phase;
ALTER TABLE gov_contingent_exports DROP CONSTRAINT gov_export_intent;
ALTER TABLE gov_contingent_exports DROP CONSTRAINT gov_export_custody_rollback_safe;
SQL);
            Schema::table('gov_contingent_exports', function (Blueprint $table): void {
                $table->dropUnique(['school_id', 'request_key']);
                $table->dropColumn(['request_key', 'request_sha256', 'basis_ids', 'operation_ids', 'phase', 'outcome', 'lease_token', 'lease_until']);
            });
        });
    }
};
