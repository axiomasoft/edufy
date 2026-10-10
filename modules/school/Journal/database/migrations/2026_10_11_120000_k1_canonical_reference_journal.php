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
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_absence_episodes
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('confirmed_by', 'declared_by', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_academic_debt_attempts
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('recorded_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_academic_debts
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('created_by', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_attendance
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('marked_by', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_attendance_episode_effects
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('applied_by', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_behavior_notes
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('author_id', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_class_sessions
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('conducted_by', 'planned_teacher_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_gia_admissions
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_gia_results
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_mark_disputes
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('raised_by', 'resolved_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_marks
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('graded_by', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON jrn_submissions
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('reviewed_by', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON lsn_assignments
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('created_by', 'student_id');
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_absence_episodes;
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_academic_debt_attempts;
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_academic_debts;
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_attendance;
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_attendance_episode_effects;
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_behavior_notes;
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_class_sessions;
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_gia_admissions;
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_gia_results;
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_mark_disputes;
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_marks;
DROP TRIGGER IF EXISTS k1_canonical_reference ON jrn_submissions;
DROP TRIGGER IF EXISTS k1_canonical_reference ON lsn_assignments;
SQL);
    }
};
