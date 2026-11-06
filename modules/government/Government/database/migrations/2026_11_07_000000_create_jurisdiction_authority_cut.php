<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Installation cannot race an old writer. Existing rows are not a historical baseline.
        DB::unprepared(<<<'SQL'
LOCK TABLE government.org_school_ministry_history IN SHARE ROW EXCLUSIVE MODE;
CREATE TABLE government.gov_jurisdiction_authority_epoch (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    epoch uuid NOT NULL,
    cursor numeric(20,0) NOT NULL CHECK (cursor BETWEEN 0 AND 18446744073709551615),
    last_transaction xid8,
    last_ordinal bigint NOT NULL CHECK (last_ordinal >= 0)
);
INSERT INTO government.gov_jurisdiction_authority_epoch VALUES (true, gen_random_uuid(), 0, NULL, 0);
CREATE TABLE government.gov_jurisdiction_authority_changes (
    epoch uuid NOT NULL,
    cursor numeric(20,0) NOT NULL CHECK (cursor BETWEEN 1 AND 18446744073709551615),
    ordinal bigint NOT NULL CHECK (ordinal > 0),
    operation text NOT NULL CHECK (operation IN ('INSERT', 'UPDATE', 'DELETE')),
    history_id uuid NOT NULL,
    before_values jsonb,
    after_values jsonb,
    writer_login name NOT NULL,
    recorded_at timestamptz NOT NULL,
    PRIMARY KEY (epoch, cursor, ordinal),
    CHECK ((operation = 'INSERT' AND before_values IS NULL AND after_values IS NOT NULL)
        OR (operation = 'UPDATE' AND before_values IS NOT NULL AND after_values IS NOT NULL)
        OR (operation = 'DELETE' AND before_values IS NOT NULL AND after_values IS NULL))
);

-- All functions are trigger-only. Definers have a fixed search_path and qualified relations.
CREATE OR REPLACE FUNCTION government.gov_jurisdiction_authority_begin() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
DECLARE previous_transaction xid8;
BEGIN
    IF TG_RELID <> 'government.org_school_ministry_history'::regclass OR TG_LEVEL <> 'STATEMENT' OR TG_WHEN <> 'BEFORE' THEN
        RAISE EXCEPTION 'Unregistered jurisdiction authority writer';
    END IF;
    IF TG_OP = 'TRUNCATE' THEN
        RAISE EXCEPTION 'Jurisdiction authority history cannot be truncated';
    END IF;
    SELECT last_transaction INTO previous_transaction
        FROM government.gov_jurisdiction_authority_epoch WHERE singleton FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'Jurisdiction authority epoch is unavailable'; END IF;
    IF previous_transaction IS DISTINCT FROM pg_current_xact_id() THEN
        UPDATE government.gov_jurisdiction_authority_epoch
            SET cursor = cursor + 1, last_transaction = pg_current_xact_id(), last_ordinal = 0
            WHERE singleton;
    END IF;
    RETURN NULL;
END $$;

CREATE OR REPLACE FUNCTION government.gov_jurisdiction_authority_capture() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS $$
DECLARE
    cut government.gov_jurisdiction_authority_epoch%ROWTYPE;
    previous_values jsonb;
    next_values jsonb;
BEGIN
    IF TG_RELID <> 'government.org_school_ministry_history'::regclass OR TG_LEVEL <> 'ROW' OR TG_WHEN <> 'AFTER' THEN
        RAISE EXCEPTION 'Unregistered jurisdiction authority writer';
    END IF;
    UPDATE government.gov_jurisdiction_authority_epoch SET last_ordinal = last_ordinal + 1
        WHERE singleton AND last_transaction = pg_current_xact_id() RETURNING * INTO cut;
    IF NOT FOUND THEN RAISE EXCEPTION 'Jurisdiction authority mutation has no fence'; END IF;
    -- Only jurisdiction identity/effective intervals are retained. No human actor/permission is inferred.
    IF TG_OP <> 'INSERT' THEN
        previous_values := jsonb_build_object('id', OLD.id, 'school_id', OLD.school_id,
            'ministry_id', OLD.ministry_id, 'valid_from', OLD.valid_from, 'valid_to', OLD.valid_to);
    END IF;
    IF TG_OP <> 'DELETE' THEN
        next_values := jsonb_build_object('id', NEW.id, 'school_id', NEW.school_id,
            'ministry_id', NEW.ministry_id, 'valid_from', NEW.valid_from, 'valid_to', NEW.valid_to);
    END IF;
    INSERT INTO government.gov_jurisdiction_authority_changes
        (epoch, cursor, ordinal, operation, history_id, before_values, after_values, writer_login, recorded_at)
        VALUES (cut.epoch, cut.cursor, cut.last_ordinal, TG_OP,
            COALESCE(next_values ->> 'id', previous_values ->> 'id')::uuid,
            previous_values, next_values, session_user, clock_timestamp());
    RETURN NULL;
END $$;

-- Broad owner-runtime CRUD grants (including later grantsOn/fixture regrants) do not allow forgery.
CREATE OR REPLACE FUNCTION government.gov_jurisdiction_authority_custody() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog AS $$
DECLARE cut government.gov_jurisdiction_authority_epoch%ROWTYPE;
BEGIN
    IF TG_OP = 'TRUNCATE' THEN RAISE EXCEPTION 'Jurisdiction authority custody cannot be truncated'; END IF;
    IF current_user <> pg_get_userbyid((SELECT relowner FROM pg_class WHERE oid = TG_RELID))
        OR pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'Jurisdiction authority custody is trigger-owned';
    END IF;
    IF TG_TABLE_NAME = 'gov_jurisdiction_authority_epoch' AND TG_OP = 'UPDATE' THEN
        IF NEW.singleton IS NOT DISTINCT FROM OLD.singleton AND NEW.epoch = OLD.epoch
            AND NEW.last_transaction = pg_current_xact_id()
            AND ((NEW.last_transaction IS DISTINCT FROM OLD.last_transaction
                    AND NEW.cursor = OLD.cursor + 1 AND NEW.last_ordinal = 0)
                OR (NEW.last_transaction IS NOT DISTINCT FROM OLD.last_transaction
                    AND NEW.cursor = OLD.cursor AND NEW.last_ordinal = OLD.last_ordinal + 1)) THEN
            RETURN NEW;
        END IF;
    ELSIF TG_TABLE_NAME = 'gov_jurisdiction_authority_changes' AND TG_OP = 'INSERT' THEN
        SELECT * INTO cut FROM government.gov_jurisdiction_authority_epoch WHERE singleton;
        IF cut.last_transaction = pg_current_xact_id() AND NEW.epoch = cut.epoch
            AND NEW.cursor = cut.cursor AND NEW.ordinal = cut.last_ordinal THEN
            RETURN NEW;
        END IF;
    END IF;
    RAISE EXCEPTION 'Jurisdiction authority custody cannot be rewritten';
END $$;

-- CREATE OR REPLACE retains the prior function owner. Reinstall must bind each
-- function to the creator of the newly installed custody relations, not stale privileges.
ALTER FUNCTION government.gov_jurisdiction_authority_begin() OWNER TO CURRENT_USER;
ALTER FUNCTION government.gov_jurisdiction_authority_capture() OWNER TO CURRENT_USER;
ALTER FUNCTION government.gov_jurisdiction_authority_custody() OWNER TO CURRENT_USER;

CREATE TRIGGER gov_jurisdiction_authority_begin
    BEFORE INSERT OR UPDATE OR DELETE OR TRUNCATE ON government.org_school_ministry_history
    FOR EACH STATEMENT EXECUTE FUNCTION government.gov_jurisdiction_authority_begin();
CREATE TRIGGER gov_jurisdiction_authority_capture
    AFTER INSERT OR UPDATE OR DELETE ON government.org_school_ministry_history
    FOR EACH ROW EXECUTE FUNCTION government.gov_jurisdiction_authority_capture();
CREATE TRIGGER gov_jurisdiction_epoch_custody
    BEFORE INSERT OR UPDATE OR DELETE ON government.gov_jurisdiction_authority_epoch
    FOR EACH ROW EXECUTE FUNCTION government.gov_jurisdiction_authority_custody();
CREATE TRIGGER gov_jurisdiction_epoch_truncate
    BEFORE TRUNCATE ON government.gov_jurisdiction_authority_epoch
    FOR EACH STATEMENT EXECUTE FUNCTION government.gov_jurisdiction_authority_custody();
CREATE TRIGGER gov_jurisdiction_changes_custody
    BEFORE INSERT OR UPDATE OR DELETE ON government.gov_jurisdiction_authority_changes
    FOR EACH ROW EXECUTE FUNCTION government.gov_jurisdiction_authority_custody();
CREATE TRIGGER gov_jurisdiction_changes_truncate
    BEFORE TRUNCATE ON government.gov_jurisdiction_authority_changes
    FOR EACH STATEMENT EXECUTE FUNCTION government.gov_jurisdiction_authority_custody();
ALTER TABLE government.org_school_ministry_history ENABLE ALWAYS TRIGGER gov_jurisdiction_authority_begin;
ALTER TABLE government.org_school_ministry_history ENABLE ALWAYS TRIGGER gov_jurisdiction_authority_capture;
ALTER TABLE government.gov_jurisdiction_authority_epoch ENABLE ALWAYS TRIGGER gov_jurisdiction_epoch_custody;
ALTER TABLE government.gov_jurisdiction_authority_epoch ENABLE ALWAYS TRIGGER gov_jurisdiction_epoch_truncate;
ALTER TABLE government.gov_jurisdiction_authority_changes ENABLE ALWAYS TRIGGER gov_jurisdiction_changes_custody;
ALTER TABLE government.gov_jurisdiction_authority_changes ENABLE ALWAYS TRIGGER gov_jurisdiction_changes_truncate;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('LOCK TABLE government.org_school_ministry_history, government.gov_jurisdiction_authority_epoch, government.gov_jurisdiction_authority_changes IN ACCESS EXCLUSIVE MODE');
        if (DB::table('government.gov_jurisdiction_authority_epoch')->where('cursor', '>', 0)->exists()
            || DB::table('government.gov_jurisdiction_authority_changes')->exists()) {
            throw new LogicException('Cannot remove used jurisdiction authority custody');
        }
        DB::unprepared(<<<'SQL'
DROP TRIGGER gov_jurisdiction_authority_begin ON government.org_school_ministry_history;
DROP TRIGGER gov_jurisdiction_authority_capture ON government.org_school_ministry_history;
DROP FUNCTION government.gov_jurisdiction_authority_begin();
DROP FUNCTION government.gov_jurisdiction_authority_capture();
DROP TABLE government.gov_jurisdiction_authority_changes;
DROP TABLE government.gov_jurisdiction_authority_epoch;
DROP FUNCTION government.gov_jurisdiction_authority_custody();
SQL);
    }
};
