<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SELECT singleton FROM school.org_school_capture_epoch WHERE singleton FOR UPDATE;
-- INVOKER is essential: blanket EXECUTE regrants must not elevate a runtime caller.
-- Only an owner-aligned registered producer definer trigger can participate.
CREATE OR REPLACE FUNCTION school.org_reporting_capture_assert(writer regclass) RETURNS void
LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS $$
BEGIN
    IF pg_trigger_depth() < 1
        OR current_user <> pg_get_userbyid((SELECT relowner FROM pg_class WHERE oid = 'school.org_school_capture_epoch'::regclass))
        OR NOT EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE c.oid = writer AND n.nspname = 'school' AND c.relkind = 'r'
                AND (c.relname IN ('idt_school_enrollments', 'idt_student_enrollments')
                    OR (c.relname = 'idt_school_staff'
                        AND to_regprocedure('school.idt_staff_capture_begin()') IS NOT NULL)
                    OR (c.relname = 'idt_education_documents'
                        AND to_regprocedure('school.idt_document_capture_begin()') IS NOT NULL)
                    OR (c.relname IN ('jrn_attendance', 'jrn_marks')
                        AND to_regprocedure('school.jrn_reporting_capture_begin()') IS NOT NULL)
                    OR (c.relname IN ('jrn_gia_admissions', 'jrn_gia_results')
                        AND to_regprocedure('school.jrn_gia_capture_begin()') IS NOT NULL))) THEN
        RAISE EXCEPTION 'School reporting capture requires a registered owner trigger';
    END IF;
END $$;

CREATE OR REPLACE FUNCTION school.org_reporting_capture_begin(writer regclass) RETURNS void
LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS $$
DECLARE previous_transaction xid8;
BEGIN
    PERFORM school.org_reporting_capture_assert(writer);
    SELECT last_transaction INTO previous_transaction
        FROM school.org_school_capture_epoch WHERE singleton FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'School reporting capture epoch is unavailable'; END IF;
    IF previous_transaction IS DISTINCT FROM pg_current_xact_id() THEN
        UPDATE school.org_school_capture_epoch
            SET cursor = cursor + 1, last_transaction = pg_current_xact_id(), last_ordinal = 0
            WHERE singleton;
    END IF;
END $$;

CREATE OR REPLACE FUNCTION school.org_reporting_capture_next(writer regclass)
RETURNS TABLE(epoch uuid, cursor numeric, ordinal bigint)
LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS $$
BEGIN
    PERFORM school.org_reporting_capture_assert(writer);
    RETURN QUERY UPDATE school.org_school_capture_epoch AS e SET last_ordinal = e.last_ordinal + 1
        WHERE e.singleton AND e.last_transaction = pg_current_xact_id()
        RETURNING e.epoch, e.cursor, e.last_ordinal;
    IF NOT FOUND THEN RAISE EXCEPTION 'School reporting mutation has no capture fence'; END IF;
END $$;

CREATE OR REPLACE FUNCTION school.org_reporting_capture_current(writer regclass)
RETURNS TABLE(epoch uuid, cursor numeric, ordinal bigint)
LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS $$
BEGIN
    PERFORM school.org_reporting_capture_assert(writer);
    RETURN QUERY SELECT e.epoch, e.cursor, e.last_ordinal FROM school.org_school_capture_epoch e
        WHERE e.singleton AND e.last_transaction = pg_current_xact_id();
    IF NOT FOUND THEN RAISE EXCEPTION 'School reporting mutation has no capture fence'; END IF;
END $$;

DO $$
DECLARE custody_owner name;
BEGIN
    SELECT pg_get_userbyid(relowner) INTO STRICT custody_owner
        FROM pg_class WHERE oid = 'school.org_school_capture_epoch'::regclass;
    EXECUTE format('ALTER FUNCTION school.org_reporting_capture_assert(regclass) OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.org_reporting_capture_begin(regclass) OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.org_reporting_capture_next(regclass) OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.org_reporting_capture_current(regclass) OWNER TO %I', custody_owner);
END $$;
SQL);
    }

    public function down(): void
    {
        DB::select('SELECT singleton FROM school.org_school_capture_epoch WHERE singleton FOR UPDATE');
        if (DB::selectOne("SELECT to_regprocedure('school.idt_enrollment_capture_begin()') IS NOT NULL OR to_regprocedure('school.idt_staff_capture_begin()') IS NOT NULL OR to_regprocedure('school.jrn_reporting_capture_begin()') IS NOT NULL OR to_regprocedure('school.jrn_gia_capture_begin()') IS NOT NULL OR to_regprocedure('school.idt_document_capture_begin()') IS NOT NULL AS installed")->installed) {
            throw new LogicException('Remove dependent enrollment/staff/Journal/document capture before the School reporting port');
        }
        DB::unprepared(<<<'SQL'
DROP FUNCTION school.org_reporting_capture_next(regclass);
DROP FUNCTION school.org_reporting_capture_current(regclass);
DROP FUNCTION school.org_reporting_capture_begin(regclass);
DROP FUNCTION school.org_reporting_capture_assert(regclass);
SQL);
    }
};
