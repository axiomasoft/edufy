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
            $table->jsonb('learning_context')->nullable();
            $table->integer('learning_context_revision')->default(0);
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE ai_sessions ADD CONSTRAINT ai_session_learning_context_shape CHECK (
    learning_context_revision >= 0 AND (learning_context IS NULL OR (
        learning_context_revision > 0 AND jsonb_typeof(learning_context) = 'object'
        AND school_id IS NOT NULL AND initiated_by IS NOT NULL AND initiated_by = student_id
        AND learning_context ?& ARRAY['version','goal','mode','checkpoint','next_step']
        AND learning_context - ARRAY['version','goal','mode','checkpoint','next_step'] = '{}'::jsonb
        AND jsonb_typeof(learning_context->'version') = 'number' AND learning_context->>'version' = '1'
        AND jsonb_typeof(learning_context->'goal') = 'string' AND char_length(learning_context->>'goal') BETWEEN 1 AND 4000
        AND jsonb_typeof(learning_context->'mode') = 'string' AND learning_context->>'mode' IN ('explain','guide','check','practice')
        AND jsonb_typeof(learning_context->'checkpoint') IN ('null','string') AND char_length(COALESCE(learning_context->>'checkpoint','')) <= 4000
        AND jsonb_typeof(learning_context->'next_step') IN ('null','string') AND char_length(COALESCE(learning_context->>'next_step','')) <= 4000
    ))
);
CREATE OR REPLACE FUNCTION guard_ai_session_learning_context() RETURNS trigger LANGUAGE plpgsql AS $body$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.learning_context IS NOT NULL OR NEW.learning_context_revision <> 0 THEN
            RAISE EXCEPTION 'Learning context requires an existing session' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;
    IF (OLD.learning_context IS NOT NULL OR NEW.learning_context IS NOT NULL) AND (
        NEW.student_id IS DISTINCT FROM OLD.student_id OR NEW.school_id IS DISTINCT FROM OLD.school_id
        OR NEW.initiated_by IS DISTINCT FROM OLD.initiated_by OR NEW.class_id IS DISTINCT FROM OLD.class_id
        OR NEW.discipline_id IS DISTINCT FROM OLD.discipline_id OR NEW.kb_topic_id IS DISTINCT FROM OLD.kb_topic_id
        OR NEW.cnt_module_id IS DISTINCT FROM OLD.cnt_module_id
    ) THEN
        RAISE EXCEPTION 'Learning context subject binding is immutable' USING ERRCODE = '23514';
    END IF;
    IF NEW.learning_context IS DISTINCT FROM OLD.learning_context THEN
        IF NEW.learning_context_revision <> OLD.learning_context_revision + 1 THEN
            RAISE EXCEPTION 'Learning context revision must advance once' USING ERRCODE = '23514';
        END IF;
        IF NEW.learning_context IS NOT NULL AND (OLD.status <> 'active' OR NEW.status <> 'active'
            OR OLD.closure_operation_id IS NOT NULL OR NEW.closure_operation_id IS NOT NULL) THEN
            RAISE EXCEPTION 'Learning context requires an active session' USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.learning_context_revision IS DISTINCT FROM OLD.learning_context_revision THEN
        RAISE EXCEPTION 'Learning context revision requires a change' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$body$;
CREATE TRIGGER ai_session_learning_context BEFORE INSERT OR UPDATE ON ai_sessions
FOR EACH ROW EXECUTE FUNCTION guard_ai_session_learning_context();
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE ai_sessions ADD CONSTRAINT ai_session_learning_context_rollback_safe CHECK (learning_context IS NULL AND learning_context_revision = 0)');
            DB::statement('ALTER TABLE ai_sessions DROP CONSTRAINT ai_session_learning_context_rollback_safe');
            DB::statement('DROP TRIGGER ai_session_learning_context ON ai_sessions');
            DB::statement('DROP FUNCTION guard_ai_session_learning_context()');
            DB::statement('ALTER TABLE ai_sessions DROP CONSTRAINT ai_session_learning_context_shape');
            Schema::table('ai_sessions', fn (Blueprint $table) => $table->dropColumn(['learning_context', 'learning_context_revision']));
        });
    }
};
