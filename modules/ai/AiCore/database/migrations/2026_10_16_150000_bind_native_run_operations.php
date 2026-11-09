<?php

declare(strict_types=1);

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        Schema::table('ai_tasks', function (Blueprint $table): void {
            $table->uuid('operation_id')->nullable()->unique();
            $table->string('request_hash', 64)->nullable();
        });
        DB::statement("ALTER TABLE ai_tasks ADD CONSTRAINT ai_tasks_operation_pair CHECK (
            (operation_id IS NULL AND request_hash IS NULL)
            OR (operation_id IS NOT NULL AND request_hash IS NOT NULL AND request_hash ~ '^[0-9a-f]{64}$'))");
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION guard_ai_task_operation_identity() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog AS $body$
BEGIN
    IF NEW.operation_id IS DISTINCT FROM OLD.operation_id OR NEW.request_hash IS DISTINCT FROM OLD.request_hash THEN
        RAISE EXCEPTION 'AI task operation identity is immutable' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$body$;
CREATE TRIGGER ai_task_operation_identity BEFORE UPDATE ON ai_tasks
FOR EACH ROW EXECUTE FUNCTION guard_ai_task_operation_identity();
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE ai_tasks ADD CONSTRAINT ai_tasks_operation_rollback_safe CHECK (operation_id IS NULL AND request_hash IS NULL)');
            DB::statement('ALTER TABLE ai_tasks DROP CONSTRAINT ai_tasks_operation_rollback_safe');
            DB::statement('ALTER TABLE ai_tasks DROP CONSTRAINT ai_tasks_operation_pair');
            DB::statement('DROP TRIGGER ai_task_operation_identity ON ai_tasks');
            DB::statement('DROP FUNCTION guard_ai_task_operation_identity()');
            Schema::table('ai_tasks', function (Blueprint $table): void {
                $table->dropUnique(['operation_id']);
                $table->dropColumn(['operation_id', 'request_hash']);
            });
        });
    }
};
