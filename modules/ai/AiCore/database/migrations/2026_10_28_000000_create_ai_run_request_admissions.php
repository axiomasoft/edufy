<?php

declare(strict_types=1);

use AiCore\Domain\Models\RunRequestAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new RunRequestAdmission)->getTable(), function (Blueprint $table): void {
            $table->string('caller_service', 63);
            $table->uuid('operation_id');
            $table->char('input_hash', 64);
            $table->string('authorization_binding', 160);
            $table->uuid('run_operation_id')->unique();
            $table->timestampTz('created_at');
            $table->primary(['caller_service', 'operation_id']);
        });
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION ai_run_request_admission_custody() RETURNS trigger LANGUAGE plpgsql AS $body$
BEGIN
    RAISE EXCEPTION 'AI run request admission is immutable; unknown obligations cannot be discarded';
END;
$body$;
CREATE TRIGGER ai_run_request_admission_custody BEFORE UPDATE OR DELETE ON ai_run_request_admissions
    FOR EACH ROW EXECUTE FUNCTION ai_run_request_admission_custody();
SQL);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE ai_run_request_admissions ADD CONSTRAINT ai_run_request_admission_rollback_safe CHECK (false)');
            Schema::drop((new RunRequestAdmission)->getTable());
            DB::statement('DROP FUNCTION ai_run_request_admission_custody()');
        });
    }
};
