<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * B2.2 explicit registry of new canonical account columns. NULL and unchanged
 * values are skipped. The guard call is schema-qualified; this migration does not insert rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION k1_guard_canonical_reference() RETURNS trigger
LANGUAGE plpgsql
AS $body$
DECLARE
    col text;
    ref uuid;
    ids uuid[];
BEGIN
    ids := ARRAY[]::uuid[];
    FOREACH col IN ARRAY TG_ARGV LOOP
        IF TG_OP = 'UPDATE' AND (pg_catalog.to_jsonb(NEW) ->> col) IS NOT DISTINCT FROM (pg_catalog.to_jsonb(OLD) ->> col) THEN
            CONTINUE;
        END IF;
        IF (pg_catalog.to_jsonb(NEW) ->> col) IS NULL THEN
            CONTINUE;
        END IF;
        ref := (pg_catalog.to_jsonb(NEW) ->> col)::uuid;
        IF ref IS NULL THEN
            CONTINUE;
        END IF;
        ids := ids || ARRAY[ref];
    END LOOP;
    IF pg_catalog.cardinality(ids) = 0 THEN
        RETURN NEW;
    END IF;
    SELECT pg_catalog.array_agg(x ORDER BY x) INTO ids FROM (SELECT DISTINCT pg_catalog.unnest(ids) AS x) s;
    FOREACH ref IN ARRAY ids LOOP
        PERFORM identity.assert_canonical_reference_v1(ref);
    END LOOP;
    RETURN NEW;
END;
$body$;
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_crisis_events
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('reviewed_by', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_cross_border_notifications
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('recorded_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_cross_border_recipients
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('recorded_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_lesson_summaries
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_primary_collections
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_recommendations
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_sessions
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_task_payloads
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_task_slots
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('initiated_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON ai_tasks
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('confirmed_by', 'initiated_by', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON idt_knowledge_map
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON tch_reports
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('author_id');
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS k1_canonical_reference ON ai_crisis_events;
DROP TRIGGER IF EXISTS k1_canonical_reference ON ai_cross_border_notifications;
DROP TRIGGER IF EXISTS k1_canonical_reference ON ai_cross_border_recipients;
DROP TRIGGER IF EXISTS k1_canonical_reference ON ai_lesson_summaries;
DROP TRIGGER IF EXISTS k1_canonical_reference ON ai_primary_collections;
DROP TRIGGER IF EXISTS k1_canonical_reference ON ai_recommendations;
DROP TRIGGER IF EXISTS k1_canonical_reference ON ai_sessions;
DROP TRIGGER IF EXISTS k1_canonical_reference ON ai_task_payloads;
DROP TRIGGER IF EXISTS k1_canonical_reference ON ai_task_slots;
DROP TRIGGER IF EXISTS k1_canonical_reference ON ai_tasks;
DROP TRIGGER IF EXISTS k1_canonical_reference ON idt_knowledge_map;
DROP TRIGGER IF EXISTS k1_canonical_reference ON tch_reports;
SQL);
    }
};
