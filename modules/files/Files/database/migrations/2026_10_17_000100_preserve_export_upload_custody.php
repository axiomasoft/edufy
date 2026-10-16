<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION att_export_upload_custody() RETURNS trigger LANGUAGE plpgsql AS $body$
BEGIN
    IF OLD.caller_service = 'government' AND OLD.purpose = 'government.contingent_export' THEN
        IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'export upload custody cannot be deleted'; END IF;
        IF (to_jsonb(NEW) - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'updated_at') THEN
            RAISE EXCEPTION 'export upload intent is immutable';
        END IF;
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$body$;
CREATE TRIGGER att_export_upload_custody BEFORE UPDATE OR DELETE ON att_uploads
    FOR EACH ROW EXECUTE FUNCTION att_export_upload_custody();
SQL);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::statement("ALTER TABLE att_uploads ADD CONSTRAINT att_export_custody_rollback_safe CHECK (caller_service <> 'government' OR purpose <> 'government.contingent_export')");
            DB::unprepared(<<<'SQL'
DROP TRIGGER att_export_upload_custody ON att_uploads;
DROP FUNCTION att_export_upload_custody();
ALTER TABLE att_uploads DROP CONSTRAINT att_export_custody_rollback_safe;
SQL);
        });
    }
};
