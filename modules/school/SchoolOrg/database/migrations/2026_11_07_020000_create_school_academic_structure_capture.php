<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Preserve the existing epoch and prefix. No baseline or old academic versions are invented.
-- Counter before owning relations, also during installation/removal.
SELECT singleton FROM school.org_school_capture_epoch WHERE singleton FOR UPDATE;
LOCK TABLE school.org_academic_years, school.org_classes IN SHARE ROW EXCLUSIVE MODE;
CREATE TABLE school.org_structure_capture_changes (
    epoch uuid NOT NULL,
    cursor numeric(20,0) NOT NULL CHECK (cursor BETWEEN 1 AND 18446744073709551615),
    ordinal bigint NOT NULL CHECK (ordinal > 0),
    dataset text NOT NULL CHECK (dataset IN ('academic_year', 'class')),
    operation text NOT NULL CHECK (operation IN ('INSERT', 'UPDATE', 'DELETE')),
    before_school_id uuid,
    after_school_id uuid,
    PRIMARY KEY (epoch, cursor, ordinal),
    CHECK ((operation = 'INSERT' AND before_school_id IS NULL AND after_school_id IS NOT NULL)
        OR (operation = 'UPDATE' AND before_school_id IS NOT NULL AND after_school_id IS NOT NULL)
        OR (operation = 'DELETE' AND before_school_id IS NOT NULL AND after_school_id IS NULL))
);

CREATE OR REPLACE FUNCTION school.org_structure_capture_begin() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
DECLARE previous_transaction xid8;
BEGIN
    IF TG_LEVEL <> 'STATEMENT' OR TG_WHEN <> 'BEFORE'
        OR TG_RELID NOT IN ('school.org_academic_years'::regclass, 'school.org_classes'::regclass) THEN
        RAISE EXCEPTION 'Unregistered School academic capture writer';
    END IF;
    IF TG_OP = 'TRUNCATE' THEN RAISE EXCEPTION 'School academic capture cannot be truncated'; END IF;
    SELECT last_transaction INTO previous_transaction
        FROM school.org_school_capture_epoch WHERE singleton FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'School registry capture epoch is unavailable'; END IF;
    IF previous_transaction IS DISTINCT FROM pg_current_xact_id() THEN
        UPDATE school.org_school_capture_epoch
            SET cursor = cursor + 1, last_transaction = pg_current_xact_id(), last_ordinal = 0
            WHERE singleton;
    END IF;
    RETURN NULL;
END $$;

CREATE OR REPLACE FUNCTION school.org_structure_capture_row() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
DECLARE cut school.org_school_capture_epoch%ROWTYPE;
BEGIN
    IF TG_LEVEL <> 'ROW' OR TG_WHEN <> 'AFTER'
        OR TG_RELID NOT IN ('school.org_academic_years'::regclass, 'school.org_classes'::regclass) THEN
        RAISE EXCEPTION 'Unregistered School academic capture writer';
    END IF;
    UPDATE school.org_school_capture_epoch SET last_ordinal = last_ordinal + 1
        WHERE singleton AND last_transaction = pg_current_xact_id() RETURNING * INTO cut;
    IF NOT FOUND THEN RAISE EXCEPTION 'School academic mutation has no capture fence'; END IF;
    -- Whole-school invalidation needs no class/year identities, source values or human references.
    INSERT INTO school.org_structure_capture_changes
        (epoch, cursor, ordinal, dataset, operation, before_school_id, after_school_id)
        VALUES (cut.epoch, cut.cursor, cut.last_ordinal,
            CASE WHEN TG_RELID = 'school.org_academic_years'::regclass THEN 'academic_year' ELSE 'class' END,
            TG_OP, CASE WHEN TG_OP <> 'INSERT' THEN OLD.school_id END,
            CASE WHEN TG_OP <> 'DELETE' THEN NEW.school_id END);
    RETURN NULL;
END $$;

CREATE OR REPLACE FUNCTION school.org_structure_capture_custody() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog AS $$
DECLARE cut school.org_school_capture_epoch%ROWTYPE;
BEGIN
    IF TG_RELID <> 'school.org_structure_capture_changes'::regclass OR TG_WHEN <> 'BEFORE'
        OR TG_OP <> 'INSERT' OR TG_LEVEL <> 'ROW'
        OR current_user <> pg_get_userbyid((SELECT relowner FROM pg_class WHERE oid = TG_RELID))
        OR pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'School academic capture custody is trigger-owned and immutable';
    END IF;
    SELECT * INTO cut FROM school.org_school_capture_epoch WHERE singleton;
    IF cut.last_transaction = pg_current_xact_id() AND NEW.epoch = cut.epoch
        AND NEW.cursor = cut.cursor AND NEW.ordinal = cut.last_ordinal THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'School academic capture custody cannot be forged';
END $$;

-- New definers and custody use the existing counter's owner, including an administrator reinstall.
DO $$
DECLARE custody_owner name;
BEGIN
    SELECT pg_get_userbyid(relowner) INTO STRICT custody_owner
        FROM pg_class WHERE oid = 'school.org_school_capture_epoch'::regclass;
    EXECUTE format('ALTER TABLE school.org_structure_capture_changes OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.org_structure_capture_begin() OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.org_structure_capture_row() OWNER TO %I', custody_owner);
    EXECUTE format('ALTER FUNCTION school.org_structure_capture_custody() OWNER TO %I', custody_owner);
END $$;

-- UPDATE OF is intentional: excluded reference-only FK SET NULL effects never acquire this fence
-- after a room/staff parent lock. No capture registration or trigger is added to Contingent.
CREATE TRIGGER org_structure_capture_begin
    BEFORE INSERT OR UPDATE OF id, school_id, name, starts_on, ends_on OR DELETE OR TRUNCATE
    ON school.org_academic_years FOR EACH STATEMENT EXECUTE FUNCTION school.org_structure_capture_begin();
CREATE TRIGGER org_structure_capture_row
    AFTER INSERT OR UPDATE OF id, school_id, name, starts_on, ends_on OR DELETE
    ON school.org_academic_years FOR EACH ROW EXECUTE FUNCTION school.org_structure_capture_row();
CREATE TRIGGER org_structure_capture_begin
    BEFORE INSERT OR UPDATE OF id, school_id, academic_year_id, grade OR DELETE OR TRUNCATE
    ON school.org_classes FOR EACH STATEMENT EXECUTE FUNCTION school.org_structure_capture_begin();
CREATE TRIGGER org_structure_capture_row
    AFTER INSERT OR UPDATE OF id, school_id, academic_year_id, grade OR DELETE
    ON school.org_classes FOR EACH ROW EXECUTE FUNCTION school.org_structure_capture_row();
CREATE TRIGGER org_structure_capture_custody
    BEFORE INSERT OR UPDATE OR DELETE ON school.org_structure_capture_changes
    FOR EACH ROW EXECUTE FUNCTION school.org_structure_capture_custody();
CREATE TRIGGER org_structure_capture_truncate
    BEFORE TRUNCATE ON school.org_structure_capture_changes
    FOR EACH STATEMENT EXECUTE FUNCTION school.org_structure_capture_custody();
ALTER TABLE school.org_academic_years ENABLE ALWAYS TRIGGER org_structure_capture_begin;
ALTER TABLE school.org_academic_years ENABLE ALWAYS TRIGGER org_structure_capture_row;
ALTER TABLE school.org_classes ENABLE ALWAYS TRIGGER org_structure_capture_begin;
ALTER TABLE school.org_classes ENABLE ALWAYS TRIGGER org_structure_capture_row;
ALTER TABLE school.org_structure_capture_changes ENABLE ALWAYS TRIGGER org_structure_capture_custody;
ALTER TABLE school.org_structure_capture_changes ENABLE ALWAYS TRIGGER org_structure_capture_truncate;
SQL);
    }

    public function down(): void
    {
        DB::select('SELECT singleton FROM school.org_school_capture_epoch WHERE singleton FOR UPDATE');
        DB::unprepared('LOCK TABLE school.org_academic_years, school.org_classes, school.org_structure_capture_changes IN ACCESS EXCLUSIVE MODE');
        if (DB::table('school.org_structure_capture_changes')->exists()) {
            throw new LogicException('Cannot remove used School academic capture custody');
        }
        DB::unprepared(<<<'SQL'
DROP TRIGGER org_structure_capture_begin ON school.org_academic_years;
DROP TRIGGER org_structure_capture_row ON school.org_academic_years;
DROP TRIGGER org_structure_capture_begin ON school.org_classes;
DROP TRIGGER org_structure_capture_row ON school.org_classes;
DROP TABLE school.org_structure_capture_changes;
DROP FUNCTION school.org_structure_capture_begin();
DROP FUNCTION school.org_structure_capture_row();
DROP FUNCTION school.org_structure_capture_custody();
SQL);
    }
};
