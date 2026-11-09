<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- Install atomically with respect to direct writes and the network FK's SET NULL path.
LOCK TABLE school.org_school_networks, school.org_schools IN SHARE ROW EXCLUSIVE MODE;
CREATE TABLE school.org_school_capture_epoch (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    epoch uuid NOT NULL,
    cursor numeric(20,0) NOT NULL CHECK (cursor BETWEEN 0 AND 18446744073709551615),
    last_transaction xid8,
    last_ordinal bigint NOT NULL CHECK (last_ordinal >= 0),
    historical_baseline text NOT NULL DEFAULT 'unknown' CHECK (historical_baseline = 'unknown'),
    source_coverage text NOT NULL DEFAULT 'unknown' CHECK (source_coverage = 'unknown')
);
INSERT INTO school.org_school_capture_epoch (singleton, epoch, cursor, last_ordinal)
    VALUES (true, gen_random_uuid(), 0, 0);
CREATE TABLE school.org_school_capture_changes (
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

CREATE OR REPLACE FUNCTION school.org_school_capture_begin() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
DECLARE previous_transaction xid8;
BEGIN
    IF TG_LEVEL <> 'STATEMENT' OR TG_WHEN <> 'BEFORE'
        OR NOT (TG_RELID = 'school.org_schools'::regclass
            OR (TG_RELID = 'school.org_school_networks'::regclass AND TG_OP = 'DELETE')) THEN
        RAISE EXCEPTION 'Unregistered School registry capture writer';
    END IF;
    IF TG_OP = 'TRUNCATE' THEN
        RAISE EXCEPTION 'School registry capture cannot be truncated';
    END IF;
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

CREATE OR REPLACE FUNCTION school.org_school_capture_row() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
DECLARE cut school.org_school_capture_epoch%ROWTYPE;
BEGIN
    IF TG_RELID <> 'school.org_schools'::regclass OR TG_LEVEL <> 'ROW' OR TG_WHEN <> 'AFTER' THEN
        RAISE EXCEPTION 'Unregistered School registry capture writer';
    END IF;
    UPDATE school.org_school_capture_epoch SET last_ordinal = last_ordinal + 1
        WHERE singleton AND last_transaction = pg_current_xact_id() RETURNING * INTO cut;
    IF NOT FOUND THEN RAISE EXCEPTION 'School registry mutation has no capture fence'; END IF;
    -- Invalidation metadata only. No school/contact/settings/ministry values or human subjects.
    INSERT INTO school.org_school_capture_changes
        (epoch, cursor, ordinal, operation, before_school_id, after_school_id)
        VALUES (cut.epoch, cut.cursor, cut.last_ordinal, TG_OP,
            CASE WHEN TG_OP <> 'INSERT' THEN OLD.id END,
            CASE WHEN TG_OP <> 'DELETE' THEN NEW.id END);
    RETURN NULL;
END $$;

CREATE OR REPLACE FUNCTION school.org_school_capture_custody() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog AS $$
DECLARE cut school.org_school_capture_epoch%ROWTYPE;
BEGIN
    IF TG_OP = 'TRUNCATE' THEN RAISE EXCEPTION 'School registry capture custody cannot be truncated'; END IF;
    IF current_user <> pg_get_userbyid((SELECT relowner FROM pg_class WHERE oid = TG_RELID))
        OR pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'School registry capture custody is trigger-owned';
    END IF;
    IF TG_TABLE_NAME = 'org_school_capture_epoch' AND TG_OP = 'UPDATE' THEN
        IF NEW.singleton IS NOT DISTINCT FROM OLD.singleton AND NEW.epoch = OLD.epoch
            AND NEW.historical_baseline = OLD.historical_baseline AND NEW.source_coverage = OLD.source_coverage
            AND NEW.last_transaction = pg_current_xact_id()
            AND ((NEW.last_transaction IS DISTINCT FROM OLD.last_transaction
                    AND NEW.cursor = OLD.cursor + 1 AND NEW.last_ordinal = 0)
                OR (NEW.last_transaction IS NOT DISTINCT FROM OLD.last_transaction
                    AND NEW.cursor = OLD.cursor AND NEW.last_ordinal = OLD.last_ordinal + 1)) THEN
            RETURN NEW;
        END IF;
    ELSIF TG_TABLE_NAME = 'org_school_capture_changes' AND TG_OP = 'INSERT' THEN
        SELECT * INTO cut FROM school.org_school_capture_epoch WHERE singleton;
        IF cut.last_transaction = pg_current_xact_id() AND NEW.epoch = cut.epoch
            AND NEW.cursor = cut.cursor AND NEW.ordinal = cut.last_ordinal THEN
            RETURN NEW;
        END IF;
    END IF;
    RAISE EXCEPTION 'School registry capture custody cannot be rewritten';
END $$;

ALTER FUNCTION school.org_school_capture_begin() OWNER TO CURRENT_USER;
ALTER FUNCTION school.org_school_capture_row() OWNER TO CURRENT_USER;
ALTER FUNCTION school.org_school_capture_custody() OWNER TO CURRENT_USER;

-- Alphabetical BEFORE statement order: capture counter precedes the existing census lock.
CREATE TRIGGER org_school_capture_begin
    BEFORE INSERT OR UPDATE OR DELETE OR TRUNCATE ON school.org_schools
    FOR EACH STATEMENT EXECUTE FUNCTION school.org_school_capture_begin();
CREATE TRIGGER org_school_capture_network_delete
    BEFORE DELETE ON school.org_school_networks
    FOR EACH STATEMENT EXECUTE FUNCTION school.org_school_capture_begin();
CREATE TRIGGER org_school_capture_row
    AFTER INSERT OR UPDATE OR DELETE ON school.org_schools
    FOR EACH ROW EXECUTE FUNCTION school.org_school_capture_row();
CREATE TRIGGER org_school_capture_epoch_custody
    BEFORE INSERT OR UPDATE OR DELETE ON school.org_school_capture_epoch
    FOR EACH ROW EXECUTE FUNCTION school.org_school_capture_custody();
CREATE TRIGGER org_school_capture_epoch_truncate
    BEFORE TRUNCATE ON school.org_school_capture_epoch
    FOR EACH STATEMENT EXECUTE FUNCTION school.org_school_capture_custody();
CREATE TRIGGER org_school_capture_changes_custody
    BEFORE INSERT OR UPDATE OR DELETE ON school.org_school_capture_changes
    FOR EACH ROW EXECUTE FUNCTION school.org_school_capture_custody();
CREATE TRIGGER org_school_capture_changes_truncate
    BEFORE TRUNCATE ON school.org_school_capture_changes
    FOR EACH STATEMENT EXECUTE FUNCTION school.org_school_capture_custody();
ALTER TABLE school.org_schools ENABLE ALWAYS TRIGGER org_school_capture_begin;
ALTER TABLE school.org_schools ENABLE ALWAYS TRIGGER org_school_capture_row;
ALTER TABLE school.org_school_networks ENABLE ALWAYS TRIGGER org_school_capture_network_delete;
ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_custody;
ALTER TABLE school.org_school_capture_epoch ENABLE ALWAYS TRIGGER org_school_capture_epoch_truncate;
ALTER TABLE school.org_school_capture_changes ENABLE ALWAYS TRIGGER org_school_capture_changes_custody;
ALTER TABLE school.org_school_capture_changes ENABLE ALWAYS TRIGGER org_school_capture_changes_truncate;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('LOCK TABLE school.org_school_networks, school.org_schools, school.org_school_capture_epoch, school.org_school_capture_changes IN ACCESS EXCLUSIVE MODE');
        if (DB::table('school.org_school_capture_epoch')->where('cursor', '>', 0)->exists()
            || DB::table('school.org_school_capture_changes')->exists()) {
            throw new LogicException('Cannot remove used School registry capture custody');
        }
        DB::unprepared(<<<'SQL'
DROP TRIGGER org_school_capture_begin ON school.org_schools;
DROP TRIGGER org_school_capture_network_delete ON school.org_school_networks;
DROP TRIGGER org_school_capture_row ON school.org_schools;
DROP FUNCTION school.org_school_capture_begin();
DROP FUNCTION school.org_school_capture_row();
DROP TABLE school.org_school_capture_changes;
DROP TABLE school.org_school_capture_epoch;
DROP FUNCTION school.org_school_capture_custody();
SQL);
    }
};
