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
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON mkt_author_profiles
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('user_id', 'verified_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON mkt_partner_agreements
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('accepted_by');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON mkt_purchases
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('buyer_id', 'student_id');
CREATE OR REPLACE TRIGGER k1_canonical_reference BEFORE INSERT OR UPDATE ON mkt_submissions
    FOR EACH ROW EXECUTE FUNCTION k1_guard_canonical_reference('reviewed_by', 'submitted_by');
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS k1_canonical_reference ON mkt_author_profiles;
DROP TRIGGER IF EXISTS k1_canonical_reference ON mkt_partner_agreements;
DROP TRIGGER IF EXISTS k1_canonical_reference ON mkt_purchases;
DROP TRIGGER IF EXISTS k1_canonical_reference ON mkt_submissions;
SQL);
    }
};
