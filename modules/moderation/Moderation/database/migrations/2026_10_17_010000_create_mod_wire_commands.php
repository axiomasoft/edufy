<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Moderation\Domain\Models\ReportPreparation;
use Moderation\Domain\Models\WireAdmission;
use Moderation\Domain\Models\WireCommand;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new WireCommand)->getTable(), function (Blueprint $table): void {
            $table->string('caller_service', 63);
            $table->uuid('operation_id');
            $table->char('input_hash', 64);
            $table->string('authorization_binding', 160);
            $table->unsignedSmallInteger('http_status');
            $table->jsonb('response_body');
            $table->timestampTz('retain_until');
            $table->timestampTz('created_at');
            $table->primary(['caller_service', 'operation_id']);
        });
        Schema::create((new WireAdmission)->getTable(), function (Blueprint $table): void {
            $table->string('caller_service', 63);
            $table->uuid('operation_id');
            $table->char('input_hash', 64);
            $table->string('authorization_binding', 160);
            $table->timestampTz('created_at');
            $table->primary(['caller_service', 'operation_id']);
        });
        Schema::create((new ReportPreparation)->getTable(), function (Blueprint $table): void {
            $table->string('source_key', 80)->primary();
            $table->uuid('school_id')->index();
            $table->uuid('report_id')->unique();
            $table->string('preparation', 12);
            $table->boolean('ai_failed')->nullable();
            $table->timestampsTz();
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE mod_wire_commands ADD CONSTRAINT mod_wire_commands_terminal CHECK (
    jsonb_typeof(response_body) = 'object' AND http_status BETWEEN 200 AND 499
    AND input_hash ~ '^[0-9a-f]{64}$' AND retain_until >= created_at + interval '7 days'
);
CREATE OR REPLACE FUNCTION mod_wire_command_custody() RETURNS trigger LANGUAGE plpgsql AS $body$
BEGIN
    RAISE EXCEPTION 'moderation command custody is immutable; unresolved obligations have no automatic expiry';
END;
$body$;
CREATE TRIGGER mod_wire_command_custody BEFORE UPDATE OR DELETE ON mod_wire_commands
    FOR EACH ROW EXECUTE FUNCTION mod_wire_command_custody();
CREATE TRIGGER mod_wire_admission_custody BEFORE UPDATE OR DELETE ON mod_wire_admissions
    FOR EACH ROW EXECUTE FUNCTION mod_wire_command_custody();
ALTER TABLE mod_report_preparations ADD CONSTRAINT mod_report_preparation_phase CHECK (
    (preparation = 'started' AND ai_failed IS NULL) OR (preparation = 'prepared' AND ai_failed IS NOT NULL)
);
CREATE OR REPLACE FUNCTION mod_report_preparation_custody() RETURNS trigger LANGUAGE plpgsql AS $body$
BEGIN
    IF TG_OP = 'UPDATE' AND OLD.preparation = 'started' AND NEW.preparation = 'prepared'
        AND NEW.source_key = OLD.source_key AND NEW.school_id = OLD.school_id
        AND NEW.report_id = OLD.report_id AND NEW.created_at = OLD.created_at THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'optional report handoff custody cannot be reassigned, replayed or deleted';
END;
$body$;
CREATE TRIGGER mod_report_preparation_custody BEFORE UPDATE OR DELETE ON mod_report_preparations
    FOR EACH ROW EXECUTE FUNCTION mod_report_preparation_custody();
SQL);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            // DDL validates every tenant before removing any custody guard.
            foreach ([(new WireCommand)->getTable(), (new WireAdmission)->getTable(), (new ReportPreparation)->getTable()] as $table) {
                DB::statement('ALTER TABLE '.$table.' ADD CONSTRAINT '.$table.'_rollback_safe CHECK (false)');
            }
            Schema::drop((new ReportPreparation)->getTable());
            Schema::drop((new WireAdmission)->getTable());
            Schema::drop((new WireCommand)->getTable());
            DB::statement('DROP FUNCTION mod_report_preparation_custody()');
            DB::statement('DROP FUNCTION mod_wire_command_custody()');
        });
    }
};
