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
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON cnt_modules
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('age_rated_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON cnt_qa_reviews
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('reviewed_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON cnt_scripts
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('approved_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON cnt_style_profiles
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('created_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON kb_entries
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('created_by', 'moderated_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON kb_pretraining_completions
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON kb_sources
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('created_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON vid_storyboards
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('approved_by');
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS k1_canonical_reference ON cnt_modules;
DROP TRIGGER IF EXISTS k1_canonical_reference ON cnt_qa_reviews;
DROP TRIGGER IF EXISTS k1_canonical_reference ON cnt_scripts;
DROP TRIGGER IF EXISTS k1_canonical_reference ON cnt_style_profiles;
DROP TRIGGER IF EXISTS k1_canonical_reference ON kb_entries;
DROP TRIGGER IF EXISTS k1_canonical_reference ON kb_pretraining_completions;
DROP TRIGGER IF EXISTS k1_canonical_reference ON kb_sources;
DROP TRIGGER IF EXISTS k1_canonical_reference ON vid_storyboards;
SQL);
    }
};
