<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolStaff;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = (new SchoolStaff)->getTable();
        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->uuid('sanction_restore_token')->nullable());
        // Existing inactive staff have no proven event-owned deactivation. Do not invent provenance in a backfill.
        // Even a same-state dismissal in the same transaction invalidates restoration; timestamps cannot prove this.
        DB::unprepared(<<<SQL
CREATE OR REPLACE FUNCTION idt_staff_invalidate_sanction_restore() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.sanction_restore_token IS NOT DISTINCT FROM OLD.sanction_restore_token THEN
        NEW.sanction_restore_token := NULL;
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER idt_staff_invalidate_sanction_restore BEFORE UPDATE ON {$table}
FOR EACH ROW EXECUTE FUNCTION idt_staff_invalidate_sanction_restore();
SQL);
    }

    public function down(): void
    {
        $table = (new SchoolStaff)->getTable();
        DB::unprepared("DROP TRIGGER idt_staff_invalidate_sanction_restore ON {$table}; DROP FUNCTION idt_staff_invalidate_sanction_restore();");
        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('sanction_restore_token'));
    }
};
