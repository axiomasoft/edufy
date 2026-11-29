<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\CalendarDay;

return new class extends Migration
{
    public function up(): void
    {
        $table = (new CalendarDay)->getTable();

        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");

        DB::statement("DROP POLICY IF EXISTS org_calendar_days_school_isolation ON {$table}");
        $school = <<<'SQL'
            school_id = (
                SELECT CASE
                    WHEN pg_catalog.current_setting('edufy.tenant_type', true) = 'school'
                        THEN NULLIF(pg_catalog.current_setting('edufy.tenant_id', true), '')::uuid
                    ELSE NULL
                END
            )
            SQL;
        DB::statement(<<<SQL
            CREATE POLICY org_calendar_days_school_isolation ON {$table} AS PERMISSIVE FOR ALL TO PUBLIC
            USING ({$school}) WITH CHECK ({$school})
            SQL);
    }

    public function down(): void
    {
        $table = (new CalendarDay)->getTable();

        DB::statement("DROP POLICY IF EXISTS org_calendar_days_school_isolation ON {$table}");
        DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
    }
};
