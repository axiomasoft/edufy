<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * D21: the persisted owner revision of a ClubStaffVerification, served by school.visibility.check and compared
 * exactly by Files. Every existing row gets the explicit baseline 1; afterwards the database itself advances the
 * value, so no writer (Eloquent save, query-builder bulk update, SQL) can skip or forge it:
 *  - an INSERT always starts at 1 and an UPDATE always stores previous + 1. A concurrent writer waits on the row
 *    lock and re-evaluates the trigger against the committed row, so increments are never lost;
 *  - a change of the linked ClubStaff identity (user_id) or school (school_id) is a change of the verification's
 *    applicant/reviewer facts and touches every linked verification once, through the same trigger.
 * The revision versions persisted object state only; authorization is re-evaluated on every request.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE org_club_staff_verifications ADD COLUMN revision bigint;
UPDATE org_club_staff_verifications SET revision = 1;
ALTER TABLE org_club_staff_verifications ALTER COLUMN revision SET DEFAULT 1;
ALTER TABLE org_club_staff_verifications ALTER COLUMN revision SET NOT NULL;
CREATE OR REPLACE FUNCTION club_verification_revision_guard() RETURNS trigger
LANGUAGE plpgsql
AS $body$
BEGIN
    IF TG_OP = 'INSERT' THEN
        NEW.revision := 1;
    ELSE
        NEW.revision := OLD.revision + 1;
    END IF;
    RETURN NEW;
END;
$body$;
CREATE TRIGGER club_verification_revision BEFORE INSERT OR UPDATE ON org_club_staff_verifications
    FOR EACH ROW EXECUTE FUNCTION club_verification_revision_guard();
CREATE OR REPLACE FUNCTION club_staff_revision_cascade() RETURNS trigger
LANGUAGE plpgsql
AS $body$
BEGIN
    IF NEW.user_id IS DISTINCT FROM OLD.user_id OR NEW.school_id IS DISTINCT FROM OLD.school_id THEN
        -- The table is addressed through the schema of the changed row, never through the session search_path.
        EXECUTE pg_catalog.format('UPDATE %I.org_club_staff_verifications SET updated_at = updated_at WHERE club_staff_id = $1', TG_TABLE_SCHEMA) USING NEW.id;
    END IF;
    RETURN NULL;
END;
$body$;
CREATE TRIGGER club_staff_revision AFTER UPDATE ON org_club_staff
    FOR EACH ROW EXECUTE FUNCTION club_staff_revision_cascade();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS club_staff_revision ON org_club_staff;
DROP FUNCTION IF EXISTS club_staff_revision_cascade();
DROP TRIGGER IF EXISTS club_verification_revision ON org_club_staff_verifications;
DROP FUNCTION IF EXISTS club_verification_revision_guard();
ALTER TABLE org_club_staff_verifications DROP COLUMN IF EXISTS revision;
SQL);
    }
};
