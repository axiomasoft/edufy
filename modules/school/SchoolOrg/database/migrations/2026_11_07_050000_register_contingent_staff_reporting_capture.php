<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Contracts\ReportingCapture;

return new class extends Migration
{
    public function up(): void
    {
        $this->registration(true);
    }

    public function down(): void
    {
        app(ReportingCapture::class)->lockBeforeMutation();
        if (DB::selectOne("SELECT to_regprocedure('school.idt_staff_capture_begin()') IS NOT NULL AS installed")->installed) {
            throw new LogicException('Remove dependent staff capture before its School reporting registration');
        }
        $this->registration(false);
    }

    private function registration(bool $staff): void
    {
        app(ReportingCapture::class)->lockBeforeMutation();
        $relations = $staff
            ? "'idt_school_enrollments', 'idt_student_enrollments', 'idt_school_staff'"
            : "'idt_school_enrollments', 'idt_student_enrollments'";
        // Legacy staff reinstall must preserve the later Journal participant.
        if (DB::selectOne("SELECT to_regprocedure('school.jrn_reporting_capture_begin()') IS NOT NULL AS installed")->installed) {
            $relations .= ", 'jrn_attendance', 'jrn_marks'";
        }
        if (DB::selectOne("SELECT to_regprocedure('school.jrn_gia_capture_begin()') IS NOT NULL AS installed")->installed) {
            $relations .= ", 'jrn_gia_admissions', 'jrn_gia_results'";
        }
        if (DB::selectOne("SELECT to_regprocedure('school.idt_document_capture_begin()') IS NOT NULL AS installed")->installed) {
            $relations .= ", 'idt_education_documents'";
        }
        DB::unprepared(<<<SQL
CREATE OR REPLACE FUNCTION school.org_reporting_capture_assert(writer regclass) RETURNS void
LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS \$\$
BEGIN
    IF pg_trigger_depth() < 1
        OR current_user <> pg_get_userbyid((SELECT relowner FROM pg_class WHERE oid = 'school.org_school_capture_epoch'::regclass))
        OR NOT EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE c.oid = writer AND n.nspname = 'school' AND c.relkind = 'r'
                AND c.relname IN ($relations)) THEN
        RAISE EXCEPTION 'School reporting capture requires a registered owner trigger';
    END IF;
END \$\$;
DO \$\$
DECLARE custody_owner name;
BEGIN
    SELECT pg_get_userbyid(relowner) INTO STRICT custody_owner
        FROM pg_class WHERE oid = 'school.org_school_capture_epoch'::regclass;
    EXECUTE format('ALTER FUNCTION school.org_reporting_capture_assert(regclass) OWNER TO %I', custody_owner);
END \$\$;
SQL);
    }
};
