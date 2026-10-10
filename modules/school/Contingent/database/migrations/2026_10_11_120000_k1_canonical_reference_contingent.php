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
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON idt_education_documents
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('issued_by', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON idt_enrollment_leaves
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('created_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON idt_enrollment_orders
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('signed_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON idt_school_enrollments
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON idt_school_staff
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('user_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON idt_staff_verifications
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('reviewed_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON idt_student_enrollments
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON idt_student_expulsions
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('initiated_by', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON idt_student_transfers
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('initiated_by', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON org_class_transfers
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('initiated_by', 'student_id');
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS k1_canonical_reference ON idt_education_documents;
DROP TRIGGER IF EXISTS k1_canonical_reference ON idt_enrollment_leaves;
DROP TRIGGER IF EXISTS k1_canonical_reference ON idt_enrollment_orders;
DROP TRIGGER IF EXISTS k1_canonical_reference ON idt_school_enrollments;
DROP TRIGGER IF EXISTS k1_canonical_reference ON idt_school_staff;
DROP TRIGGER IF EXISTS k1_canonical_reference ON idt_staff_verifications;
DROP TRIGGER IF EXISTS k1_canonical_reference ON idt_student_enrollments;
DROP TRIGGER IF EXISTS k1_canonical_reference ON idt_student_expulsions;
DROP TRIGGER IF EXISTS k1_canonical_reference ON idt_student_transfers;
DROP TRIGGER IF EXISTS k1_canonical_reference ON org_class_transfers;
SQL);
    }
};
