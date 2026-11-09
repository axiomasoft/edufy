<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolStaff;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $table = (new SchoolStaff)->getTable();
        // Profile edits must preserve provenance. Explicit membership/lifecycle writes still invalidate it,
        // even when is_active/fired_at keep their exact previous values (same-day dismissal).
        DB::unprepared(<<<SQL
DROP TRIGGER idt_staff_invalidate_sanction_restore ON {$table};
CREATE TRIGGER idt_staff_invalidate_sanction_restore
BEFORE UPDATE OF id, user_id, school_id, hired_at, is_active, fired_at ON {$table}
FOR EACH ROW EXECUTE FUNCTION idt_staff_invalidate_sanction_restore();
SQL);
    }

    public function down(): void
    {
        $table = (new SchoolStaff)->getTable();
        DB::unprepared(<<<SQL
DROP TRIGGER idt_staff_invalidate_sanction_restore ON {$table};
CREATE TRIGGER idt_staff_invalidate_sanction_restore BEFORE UPDATE ON {$table}
FOR EACH ROW EXECUTE FUNCTION idt_staff_invalidate_sanction_restore();
SQL);
    }
};
