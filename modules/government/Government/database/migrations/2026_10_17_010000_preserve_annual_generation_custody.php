<?php

declare(strict_types=1);

use Government\Domain\Models\GovProjectionGeneration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = (new GovProjectionGeneration)->getTable();
        Schema::table($table, function (Blueprint $table): void {
            $table->jsonb('annual_jurisdictions_snapshot')->nullable();
            $table->string('annual_request_key', 200)->nullable()->unique();
        });
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION gov_annual_preserve_generation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.kind <> 'annual_contingent' THEN
                    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                    RETURN NEW;
                END IF;
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Annual intent custody cannot be deleted'; END IF;
                IF OLD.status = 'complete' THEN RAISE EXCEPTION 'Complete annual generation is immutable'; END IF;
                IF NEW.kind IS DISTINCT FROM OLD.kind OR NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.request_key IS DISTINCT FROM OLD.request_key OR NEW.annual_request_key IS DISTINCT FROM OLD.annual_request_key
                    OR NEW.window_from IS DISTINCT FROM OLD.window_from
                    OR NEW.window_to IS DISTINCT FROM OLD.window_to OR NEW.high_water_mark IS DISTINCT FROM OLD.high_water_mark THEN
                    RAISE EXCEPTION 'Annual intent identity is immutable';
                END IF;
                IF (OLD.school_ids_snapshot IS NOT NULL AND NEW.school_ids_snapshot IS DISTINCT FROM OLD.school_ids_snapshot)
                    OR (OLD.annual_jurisdictions_snapshot IS NOT NULL AND NEW.annual_jurisdictions_snapshot IS DISTINCT FROM OLD.annual_jurisdictions_snapshot) THEN
                    RAISE EXCEPTION 'Annual jurisdiction membership is immutable';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER gov_annual_generation_immutable BEFORE UPDATE OR DELETE ON {$table}
                FOR EACH ROW EXECUTE FUNCTION gov_annual_preserve_generation();
            SQL);
    }

    public function down(): void
    {
        $table = (new GovProjectionGeneration)->getTable();
        DB::statement("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");
        if (DB::table($table)->where('kind', 'annual_contingent')->exists()) {
            throw new LogicException('Cannot remove pending or used annual protocol. Retain generation custody.');
        }
        DB::unprepared(<<<SQL
            DROP TRIGGER gov_annual_generation_immutable ON {$table};
            DROP FUNCTION gov_annual_preserve_generation();
            SQL);
        Schema::table($table, function (Blueprint $table): void {
            $table->dropUnique(['annual_request_key']);
            $table->dropColumn(['annual_jurisdictions_snapshot', 'annual_request_key']);
        });
    }
};
