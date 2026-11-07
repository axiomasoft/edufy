<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        app(\SchoolOrg\Contracts\ReportingCapture::class)->lockBeforeMutation();
        DB::unprepared(<<<'SQL'
-- Installation preserves the existing prefix and creates no retrospective baseline.
LOCK TABLE school.idt_school_enrollments, school.idt_student_enrollments IN SHARE ROW EXCLUSIVE MODE;
CREATE TABLE school.idt_enrollment_capture_changes (
    epoch uuid NOT NULL,
    cursor numeric(20,0) NOT NULL CHECK (cursor BETWEEN 1 AND 18446744073709551615),
    ordinal bigint NOT NULL CHECK (ordinal > 0),
    dataset text NOT NULL CHECK (dataset IN ('school_enrollment', 'student_enrollment')),
    operation text NOT NULL CHECK (operation IN ('INSERT', 'UPDATE', 'DELETE')),
    before_school_id uuid,
    after_school_id uuid,
    PRIMARY KEY (epoch, cursor, ordinal),
    CHECK ((operation = 'INSERT' AND before_school_id IS NULL AND after_school_id IS NOT NULL)
        OR (operation = 'UPDATE' AND before_school_id IS NOT NULL AND after_school_id IS NOT NULL)
        OR (operation = 'DELETE' AND before_school_id IS NOT NULL AND after_school_id IS NULL))
);

CREATE OR REPLACE FUNCTION school.idt_enrollment_capture_begin() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
BEGIN
    IF TG_LEVEL <> 'STATEMENT' OR TG_WHEN <> 'BEFORE'
        OR TG_RELID NOT IN ('school.idt_school_enrollments'::regclass, 'school.idt_student_enrollments'::regclass) THEN
        RAISE EXCEPTION 'Unregistered Contingent enrollment capture writer';
    END IF;
    IF TG_OP = 'TRUNCATE' THEN RAISE EXCEPTION 'Contingent enrollment capture cannot be truncated'; END IF;
    PERFORM school.org_reporting_capture_begin(TG_RELID);
    RETURN NULL;
END $$;

CREATE OR REPLACE FUNCTION school.idt_enrollment_capture_row() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
DECLARE cut record;
BEGIN
    IF TG_LEVEL <> 'ROW' OR TG_WHEN <> 'AFTER'
        OR TG_RELID NOT IN ('school.idt_school_enrollments'::regclass, 'school.idt_student_enrollments'::regclass) THEN
        RAISE EXCEPTION 'Unregistered Contingent enrollment capture writer';
    END IF;
    SELECT * INTO STRICT cut FROM school.org_reporting_capture_next(TG_RELID);
    INSERT INTO school.idt_enrollment_capture_changes
        (epoch, cursor, ordinal, dataset, operation, before_school_id, after_school_id)
        VALUES (cut.epoch, cut.cursor, cut.ordinal,
            CASE WHEN TG_RELID = 'school.idt_school_enrollments'::regclass THEN 'school_enrollment' ELSE 'student_enrollment' END,
            TG_OP, CASE WHEN TG_OP <> 'INSERT' THEN OLD.school_id END,
            CASE WHEN TG_OP <> 'DELETE' THEN NEW.school_id END);
    RETURN NULL;
END $$;

CREATE OR REPLACE FUNCTION school.idt_enrollment_capture_custody() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog AS $$
BEGIN
    IF TG_RELID <> 'school.idt_enrollment_capture_changes'::regclass OR TG_WHEN <> 'BEFORE'
        OR TG_OP <> 'INSERT' OR TG_LEVEL <> 'ROW'
        OR current_user <> pg_get_userbyid((SELECT relowner FROM pg_class WHERE oid = TG_RELID))
        OR pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'Contingent enrollment capture custody is trigger-owned and immutable';
    END IF;
    IF EXISTS (SELECT 1 FROM school.org_reporting_capture_current(
        CASE NEW.dataset WHEN 'school_enrollment' THEN 'school.idt_school_enrollments'::regclass
            ELSE 'school.idt_student_enrollments'::regclass END) e
        WHERE NEW.epoch = e.epoch AND NEW.cursor = e.cursor AND NEW.ordinal = e.ordinal) THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Contingent enrollment capture custody cannot be forged';
END $$;

-- A service's trusted migration owner is shared; runtime LOGIN never inherits it.
-- Align definers on reinstall without granting Contingent runtime counter mutation rights.
DO $$
DECLARE custody_owner name;
BEGIN
    SELECT pg_get_userbyid(relowner) INTO STRICT custody_owner
        FROM pg_class WHERE oid = 'school.org_school_capture_epoch'::regclass;
    EXECUTE format('ALTER TABLE school.idt_enrollment_capture_changes OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.idt_enrollment_capture_begin() OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.idt_enrollment_capture_row() OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.idt_enrollment_capture_custody() OWNER TO %I', custody_owner);
END $$;

CREATE TRIGGER idt_enrollment_capture_begin BEFORE INSERT OR UPDATE OR DELETE OR TRUNCATE
    ON school.idt_school_enrollments FOR EACH STATEMENT EXECUTE FUNCTION school.idt_enrollment_capture_begin();
CREATE TRIGGER idt_enrollment_capture_row AFTER INSERT OR UPDATE OR DELETE
    ON school.idt_school_enrollments FOR EACH ROW EXECUTE FUNCTION school.idt_enrollment_capture_row();
CREATE TRIGGER idt_enrollment_capture_begin BEFORE INSERT OR UPDATE OR DELETE OR TRUNCATE
    ON school.idt_student_enrollments FOR EACH STATEMENT EXECUTE FUNCTION school.idt_enrollment_capture_begin();
CREATE TRIGGER idt_enrollment_capture_row AFTER INSERT OR UPDATE OR DELETE
    ON school.idt_student_enrollments FOR EACH ROW EXECUTE FUNCTION school.idt_enrollment_capture_row();
CREATE TRIGGER idt_enrollment_capture_custody BEFORE INSERT OR UPDATE OR DELETE
    ON school.idt_enrollment_capture_changes FOR EACH ROW EXECUTE FUNCTION school.idt_enrollment_capture_custody();
CREATE TRIGGER idt_enrollment_capture_truncate BEFORE TRUNCATE
    ON school.idt_enrollment_capture_changes FOR EACH STATEMENT EXECUTE FUNCTION school.idt_enrollment_capture_custody();
ALTER TABLE school.idt_school_enrollments ENABLE ALWAYS TRIGGER idt_enrollment_capture_begin;
ALTER TABLE school.idt_school_enrollments ENABLE ALWAYS TRIGGER idt_enrollment_capture_row;
ALTER TABLE school.idt_student_enrollments ENABLE ALWAYS TRIGGER idt_enrollment_capture_begin;
ALTER TABLE school.idt_student_enrollments ENABLE ALWAYS TRIGGER idt_enrollment_capture_row;
ALTER TABLE school.idt_enrollment_capture_changes ENABLE ALWAYS TRIGGER idt_enrollment_capture_custody;
ALTER TABLE school.idt_enrollment_capture_changes ENABLE ALWAYS TRIGGER idt_enrollment_capture_truncate;
SQL);
    }

    public function down(): void
    {
        app(\SchoolOrg\Contracts\ReportingCapture::class)->lockBeforeMutation();
        DB::unprepared('LOCK TABLE school.idt_school_enrollments, school.idt_student_enrollments, school.idt_enrollment_capture_changes IN ACCESS EXCLUSIVE MODE');
        if (DB::table('school.idt_enrollment_capture_changes')->exists()) {
            throw new LogicException('Cannot remove used Contingent enrollment capture custody');
        }
        DB::unprepared(<<<'SQL'
DROP TRIGGER idt_enrollment_capture_begin ON school.idt_school_enrollments;
DROP TRIGGER idt_enrollment_capture_row ON school.idt_school_enrollments;
DROP TRIGGER idt_enrollment_capture_begin ON school.idt_student_enrollments;
DROP TRIGGER idt_enrollment_capture_row ON school.idt_student_enrollments;
DROP TABLE school.idt_enrollment_capture_changes;
DROP FUNCTION school.idt_enrollment_capture_begin();
DROP FUNCTION school.idt_enrollment_capture_row();
DROP FUNCTION school.idt_enrollment_capture_custody();
SQL);
    }
};
