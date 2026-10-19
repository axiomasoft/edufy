<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX jrn_marks_terminal_slot_uniq');
        DB::statement("CREATE UNIQUE INDEX jrn_marks_terminal_slot_uniq ON jrn_marks (student_id, class_subject_id, term_id, mark_kind) NULLS NOT DISTINCT WHERE mark_kind IN ('term', 'year', 'exam') AND corrects_mark_id IS NULL");
        DB::statement('ALTER TABLE jrn_marks ADD CONSTRAINT jrn_marks_no_self_correction CHECK (corrects_mark_id IS NULL OR corrects_mark_id <> id)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE jrn_marks DROP CONSTRAINT jrn_marks_no_self_correction');
        DB::statement('DROP INDEX jrn_marks_terminal_slot_uniq');
        DB::statement("CREATE UNIQUE INDEX jrn_marks_terminal_slot_uniq ON jrn_marks (student_id, class_subject_id, term_id, mark_kind) WHERE mark_kind IN ('term', 'year', 'exam')");
    }
};
