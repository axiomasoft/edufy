<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Installation and the first generation must cover the same committed school set.
        DB::unprepared(<<<'SQL'
LOCK TABLE org_schools IN SHARE ROW EXCLUSIVE MODE;
CREATE TABLE org_school_census_generation (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    generation uuid NOT NULL
);
INSERT INTO org_school_census_generation VALUES (true, gen_random_uuid());
CREATE OR REPLACE FUNCTION org_school_census_bump() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE org_school_census_generation SET generation = gen_random_uuid() WHERE singleton;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'School census generation is unavailable';
    END IF;
    RETURN NULL;
END;
$$;
CREATE TRIGGER org_school_census_mutation
    BEFORE INSERT OR UPDATE OR DELETE OR TRUNCATE ON org_schools
    FOR EACH STATEMENT EXECUTE FUNCTION org_school_census_bump();
CREATE OR REPLACE FUNCTION org_school_census_custody() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'UPDATE' OR pg_trigger_depth() < 2 THEN
        RAISE EXCEPTION 'School census generation is trigger-owned';
    END IF;
    IF NEW.singleton IS DISTINCT FROM OLD.singleton OR NEW.generation = OLD.generation THEN
        RAISE EXCEPTION 'School census generation cannot be reused';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER org_school_census_custody
    BEFORE INSERT OR UPDATE OR DELETE ON org_school_census_generation
    FOR EACH ROW EXECUTE FUNCTION org_school_census_custody();
CREATE TRIGGER org_school_census_truncate
    BEFORE TRUNCATE ON org_school_census_generation
    FOR EACH STATEMENT EXECUTE FUNCTION org_school_census_custody();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER org_school_census_mutation ON org_schools;
DROP FUNCTION org_school_census_bump();
DROP TABLE org_school_census_generation;
DROP FUNCTION org_school_census_custody();
SQL);
    }
};
