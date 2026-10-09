<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        $table = 'bil_credit_entries';

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION bil_credit_entries_append_only()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                RAISE EXCEPTION 'bil_credit_entries is append-only';
            END;
            $$;
            SQL);

        DB::unprepared(<<<SQL
            CREATE TRIGGER bil_credit_entries_append_only_trigger
            BEFORE UPDATE OR DELETE ON {$table}
            FOR EACH ROW
            EXECUTE FUNCTION bil_credit_entries_append_only();
            SQL);
    }

    public function down(): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        $table = 'bil_credit_entries';

        DB::unprepared("DROP TRIGGER IF EXISTS bil_credit_entries_append_only_trigger ON {$table}");
        DB::unprepared('DROP FUNCTION IF EXISTS bil_credit_entries_append_only()');
    }
};
