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
        Schema::table('ai_sessions', function (Blueprint $table): void {
            $table->uuid('initiated_by')->nullable();
            $table->uuid('closure_operation_id')->nullable()->unique();
            $table->string('closure_state', 24)->default('none');
            $table->jsonb('closure_snapshot')->nullable();
            $table->jsonb('closure_request')->nullable();
            $table->timestampTz('closure_finalized_at')->nullable();
            $table->unsignedSmallInteger('closure_attempts')->default(0);
            $table->timestampTz('closure_retry_at')->nullable();
            $table->string('closure_error', 120)->nullable();
        });
        DB::statement("ALTER TABLE ai_sessions ADD CONSTRAINT ai_sessions_closure_pair CHECK (
            (closure_operation_id IS NULL AND closure_state = 'none' AND closure_snapshot IS NULL AND closure_request IS NULL AND closure_finalized_at IS NULL)
            OR (closure_operation_id IS NOT NULL AND closure_state IN ('pending','queued','operator_needed','finalized')
                AND closure_snapshot IS NOT NULL AND jsonb_typeof(closure_snapshot) = 'object' AND ended_at IS NOT NULL
                AND (closure_state = 'operator_needed' OR initiated_by IS NOT NULL)
                AND (closure_request IS NULL OR jsonb_typeof(closure_request) = 'object')
                AND ((closure_state = 'finalized') = (closure_finalized_at IS NOT NULL))))");
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_sessions
FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('initiated_by', 'student_id');
CREATE OR REPLACE FUNCTION guard_ai_session_closure() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog AS $body$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.closure_operation_id IS NOT NULL AND OLD.closure_state <> 'finalized' THEN
            RAISE EXCEPTION 'Unresolved AI session closure must be retained' USING ERRCODE = '23514';
        END IF;
        RETURN OLD;
    END IF;
    IF NEW.initiated_by IS DISTINCT FROM OLD.initiated_by THEN
        RAISE EXCEPTION 'AI session initiator is immutable' USING ERRCODE = '23514';
    END IF;
    IF OLD.closure_operation_id IS NOT NULL AND (
        NEW.closure_operation_id IS DISTINCT FROM OLD.closure_operation_id
        OR NEW.closure_snapshot IS DISTINCT FROM OLD.closure_snapshot
        OR NEW.student_id IS DISTINCT FROM OLD.student_id OR NEW.school_id IS DISTINCT FROM OLD.school_id
        OR NEW.discipline_id IS DISTINCT FROM OLD.discipline_id OR NEW.kb_topic_id IS DISTINCT FROM OLD.kb_topic_id
        OR NEW.cnt_module_id IS DISTINCT FROM OLD.cnt_module_id
        OR NEW.ended_at IS DISTINCT FROM OLD.ended_at OR NEW.duration_sec IS DISTINCT FROM OLD.duration_sec
        OR (OLD.closure_request IS NOT NULL AND NEW.closure_request IS DISTINCT FROM OLD.closure_request)
        OR (OLD.ai_task_id IS NOT NULL AND NEW.ai_task_id IS DISTINCT FROM OLD.ai_task_id)
        OR (OLD.closure_finalized_at IS NOT NULL AND (NEW.closure_finalized_at IS DISTINCT FROM OLD.closure_finalized_at OR NEW.closure_state <> 'finalized'))
    ) THEN
        RAISE EXCEPTION 'AI session closure custody is immutable' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$body$;
CREATE TRIGGER ai_session_closure_custody BEFORE UPDATE OR DELETE ON ai_sessions
FOR EACH ROW EXECUTE FUNCTION guard_ai_session_closure();
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE ai_sessions ADD CONSTRAINT ai_sessions_closure_rollback_safe CHECK (initiated_by IS NULL AND closure_operation_id IS NULL)');
            DB::statement('ALTER TABLE ai_sessions DROP CONSTRAINT ai_sessions_closure_rollback_safe');
            DB::statement('ALTER TABLE ai_sessions DROP CONSTRAINT ai_sessions_closure_pair');
            DB::statement('DROP TRIGGER ai_session_closure_custody ON ai_sessions');
            DB::statement('DROP FUNCTION guard_ai_session_closure()');
            DB::statement("CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_sessions FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id')");
            Schema::table('ai_sessions', function (Blueprint $table): void {
                $table->dropUnique(['closure_operation_id']);
                $table->dropColumn(['initiated_by', 'closure_operation_id', 'closure_state', 'closure_snapshot', 'closure_request', 'closure_finalized_at', 'closure_attempts', 'closure_retry_at', 'closure_error']);
            });
        });
    }
};
