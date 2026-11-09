<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Contracts\ReportingCapture;

return new class extends Migration
{
    public function up(): void
    {
        app(ReportingCapture::class)->lockBeforeMutation();
        DB::unprepared(<<<'SQL'
-- Installation preserves the original prefix. Retained rows receive no baseline witness.
LOCK TABLE school.jrn_attendance, school.jrn_marks IN SHARE ROW EXCLUSIVE MODE;
CREATE TABLE school.jrn_reporting_capture_changes (
    epoch uuid NOT NULL,
    cursor numeric(20,0) NOT NULL CHECK (cursor BETWEEN 1 AND 18446744073709551615),
    ordinal bigint NOT NULL CHECK (ordinal > 0),
    dataset text NOT NULL CHECK (dataset IN ('attendance', 'mark')),
    operation text NOT NULL CHECK (operation IN ('INSERT', 'UPDATE', 'DELETE')),
    before_school_id uuid,
    after_school_id uuid,
    PRIMARY KEY (epoch, cursor, ordinal),
    CHECK ((operation = 'INSERT' AND before_school_id IS NULL AND after_school_id IS NOT NULL)
        OR (operation = 'UPDATE' AND before_school_id IS NOT NULL AND after_school_id IS NOT NULL)
        OR (operation = 'DELETE' AND before_school_id IS NOT NULL AND after_school_id IS NULL))
);

CREATE OR REPLACE FUNCTION school.jrn_reporting_capture_begin() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
BEGIN
    IF TG_LEVEL <> 'STATEMENT' OR TG_WHEN <> 'BEFORE'
        OR TG_RELID NOT IN ('school.jrn_attendance'::regclass, 'school.jrn_marks'::regclass) THEN
        RAISE EXCEPTION 'Unregistered Journal capture writer';
    END IF;
    IF TG_OP = 'TRUNCATE' THEN RAISE EXCEPTION 'Journal capture cannot be truncated'; END IF;
    PERFORM school.org_reporting_capture_begin(TG_RELID);
    RETURN NULL;
END $$;

CREATE OR REPLACE FUNCTION school.jrn_reporting_capture_row() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
DECLARE cut record;
BEGIN
    IF TG_LEVEL <> 'ROW' OR TG_WHEN <> 'AFTER'
        OR TG_OP NOT IN ('INSERT', 'UPDATE', 'DELETE')
        OR TG_RELID NOT IN ('school.jrn_attendance'::regclass, 'school.jrn_marks'::regclass) THEN
        RAISE EXCEPTION 'Unregistered Journal capture writer';
    END IF;
    SELECT * INTO STRICT cut FROM school.org_reporting_capture_next(TG_RELID);
    INSERT INTO school.jrn_reporting_capture_changes
        (epoch, cursor, ordinal, dataset, operation, before_school_id, after_school_id)
        VALUES (cut.epoch, cut.cursor, cut.ordinal,
            CASE TG_RELID WHEN 'school.jrn_attendance'::regclass THEN 'attendance' ELSE 'mark' END,
            TG_OP, CASE WHEN TG_OP <> 'INSERT' THEN OLD.school_id END,
            CASE WHEN TG_OP <> 'DELETE' THEN NEW.school_id END);
    RETURN NULL;
END $$;

CREATE OR REPLACE FUNCTION school.jrn_reporting_capture_custody() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog AS $$
DECLARE writer regclass;
BEGIN
    IF TG_RELID <> 'school.jrn_reporting_capture_changes'::regclass OR TG_WHEN <> 'BEFORE'
        OR TG_OP <> 'INSERT' OR TG_LEVEL <> 'ROW'
        OR current_user <> pg_get_userbyid((SELECT relowner FROM pg_class WHERE oid = TG_RELID))
        OR pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'Journal capture custody is trigger-owned and immutable';
    END IF;
    writer := CASE NEW.dataset WHEN 'attendance' THEN 'school.jrn_attendance'::regclass
        WHEN 'mark' THEN 'school.jrn_marks'::regclass ELSE NULL END;
    IF writer IS NOT NULL AND EXISTS (SELECT 1 FROM school.org_reporting_capture_current(writer) e
        WHERE NEW.epoch = e.epoch AND NEW.cursor = e.cursor AND NEW.ordinal = e.ordinal) THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Journal capture custody cannot be forged';
END $$;

DO $$
DECLARE custody_owner name;
BEGIN
    SELECT pg_get_userbyid(relowner) INTO STRICT custody_owner
        FROM pg_class WHERE oid = 'school.org_school_capture_epoch'::regclass;
    EXECUTE format('ALTER TABLE school.jrn_reporting_capture_changes OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.jrn_reporting_capture_begin() OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.jrn_reporting_capture_row() OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.jrn_reporting_capture_custody() OWNER TO %I', custody_owner);
END $$;

CREATE TRIGGER jrn_reporting_capture_begin BEFORE INSERT OR UPDATE OR DELETE OR TRUNCATE
    ON school.jrn_attendance FOR EACH STATEMENT EXECUTE FUNCTION school.jrn_reporting_capture_begin();
CREATE TRIGGER jrn_reporting_capture_row AFTER INSERT OR UPDATE OR DELETE
    ON school.jrn_attendance FOR EACH ROW EXECUTE FUNCTION school.jrn_reporting_capture_row();
CREATE TRIGGER jrn_reporting_capture_begin BEFORE INSERT OR UPDATE OR DELETE OR TRUNCATE
    ON school.jrn_marks FOR EACH STATEMENT EXECUTE FUNCTION school.jrn_reporting_capture_begin();
CREATE TRIGGER jrn_reporting_capture_row AFTER INSERT OR UPDATE OR DELETE
    ON school.jrn_marks FOR EACH ROW EXECUTE FUNCTION school.jrn_reporting_capture_row();
CREATE TRIGGER jrn_reporting_capture_custody BEFORE INSERT OR UPDATE OR DELETE
    ON school.jrn_reporting_capture_changes FOR EACH ROW EXECUTE FUNCTION school.jrn_reporting_capture_custody();
CREATE TRIGGER jrn_reporting_capture_truncate BEFORE TRUNCATE
    ON school.jrn_reporting_capture_changes FOR EACH STATEMENT EXECUTE FUNCTION school.jrn_reporting_capture_custody();
ALTER TABLE school.jrn_attendance ENABLE ALWAYS TRIGGER jrn_reporting_capture_begin;
ALTER TABLE school.jrn_attendance ENABLE ALWAYS TRIGGER jrn_reporting_capture_row;
ALTER TABLE school.jrn_marks ENABLE ALWAYS TRIGGER jrn_reporting_capture_begin;
ALTER TABLE school.jrn_marks ENABLE ALWAYS TRIGGER jrn_reporting_capture_row;
ALTER TABLE school.jrn_reporting_capture_changes ENABLE ALWAYS TRIGGER jrn_reporting_capture_custody;
ALTER TABLE school.jrn_reporting_capture_changes ENABLE ALWAYS TRIGGER jrn_reporting_capture_truncate;
SQL);
    }

    public function down(): void
    {
        app(ReportingCapture::class)->lockBeforeMutation();
        DB::unprepared('LOCK TABLE school.jrn_attendance, school.jrn_marks, school.jrn_reporting_capture_changes IN ACCESS EXCLUSIVE MODE');
        if (DB::table('school.jrn_reporting_capture_changes')->exists()) {
            throw new LogicException('Cannot remove used Journal capture custody');
        }
        DB::unprepared(<<<'SQL'
DROP TRIGGER jrn_reporting_capture_begin ON school.jrn_attendance;
DROP TRIGGER jrn_reporting_capture_row ON school.jrn_attendance;
DROP TRIGGER jrn_reporting_capture_begin ON school.jrn_marks;
DROP TRIGGER jrn_reporting_capture_row ON school.jrn_marks;
DROP TABLE school.jrn_reporting_capture_changes;
DROP FUNCTION school.jrn_reporting_capture_begin();
DROP FUNCTION school.jrn_reporting_capture_row();
DROP FUNCTION school.jrn_reporting_capture_custody();
SQL);
    }
};
