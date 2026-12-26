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
-- Preserve the original epoch/prefix. Retained education document rows are not a historical baseline.
LOCK TABLE school.idt_education_documents IN SHARE ROW EXCLUSIVE MODE;
CREATE TABLE school.idt_document_capture_changes (
    epoch uuid NOT NULL,
    cursor numeric(20,0) NOT NULL CHECK (cursor BETWEEN 1 AND 18446744073709551615),
    ordinal bigint NOT NULL CHECK (ordinal > 0),
    operation text NOT NULL CHECK (operation IN ('INSERT', 'UPDATE', 'DELETE')),
    before_school_id uuid,
    after_school_id uuid,
    PRIMARY KEY (epoch, cursor, ordinal),
    CHECK ((operation = 'INSERT' AND before_school_id IS NULL AND after_school_id IS NOT NULL)
        OR (operation = 'UPDATE' AND before_school_id IS NOT NULL AND after_school_id IS NOT NULL)
        OR (operation = 'DELETE' AND before_school_id IS NOT NULL AND after_school_id IS NULL))
);

CREATE OR REPLACE FUNCTION school.idt_document_capture_begin() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
BEGIN
    IF TG_LEVEL <> 'STATEMENT' OR TG_WHEN <> 'BEFORE' OR TG_RELID <> 'school.idt_education_documents'::regclass THEN
        RAISE EXCEPTION 'Unregistered Contingent education document capture writer';
    END IF;
    IF TG_OP = 'TRUNCATE' THEN RAISE EXCEPTION 'Contingent education document capture cannot be truncated'; END IF;
    PERFORM school.org_reporting_capture_begin(TG_RELID);
    RETURN NULL;
END $$;

CREATE OR REPLACE FUNCTION school.idt_document_capture_row() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
DECLARE cut record;
BEGIN
    IF TG_LEVEL <> 'ROW' OR TG_WHEN <> 'AFTER' OR TG_RELID <> 'school.idt_education_documents'::regclass THEN
        RAISE EXCEPTION 'Unregistered Contingent education document capture writer';
    END IF;
    SELECT * INTO STRICT cut FROM school.org_reporting_capture_next(TG_RELID);
    INSERT INTO school.idt_document_capture_changes
        (epoch, cursor, ordinal, operation, before_school_id, after_school_id)
        VALUES (cut.epoch, cut.cursor, cut.ordinal, TG_OP,
            CASE WHEN TG_OP <> 'INSERT' THEN OLD.school_id END,
            CASE WHEN TG_OP <> 'DELETE' THEN NEW.school_id END);
    RETURN NULL;
END $$;

CREATE OR REPLACE FUNCTION school.idt_document_capture_custody() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog AS $$
BEGIN
    IF TG_RELID <> 'school.idt_document_capture_changes'::regclass OR TG_WHEN <> 'BEFORE'
        OR TG_OP <> 'INSERT' OR TG_LEVEL <> 'ROW'
        OR current_user <> pg_get_userbyid((SELECT relowner FROM pg_class WHERE oid = TG_RELID))
        OR pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'Contingent education document capture custody is trigger-owned and immutable';
    END IF;
    IF EXISTS (SELECT 1 FROM school.org_reporting_capture_current('school.idt_education_documents'::regclass) e
        WHERE NEW.epoch = e.epoch AND NEW.cursor = e.cursor AND NEW.ordinal = e.ordinal) THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Contingent education document capture custody cannot be forged';
END $$;

DO $$
DECLARE custody_owner name;
BEGIN
    SELECT pg_get_userbyid(relowner) INTO STRICT custody_owner
        FROM pg_class WHERE oid = 'school.org_school_capture_epoch'::regclass;
    EXECUTE format('ALTER TABLE school.idt_document_capture_changes OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.idt_document_capture_begin() OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.idt_document_capture_row() OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.idt_document_capture_custody() OWNER TO %I', custody_owner);
END $$;

CREATE TRIGGER idt_document_capture_begin BEFORE INSERT OR UPDATE OR DELETE OR TRUNCATE
    ON school.idt_education_documents FOR EACH STATEMENT EXECUTE FUNCTION school.idt_document_capture_begin();
CREATE TRIGGER idt_document_capture_row AFTER INSERT OR UPDATE OR DELETE
    ON school.idt_education_documents FOR EACH ROW EXECUTE FUNCTION school.idt_document_capture_row();
CREATE TRIGGER idt_document_capture_custody BEFORE INSERT OR UPDATE OR DELETE
    ON school.idt_document_capture_changes FOR EACH ROW EXECUTE FUNCTION school.idt_document_capture_custody();
CREATE TRIGGER idt_document_capture_truncate BEFORE TRUNCATE
    ON school.idt_document_capture_changes FOR EACH STATEMENT EXECUTE FUNCTION school.idt_document_capture_custody();
ALTER TABLE school.idt_education_documents ENABLE ALWAYS TRIGGER idt_document_capture_begin;
ALTER TABLE school.idt_education_documents ENABLE ALWAYS TRIGGER idt_document_capture_row;
ALTER TABLE school.idt_document_capture_changes ENABLE ALWAYS TRIGGER idt_document_capture_custody;
ALTER TABLE school.idt_document_capture_changes ENABLE ALWAYS TRIGGER idt_document_capture_truncate;
SQL);
    }

    public function down(): void
    {
        app(ReportingCapture::class)->lockBeforeMutation();
        DB::unprepared('LOCK TABLE school.idt_education_documents, school.idt_document_capture_changes IN ACCESS EXCLUSIVE MODE');
        if (DB::table('school.idt_document_capture_changes')->exists()) {
            throw new LogicException('Cannot remove used Contingent education document capture custody');
        }
        DB::unprepared(<<<'SQL'
DROP TRIGGER idt_document_capture_begin ON school.idt_education_documents;
DROP TRIGGER idt_document_capture_row ON school.idt_education_documents;
DROP TABLE school.idt_document_capture_changes;
DROP FUNCTION school.idt_document_capture_begin();
DROP FUNCTION school.idt_document_capture_row();
DROP FUNCTION school.idt_document_capture_custody();
SQL);
    }
};
